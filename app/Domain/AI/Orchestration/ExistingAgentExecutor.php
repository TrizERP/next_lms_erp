<?php

namespace App\Domain\AI\Orchestration;

use App\Brain\Intelligence\CrossModuleInsights;
use App\Brain\Intelligence\ExecutionCenter;
use App\Brain\Intelligence\AttendanceIntelligence;
use App\Brain\Intelligence\ResultIntelligence;
use App\Brain\Support\AcademicYear;
use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\Agents\AgentManifest;
use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Recommendations\RecommendationDrafter;
use App\Domain\AI\Signals\SignalStore;
use App\Domain\Governance\Verb;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\Ontology\EntityResolver;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Contracts\Container\Container;
use RuntimeException;
use Throwable;

/**
 * Executes any real existing agent discovered by CentralAgentRegistry without
 * duplicating its business logic or bypassing its governance/tenant rules.
 */
class ExistingAgentExecutor
{
    public function __construct(
        private readonly AgentRunner $agentRunner,
        private readonly Container $container,
        private readonly AdministratorCheck $adminCheck,
        private readonly EntityResolver $entities,
        private readonly GraphQueryService $graph,
        private readonly SignalStore $signals,
        private readonly EvidenceStore $evidence,
        private readonly CaseBuilder $cases,
        private readonly ExplanationBuilder $explanations,
        private readonly RecommendationDrafter $recommendations,
    ) {
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *   status: string,
     *   summary: string,
     *   result: array<string, mixed>,
     *   agent_run_id: int|null,
     *   counters: array<string, int>,
     *   error: string|null
     * }
     */
    public function execute(
        AgentDescriptor $descriptor,
        McpRequestContext $scope,
        array $input,
        string $runReference
    ): array {
        if (! $descriptor->permitsRole($scope->role)) {
            return [
                'status' => 'rejected',
                'summary' => sprintf('Role "%s" is not authorized for agent "%s".', $scope->role, $descriptor->key),
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => 'Role not authorized.',
            ];
        }

        return match ($descriptor->source) {
            'ai_agents' => $this->runManifestAgent($descriptor, $scope, $input, $runReference),
            'code_agent' => $this->runCodeAgent($descriptor, $scope, $input),
            'module_pipeline' => $this->runModulePipeline($descriptor, $scope, $input, $runReference),
            'brain_intelligence' => $this->runBrainIntelligence($descriptor, $scope, $input),
            'state_pipeline' => $this->container->make(StatePipelineCatalog::class)->run($descriptor->key, $scope, $input, $runReference),
            default => throw new RuntimeException("Unsupported agent source '{$descriptor->source}'."),
        };
    }

    private function runManifestAgent(
        AgentDescriptor $descriptor,
        McpRequestContext $scope,
        array $input,
        string $runReference
    ): array {
        $run = $this->agentRunner->run(
            $descriptor->key,
            $scope,
            $input,
            'coordinator',
            $runReference
        );

        return [
            'status' => (string) ($run['status'] ?? 'failed'),
            'summary' => (string) ($run['summary'] ?? ''),
            'result' => (array) ($run['result'] ?? []),
            'agent_run_id' => isset($run['run_id']) ? (int) $run['run_id'] : null,
            'counters' => (array) ($run['counters'] ?? []),
            'error' => $run['error'] ?? null,
            'non_retryable' => (bool) ($run['non_retryable'] ?? false),
        ];
    }

    private function runCodeAgent(
        AgentDescriptor $descriptor,
        McpRequestContext $scope,
        array $input
    ): array {
        $agent = $this->container->make($descriptor->runnerClass);
        if (! $agent instanceof Agent) {
            throw new RuntimeException("Class {$descriptor->runnerClass} does not implement Agent.");
        }

        $manifest = new AgentManifest(
            id: 0,
            key: $descriptor->key,
            name: $descriptor->name,
            domain: $descriptor->domain,
            runnerClass: $descriptor->runnerClass,
            agentType: $descriptor->agentType,
            purpose: $descriptor->purpose,
            allowedTools: $descriptor->tools,
            allowedEntities: $descriptor->entities,
            allowedSignalKeys: $descriptor->signals,
            maxVerb: Verb::fromName($descriptor->maxVerb),
            mayExecuteActions: $descriptor->mayExecuteActions,
            allowedRoles: $descriptor->allowedRoles,
            subInstituteId: $scope->selectedInstituteId,
        );

        $context = new AgentContext(
            manifest: $manifest,
            scope: $scope,
            runId: 0,
            input: $input,
            entities: $this->entities,
            graph: $this->graph,
            signals: $this->signals,
            evidence: $this->evidence,
            cases: $this->cases,
            explanations: $this->explanations,
            recommendations: $this->recommendations,
        );

        $result = $agent->run($context);

        return [
            'status' => 'completed',
            'summary' => $agent->summarize($result),
            'result' => $result,
            'agent_run_id' => null,
            'counters' => $context->counters(),
            'error' => null,
        ];
    }

