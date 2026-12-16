<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\Workflow\ConditionEvaluator;
use App\Services\Mcp\McpRequestContext;
use InvalidArgumentException;

/**
 * DAG Workflow Orchestrator across all three products inside next_lms_erp.
 *
 * A run has three separate phases so that other callers (the goal loop, resume) can reuse each one:
 *
 *   open()      decompose the request into a DAG and create the durable run (workflow_runs + one workflow_steps per task)
 *   execute()   run every task that is ready, wave after wave, until nothing more can run (or the run's time is up)
 *   finalize()  derive the run's status and summary, project it to Neo4j, close the run
 *
 * orchestrate() is simply open + execute + finalize. resume() reloads the last checkpoint and runs only what did not
 * finish, so a failed or interrupted run continues instead of starting over.
 *
 * Supports sequential, parallel (queue-backed), conditional and dependency-based execution; bounded retries with
 * exponential backoff; per-run time limits; agent-requested follow-up work (delegation) through the orchestrator;
 * structured handoffs through AgentHandoffBus; and state, logs and errors in the database at every step.
 */
final class WorkflowOrchestrator
{
    private const MAX_WAVES = 25;

    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly TaskDecomposer $decomposer,
        private readonly AgentHandoffBus $handoffs,
        private readonly TaskExecutionService $tasks,
        private readonly ConditionEvaluator $conditions,
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationGraphService $graph,
        private readonly ParallelWaveRunner $parallel,
        private readonly OrchestrationPolicy $policy,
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
     * @param  array<string, mixed>  $options  product, tasks, input, entities, capabilities, max_agents, run_timeout,
     *                                         adopt (a queued row's run_reference to continue as one run)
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
        $emit = $this->emitter($onEvent);

        $state = $this->open($requestText, $scope, $options, $emit);

        if ($state['tasks'] === []) {
            $state['status'] = 'completed';
            $state['summary'] = 'No matching active agents were selected for the supplied request.';
            $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            $this->store->appendLog($state, 'warning', 'orchestration.no_agents', $state['summary']);
            $this->store->closeRun($state, $scope);
            $emit('orchestration.completed', $state);

            return $state;
        }

        // The plan is in the graph from the first moment, then follows every task and wave (see project()).
        $this->project($state, $scope);
        $this->execute($state, $scope, $emit, isset($options['run_timeout']) ? (int) $options['run_timeout'] : null);

        return $this->finalize($state, $scope, $emit, $startedAt);
    }

    /**
     * Continue a run from its last checkpoint. Tasks that completed (or were legitimately skipped) are kept as they
     * are, with their results available to downstream tasks; everything else is run again.
     *
     * @return array<string, mixed>
     */
    public function resume(string $runReference, McpRequestContext $scope, ?callable $onEvent = null, ?int $runTimeout = null): array
    {
        $startedAt = microtime(true);
        $emit = $this->emitter($onEvent);

        $state = $this->reopen($runReference, $scope, $emit);
        if ($state === null) {
            return (array) $this->store->loadCheckpoint($runReference, $scope->selectedInstituteId); // already complete
        }

        $carried = (int) ($state['duration_ms'] ?? 0);
        unset($state['neo4j_progress_failed']); // a resume gets a fresh chance at the graph
        $this->project($state, $scope);
        $this->execute($state, $scope, $emit, $runTimeout);
        $final = $this->finalize($state, $scope, $emit, $startedAt);
        $final['duration_ms'] = $carried + (int) ($final['duration_ms'] ?? 0);

        return $final;
    }

    /**
     * Reload a run from its checkpoint and make it runnable, without executing it.
     *
     * @param  callable(string, array<string, mixed>): void  $emit
     * @return array<string, mixed>|null the open state, or null when the run had already completed everything
     */
    public function reopen(string $runReference, McpRequestContext $scope, callable $emit): ?array
    {
        $state = $this->store->loadCheckpoint($runReference, $scope->selectedInstituteId);
        if ($state === null) {
            throw new InvalidArgumentException("Run '{$runReference}' has no checkpoint to resume in this institute.");
        }
        if (($state['status'] ?? '') === 'completed' && ! $this->hasUnfinished($state)) {
            return null;
        }

        [$state, $rerun] = $this->store->prepareResume($state, $scope);
        $emit('orchestration.resumed', ['run_reference' => $runReference, 'rerun' => $rerun, 'resumes' => $state['resumes']]);

        return $state;
    }

