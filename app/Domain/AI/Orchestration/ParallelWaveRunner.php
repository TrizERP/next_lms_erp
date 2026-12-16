<?php

namespace App\Domain\AI\Orchestration;

use App\Jobs\RunOrchestrationTaskJob;
use App\Services\Mcp\McpRequestContext;
use Closure;

/**
 * Runs the independent tasks of one wave at the same time, on the existing Laravel database queue.
 *
 * How it stays honest about "parallel":
 *   1. Each task's resolved input is written to its workflow_steps row and a RunOrchestrationTaskJob is dispatched.
 *   2. Workers claim a step with an atomic UPDATE and run it; the dispatcher only polls the rows.
 *   3. A step no worker has claimed after `claim_wait` seconds is claimed and run by the dispatcher itself, so a
 *      missing worker makes the wave slower, never stuck. (Those fallback tasks run one after another.)
 *   4. At the run's deadline every unfinished step is marked timed out; a worker that finishes later finds its step
 *      already closed and its result is discarded.
 *
 * `settle()` holds all of the waiting rules and takes its clock and sleeper as closures so they are testable.
 */
final class ParallelWaveRunner
{
    public function __construct(
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationPolicy $policy,
        private readonly TaskExecutionService $tasks,
    ) {
    }

    /**
     * Execute every runnable task and fold the outcomes into $state.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, array<string, mixed>>  $runnable  task id => handoff-resolved input
     * @param  callable(string, array<string, mixed>): void  $emit
     * @param  (Closure(RunOrchestrationTaskJob): void)|null  $dispatch  overridable for tests
     */
    public function run(array &$state, array $runnable, McpRequestContext $scope, int $deadline, callable $emit, ?Closure $dispatch = null): void
    {
        $dispatch ??= fn (RunOrchestrationTaskJob $job) => dispatch($job->onQueue($this->policy->parallelQueue()));
        $stepIds = [];

        foreach ($runnable as $tid => $input) {
            $task = $state['tasks'][$tid];
            $stepId = (int) ($task['workflow_step_id'] ?? 0);
            if ($stepId === 0) {
                // No step row (workflow tables unavailable): this task cannot be coordinated through the board.
                $this->inline($state, $tid, $input, $scope, $deadline);
                continue;
            }

            $this->store->updateTask($state, $tid, ['status' => 'pending', 'started_at' => now()->toIso8601String()], $scope);
            $this->store->setStepInput($stepId, $input);
            $stepIds[$tid] = $stepId;
            $dispatch(new RunOrchestrationTaskJob(
                (string) $state['run_reference'],
                $tid,
                $stepId,
                (int) ($state['workflow_run_id'] ?? 0),
                (string) $task['agent_key'],
                $scope->toArray(),
                isset($task['max_retries']) ? (int) $task['max_retries'] : null,
                $deadline
            ));
            $emit('orchestration.task.dispatched', ['task_id' => $tid, 'agent_key' => $task['agent_key']]);
        }

        if ($stepIds === []) {
            return;
        }

        $rows = $this->settle(
            $this->store,
            $stepIds,
            $deadline,
            $this->policy->claimWait(),
            $this->policy->pollMs(),
            function (string $tid) use (&$state, $runnable, $scope, $deadline): void {
                $this->runClaimed($state, $tid, $runnable[$tid], $scope, $deadline);
            }
        );

        foreach ($stepIds as $tid => $_) {
            $patch = self::patchFromRow($rows[$stepIds[$tid]] ?? null);
            $this->store->updateTask($state, $tid, $patch, $scope);
        }
    }

