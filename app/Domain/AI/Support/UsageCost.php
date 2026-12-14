<?php

namespace App\Domain\AI\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a call cost, from two things that were both really recorded: the token counts the provider returned, and the per-1k prices an
 * administrator saved on the model row (`ai_models.input_cost_per_1k` / `output_cost_per_1k`).
 *
 * If either is missing the answer is null — "unavailable" — and never a guess: no built-in price list exists, and a count the provider
 * did not report is not estimated.
 */
final class UsageCost
{
    /** @var array<string, array{0: float|null, 1: float|null}> */
    private static array $rates = [];

    public static function for(?string $modelId, ?int $inputTokens, ?int $outputTokens): ?float
    {
        if ($modelId === null || $modelId === '' || $inputTokens === null || $outputTokens === null) {
            return null;
        }

        if (! array_key_exists($modelId, self::$rates)) {
            try {
                $row = DB::table('ai_models')->where('model_id', $modelId)->first(['input_cost_per_1k', 'output_cost_per_1k']);
            } catch (Throwable) {
                $row = null; // a missing table or column is "no price", not a failed call
            }
            self::$rates[$modelId] = $row ? [
                $row->input_cost_per_1k === null ? null : (float) $row->input_cost_per_1k,
                $row->output_cost_per_1k === null ? null : (float) $row->output_cost_per_1k,
            ] : [null, null];
        }

        [$in, $out] = self::$rates[$modelId];
        if ($in === null || $out === null || ($in <= 0.0 && $out <= 0.0)) {
            return null;
        }

        return round(($inputTokens / 1000) * $in + ($outputTokens / 1000) * $out, 6);
    }

    /** For tests and after a price change. */
    public static function forget(): void
    {
        self::$rates = [];
    }
}
