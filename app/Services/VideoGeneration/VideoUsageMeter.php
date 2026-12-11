<?php

namespace App\Services\VideoGeneration;

/**
 * What one plan run cost, per stage: requests, tokens, which key id and model answered, and the quota errors met. It records key IDS
 * (rows of ai_api_keys), never a key. The summary is stored with the plan so a teacher or an administrator can see where the free quota went.
 */
final class VideoUsageMeter
{
    /** @var array<string,array<string,mixed>> */
    private array $stages = [];

    /**
     * @param array{model:?string,key_id:int|string|null,input_tokens:int,output_tokens:int,requests:int,quota_errors:int,failed:bool} $call
     */
    public function record(string $stage, array $call): void
    {
        $s = $this->stages[$stage] ?? ['calls' => 0, 'provider_requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'quota_errors' => 0, 'failed_calls' => 0, 'models' => [], 'key_ids' => []];
        $s['calls']++;
        $s['provider_requests'] += $call['requests'];
        $s['input_tokens'] += $call['input_tokens'];
        $s['output_tokens'] += $call['output_tokens'];
        $s['quota_errors'] += $call['quota_errors'];
        $s['failed_calls'] += $call['failed'] ? 1 : 0;
        if ($call['model'] !== null) {
            $s['models'][$call['model']] = ($s['models'][$call['model']] ?? 0) + 1;
        }
        if ($call['key_id'] !== null) {
            $s['key_ids'][(string) $call['key_id']] = ($s['key_ids'][(string) $call['key_id']] ?? 0) + 1;
        }
        $this->stages[$stage] = $s;
    }

    /** @return array{stages:array<string,array<string,mixed>>,totals:array<string,int>} */
    public function summary(): array
    {
        $totals = ['calls' => 0, 'provider_requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'quota_errors' => 0, 'failed_calls' => 0];
        foreach ($this->stages as $s) {
            foreach (array_keys($totals) as $k) {
                $totals[$k] += $s[$k];
            }
        }

        return ['stages' => $this->stages, 'totals' => $totals];
    }
}
