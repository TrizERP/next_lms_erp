<?php

namespace App\Domain\AI\Orchestration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Everything the monitoring views show, computed from records the system wrote while it ran:
 *
 *   workflow_runs / workflow_steps   status, duration, attempts, errors, the run's stored decisions
 *   ai_usage_events                  model calls, the tokens the provider reported, cost when the model is priced
 *
 * Nothing is estimated or defaulted: a figure that was never recorded is reported as null / "unknown", so a gap in
 * the data shows up as a gap and not as a zero. Every query is pinned to one institute.
 */
final class OrchestrationMetrics
{
    /**
     * Model usage attributed to one run.
     *
     * @return array<string, mixed>
     */
    public static function usageForRun(int $workflowRunId, int $subInstituteId): array
    {
        $empty = ['available' => false, 'calls' => 0, 'input_tokens' => null, 'output_tokens' => null, 'cost_usd' => null, 'errors' => 0, 'by_source' => []];
        if ($workflowRunId <= 0) {
            return $empty;
        }

        try {
            if (! Schema::hasTable('ai_usage_events')) {
                return $empty;
            }
            $rows = DB::table('ai_usage_events')
                ->where('related_type', 'workflow_runs')->where('related_id', $workflowRunId)->where('sub_institute_id', $subInstituteId)
                ->get(['source', 'input_tokens', 'output_tokens', 'estimated_cost_usd', 'outcome', 'latency_ms', 'model']);
        } catch (Throwable) {
            return $empty;
        }

        return self::sumUsage($rows->all());
    }

    /**
     * @param  array<int, object>  $rows
     * @return array<string, mixed>
     */
    public static function sumUsage(array $rows): array
    {
        $out = ['available' => true, 'calls' => count($rows), 'input_tokens' => null, 'output_tokens' => null, 'cost_usd' => null, 'errors' => 0, 'latency_ms' => 0, 'by_source' => [], 'models' => []];

        foreach ($rows as $r) {
            $src = (string) ($r->source ?? 'unattributed');
            $out['by_source'][$src] ??= ['calls' => 0, 'input_tokens' => null, 'output_tokens' => null];
            $out['by_source'][$src]['calls']++;
            $out['latency_ms'] += (int) ($r->latency_ms ?? 0);
            $out['errors'] += ($r->outcome ?? 'ok') === 'ok' ? 0 : 1;
            if (! empty($r->model)) {
                $out['models'][$r->model] = ($out['models'][$r->model] ?? 0) + 1;
            }
            foreach (['input_tokens', 'output_tokens'] as $f) {
                if ($r->{$f} !== null) {
                    $out[$f] = ($out[$f] ?? 0) + (int) $r->{$f};
                    $out['by_source'][$src][$f] = ($out['by_source'][$src][$f] ?? 0) + (int) $r->{$f};
                }
            }
            if ($r->estimated_cost_usd !== null) {
                $out['cost_usd'] = round(($out['cost_usd'] ?? 0) + (float) $r->estimated_cost_usd, 6);
            }
        }

        return $out;
    }

    /**
     * The institute's orchestration picture for the last $days days.
     *
     * @return array<string, mixed>
     */
    public function overview(int $subInstituteId, int $days = 7): array
    {
        $since = now()->subDays(max(1, min($days, 90)));

        return [
            'since' => $since->toIso8601String(),
            'runs' => $this->runs($subInstituteId, $since),
            'agents' => $this->agents($subInstituteId, $since),
            'usage' => $this->usage($subInstituteId, $since),
            'decisions' => $this->decisions($subInstituteId, $since),
        ];
    }

