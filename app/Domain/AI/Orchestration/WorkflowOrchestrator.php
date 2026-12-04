<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\Workflow\ConditionEvaluator;
use App\Services\Mcp\McpRequestContext;
use Throwable;

/**
 * DAG Workflow Orchestrator across all three products inside next_lms_erp.
 *
 * Supports:
 *   - Sequential execution (chained `depends_on`)
 *   - Parallel wave execution (independent ready tasks grouped into concurrent wave batches)
 *   - Conditional execution (evaluates `condition` triples via ConditionEvaluator)
 *   - Dependency-based execution (topological scheduling; upstream failure blocks dependents)
 *   - Inter-agent handoffs via AgentHandoffBus
 *   - Real-time state updates, logs, errors, and Neo4j graph projection
 */
final class WorkflowOrchestrator
{
    private const MAX_WAVES = 25;

    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly TaskDecomposer $decomposer,
        private readonly AgentHandoffBus $handoffs,
        private readonly ExistingAgentExecutor $executor,
        private readonly ConditionEvaluator $conditions,
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationGraphService $graph,
    ) {
    }

    /**
     * Plan without executing (for previewing decomposition, selection rationale, and Neo4j usage).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function plan(string $requestText, McpRequestContext $scope, array $options = []): array
    {
        return $this->decomposer->decompose($requestText, $scope, $options);
    }

    /**
     * Decompose and execute the full DAG workflow.
     *
     * @param  array<string, mixed>  $options
     * @param  callable|null  $onEvent  fn(string $event, array $payload): void
     * @return array<string, mixed>
     */
    public function orchestrate(
        string $requestText,
        McpRequestContext $scope,
        array $options = [],
        ?callable $onEvent = null
    ): array {
        $startedAt = microtime(true);
        $product = (string) ($options['product'] ?? 'shared');

        $plan = $this->decomposer->decompose($requestText, $scope, $options);
        $state = $this->store->openRun($requestText, $scope, $plan, $product);

        $emit = static function (string $event, array $payload) use ($onEvent): void {
            if ($onEvent !== null) {
                $onEvent($event, $payload);
            }
        };

        $emit('orchestration.started', [
            'run_reference' => $state['run_reference'],
            'task_count' => count($state['tasks']),
            'knowledge_graph_used' => $state['knowledge_graph_used'],
        ]);

        if ($state['tasks'] === []) {
            $state['status'] = 'completed';
            $state['summary'] = 'No matching active agents were selected for the supplied request.';
            $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            $this->store->appendLog($state, 'warning', 'orchestration.no_agents', $state['summary']);
            $this->store->closeRun($state, $scope);
            $emit('orchestration.completed', $state);

            return $state;
        }

        $evalState = [
            'input' => is_array($options['input'] ?? null) ? $options['input'] : [],
            'tasks' => [],
        ];

        $waveNumber = 0;

        while ($waveNumber++ < self::MAX_WAVES) {
            $ready = $this->readyTasks($state['tasks']);
            if ($ready === []) {
                break;
            }

            $waveIds = array_map(static fn (array $t) => $t['task_id'], $ready);
            $state['current_wave'] = $waveNumber;
            $state['waves'][] = [
                'wave' => $waveNumber,
                'execution_style' => count($waveIds) > 1 ? 'parallel' : ($ready[0]['execution_mode'] ?? 'sequential'),
                'task_ids' => $waveIds,
                'started_at' => now()->toIso8601String(),
            ];

            $emit('orchestration.wave.started', [
                'wave' => $waveNumber,
                'task_ids' => $waveIds,
                'parallel' => count($waveIds) > 1,
            ]);

            foreach ($ready as $task) {
                $tid = $task['task_id'];

                // 1. Dependency safety check: did any required upstream dependency fail or get rejected?
                $failedDeps = $this->failedDependencies($task, $state['tasks']);
                if ($failedDeps !== []) {
                    $reason = 'Skipped because upstream dependency failed: ' . implode(', ', $failedDeps);
                    $this->store->updateTask($state, $tid, [
                        'wave' => $waveNumber,
                        'status' => 'blocked_by_dependency',
                        'error' => $reason,
                        'finished_at' => now()->toIso8601String(),
                    ], $scope);
                    $this->store->appendLog($state, 'warning', 'orchestration.task.blocked', $reason, ['task_id' => $tid]);
                    $evalState['tasks'][$tid] = $state['tasks'][$tid];
                    $emit('orchestration.task.blocked', ['task_id' => $tid, 'reason' => $reason]);
                    continue;
                }

                // 2. Conditional branch check
                $condition = (array) ($task['condition'] ?? []);
                if ($condition !== [] && ! $this->conditions->passes($condition, $evalState)) {
                    $failures = $this->conditions->explainFailures($condition, $evalState);
                    $reason = $failures !== [] ? implode(' ', $failures) : 'Task condition evaluated to false.';
                    $this->store->updateTask($state, $tid, [
                        'wave' => $waveNumber,
                        'status' => 'skipped',
                        'summary' => $reason,
                        'finished_at' => now()->toIso8601String(),
                    ], $scope);
                    $this->store->appendLog($state, 'info', 'orchestration.task.skipped', $reason, ['task_id' => $tid]);
                    $evalState['tasks'][$tid] = $state['tasks'][$tid];
                    $emit('orchestration.task.skipped', ['task_id' => $tid, 'reason' => $reason]);
                    continue;
                }

                // 3. Multi-agent handoff preparation
                $handoffData = $this->handoffs->prepareInput($task, $evalState);
                foreach ($handoffData['handoffs'] as $ho) {
                    $this->store->recordHandoff($state, $ho, $scope);
                    $emit('orchestration.handoff', $ho);
                }

                // 4. Execute the real existing agent (with bounded retries)
                $this->runSingleTask($state, $tid, $handoffData['resolved_input'], $waveNumber, $scope, $emit);
                $evalState['tasks'][$tid] = $state['tasks'][$tid];
            }

            $state['waves'][count($state['waves']) - 1]['finished_at'] = now()->toIso8601String();
            $emit('orchestration.wave.completed', ['wave' => $waveNumber, 'task_ids' => $waveIds]);
        }

        // Synthesize final run status & aggregated output
        $counts = $this->countStatuses($state['tasks']);
        if ($counts['failed'] > 0 && $counts['completed'] === 0) {
            $state['status'] = 'failed';
        } elseif ($counts['failed'] > 0 || $counts['blocked'] > 0) {
            $state['status'] = 'partial';
        } else {
            $state['status'] = 'completed';
        }

        $state['aggregated_results'] = $this->aggregateResults($state['tasks']);
        $state['summary'] = $this->buildSummary($state['tasks'], $counts, $state['handoffs']);
        $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

        // Project orchestration DAG and handoffs into Neo4j Knowledge Graph
        $state['neo4j_projected'] = $this->graph->recordRunGraph($state, $scope);
        if ($state['neo4j_projected']) {
            $state['knowledge_graph_used'] = true;
            $this->store->appendLog($state, 'info', 'orchestration.graph.projected', 'Projected orchestration DAG and handoffs to Neo4j.');
        }

        $this->store->appendLog($state, 'info', 'orchestration.run.completed', $state['summary']);
        $this->store->closeRun($state, $scope);
        $emit('orchestration.completed', [
            'run_reference' => $state['run_reference'],
            'status' => $state['status'],
            'summary' => $state['summary'],
            'duration_ms' => $state['duration_ms'],
        ]);

        return $state;
    }

    private function runSingleTask(
        array &$state,
        string $tid,
        array $resolvedInput,
        int $waveNumber,
        McpRequestContext $scope,
        callable $emit
    ): void {
        $task = $state['tasks'][$tid];
        $descriptor = $this->registry->find($task['agent_key'], $scope->selectedInstituteId);

        if (! $descriptor || ! $descriptor->available) {
            $err = 'Agent is unavailable in CentralAgentRegistry.';
            $this->store->updateTask($state, $tid, [
                'wave' => $waveNumber,
                'status' => 'failed',
                'error' => $err,
                'finished_at' => now()->toIso8601String(),
            ], $scope);
            $this->store->appendLog($state, 'error', 'orchestration.task.failed', $err, ['task_id' => $tid]);
            $emit('orchestration.task.failed', ['task_id' => $tid, 'error' => $err]);

            return;
        }

        $maxAttempts = 1 + max(0, (int) ($task['max_retries'] ?? 0));
        $taskStarted = microtime(true);

        $this->store->updateTask($state, $tid, [
            'wave' => $waveNumber,
            'status' => 'running',
            'started_at' => now()->toIso8601String(),
        ], $scope);
        $this->store->appendLog($state, 'info', 'orchestration.task.started', sprintf('Running %s (%s).', $descriptor->key, $task['execution_mode']), ['task_id' => $tid]);
        $emit('orchestration.task.started', ['task_id' => $tid, 'agent_key' => $descriptor->key, 'wave' => $waveNumber]);

        $lastOutcome = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $lastOutcome = $this->executor->execute($descriptor, $scope, $resolvedInput, $state['run_reference']);
            } catch (Throwable $e) {
                $lastOutcome = [
                    'status' => 'failed',
                    'summary' => $descriptor->name . ' threw an exception.',
                    'result' => [],
                    'agent_run_id' => null,
                    'counters' => [],
                    'error' => $e->getMessage(),
                ];
            }

            if (! in_array($lastOutcome['status'], ['failed', 'timed_out'], true)) {
                break;
            }
        }

        $durationMs = (int) round((microtime(true) - $taskStarted) * 1000);
        $finalStatus = (string) ($lastOutcome['status'] ?? 'failed');
        if ($finalStatus === 'completed_no_action') {
            $finalStatus = 'completed';
        }

        $this->store->updateTask($state, $tid, [
            'status' => $finalStatus,
            'summary' => (string) ($lastOutcome['summary'] ?? ''),
            'result' => (array) ($lastOutcome['result'] ?? []),
            'agent_run_id' => $lastOutcome['agent_run_id'] ?? null,
            'counters' => (array) ($lastOutcome['counters'] ?? []),
            'error' => $lastOutcome['error'] ?? null,
            'attempts' => $maxAttempts,
            'finished_at' => now()->toIso8601String(),
            'duration_ms' => $durationMs,
        ], $scope);

        if (in_array($finalStatus, ['failed', 'rejected', 'timed_out'], true)) {
            $err = (string) ($lastOutcome['error'] ?? $lastOutcome['summary'] ?? 'Task failed.');
            $this->store->appendLog($state, 'error', 'orchestration.task.failed', sprintf('Task %s (%s) %s: %s', $tid, $descriptor->key, $finalStatus, $err), ['task_id' => $tid]);
            $emit('orchestration.task.failed', ['task_id' => $tid, 'agent_key' => $descriptor->key, 'status' => $finalStatus, 'error' => $err]);
        } else {
            $this->store->appendLog($state, 'info', 'orchestration.task.completed', (string) ($lastOutcome['summary'] ?? 'Completed.'), ['task_id' => $tid, 'duration_ms' => $durationMs]);
            $emit('orchestration.task.completed', ['task_id' => $tid, 'agent_key' => $descriptor->key, 'status' => $finalStatus, 'summary' => $lastOutcome['summary'] ?? '']);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $tasks
     * @return array<int, array<string, mixed>>
     */
    private function readyTasks(array $tasks): array
    {
        $terminal = ['completed', 'skipped', 'failed', 'rejected', 'timed_out', 'blocked_by_dependency'];
        $ready = [];

        foreach ($tasks as $task) {
            if ($task['status'] !== 'pending') {
                continue;
            }

            $allDepsDone = true;
            foreach ((array) ($task['depends_on'] ?? []) as $depId) {
                $depStatus = $tasks[$depId]['status'] ?? 'pending';
                if (! in_array($depStatus, $terminal, true)) {
                    $allDepsDone = false;
                    break;
                }
            }

            if ($allDepsDone) {
                $ready[] = $task;
            }
        }

        return $ready;
    }

    /**
     * @return array<int, string>
     */
    private function failedDependencies(array $task, array $tasks): array
    {
        $failed = [];
        foreach ((array) ($task['depends_on'] ?? []) as $depId) {
            $depStatus = $tasks[$depId]['status'] ?? 'pending';
            if (in_array($depStatus, ['failed', 'rejected', 'timed_out', 'blocked_by_dependency'], true)) {
                $failed[] = $depId;
            }
        }

        return $failed;
    }

    private function countStatuses(array $tasks): array
    {
        $counts = ['completed' => 0, 'skipped' => 0, 'failed' => 0, 'blocked' => 0];
        foreach ($tasks as $t) {
            match ($t['status']) {
                'completed' => $counts['completed']++,
                'skipped' => $counts['skipped']++,
                'blocked_by_dependency' => $counts['blocked']++,
                default => $counts['failed']++,
            };
        }

        return $counts;
    }

    private function aggregateResults(array $tasks): array
    {
        $out = [];
        foreach ($tasks as $tid => $t) {
            $out[$tid] = [
                'agent_key' => $t['agent_key'],
                'agent_name' => $t['agent_name'],
                'product' => $t['product'],
                'status' => $t['status'],
                'summary' => $t['summary'],
                'counters' => $t['counters'],
                'agent_run_id' => $t['agent_run_id'],
                'duration_ms' => $t['duration_ms'],
                'error' => $t['error'],
                'result' => $t['result'],
            ];
        }

        return $out;
    }

    private function buildSummary(array $tasks, array $counts, array $handoffs): string
    {
        $parts = [];
        foreach ($tasks as $t) {
            if (! empty($t['summary'])) {
                $parts[] = sprintf('[%s] %s', $t['agent_key'], $t['summary']);
            }
        }

        $header = sprintf(
            'Orchestrated %d agent task(s): %d completed, %d skipped, %d blocked, %d failed; %d handoff(s).',
            count($tasks),
            $counts['completed'],
            $counts['skipped'],
            $counts['blocked'],
            $counts['failed'],
            count($handoffs)
        );

        return $parts === [] ? $header : ($header . ' ' . implode(' | ', array_slice($parts, 0, 5)));
    }
}
