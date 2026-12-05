<?php

namespace App\Domain\AI\DevPilot;

use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Str;

/**
 * Builds the pilot's task graph and hands it to the existing WorkflowOrchestrator. There is no second engine: the seven
 * agents are ordinary tasks, so retries, checkpoints, resume, handoffs, usage tracking and the audit all come from the
 * orchestrator. A task that needs a person's approval stops without retrying, its dependants are blocked, and `resume`
 * continues from there once the person has decided.
 */
class DevPilotWorkflow
{
    public function __construct(private readonly DevPilotPolicy $policy, private readonly WorkflowOrchestrator $orchestrator)
    {
    }

    /**
     * The seven tasks, in order, with the result of each mapped into the next.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function tasks(): array
    {
        $t = static fn (string $id, string $agent, array $dependsOn, array $mapping, ?int $retries = null) => [
            'task_id' => $id,
            'agent_key' => $agent,
            'depends_on' => $dependsOn,
            'execution_mode' => 'sequential',
            'input_mapping' => $mapping,
            'max_retries' => $retries,
        ];

        return [
            $t('analyse', 'dev_requirement_analysis', [], []),
            $t('plan', 'dev_planning', ['analyse'], ['analysis' => 'tasks.analyse.result']),
            $t('code', 'dev_code_development', ['plan'], ['analysis' => 'tasks.analyse.result', 'plan' => 'tasks.plan.result']),
            $t('test', 'dev_testing', ['code'], []),
            $t('fix', 'dev_error_fixing', ['test'], ['test_result' => 'tasks.test.result']),
            $t('review', 'dev_code_review', ['fix'], ['fix' => 'tasks.fix.result']),
            $t('github', 'dev_github_integration', ['review'], [
                'plan' => 'tasks.plan.result', 'fix' => 'tasks.fix.result', 'review' => 'tasks.review.result',
            ], 0),
        ];
    }

    /**
     * Create a fresh sandbox for this institute and run the whole workflow. Stops (resumably) at any approval gate.
     *
     * @param  array<string, mixed>  $options
     * @return array{workspace: string, run: array<string, mixed>}
     */
    public function start(string $requirement, McpRequestContext $scope, array $options = [], ?callable $onEvent = null): array
    {
        if (! $this->policy->enabled()) {
            throw new SandboxViolation('Autonomous Development is switched off (ai.dev_pilot.enabled).');
        }
        $requirement = trim($requirement);
        if ($requirement === '' || mb_strlen($requirement) > 4000) {
            throw new \InvalidArgumentException('A requirement of 1-4000 characters is needed.');
        }

        $key = 'dp-' . Str::lower(Str::random(12));
        SandboxWorkspace::create($this->policy, (int) $scope->selectedInstituteId, $key);

        $run = $this->orchestrator->orchestrate($requirement, $scope, [
            'product' => DevPilotCatalog::DOMAIN,
            'tasks' => self::tasks(),
            'input' => ['workspace' => $key, 'requirement' => $requirement],
        ] + $options, $onEvent);

        return ['workspace' => $key, 'run' => $run];
    }
}