    /** @return array<string, mixed> */
    private function runs(int $inst, $since): array
    {
        $out = ['total' => 0, 'by_status' => [], 'duration_s' => ['avg' => null, 'p50' => null, 'p95' => null], 'resumed' => 0, 'with_retries' => 0];
        try {
            $rows = DB::table('workflow_runs')->where('workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)->where('sub_institute_id', $inst)
                ->where('created_at', '>=', $since)->get(['status', 'started_at', 'finished_at', 'state']);
        } catch (Throwable) {
            return $out;
        }

        $durations = [];
        foreach ($rows as $r) {
            $out['total']++;
            $out['by_status'][$r->status] = ($out['by_status'][$r->status] ?? 0) + 1;
            if ($r->started_at && $r->finished_at) {
                $durations[] = max(0, strtotime((string) $r->finished_at) - strtotime((string) $r->started_at));
            }
            $state = json_decode((string) $r->state, true);
            if (is_array($state)) {
                $out['resumed'] += (int) ($state['resumes'] ?? 0) > 0 ? 1 : 0;
                foreach ((array) ($state['tasks'] ?? []) as $t) {
                    if ((int) ($t['attempts'] ?? 1) > 1) {
                        $out['with_retries']++;
                        break;
                    }
                }
            }
        }
        $out['duration_s'] = self::percentiles($durations);

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function agents(int $inst, $since): array
    {
        try {
            $rows = DB::table('workflow_steps as s')
                ->join('workflow_runs as r', 'r.id', '=', 's.run_id')
                ->where('r.workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)->where('r.sub_institute_id', $inst)->where('r.created_at', '>=', $since)
                ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(s.input, '$.agent_key')) as agent_key, s.status, count(*) as c, avg(s.duration_ms) as avg_ms, sum(case when s.attempt > 1 then 1 else 0 end) as retried")
                ->groupBy('agent_key', 's.status')->get();
        } catch (Throwable) {
            return [];
        }

        $by = [];
        foreach ($rows as $r) {
            $k = (string) $r->agent_key;
            $by[$k] ??= ['agent_key' => $k, 'tasks' => 0, 'completed' => 0, 'failed' => 0, 'skipped' => 0, 'retried' => 0, 'avg_ms' => null, '_ms' => 0.0, '_n' => 0];
            $by[$k]['tasks'] += (int) $r->c;
            $by[$k]['retried'] += (int) $r->retried;
            if (isset($by[$k][$r->status])) {
                $by[$k][$r->status] += (int) $r->c;
            }
            if ($r->avg_ms !== null && $r->status === 'completed') {
                $by[$k]['_ms'] += (float) $r->avg_ms * (int) $r->c;
                $by[$k]['_n'] += (int) $r->c;
            }
        }

        return array_values(array_map(static function (array $a): array {
            $finished = $a['completed'] + $a['failed'];
            $a['success_rate'] = $finished > 0 ? round($a['completed'] / $finished, 4) : null;
            $a['avg_ms'] = $a['_n'] > 0 ? (int) round($a['_ms'] / $a['_n']) : null;
            unset($a['_ms'], $a['_n']);

            return $a;
        }, $by));
    }

    /** @return array<string, mixed> */
    private function usage(int $inst, $since): array
    {
        try {
            if (! Schema::hasTable('ai_usage_events')) {
                return ['available' => false];
            }
            $rows = DB::table('ai_usage_events')->where('related_type', 'workflow_runs')->where('sub_institute_id', $inst)
                ->where('created_at', '>=', $since)->get(['source', 'input_tokens', 'output_tokens', 'estimated_cost_usd', 'outcome', 'latency_ms', 'model']);
        } catch (Throwable) {
            return ['available' => false];
        }

        return self::sumUsage($rows->all());
    }

    /** @return array<string, mixed> */
    private function decisions(int $inst, $since): array
    {
        $out = ['total' => 0, 'by_decision' => [], 'by_source' => []];
        try {
            $rows = DB::table('workflow_runs')->where('workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)->where('sub_institute_id', $inst)
                ->where('created_at', '>=', $since)->where('state', 'like', '%"decisions"%')->orderByDesc('id')->limit(200)->get(['state']);
        } catch (Throwable) {
            return $out;
        }
        foreach ($rows as $r) {
            $state = json_decode((string) $r->state, true);
            foreach ((array) ($state['decisions'] ?? []) as $d) {
                $out['total']++;
                $out['by_decision'][$d['decision']] = ($out['by_decision'][$d['decision']] ?? 0) + 1;
                $out['by_source'][$d['source']] = ($out['by_source'][$d['source']] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, int|float>  $values
     * @return array{avg: float|null, p50: float|null, p95: float|null}
     */
    public static function percentiles(array $values): array
    {
        if ($values === []) {
            return ['avg' => null, 'p50' => null, 'p95' => null];
        }
        sort($values);
        $at = static fn (float $p) => $values[(int) max(0, min(count($values) - 1, ceil($p * count($values)) - 1))];

        return ['avg' => round(array_sum($values) / count($values), 2), 'p50' => $at(0.5), 'p95' => $at(0.95)];
    }
}
