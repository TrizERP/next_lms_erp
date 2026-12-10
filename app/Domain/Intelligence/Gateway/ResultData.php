<?php

namespace App\Domain\Intelligence\Gateway;

/**
 * The `data` object of a ResultResponse (docs/intelligence-api/openapi.yaml, ResultData), for the endpoints that
 * call no AI model: signals and graph. `model_used` is null and says so rather than naming a model that was not used.
 */
final class ResultData
{
    /**
     * @param  array<string, mixed>  $result
     * @param  array<int, array{type: string, ref: string, label?: string, score?: float}>  $sources
     * @return array<string, mixed>
     */
    public static function make(array $result, array $sources, ?float $startedAt): array
    {
        $data = [
            'result' => $result,
            'confidence' => null,
            'sources' => $sources,
            'model_used' => null,
            'requires_approval' => false,
        ];

        // A finished job's result was not produced by this request, so it has no latency to report.
        if ($startedAt !== null) {
            $data['usage'] = ['latency_ms' => (int) round((microtime(true) - $startedAt) * 1000)];
        }

        return $data;
    }
}