    /** The run's last saved checkpoint, if it has one (used to decide between starting and resuming). */
    public function checkpointOf(string $runReference, int $subInstituteId): ?array
    {
        return $this->store->loadCheckpoint($runReference, $subInstituteId);
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  callable(string, array<string, mixed>): void  $emit
     * @return array<string, mixed>
     */
    public function open(string $requestText, McpRequestContext $scope, array $options, callable $emit): array
    {
        $product = (string) ($options['product'] ?? 'shared');
        $options = self::withoutWriteSwitches($options);

        $plan = $this->decomposer->decompose($requestText, $scope, $options);
        $adopt = isset($options['adopt']) && is_array($options['adopt']) ? $options['adopt'] : null;
        $state = $this->store->openRun($requestText, $scope, $plan, $product, $adopt);
        $state['input'] = is_array($options['input'] ?? null) ? $options['input'] : [];

        $emit('orchestration.started', [
            'run_reference' => $state['run_reference'],
            'task_count' => count($state['tasks']),
            'knowledge_graph_used' => $state['knowledge_graph_used'],
        ]);

        return $state;
    }

    /**
     * Run every task that is ready until nothing more can run. Does not close the run, so a caller may add tasks
     * (replanning, delegation) and call it again.
     *
     * @param  array<string, mixed>  $state
     * @param  callable(string, array<string, mixed>): void  $emit
     */
    public function execute(array &$state, McpRequestContext $scope, callable $emit, ?int $runTimeout = null): void
    {
        $deadline = time() + max(1, $runTimeout ?? $this->policy->runTimeout());
        $waveNumber = (int) ($state['current_wave'] ?? 0);
        $passes = 0;

        while ($passes++ < self::MAX_WAVES) {
            $ready = $this->readyTasks($state['tasks']);
            if ($ready === []) {
                break;
            }

            if (time() >= $deadline) {
                $this->timeOutRemaining($state, $scope, $emit);
                break;
            }

            $waveNumber++;
            $waveIds = array_map(static fn (array $t) => $t['task_id'], $ready);
            $state['current_wave'] = $waveNumber;
            $state['waves'][] = [
                'wave' => $waveNumber,
                'execution_style' => count($waveIds) > 1 ? 'parallel' : ($ready[0]['execution_mode'] ?? 'sequential'),
                'task_ids' => $waveIds,
                'started_at' => now()->toIso8601String(),
            ];
            $emit('orchestration.wave.started', ['wave' => $waveNumber, 'task_ids' => $waveIds, 'parallel' => count($waveIds) > 1]);

            // Decide what actually runs: dependency check, condition, handoff input.
            $runnable = [];
            foreach ($ready as $task) {
                $input = $this->admit($state, $task, $waveNumber, $scope, $emit);
                if ($input !== null) {
                    $runnable[$task['task_id']] = $input;
                }
            }

            // Run it: concurrently through the queue when enabled and there is more than one, otherwise in turn.
            if (count($runnable) > 1 && $this->policy->parallelEnabled()) {
                foreach (array_keys($runnable) as $tid) {
                    $this->store->updateTask($state, $tid, ['wave' => $waveNumber], $scope);
                }
                $this->parallel->run($state, $runnable, $scope, $deadline, $emit);
                foreach (array_keys($runnable) as $tid) {
                    $this->logOutcome($state, $tid, $emit);
                }
                $this->project($state, $scope);
            } else {
                foreach ($runnable as $tid => $input) {
                    $this->runSingleTask($state, $tid, $input, $waveNumber, $scope, $emit, $deadline);
                    $this->project($state, $scope);
                }
            }

            // Agents may ask for more work; it is validated and added to this same run.
            foreach (array_keys($runnable) as $tid) {
                $requests = (array) ($state['tasks'][$tid]['result']['_requests'] ?? []);
                if ($requests !== [] && ($state['tasks'][$tid]['status'] ?? '') === 'completed') {
                    $this->delegate($state, $tid, $requests, $scope, $emit);
                }
            }

            $state['waves'][count($state['waves']) - 1]['finished_at'] = now()->toIso8601String();
            $emit('orchestration.wave.completed', ['wave' => $waveNumber, 'task_ids' => $waveIds]);
            $this->store->checkpoint($state, $scope);
            $this->project($state, $scope);
        }
    }

    /**
     * Mirror the run into Neo4j as it happens (idempotent MERGEs), so the graph shows live status, not just the end.
     * Best effort: one failure stops further mid-run attempts (so a down graph costs one timeout, not one per task); the
     * final projection in finalize() still tries, and the run itself never depends on the graph.
     *
     * @param  array<string, mixed>  $state
     */
    private function project(array &$state, McpRequestContext $scope): void
    {
        if (! empty($state['neo4j_progress_failed'])) {
            return;
        }
        if ($this->graph->recordRunGraph($state, $scope)) {
            $state['neo4j_projected'] = true;
            $state['knowledge_graph_used'] = true;
            $state['neo4j_syncs'] = (int) ($state['neo4j_syncs'] ?? 0) + 1;
            $state['neo4j_synced_at'] = now()->toIso8601String();
        } else {
            $state['neo4j_progress_failed'] = true;
        }
    }

    /**
     * Derive the run's status and summary, project it to Neo4j and close it.
     *
     * @param  array<string, mixed>  $state
     * @param  callable(string, array<string, mixed>): void  $emit
     * @return array<string, mixed>
     */
    public function finalize(array &$state, McpRequestContext $scope, callable $emit, float $startedAt): array
    {
        $counts = $this->countStatuses($state['tasks']);
        if ($counts['failed'] > 0 && $counts['completed'] === 0) {
            $state['status'] = 'failed';
        } elseif ($counts['awaiting'] > 0 && $counts['failed'] === 0) {
            // Paused for a person, not broken: resume after the decision (or after the answer to a question).
            $onlyInput = collect($state['tasks'])->contains(fn ($t) => $t['status'] === 'awaiting_input')
                && ! collect($state['tasks'])->contains(fn ($t) => $t['status'] === 'awaiting_approval');
            $state['status'] = $onlyInput ? 'awaiting_input' : 'awaiting_approval';
        } elseif ($counts['failed'] > 0 || $counts['blocked'] > 0) {
            $state['status'] = 'partial';
        } else {
            $state['status'] = 'completed';
        }

        $state['aggregated_results'] = $this->aggregateResults($state['tasks']);
        $state['summary'] = $this->buildSummary($state['tasks'], $counts, $state['handoffs']);
        $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

        // Project orchestration DAG and handoffs into Neo4j Knowledge Graph
        unset($state['neo4j_progress_failed']);
        $finalProjected = $this->graph->recordRunGraph($state, $scope);
        $state['neo4j_projected'] = $finalProjected || ! empty($state['neo4j_syncs']);
        if ($finalProjected) {
            $state['neo4j_syncs'] = (int) ($state['neo4j_syncs'] ?? 0) + 1;
            $state['neo4j_synced_at'] = now()->toIso8601String();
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

    /**
     * Validate follow-up work an agent (or the goal evaluator) asked for and add it to the run.
     *
     * A request is refused, and logged as such, when its agent is unknown, unavailable, not permitted for the caller's
     * role, able to execute actions, the orchestrator itself, or when the same agent with the same input is already in
     * the run (no duplicate execution), or when the run's delegation or task budget is spent. Accepted tasks depend on
     * the requester, so they receive its output and cannot form a cycle.
     *
     * @param  array<string, mixed>  $state
     * @param  array<int, mixed>  $requests  each [agent_key, input?, reason?]
     * @param  callable(string, array<string, mixed>): void  $emit
     * @return array<int, string> ids of the tasks added
     */
    public function delegate(array &$state, string $fromTid, array $requests, McpRequestContext $scope, callable $emit, string $origin = 'delegation'): array
    {
        $fresh = [];
        $refused = [];

        foreach ($requests as $req) {
            $key = trim((string) (is_array($req) ? ($req['agent_key'] ?? '') : ''));
            $input = is_array($req['input'] ?? null) ? $req['input'] : [];
            $reason = (string) ($req['reason'] ?? '');
            $why = $this->refusalFor($state, $key, $input, $scope, $fresh);
            if ($why !== null) {
                $refused[] = ['agent_key' => $key, 'reason' => $why];
                continue;
            }

            $descriptor = $this->registry->find($key, $scope->selectedInstituteId);
            $n = (int) ($state['delegations'] ?? 0) + count($fresh) + 1;
            $requested = array_values(array_intersect(array_map('strval', (array) (is_array($req) ? ($req['depends_on'] ?? []) : [])), array_keys($state['tasks'])));
            $dependsOn = array_values(array_unique(array_merge($fromTid === '' ? [] : [$fromTid], $requested)));
            $fresh[] = [
                'task_id' => 'deleg_' . $n . '_' . preg_replace('/[^a-z0-9_]+/i', '_', $key),
                'agent_key' => $descriptor->key,
                'agent_name' => $descriptor->name,
                'product' => $descriptor->product,
                'module' => $descriptor->module,
                'execution_mode' => $dependsOn === [] ? 'parallel' : 'sequential',
                'depends_on' => $dependsOn,
                'condition' => [],
                'input' => $input,
                'input_mapping' => array_combine(array_map(static fn (string $d) => 'upstream_' . $d, $dependsOn), array_map(static fn (string $d) => "tasks.{$d}.summary", $dependsOn)) ?: [],
                'max_retries' => null,
                'origin' => $origin,
                'requested_by' => $fromTid,
                'reason' => $reason,
            ];
        }

        if ($fresh !== []) {
            $this->decomposer->validateDag(array_merge(array_values($state['tasks']), $fresh));
            $this->store->addTasks($state, $fresh, $scope);
            $state['delegations'] = (int) ($state['delegations'] ?? 0) + count($fresh);
            foreach ($fresh as $t) {
                $this->store->appendLog($state, 'info', 'orchestration.delegation.accepted', sprintf('%s asked for %s (%s).', $fromTid ?: 'orchestrator', $t['agent_key'], $t['reason'] ?: 'no reason given'), ['task_id' => $t['task_id']]);
                $emit('orchestration.delegation', ['from_task_id' => $fromTid, 'task_id' => $t['task_id'], 'agent_key' => $t['agent_key'], 'reason' => $t['reason']]);
            }
        }
        foreach ($refused as $r) {
            $this->store->appendLog($state, 'warning', 'orchestration.delegation.refused', sprintf('Request for %s refused: %s', $r['agent_key'] ?: '(none)', $r['reason']), ['from' => $fromTid]);
        }

        return array_column($fresh, 'task_id');
    }

    /** @return string|null why the request cannot be accepted, or null when it can */
    private function refusalFor(array $state, string $key, array $input, McpRequestContext $scope, array $fresh = []): ?string
    {
        $pendingNew = count($fresh);
        if ($key === '') {
            return 'No agent was named.';
        }
        if ($key === CentralAgentRegistry::MASTER_AGENT_KEY) {
            return 'The orchestrator cannot be asked to run itself.';
        }
        $descriptor = $this->registry->find($key, $scope->selectedInstituteId);
        if (! $descriptor) {
            return 'Unknown agent.';
        }
        if (! $descriptor->available) {
            return 'The agent is unavailable: ' . ($descriptor->unavailableReason ?? 'unavailable');
        }
        if (! $descriptor->permitsRole($scope->role)) {
            return sprintf('Role "%s" may not use this agent.', $scope->role);
        }
        if ($descriptor->mayExecuteActions) {
            return 'An agent that can execute actions is never started by another agent; a person must request it.';
        }
        if ((int) ($state['delegations'] ?? 0) + $pendingNew >= $this->policy->maxDelegations()) {
            return 'The delegation budget for this run is used up.';
        }
        if (count($state['tasks']) + $pendingNew >= $this->policy->goalMaxTasks()) {
            return 'The run already has the maximum number of tasks.';
        }

        $signature = self::signature($key, $input);
        foreach (array_merge(array_values($state['tasks']), $fresh) as $t) {
            if (self::signature((string) $t['agent_key'], (array) ($t['input'] ?? [])) === $signature) {
                return 'This agent already runs in this run with the same input.';
            }
        }

        return null;
    }

    /**
     * Orchestrated agents analyse and recommend; they do not write. Any input key that switches an agent from reading
     * to writing (persist, apply, send, confirm, approve, execute) is removed from the shared and per-task input, so
     * a request body cannot turn an analysis into a change. Writes go through the existing approval gates instead.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function withoutWriteSwitches(array $options): array
    {
        if (isset($options['input']) && is_array($options['input'])) {
            $options['input'] = GoalPlanner::cleanInput($options['input']);
        }
        if (isset($options['tasks']) && is_array($options['tasks'])) {
            foreach ($options['tasks'] as $i => $task) {
                if (is_array($task) && isset($task['input']) && is_array($task['input'])) {
                    $options['tasks'][$i]['input'] = GoalPlanner::cleanInput($task['input']);
                }
            }
        }

        return $options;
    }

    public static function signature(string $agentKey, array $input): string
    {
        ksort($input);

        return $agentKey . '|' . md5((string) json_encode($input));
    }

    /**
     * Apply the dependency and condition checks to one ready task.
     *
     * @return array<string, mixed>|null the input to run it with, or null when it was blocked or skipped
     */
    private function admit(array &$state, array $task, int $waveNumber, McpRequestContext $scope, callable $emit): ?array
    {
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
            $emit('orchestration.task.blocked', ['task_id' => $tid, 'reason' => $reason]);

            return null;
        }

        $evalState = ['input' => (array) ($state['input'] ?? []), 'tasks' => $state['tasks']];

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
            $emit('orchestration.task.skipped', ['task_id' => $tid, 'reason' => $reason]);

            return null;
        }

        // 3. Multi-agent handoff preparation
        $handoffData = $this->handoffs->prepareInput($task, $evalState);
        foreach ($handoffData['handoffs'] as $ho) {
            $this->store->recordHandoff($state, $ho, $scope);
            $emit('orchestration.handoff', $ho);
        }

        return $handoffData['resolved_input'];
    }

    /** @param array<string, mixed> $resolvedInput */
    private function runSingleTask(
        array &$state,
        string $tid,
        array $resolvedInput,
        int $waveNumber,
        McpRequestContext $scope,
        callable $emit,
        int $deadline
    ): void {
        $task = $state['tasks'][$tid];
        $taskStarted = microtime(true);

        $this->store->updateTask($state, $tid, [
            'wave' => $waveNumber,
            'status' => 'running',
            'started_at' => now()->toIso8601String(),
        ], $scope);
        $this->store->appendLog($state, 'info', 'orchestration.task.started', sprintf('Running %s (%s).', $task['agent_key'], $task['execution_mode']), ['task_id' => $tid]);
        $emit('orchestration.task.started', ['task_id' => $tid, 'agent_key' => $task['agent_key'], 'wave' => $waveNumber]);

        $outcome = $this->tasks->execute(
            (string) $task['agent_key'],
            $scope,
            $resolvedInput,
            (string) $state['run_reference'],
            (int) ($state['workflow_run_id'] ?? 0) ?: null,
            isset($task['max_retries']) ? (int) $task['max_retries'] : null,
            $deadline,
            function (array $attempt) use (&$state, $tid, $emit): void {
                if (in_array($attempt['status'], ['failed', 'timed_out'], true)) {
                    $this->store->appendLog($state, 'warning', 'orchestration.task.retry', sprintf('Task %s attempt %d %s: %s', $tid, $attempt['attempt'], $attempt['status'], (string) ($attempt['error'] ?? '')), ['task_id' => $tid]);
                    $emit('orchestration.task.attempt_failed', ['task_id' => $tid] + $attempt);
                }
            }
        );

        $this->store->updateTask($state, $tid, ParallelWaveRunner::patchFromOutcome($outcome, (int) round((microtime(true) - $taskStarted) * 1000)), $scope);
        $this->logOutcome($state, $tid, $emit);
    }

    /** One log line and one event per finished task, whichever path ran it. */
    private function logOutcome(array &$state, string $tid, callable $emit): void
    {
        $t = $state['tasks'][$tid];
        $status = (string) $t['status'];

        if ($status === 'awaiting_approval') {
            $this->store->appendLog($state, 'info', 'orchestration.task.awaiting_approval', sprintf('Task %s (%s) is waiting for a person: %s', $tid, $t['agent_key'], (string) ($t['error'] ?? '')), ['task_id' => $tid]);
            $emit('orchestration.task.awaiting_approval', ['task_id' => $tid, 'agent_key' => $t['agent_key'], 'status' => $status, 'message' => (string) ($t['error'] ?? '')]);

            return;
        }

        if ($status === 'awaiting_input') {
            $this->store->appendLog($state, 'info', 'orchestration.task.awaiting_input', sprintf('Task %s (%s) needs an answer from an administrator: %s', $tid, $t['agent_key'], (string) ($t['error'] ?? '')), ['task_id' => $tid]);
            $emit('orchestration.task.awaiting_input', ['task_id' => $tid, 'agent_key' => $t['agent_key'], 'status' => $status, 'message' => (string) ($t['error'] ?? '')]);

            return;
        }

        if (in_array($status, ['failed', 'rejected', 'timed_out'], true)) {
            $err = (string) ($t['error'] ?? $t['summary'] ?? 'Task failed.');
            $this->store->appendLog($state, 'error', 'orchestration.task.failed', sprintf('Task %s (%s) %s: %s', $tid, $t['agent_key'], $status, $err), ['task_id' => $tid]);
            $emit('orchestration.task.failed', ['task_id' => $tid, 'agent_key' => $t['agent_key'], 'status' => $status, 'error' => $err]);

            return;
        }

        $this->store->appendLog($state, 'info', 'orchestration.task.completed', (string) ($t['summary'] ?: 'Completed.'), ['task_id' => $tid, 'duration_ms' => $t['duration_ms']]);
        $emit('orchestration.task.completed', ['task_id' => $tid, 'agent_key' => $t['agent_key'], 'status' => $status, 'summary' => $t['summary'] ?? '']);
    }

    /** The run's time is up: whatever has not run is closed as timed out, with the reason, never left pending. */
    private function timeOutRemaining(array &$state, McpRequestContext $scope, callable $emit): void
    {
        foreach ($state['tasks'] as $tid => $task) {
            if ($task['status'] !== 'pending') {
                continue;
            }
            $this->store->updateTask($state, $tid, [
                'status' => 'timed_out',
                'error' => 'The run time limit was reached before this task started.',
                'finished_at' => now()->toIso8601String(),
            ], $scope);
            $emit('orchestration.task.failed', ['task_id' => $tid, 'agent_key' => $task['agent_key'], 'status' => 'timed_out', 'error' => 'run time limit reached']);
        }
        $this->store->appendLog($state, 'error', 'orchestration.run.timeout', 'The run time limit was reached; unfinished tasks were closed as timed out. Resume the run to continue.');
    }

    /**
     * @param  array<string, array<string, mixed>>  $tasks
     * @return array<int, array<string, mixed>>
     */
    private function readyTasks(array $tasks): array
    {
        $ready = [];

        foreach ($tasks as $task) {
            if ($task['status'] !== 'pending') {
                continue;
            }

            $allDepsDone = true;
            foreach ((array) ($task['depends_on'] ?? []) as $depId) {
                $depStatus = $tasks[$depId]['status'] ?? 'pending';
                if (! in_array($depStatus, OrchestrationRunStore::TERMINAL, true)) {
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

    private function hasUnfinished(array $state): bool
    {
        foreach ($state['tasks'] as $t) {
            if (! in_array($t['status'], ['completed', 'skipped'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function failedDependencies(array $task, array $tasks): array
    {
        $failed = [];
        foreach ((array) ($task['depends_on'] ?? []) as $depId) {
            $depStatus = $tasks[$depId]['status'] ?? 'pending';
            if (in_array($depStatus, ['failed', 'rejected', 'timed_out', 'blocked_by_dependency', 'awaiting_approval', 'awaiting_input'], true)) {
                $failed[] = $depId;
            }
        }

        return $failed;
    }

    private function countStatuses(array $tasks): array
    {
        $counts = ['completed' => 0, 'skipped' => 0, 'failed' => 0, 'blocked' => 0, 'awaiting' => 0];
        foreach ($tasks as $t) {
            match ($t['status']) {
                'completed' => $counts['completed']++,
                'skipped' => $counts['skipped']++,
                'blocked_by_dependency' => $counts['blocked']++,
                'awaiting_approval', 'awaiting_input' => $counts['awaiting']++,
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
                'attempts' => $t['attempts'] ?? 1,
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
            'Orchestrated %d agent task(s): %d completed, %d skipped, %d blocked, %d failed%s; %d handoff(s).',
            count($tasks),
            $counts['completed'],
            $counts['skipped'],
            $counts['blocked'],
            $counts['failed'],
            $counts['awaiting'] > 0 ? sprintf(', %d awaiting approval', $counts['awaiting']) : '',
            count($handoffs)
        );

        return $parts === [] ? $header : ($header . ' ' . implode(' | ', array_slice($parts, 0, 5)));
    }

    /** @return callable(string, array<string, mixed>): void */
    private function emitter(?callable $onEvent): callable
    {
        return static function (string $event, array $payload) use ($onEvent): void {
            if ($onEvent !== null) {
                $onEvent($event, $payload);
            }
        };
    }
}