    private function runModulePipeline(
        AgentDescriptor $descriptor,
        McpRequestContext $scope,
        array $input,
        string $runReference = ''
    ): array {
        if ($descriptor->key === 'pipeline:users' && ! $this->adminCheck->isAdministrator($scope)) {
            return [
                'status' => 'rejected',
                'summary' => 'The Users pipeline requires administrator privileges.',
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => 'Administrator access required.',
            ];
        }

        /** @var ModuleAgentPipeline $pipeline */
        $pipeline = $this->container->make($descriptor->runnerClass);
        $options = array_filter([
            'limit' => $input['limit'] ?? null,
            'persist' => $input['persist'] ?? false,
            'academic_year' => $input['academic_year'] ?? $scope->academicYear,
            'days' => $input['days'] ?? null,
            'min_attendance_rate' => $input['min_attendance_rate'] ?? null,
            'standard_id' => $input['standard_id'] ?? null,
        ], static fn ($v) => $v !== null);

        // Inside an orchestration run, every module pipeline runs stage by stage through the pipeline's own runStep():
        // a durable checkpoint per stage, a recorded hand-off between stages, a diagnosed failure and resume from the
        // first unfinished stage. Without a run reference (or when its run state cannot be located) it is one call, as before.
        $staged = $runReference !== '' ? PipelineStageRunner::definitionsFor($pipeline) : null;
        if ($staged !== null) {
            return $this->container->make(PipelineStageRunner::class)->run(
                $descriptor->key,
                $descriptor->name,
                $pipeline,
                $scope,
                $options,
                $runReference,
                $staged['steps'],
                $staged['defs']
            );
        }

        $out = $pipeline->runPipeline($scope->selectedInstituteId, $scope, $options);
        $ok = (bool) ($out['success'] ?? false);
        $status = ! $ok ? 'failed' : ((string) ($out['status'] ?? 'completed'));

        $headline = $out['final']['headline']
            ?? $out['message']
            ?? sprintf('%s finished (%s).', $descriptor->name, $status);

        return [
            'status' => $status,
            'summary' => (string) $headline,
            'result' => $out,
            'agent_run_id' => null,
            'counters' => [
                'steps_executed' => count((array) ($out['steps'] ?? [])),
            ],
            'error' => $ok ? null : (string) ($out['message'] ?? 'Pipeline step failed.'),
        ];
    }

    private function runBrainIntelligence(
        AgentDescriptor $descriptor,
        McpRequestContext $scope,
        array $input
    ): array {
        $tenantId = (string) $scope->selectedInstituteId;
        $syear = isset($input['syear'])
            ? (string) $input['syear']
            : AcademicYear::resolve($tenantId, $scope->academicYear ? (string) $scope->academicYear : null);

        if ($descriptor->key === 'brain:cross_module') {
            $att = new AttendanceIntelligence($tenantId, $syear);
            $res = new ResultIntelligence($tenantId, $syear);
            $attCov = $att->coverage();
            $resCov = $res->coverage();
            $attOk = (bool) ($attCov['available'] ?? false);
            $resOk = (bool) ($resCov['available'] ?? false);

            $insight = CrossModuleInsights::attendanceVsResults(
                $attOk ? $att->byStandard() : [],
                $resOk ? $res->byClass() : [],
                $attOk ? ($att->position()['attendanceRate'] ?? null) : null,
                $resOk ? ($res->position()['meanPercentage'] ?? null) : null,
                $syear
            );

            return [
                'status' => 'completed',
                'summary' => (string) ($insight['headline'] ?? $insight['summary'] ?? 'Cross-module attendance vs results analysis completed.'),
                'result' => [
                    'academic_year' => $syear,
                    'attendance_available' => $attOk,
                    'result_available' => $resOk,
                    'insight' => $insight,
                ],
                'agent_run_id' => null,
                'counters' => ['insights' => 1],
                'error' => null,
            ];
        }

        if ($descriptor->key === 'brain:execution_center') {
            $center = new ExecutionCenter($tenantId);
            $payload = $center->build(['perPage' => (int) ($input['limit'] ?? 20)]);

            return [
                'status' => 'completed',
                'summary' => ! empty($payload['available'])
                    ? sprintf('Execution Center loaded (%d attention item(s), %d impact record(s)).', count((array) ($payload['attention'] ?? [])), count((array) ($payload['impact'] ?? [])))
                    : (string) ($payload['message'] ?? 'Execution Center unavailable.'),
                'result' => $payload,
                'agent_run_id' => null,
                'counters' => [
                    'attention' => count((array) ($payload['attention'] ?? [])),
                    'impact' => count((array) ($payload['impact'] ?? [])),
                ],
                'error' => null,
            ];
        }

        $analyticsClass = $descriptor->runnerClass;
        $rulesClass = $descriptor->metadata['rules_class'] ?? null;

        try {
            $analytics = new $analyticsClass($tenantId, $syear);
            $coverage = method_exists($analytics, 'coverage') ? $analytics->coverage() : ['available' => true];
            $position = method_exists($analytics, 'position') ? $analytics->position() : null;
            $raised = ['findings' => [], 'ruleStatus' => []];

            if (! empty($coverage['available']) && is_string($rulesClass) && class_exists($rulesClass)) {
                $rules = new $rulesClass($analytics, $syear);
                if (method_exists($rules, 'run')) {
                    $raised = $rules->run();
                }
            }

            $findingCount = count((array) ($raised['findings'] ?? []));

            return [
                'status' => 'completed',
                'summary' => ! empty($coverage['available'])
                    ? sprintf('%s completed: %d signal finding(s) evaluated.', $descriptor->name, $findingCount)
                    : sprintf('%s: %s', $descriptor->name, (string) ($coverage['reason'] ?? 'No live data in scope.')),
                'result' => [
                    'module' => $descriptor->module,
                    'product' => $descriptor->product,
                    'academic_year' => $syear,
                    'coverage' => $coverage,
                    'position' => $position,
                    'findings' => $raised['findings'] ?? [],
                    'rule_status' => $raised['ruleStatus'] ?? [],
                ],
                'agent_run_id' => null,
                'counters' => ['findings' => $findingCount],
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'failed',
                'summary' => $descriptor->name . ' failed.',
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => $e->getMessage(),
            ];
        }
    }
}
