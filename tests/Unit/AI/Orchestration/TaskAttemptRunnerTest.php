<?php

namespace Tests\Unit\AI\Orchestration;

use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\TaskAttemptRunner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TaskAttemptRunnerTest extends TestCase
{
    private function policy(array $over = []): OrchestrationPolicy
    {
        return new OrchestrationPolicy(array_replace_recursive([
            'retry' => ['default_retries' => 2, 'max_retries_cap' => 3, 'base_delay' => 2, 'factor' => 2, 'max_delay' => 10, 'jitter_pct' => 0],
            'timeouts' => ['task_timeout' => 300, 'run_timeout' => 900],
        ], $over));
    }

    /** @return array{0: TaskAttemptRunner, 1: \ArrayObject} */
    private function runner(OrchestrationPolicy $p): array
    {
        $sleeps = new \ArrayObject();

        return [new TaskAttemptRunner($p, function (float $s) use ($sleeps) { $sleeps[] = $s; }, fn () => 0.0), $sleeps];
    }

    public function test_backoff_is_exponential_and_capped(): void
    {
        $p = $this->policy();
        $this->assertSame(2.0, $p->baseDelay(1));
        $this->assertSame(4.0, $p->baseDelay(2));
        $this->assertSame(8.0, $p->baseDelay(3));
        $this->assertSame(10.0, $p->baseDelay(4), 'capped at max_delay');
    }

    public function test_jitter_adds_up_to_the_configured_percentage(): void
    {
        $p = $this->policy(['retry' => ['jitter_pct' => 50]]);
        $this->assertSame(2.0, $p->delay(1, 0.0));
        $this->assertSame(3.0, $p->delay(1, 1.0));
    }

    public function test_task_retry_limit_is_clamped_and_default_applies(): void
    {
        $p = $this->policy();
        $this->assertSame(2, $p->retriesFor(null));
        $this->assertSame(0, $p->retriesFor(0));
        $this->assertSame(3, $p->retriesFor(99), 'never above the cap');
        $this->assertSame(0, $p->retriesFor(-5));
    }

    public function test_recovers_on_a_later_attempt_and_records_history(): void
    {
        [$runner, $sleeps] = $this->runner($this->policy());
        $calls = 0;

        $res = $runner->run(function (int $n) use (&$calls) {
            $calls++;

            return $n < 3 ? ['status' => 'failed', 'error' => 'boom ' . $n] : ['status' => 'completed', 'summary' => 'ok'];
        });

        $this->assertSame('completed', $res['outcome']['status']);
        $this->assertSame(3, $res['attempts']);
        $this->assertSame([2.0, 4.0], $sleeps->getArrayCopy(), 'backoff between attempts');
        $this->assertSame(['failed', 'failed', 'completed'], array_column($res['history'], 'status'));
        $this->assertSame('boom 1', $res['history'][0]['error']);
    }

    public function test_gives_up_after_the_last_attempt(): void
    {
        [$runner] = $this->runner($this->policy());
        $res = $runner->run(fn () => ['status' => 'timed_out', 'error' => 'slow'], 1);

        $this->assertSame('timed_out', $res['outcome']['status']);
        $this->assertSame(2, $res['attempts']);
    }

    public function test_rejected_is_never_retried(): void
    {
        [$runner, $sleeps] = $this->runner($this->policy());
        $res = $runner->run(fn () => ['status' => 'rejected', 'error' => 'Role not authorized.']);

        $this->assertSame(1, $res['attempts']);
        $this->assertCount(0, $sleeps);
    }

    public function test_invalid_argument_is_not_retried_but_other_exceptions_are(): void
    {
        [$runner] = $this->runner($this->policy());
        $bad = $runner->run(fn () => throw new InvalidArgumentException('bad request'));
        $this->assertSame(1, $bad['attempts']);
        $this->assertSame('bad request', $bad['outcome']['error']);

        $flaky = $runner->run(fn () => throw new \RuntimeException('network'));
        $this->assertSame(3, $flaky['attempts']);
        $this->assertSame('failed', $flaky['outcome']['status']);
    }

    public function test_no_retry_that_would_pass_the_run_deadline(): void
    {
        [$runner, $sleeps] = $this->runner($this->policy());
        $res = $runner->run(fn () => ['status' => 'failed', 'error' => 'x'], null, time() + 1);

        $this->assertSame(1, $res['attempts']);
        $this->assertCount(0, $sleeps);
        $this->assertStringContainsString('deadline', $res['history'][0]['stopped']);
    }

    public function test_zero_retries_means_one_attempt(): void
    {
        [$runner] = $this->runner($this->policy());
        $this->assertSame(1, $runner->run(fn () => ['status' => 'failed'], 0)['attempts']);
    }

    public function test_chat_mode_honours_the_legacy_bridge_flag(): void
    {
        $this->assertSame('ticket', (new OrchestrationPolicy(['chat_bridge' => true]))->chatMode());
        $this->assertSame('run', (new OrchestrationPolicy(['chat_mode' => 'run']))->chatMode());
        $this->assertSame('off', (new OrchestrationPolicy(['chat_mode' => 'nonsense']))->chatMode());
    }
}
