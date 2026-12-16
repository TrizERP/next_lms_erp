<?php

namespace App\Domain\AI\Agents;

use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Recommendations\RecommendationDrafter;
use App\Domain\AI\Signals\SignalStore;
use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Governance\GovernanceValidator;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\Ontology\EntityResolver;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Runs agents, and is the only thing that does.
 *
 * Every rule that must hold for *all* agents lives here rather than in the agents:
 * the role check, the tenant pinning, the verb ceiling, the run record, the audit
 * trail, and the failure handling. A new agent written next year inherits all of it
 * without knowing it exists, which is the point — an agent cannot forget a rule it
 * was never asked to implement.
 *
 * The scope is pinned once, at the start, from the McpRequestContext the caller was
 * already authenticated under. It is never re-derived mid-run and never taken from
 * agent input, so an agent cannot ask to be run against another school.
 */
class AgentRunner
{
    public function __construct(
        private readonly AgentRegistry $registry,
        private readonly Container $container,
        private readonly GovernanceValidator $governance,
        private readonly AiAuditLogger $audit,
        private readonly EntityResolver $entities,
        private readonly GraphQueryService $graph,
        private readonly SignalStore $signals,
        private readonly EvidenceStore $evidence,
        private readonly CaseBuilder $cases,
        private readonly ExplanationBuilder $explanations,
        private readonly RecommendationDrafter $recommendations,
        private readonly ContextGraphResolver $contextGraph,
        // Additive (Shared Context Graph Phase 2). Threaded into every
        // AgentContext this runner builds, so AgentContext::sharedContextFor()
        // has a real resolved contract rather than falling back to its own
        // lazy app() resolution. No existing agent is required to call it.
        //
        // Nullable with a default, deliberately -- not a hard constructor
        // requirement. AgentRunner is directly constructed with positional
        // arguments (bypassing the container, and this exact 12-argument
        // list) in two existing DevPilot test files
        // (DevPilotWorkflowTest.php, Work/DevStackTestCase.php). A required
        // 13th argument there is a hard ArgumentCountError, not a
        // behavior change -- the AiServiceProvider binding (the only
        // production call site) still passes the real resolved contract
        // explicitly, unaffected by this default.
        private readonly ?ContextAssemblyContract $sharedContext = null,
    ) {
    }

