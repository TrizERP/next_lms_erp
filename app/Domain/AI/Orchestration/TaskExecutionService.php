<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Closure;

/**
 * Executes one orchestration task: the single place that turns "run this agent for this scope" into a final outcome.
 *
 * Both the in-process path (WorkflowOrchestrator) and the queue worker (RunOrchestrationTaskJob) call this, so a task
 * is retried, timed and attributed identically wherever it runs. It adds nothing to what an agent may do: every call
 * still goes through ExistingAgentExecutor, which goes through AgentRunner's role check, tenant pinning and audit.
 */
class TaskExecutionService
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly ExistingAgentExecutor $executor,
        private readonly TaskAttemptRunner $attempts,
    ) {
    }

    /**
     * @param  array<string, mixed>  $input  the handoff-resolved input
     * @param  (Closure(array<string, mixed>): void)|null  $onAttempt
     * @return array<string, mixed> outcome + `attempts` + `attempt_history`
     */
    public function execute(
        string $agentKey,
        McpRequestContext $scope,
        array $input,
        string $runReference,
        ?int $runId = null,
        ?int $retries = null,
        ?int $deadline = null,
        ?Closure $onAttempt = null,
    ): array {
        $descriptor = $this->registry->find($agentKey, $scope->selectedInstituteId);
        if (! $descriptor || ! $descriptor->available) {
            return [
                'status' => 'failed',
                'summary' => 'Agent is unavailable in CentralAgentRegistry.',
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => 'Agent is unavailable in CentralAgentRegistry.',
                'attempts' => 1,
                'attempt_history' => [],
            ];
        }

        $res = $this->attempts->run(
            fn (int $n): array => OrchestrationUsageContext::within(
                $runId,
                $scope->userId,
                'orchestration',
                fn (): array => $this->executor->execute($descriptor, $scope, $input, $runReference)
            ),
            $retries,
            $deadline,
            $onAttempt
        );

        return $res['outcome'] + ['attempts' => $res['attempts'], 'attempt_history' => $res['history']];
    }
}
