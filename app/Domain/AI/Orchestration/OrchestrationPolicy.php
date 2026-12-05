<?php

namespace App\Domain\AI\Orchestration;

/**
 * Every tunable of the orchestrator, read from config/ai.php (env-driven) and nowhere else.
 *
 * Built from an array so tests and callers can hand it explicit values; `fromConfig()` is the only place that touches
 * the config repository. Nothing here knows a tenant, an agent or a provider.
 */
final class OrchestrationPolicy
{
    /** @param array<string, mixed>|null $cfg the `ai.orchestration` array; null reads config/ai.php at call time */
    public function __construct(private readonly ?array $cfg = null)
    {
    }

    public static function fromConfig(): self
    {
        return new self((array) config('ai.orchestration', []));
    }

    /** Retries allowed for a task: its own value when given (clamped), otherwise the platform default. */
    public function retriesFor(mixed $taskValue): int
    {
        $cap = max(0, (int) $this->get('retry.max_retries_cap', 3));
        $value = $taskValue === null ? (int) $this->get('retry.default_retries', 1) : (int) $taskValue;

        return max(0, min($value, $cap));
    }

    /** Seconds to wait before retry number $retry (1 = the first retry), without jitter. */
    public function baseDelay(int $retry): float
    {
        $base = max(0.0, (float) $this->get('retry.base_delay', 2));
        $factor = max(1.0, (float) $this->get('retry.factor', 2));
        $max = max($base, (float) $this->get('retry.max_delay', 60));

        return min($max, $base * ($factor ** max(0, $retry - 1)));
    }

    /** Delay with jitter applied. $random is a 0..1 sample so tests can pin it. */
    public function delay(int $retry, float $random): float
    {
        $pct = max(0, min(100, (int) $this->get('retry.jitter_pct', 20)));
        $base = $this->baseDelay($retry);

        return round($base + ($base * $pct / 100) * max(0.0, min(1.0, $random)), 3);
    }

    public function taskTimeout(): int
    {
        return max(1, (int) $this->get('timeouts.task_timeout', 300));
    }

    public function runTimeout(): int
    {
        return max(1, (int) $this->get('timeouts.run_timeout', 900));
    }

    public function parallelEnabled(): bool
    {
        return (bool) $this->get('parallel.enabled', false);
    }

    public function parallelQueue(): string
    {
        return (string) $this->get('parallel.queue', 'orchestration');
    }

    public function claimWait(): int
    {
        return max(0, (int) $this->get('parallel.claim_wait', 15));
    }

    public function pollMs(): int
    {
        return max(50, (int) $this->get('parallel.poll_ms', 500));
    }

    public function leaseSeconds(): int
    {
        return max(30, (int) $this->get('lease.seconds', 900));
    }

    public function maxAttempts(): int
    {
        return max(1, (int) $this->get('lease.max_attempts', 3));
    }

    public function goalEnabled(): bool
    {
        return (bool) $this->get('goal.enabled', false);
    }

    public function goalIterations(): int
    {
        return max(1, (int) $this->get('goal.max_iterations', 3));
    }

    public function goalMaxTasks(): int
    {
        return max(1, (int) $this->get('goal.max_tasks', 12));
    }

    public function maxDelegations(): int
    {
        return max(0, (int) $this->get('goal.max_delegations', 4));
    }

    public function goalModule(): string
    {
        return (string) $this->get('goal.ai_module', 'agent_reasoning');
    }

    /** Seconds a chat turn may spend orchestrating before it stops and leaves the run resumable. */
    public function chatRunTimeout(): int
    {
        return max(5, (int) $this->get('chat_timeout', 90));
    }

    /** off | ticket | run */
    public function chatMode(): string
    {
        $mode = strtolower((string) $this->get('chat_mode', 'off'));
        if ($mode === 'off' && (bool) $this->get('chat_bridge', false)) {
            return 'ticket';
        }

        return in_array($mode, ['off', 'ticket', 'run'], true) ? $mode : 'off';
    }

    private function get(string $path, mixed $default): mixed
    {
        $cursor = $this->cfg ?? (array) config('ai.orchestration', []);
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }
}