    /**
     * Run an agent by key.
     *
     * @return array{
     *   run_id:int|null, status:string, summary:string, result:array,
     *   counters:array, error:string|null
     * }
     */
    public function run(
        string $agentKey,
        McpRequestContext $scope,
        array $input = [],
        string $triggerType = 'manual',
        ?string $triggerReference = null
    ): array {
        $manifest = $this->registry->find($agentKey, $scope->selectedInstituteId);

        if (! $manifest) {
            return $this->refuse($agentKey, $scope, 'No such agent, or it is disabled.', $input, $triggerType);
        }

        // Role gate, before anything is written.
        $roleReport = $this->governance->authorizeRole($scope, $manifest->allowedRoles);

        if (! $roleReport->passed) {
            $this->audit->recordRejection(
                $roleReport->reason() ?? 'Role not permitted.',
                $scope,
                [
                    'actor_label' => $manifest->name,
                    'related_type' => 'ai_agents',
                    'related_id' => $manifest->id,
                    'payload' => ['agent_key' => $agentKey, 'role' => $scope->role],
                ]
            );

            return $this->refuse($agentKey, $scope, $roleReport->reason() ?? 'Not permitted.', $input, $triggerType);
        }

        $runId = $this->openRun($manifest, $scope, $input, $triggerType, $triggerReference);

        $agent = $this->instantiate($manifest);

        if (! $agent instanceof Agent) {
            $this->closeRun($runId, 'failed', [], [], null, 'Agent class does not implement the Agent contract.');

            return $this->refuse(
                $agentKey,
                $scope,
                'This agent is misconfigured and cannot run.',
                $input,
                $triggerType,
                $runId
            );
        }

        $context = new AgentContext(
            manifest: $manifest,
            scope: $scope,
            runId: $runId ?? 0,
            input: $input,
            entities: $this->entities,
            graph: $this->graph,
            signals: $this->signals,
            evidence: $this->evidence,
            cases: $this->cases,
            explanations: $this->explanations,
            recommendations: $this->recommendations,
            contextGraph: $this->contextGraph,
            sharedContext: $this->sharedContext,
        );

        $this->audit->record(AiAuditLogger::AGENT_RUN_STARTED, $scope, [
            'actor_type' => 'agent',
            'actor_label' => $manifest->name,
            'related_type' => 'ai_agent_runs',
            'related_id' => $runId,
            'message' => sprintf('Agent %s started.', $manifest->key),
            'payload' => ['trigger' => $triggerType, 'input' => $input],
        ]);

        $startedAt = microtime(true);

        try {
            $result = $agent->run($context);
            $summary = $agent->summarize($result);
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            // A run that overruns its declared budget is recorded as such rather than
            // silently accepted — the timeout is a statement about expected cost.
            $status = $durationMs > ($manifest->timeoutSeconds * 1000) ? 'timed_out' : 'completed';

            $this->closeRun(
                $runId,
                $status,
                $result,
                $context->toolCalls(),
                $context->counters(),
                null,
                $durationMs,
                $result['confidence'] ?? null
            );

            $this->audit->record(AiAuditLogger::AGENT_RUN_COMPLETED, $scope, [
                'actor_type' => 'agent',
                'actor_label' => $manifest->name,
                'related_type' => 'ai_agent_runs',
                'related_id' => $runId,
                'message' => $summary,
                'payload' => $context->counters() + ['duration_ms' => $durationMs, 'status' => $status],
            ]);

            return [
                'run_id' => $runId,
                'status' => $status,
                'summary' => $summary,
                'result' => $result,
                'counters' => $context->counters(),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            // Paused for a person's decision: not a failure, so it is recorded and reported as what it is.
            if ($exception instanceof \App\Domain\AI\Orchestration\AwaitsApproval) {
                $this->closeRun($runId, 'awaiting_approval', [], $context->toolCalls(), $context->counters(), $exception->getMessage(), $durationMs);

                $this->audit->record(AiAuditLogger::AGENT_RUN_COMPLETED, $scope, [
                    'actor_type' => 'agent',
                    'actor_label' => $manifest->name,
                    'related_type' => 'ai_agent_runs',
                    'related_id' => $runId,
                    'message' => $exception->getMessage(),
                    'payload' => ['duration_ms' => $durationMs, 'status' => 'awaiting_approval'],
                ]);

                return [
                    'run_id' => $runId,
                    'status' => 'awaiting_approval',
                    'summary' => 'Waiting for a person to approve before continuing.',
                    'result' => [],
                    'counters' => $context->counters(),
                    'error' => $exception->getMessage(),
                    'non_retryable' => true,
                ];
            }

            $this->closeRun(
                $runId,
                'failed',
                [],
                $context->toolCalls(),
                $context->counters(),
                $exception->getMessage(),
                $durationMs
            );

            $this->audit->record(AiAuditLogger::AGENT_RUN_FAILED, $scope, [
                'actor_type' => 'agent',
                'actor_label' => $manifest->name,
                'related_type' => 'ai_agent_runs',
                'related_id' => $runId,
                'outcome' => 'failure',
                'message' => $exception->getMessage(),
                'payload' => ['duration_ms' => $durationMs],
            ]);

            return [
                'run_id' => $runId,
                'status' => 'failed',
                'summary' => 'The agent could not complete its analysis.',
                'result' => [],
                'counters' => $context->counters(),
                // The cause (provider text, SQL, hosts) stays in the run record and audit log; the caller gets a reference.
                'error' => $exception instanceof \App\Domain\AI\Orchestration\NonRetryableFailure
                    ? $exception->getMessage()
                    : 'The agent run failed (reference ' . $runId . '). An administrator can see the details in the AI run log.',
                'non_retryable' => $exception instanceof \App\Domain\AI\Orchestration\NonRetryableFailure,
            ];
        }
    }

    /**
     * Run history, newest first. Used by the AI Administration run log.
     */
    public function runs(McpRequestContext $scope, ?string $agentKey = null, int $limit = 50): array
    {
        if (! Schema::hasTable('ai_agent_runs')) {
            return [];
        }

        $query = DB::table('ai_agent_runs')
            ->where('sub_institute_id', $scope->selectedInstituteId);

        if ($agentKey !== null) {
            $query->where('agent_key', $agentKey);
        }

        $rows = $query->orderByDesc('id')->limit($limit)->get();

        // Who pressed Run, by name, within this institute only.
        $names = $rows->pluck('triggered_by')->filter()->unique()->values()->all() === []
            ? collect()
            : DB::table('tbluser')->where('sub_institute_id', $scope->selectedInstituteId)
                ->whereIn('id', $rows->pluck('triggered_by')->filter()->unique()->values()->all())
                ->get(['id', 'first_name', 'last_name'])
                ->mapWithKeys(fn ($u) => [(int) $u->id => trim($u->first_name . ' ' . $u->last_name)]);

        return $rows
            ->map(fn ($row) => [
                'triggered_by' => $row->triggered_by ? (int) $row->triggered_by : null,
                'triggered_by_name' => $names[(int) $row->triggered_by] ?? null,
                'id' => (int) $row->id,
                'reference' => $row->run_reference,
                'agent_key' => $row->agent_key,
                'trigger_type' => $row->trigger_type,
                'status' => $row->status,
                'confidence' => $row->confidence === null ? null : (float) $row->confidence,
                'signals_detected' => (int) $row->signals_detected,
                'evidence_collected' => (int) $row->evidence_collected,
                'cases_opened' => (int) $row->cases_opened,
                'recommendations_drafted' => (int) $row->recommendations_drafted,
                'started_at' => $row->started_at,
                'finished_at' => $row->finished_at,
                'duration_ms' => $row->duration_ms === null ? null : (int) $row->duration_ms,
                'error_message' => $row->error_message,
            ])
            ->all();
    }

    // ---------------------------------------------------------------- internals

    private function instantiate(AgentManifest $manifest): ?object
    {
        if (! class_exists($manifest->runnerClass)) {
            return null;
        }

        try {
            return $this->container->make($manifest->runnerClass);
        } catch (Throwable) {
            return null;
        }
    }

    private function openRun(
        AgentManifest $manifest,
        McpRequestContext $scope,
        array $input,
        string $triggerType,
        ?string $triggerReference
    ): ?int {
        if (! Schema::hasTable('ai_agent_runs')) {
            return null;
        }

        return (int) DB::table('ai_agent_runs')->insertGetId([
            'run_reference' => $this->nextReference(),
            'agent_id' => $manifest->id,
            'agent_key' => $manifest->key,
            'trigger_type' => $triggerType,
            'trigger_reference' => $triggerReference,
            'triggered_by' => $scope->userId,
            'subject_entity_key' => $input['subject_entity_key'] ?? null,
            'subject_id' => isset($input['subject_id']) && is_numeric($input['subject_id'])
                ? (int) $input['subject_id']
                : null,
            'input' => json_encode($input),
            'status' => 'running',
            'started_at' => now(),
            // Scope pinned here, once.
            'sub_institute_id' => $scope->selectedInstituteId,
            'client_id' => $scope->clientId,
            'academic_year' => $scope->academicYear,
            'term_id' => $scope->termId,
            'actor_role' => $scope->role,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function closeRun(
        ?int $runId,
        string $status,
        array $result,
        array $toolCalls,
        ?array $counters,
        ?string $error,
        ?int $durationMs = null,
        mixed $confidence = null
    ): void {
        if ($runId === null || ! Schema::hasTable('ai_agent_runs')) {
            return;
        }

        DB::table('ai_agent_runs')->where('id', $runId)->update([
            'status' => $status,
            'output' => $result === [] ? null : json_encode($result),
            'tool_calls' => $toolCalls === [] ? null : json_encode($toolCalls),
            'signals_detected' => $counters['signals_detected'] ?? 0,
            'evidence_collected' => $counters['evidence_collected'] ?? 0,
            'cases_opened' => $counters['cases_opened'] ?? 0,
            'recommendations_drafted' => $counters['recommendations_drafted'] ?? 0,
            'confidence' => is_numeric($confidence) ? (float) $confidence : null,
            'error_message' => $error,
            'finished_at' => now(),
            'duration_ms' => $durationMs,
            'updated_at' => now(),
        ]);
    }

    private function refuse(
        string $agentKey,
        McpRequestContext $scope,
        string $reason,
        array $input,
        string $triggerType,
        ?int $runId = null
    ): array {
        return [
            'run_id' => $runId,
            'status' => 'rejected',
            'summary' => $reason,
            'result' => [],
            'counters' => [
                'signals_detected' => 0,
                'evidence_collected' => 0,
                'cases_opened' => 0,
                'recommendations_drafted' => 0,
            ],
            'error' => $reason,
        ];
    }

    /**
     * The next run reference for this year.
     *
     * Derived from the highest *sequence* in use, not from the newest row by id. Those
     * are the same number only while every insert lands in order and no row is ever
     * removed — and neither holds. Two runs starting together both read the same newest
     * row and computed the same sequence; the first inserted it, and the second crashed
     * on the unique index with "Duplicate entry 'RUN-2026-000213'", taking an agent run
     * down for a reason that had nothing to do with the analysis it was performing.
     *
     * `MAX(CAST(suffix))` closes that off for the ordinary case, and the caller retries
     * on the genuine race, because two processes can still read the same maximum before
     * either writes. Reserving the number through a sequence table would be the airtight
     * fix; it would also mean a new table, and this is a reference string, not a ledger
     * entry.
     */
    private function nextReference(): string
    {
        $prefix = sprintf('RUN-%d-', now()->year);

        $highest = (int) DB::table('ai_agent_runs')
            ->where('run_reference', 'like', $prefix . '%')
            ->selectRaw('MAX(CAST(SUBSTRING(run_reference, ?) AS UNSIGNED)) as seq', [strlen($prefix) + 1])
            ->value('seq');

        return $prefix . str_pad((string) ($highest + 1), 6, '0', STR_PAD_LEFT);
    }
}
