<?php

namespace App\Domain\AI\Orchestration;

/**
 * Who a model call is being made for, and what the provider reported it cost in tokens.
 *
 * Two tiny pieces of request-scoped state, both written by code that already sees the information and read by the one
 * place that records usage (UsageTrackingModelClient):
 *
 *   - `within()` names the orchestration run for the duration of a closure, so every ai_usage_events row written
 *     inside it carries related_type='workflow_runs' and the run's id. No agent needs to know.
 *   - `reportTokens()` / `takeTokens()` pass the provider's own token counts from the HTTP client to that recorder.
 *     They are exactly what the provider returned; nothing is estimated here.
 */
final class OrchestrationUsageContext
{
    /** @var array{run_id: int|null, user_id: int|null, source: string}|null */
    private static ?array $current = null;

    /** @var array{input: int|null, output: int|null}|null */
    private static ?array $tokens = null;

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function within(?int $runId, ?int $userId, string $source, callable $callback): mixed
    {
        $previous = self::$current;
        self::$current = ['run_id' => $runId, 'user_id' => $userId, 'source' => $source];
        try {
            return $callback();
        } finally {
            self::$current = $previous;
        }
    }

    /** @return array{run_id: int|null, user_id: int|null, source: string}|null */
    public static function current(): ?array
    {
        return self::$current;
    }

    public static function reportTokens(?int $input, ?int $output): void
    {
        self::$tokens = ['input' => $input, 'output' => $output];
    }

    /** @return array{input: int|null, output: int|null}|null  the last reported counts, which are then cleared */
    public static function takeTokens(): ?array
    {
        $tokens = self::$tokens;
        self::$tokens = null;

        return $tokens;
    }
}
