<?php

namespace App\Domain\Intelligence\Metering;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One `ai_usage_events` row per gateway call, whether or not a model was involved.
 *
 * Rows from this class carry `source = 'intelligence_gateway'` and no tokens or cost. When the call goes on to
 * use a model, UsageTrackingModelClient writes its own row with the tokens and cost and the same `trace_id`.
 * So a sum of cost is correct as is, and a count of calls is a count of rows with this source: the two kinds
 * of row never double-count one thing.
 *
 * Like every usage write in this codebase it can never be the reason a call fails.
 */
final class GatewayUsageRecorder
{
    public const SOURCE = 'intelligence_gateway';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * @param  array{product: string, module: string, endpoint: string, trace_id: string, task_type: string, job_id?: ?string, tenant_id: int, user_id: int, latency_ms: int, outcome: string, error?: ?string}  $call
     */
    public function record(array $call): void
    {
        try {
            $this->db->table('ai_usage_events')->insert([
                'product' => $call['product'],
                'product_module' => $call['module'],
                'source' => self::SOURCE,
                'endpoint' => $call['endpoint'],
                'trace_id' => $call['trace_id'],
                'job_id' => $call['job_id'] ?? null,
                'task_type' => $call['task_type'],
                'outcome' => $call['outcome'],
                'error' => isset($call['error']) ? mb_substr($call['error'], 0, 500) : null,
                'latency_ms' => $call['latency_ms'],
                'user_id' => $call['user_id'],
                'sub_institute_id' => $call['tenant_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::channel(config('logging.default') ?: 'stack')->warning('Intelligence gateway usage logging failed', ['error' => $e->getMessage()]);
        }
    }
}