    /**
     * Wait until every step is terminal, running unclaimed steps in-process after the claim window and timing out
     * whatever is left at the deadline.
     *
     * @param  array<string, int>  $stepIds  task id => step id
     * @param  Closure(string): void  $runUnclaimed  runs a step the caller has already claimed
     * @param  (Closure(): int)|null  $clock
     * @param  (Closure(int): void)|null  $sleep  milliseconds
     * @return array<int, object>  final rows keyed by step id
     */
    public function settle(
        StepBoard $board,
        array $stepIds,
        int $deadline,
        int $claimWait,
        int $pollMs,
        Closure $runUnclaimed,
        ?Closure $clock = null,
        ?Closure $sleep = null,
    ): array {
        $clock ??= static fn (): int => time();
        $sleep ??= static function (int $ms): void {
            usleep($ms * 1000);
        };
        $claimFrom = $clock() + $claimWait;
        $ids = array_values($stepIds);
        $byStep = array_flip($stepIds);
        $done = ['completed', 'failed', 'skipped', 'awaiting_approval', 'awaiting_input'];

        while (true) {
            $rows = $board->readSteps($ids);
            $open = array_filter($ids, static fn (int $id): bool => ! in_array($rows[$id]->status ?? 'pending', $done, true));
            if ($open === []) {
                return $rows;
            }

            $now = $clock();
            if ($now >= $deadline) {
                $board->timeOutSteps(array_values($open), 'The run time limit was reached before this task finished.');

                return $board->readSteps($ids);
            }

            if ($now >= $claimFrom) {
                $ranAny = false;
                foreach ($open as $id) {
                    if (($rows[$id]->status ?? 'pending') === 'pending' && $board->claimStep($id)) {
                        $runUnclaimed($byStep[$id]);
                        $ranAny = true;
                    }
                }
                if ($ranAny) {
                    continue; // re-read straight away: the work just done may have finished the wave
                }
            }

            $sleep($pollMs);
        }
    }

    /** @param array<string, mixed> $input */
    private function runClaimed(array &$state, string $tid, array $input, McpRequestContext $scope, int $deadline): void
    {
        $task = $state['tasks'][$tid];
        $startedAt = microtime(true);
        $outcome = $this->tasks->execute(
            (string) $task['agent_key'],
            $scope,
            $input,
            (string) $state['run_reference'],
            (int) ($state['workflow_run_id'] ?? 0),
            isset($task['max_retries']) ? (int) $task['max_retries'] : null,
            $deadline
        );
        $this->store->finishStep((int) $task['workflow_step_id'], $outcome, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /** Fallback for a task with no step row: run it here, straight into the state. */
    private function inline(array &$state, string $tid, array $input, McpRequestContext $scope, int $deadline): void
    {
        $task = $state['tasks'][$tid];
        $startedAt = microtime(true);
        $outcome = $this->tasks->execute(
            (string) $task['agent_key'],
            $scope,
            $input,
            (string) $state['run_reference'],
            (int) ($state['workflow_run_id'] ?? 0),
            isset($task['max_retries']) ? (int) $task['max_retries'] : null,
            $deadline
        );
        $this->store->updateTask($state, $tid, self::patchFromOutcome($outcome, (int) round((microtime(true) - $startedAt) * 1000)), $scope);
    }

    /**
     * The task patch for a finished step row. A missing row is a failure, never a silent success.
     *
     * @return array<string, mixed>
     */
    public static function patchFromRow(?object $row): array
    {
        if ($row === null) {
            return ['status' => 'failed', 'error' => 'The task step disappeared.', 'finished_at' => now()->toIso8601String()];
        }
        $out = json_decode((string) ($row->output ?? ''), true);
        $out = is_array($out) ? $out : [];
        $status = (string) ($out['task_status'] ?? ($row->status === 'completed' ? 'completed' : 'failed'));

        return self::patchFromOutcome([
            'status' => $status,
            'summary' => $out['summary'] ?? '',
            'result' => $out['result'] ?? [],
            'counters' => $out['counters'] ?? [],
            'agent_run_id' => $out['agent_run_id'] ?? null,
            'error' => $row->error_message ?? null,
            'attempts' => $out['attempts'] ?? 1,
            'attempt_history' => $out['attempt_history'] ?? [],
        ], (int) ($row->duration_ms ?? 0));
    }

    /**
     * @param  array<string, mixed>  $outcome
     * @return array<string, mixed>
     */
    public static function patchFromOutcome(array $outcome, int $durationMs): array
    {
        $status = (string) ($outcome['status'] ?? 'failed');

        return [
            'status' => $status === 'completed_no_action' ? 'completed' : $status,
            'summary' => (string) ($outcome['summary'] ?? ''),
            'result' => (array) ($outcome['result'] ?? []),
            'agent_run_id' => $outcome['agent_run_id'] ?? null,
            'counters' => (array) ($outcome['counters'] ?? []),
            'error' => $outcome['error'] ?? null,
            'attempts' => (int) ($outcome['attempts'] ?? 1),
            'attempt_history' => (array) ($outcome['attempt_history'] ?? []),
            'finished_at' => now()->toIso8601String(),
            'duration_ms' => $durationMs,
        ];
    }
}
