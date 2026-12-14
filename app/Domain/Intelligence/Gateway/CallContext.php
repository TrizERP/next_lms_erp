<?php

namespace App\Domain\Intelligence\Gateway;

/**
 * What the usage writers need to know about the gateway call they are running inside.
 *
 * UsageTrackingModelClient (and any later writer) cannot be handed the endpoint, trace id and product
 * through their method signatures without changing the model-client interface and every call site. This
 * is the same device OrchestrationUsageContext uses: set once at the edge, read where the row is written.
 *
 * It is set for the length of one request by IntelligenceMeter and always cleared in a `finally`. A call
 * that does not come through the gateway sees `current() === null` and behaves exactly as before.
 */
final class CallContext
{
    /** @var array{endpoint: string, trace_id: string, product: string, module: string, task_type: string, job_id: ?string}|null */
    private static ?array $current = null;

    /**
     * @param  array{endpoint: string, trace_id: string, product: string, module: string, task_type: string, job_id: ?string}  $context
     */
    public static function begin(array $context): void
    {
        self::$current = $context;
    }

    /**
     * @return array{endpoint: string, trace_id: string, product: string, module: string, task_type: string, job_id: ?string}|null
     */
    public static function current(): ?array
    {
        return self::$current;
    }

    /**
     * The ai_usage_events columns a usage writer should add to its row, or none outside the gateway. The writer
     * puts its own values AFTER these with `+`, so a column it already sets keeps the writer's value.
     *
     * @return array<string, mixed>
     */
    public static function usageColumns(): array
    {
        if (self::$current === null) {
            return [];
        }

        return [
            'product' => self::$current['product'],
            'product_module' => self::$current['module'],
            'endpoint' => self::$current['endpoint'],
            'trace_id' => self::$current['trace_id'],
            'job_id' => self::$current['job_id'],
            'task_type' => self::$current['task_type'],
        ];
    }

    /** Ties the model calls the rest of this request makes to a job it has just created. */
    public static function attachJob(string $jobId): void
    {
        if (self::$current !== null) {
            self::$current['job_id'] = $jobId;
        }
    }

    public static function end(): void
    {
        self::$current = null;
    }
}
