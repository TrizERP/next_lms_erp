<?php

namespace App\Domain\Intelligence\Jobs;

use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Services\Mcp\McpRequestContext;

/**
 * GoalEngine over the existing orchestration queue: the same plan-then-submit sequence as
 * OrchestrationController::submit. Nothing runs inside the HTTP call; AutonomousSupervisor picks the ticket up.
 */
final class OrchestrationGoalEngine implements GoalEngine
{
    public function __construct(
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationQueue $queue,
        private readonly OrchestrationRunStore $runs,
    ) {
    }

    public function validate(string $goal, McpRequestContext $scope, array $options): void
    {
        $this->orchestrator->plan($goal, $scope, $options);
    }

    public function submit(string $goal, McpRequestContext $scope, array $options): string
    {
        $entry = $this->queue->submit($goal, $scope, $options);

        return (string) $entry['ticket'];
    }

    public function find(string $reference, int $tenant): ?array
    {
        $entry = $this->queue->find($reference, $tenant);
        if ($entry === null) {
            return null;
        }

        $summary = null;
        if ($entry['status'] === 'completed') {
            $run = $this->runs->find($reference, $tenant);
            $text = is_array($run) ? ($run['summary'] ?? null) : null;
            $summary = is_string($text) && $text !== '' ? mb_substr($text, 0, 2000) : null;
        }

        return ['status' => (string) $entry['status'], 'summary' => $summary];
    }

    public function cancel(string $reference, int $tenant): ?string
    {
        $entry = $this->queue->cancel($reference, $tenant);

        return $entry === null ? null : (string) $entry['status'];
    }
}
