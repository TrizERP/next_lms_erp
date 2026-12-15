<?php

namespace App\Domain\AI\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One `ai_usage_events` row for a provider call that does NOT go through the fallback chain (a direct HTTP integration). The chain
 * writes its own rows; this is the same row shape for the callers that bypass it, so their calls stop being invisible.
 *
 * Tokens are what the provider returned (null if it returned none); cost comes from UsageCost (null without a saved price). It never
 * throws: usage logging must not be the reason a real call fails.
 */
final class UsageLog
{
    public static function direct(
        string $module,
        string $provider,
        ?string $model,
        string $outcome,
        float $startedAt,
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?string $error = null,
        int|string|null $institute = null,
    ): void {
        try {
            $run = \App\Domain\AI\Orchestration\OrchestrationUsageContext::current();

            DB::table('ai_usage_events')->insert([
                'product' => 'k12',
                'ai_module' => $module,
                'provider' => $provider,
                'model' => $model,
                'source' => 'direct',
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'estimated_cost_usd' => UsageCost::for($model, $inputTokens, $outputTokens),
                'outcome' => $outcome,
                'error' => $error !== null ? mb_substr($error, 0, 500) : null,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'related_type' => ($run['run_id'] ?? null) !== null ? 'workflow_runs' : null,
                'related_id' => $run['run_id'] ?? null,
                'user_id' => $run['user_id'] ?? null,
                'sub_institute_id' => is_numeric($institute) ? (int) $institute : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::channel('daily')->warning('AI usage logging failed', ['error' => $e->getMessage()]);
        }
    }
}
