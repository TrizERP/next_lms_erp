<?php

namespace App\Domain\AI\Orchestration;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Runs ONE task to a final outcome: attempts, exponential backoff, a run deadline and an honest attempt history.
 *
 * The attempt itself is a closure, so this class owns only the policy and can be tested with no database, no agent and
 * no clock: the sleeper and the random source are injectable. It never decides what a task means, only whether and
 * when to try again.
 *
 * What is retried: a `failed` or `timed_out` outcome, or an exception. What is not: `rejected` (a permission refusal
 * will not change on a second try), `InvalidArgumentException` (the request itself is wrong), and anything once the
 * run's deadline has passed or would pass during the wait.
 *
 * Timeouts: PHP cannot interrupt a synchronous agent call, so an attempt that finishes after the task timeout but
 * succeeded keeps its result and is flagged `slow` in the history rather than thrown away and re-run (re-running a
 * write-capable agent to punish slowness would risk duplicate effects). An agent that itself reports `timed_out` is
 * retried. Parallel tasks get a hard deadline from the dispatcher.
 */
final class TaskAttemptRunner
{
    /** @var Closure(float): void */
    private Closure $sleeper;

    /** @var Closure(): float */
    private Closure $random;

    public function __construct(
        private readonly OrchestrationPolicy $policy,
        ?Closure $sleeper = null,
        ?Closure $random = null,
    ) {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };
        $this->random = $random ?? static fn (): float => mt_rand() / mt_getrandmax();
    }

    /**
     * @param  Closure(int): array<string, mixed>  $attempt  receives the attempt number (1-based), returns an outcome
     * @param  int|null  $retries  the task's own retry limit, or null for the platform default
     * @param  int|null  $deadline  unix time after which no further attempt may start
     * @param  (Closure(array<string, mixed>): void)|null  $onAttempt  called after every attempt with its history row
     * @return array{outcome: array<string, mixed>, attempts: int, history: array<int, array<string, mixed>>}
     */
    public function run(Closure $attempt, ?int $retries = null, ?int $deadline = null, ?Closure $onAttempt = null): array
    {
        $maxAttempts = 1 + $this->policy->retriesFor($retries);
        $timeout = $this->policy->taskTimeout();
        $history = [];
        $outcome = null;
        $waited = 0.0;

        for ($n = 1; $n <= $maxAttempts; $n++) {
            $startedAt = microtime(true);
            $nonRetryable = false;

            try {
                $outcome = $attempt($n);
            } catch (InvalidArgumentException $e) {
                $nonRetryable = true;
                $outcome = $this->failure($e);
            } catch (Throwable $e) {
                $outcome = $this->failure($e);
            }

            // An agent that failed for a reason retrying cannot fix (it needs a person, or the sandbox refused it) says so.
            $nonRetryable = $nonRetryable || ! empty($outcome['non_retryable']);

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $status = (string) ($outcome['status'] ?? 'failed');

            $row = [
                'attempt' => $n,
                'status' => $status,
                'error' => $outcome['error'] ?? null,
                'duration_ms' => $durationMs,
                'waited_before_s' => $waited,
                'slow' => $durationMs > $timeout * 1000 && ! in_array($status, ['failed', 'timed_out'], true),
            ];
            $history[] = $row;
            if ($onAttempt !== null) {
                $onAttempt($row);
            }

            if (! in_array($status, ['failed', 'timed_out'], true) || $nonRetryable || $n === $maxAttempts) {
                break;
            }

            $delay = $this->policy->delay($n, ($this->random)());
            if ($deadline !== null && time() + (int) ceil($delay) >= $deadline) {
                $history[count($history) - 1]['stopped'] = 'run deadline reached; not retrying';
                break;
            }

            ($this->sleeper)($delay);
            $waited = $delay;
        }

        return ['outcome' => (array) $outcome, 'attempts' => count($history), 'history' => $history];
    }

    /** @return array<string, mixed> */
    private function failure(Throwable $e): array
    {
        return [
            'status' => 'failed',
            'summary' => 'The agent threw an exception.',
            'result' => [],
            'agent_run_id' => null,
            'counters' => [],
            'error' => $e->getMessage(),
        ];
    }
}
