<?php

namespace App\Services\Fees;

use App\Services\Fees\Eso\FeesEsoRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The Fees pipeline's run log, read from what the pipeline itself stored: one `ai_agent_runs` row per executed step
 * (`fees_pipeline_step_N`) and one `module.fees.pipeline_final` audit row per finished cycle.
 *
 * It answers in the same shape as PipelineHistoryService::history() so one adapter serves every pipeline module.
 * Nothing is invented: the step rows carry no cycle id, so steps are grouped into cycles the only deterministic way
 * available — a cycle starts at step 1 and a tenant's cycles never overlap (a lease guarantees it) — and each cycle
 * is named by the real run reference of its first step. The quality gate is not stored per step, so none is reported.
 * Every read is bound to the caller's institute.
 */
class FeesRunHistoryService
{
    private const PREFIX = FeesAgentPipelineService::TRIGGER_PREFIX;

    public function __construct(private readonly FeesEsoRegistry $eso)
    {
    }

    /** @return array<string, mixed> */
    public function history(int $inst, int $limit = 200): array
    {
        $agents = $this->roster($inst);
        $byStep = [];
        foreach ($agents as $a) {
            $byStep[$a['order']] = $a;
        }

        if (! Schema::hasTable('ai_agent_runs')) {
            return ['agents' => $agents, 'steps' => [], 'finals' => [], 'running' => null];
        }

        $rows = DB::table('ai_agent_runs')->where('sub_institute_id', $inst)->where('trigger_type', 'pipeline')
            ->where('trigger_reference', 'like', self::PREFIX . '%')->orderByDesc('id')->limit(min(max($limit, 1), 500))
            ->get(['id', 'run_reference', 'agent_key', 'trigger_reference', 'status', 'error_message', 'input', 'output', 'started_at', 'finished_at', 'duration_ms', 'triggered_by', 'academic_year']);
        $asc = $rows->reverse()->values();

        // Group into cycles: a new cycle starts whenever the step number does not advance.
        $cycleOf = [];
        $cycleId = null;
        $prev = 0;
        foreach ($asc as $r) {
            $n = (int) str_replace(self::PREFIX, '', (string) $r->trigger_reference);
            // A cycle starts at step 1 or whenever the step number drops; a repeated number is a sub-step (e.g. dispatch) of the same cycle.
            if ($cycleId === null || $n === 1 || $n < $prev) {
                $cycleId = (string) $r->run_reference;
            }
            $cycleOf[$r->id] = $cycleId;
            $prev = $n;
        }

        $users = DB::table('tbluser')->where('sub_institute_id', $inst)->whereIn('id', $rows->pluck('triggered_by')->filter()->unique()->all() ?: [0])
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn ($u) => [(int) $u->id => trim($u->first_name . ' ' . $u->last_name)])->all();

        $steps = [];
        $step5End = [];
        foreach ($rows as $r) {
            $n = (int) str_replace(self::PREFIX, '', (string) $r->trigger_reference);
            $o = json_decode((string) $r->output, true) ?: [];
            $ok = $r->status === 'completed';
            $metrics = [];
            foreach ($o as $k => $v) {
                if (is_int($v) || is_float($v)) {
                    if (! in_array($k, ['academic_year', 'cycle_audit_id', 'delivery_event_id'], true)) {
                        $metrics[] = ['label' => ucfirst(str_replace('_', ' ', (string) $k)), 'value' => $v];
                    }
                } elseif (is_bool($v)) {
                    $metrics[] = ['label' => ucfirst(str_replace('_', ' ', (string) $k)), 'value' => $v ? 'yes' : 'no'];
                } elseif (is_string($v) && in_array($k, ['outcome', 'channel'], true)) {
                    $metrics[] = ['label' => ucfirst($k), 'value' => $v];
                }
            }
            $summary = (string) ($o['summary'] ?? $o['headline'] ?? '');
            $fetched = (int) ($o['records_fetched'] ?? $o['students_analysed'] ?? 0);
            $processed = (int) ($o['records_processed'] ?? $o['students_analysed'] ?? $fetched);
            $produced = (int) ($o['records_passed'] ?? $o['eligible_count'] ?? $o['eligible_recipients'] ?? $o['accepted'] ?? 0);
            $end = strtotime((string) $r->finished_at);
            if ($n === 5 && $end) {
                $step5End[$cycleOf[$r->id]] = $end;
            }

            $steps[] = [
                'pipeline_run_id' => $cycleOf[$r->id], 'run_reference' => $r->run_reference, 'step' => $n,
                'agent_id' => $byStep[$n]['agent_id'] ?? ('fees_step_' . $n), 'agent_name' => $byStep[$n]['name'] ?? ('Fees agent ' . $n),
                'status' => $ok ? 'success' : 'failure',
                'started_at' => $r->started_at, 'finished_at' => $r->finished_at, 'duration_ms' => (int) $r->duration_ms,
                'started_by' => ['id' => $r->triggered_by ? (int) $r->triggered_by : null, 'name' => $users[(int) $r->triggered_by] ?? null],
                'academic_year' => $r->academic_year ?? ($o['academic_year'] ?? null),
                'records' => ['fetched' => $fetched, 'processed' => $processed, 'produced' => $produced],
                'metrics' => array_slice($metrics, 0, 10), 'findings' => $summary !== '' ? [$summary] : [],
                'sources' => array_values((array) ($o['tables_accessed'] ?? [])), 'gate' => null,
                // The pipeline stores no reason for a failed gate; show the stored result beside the failure rather than invent a cause.
                'error' => $ok ? null : ((string) ($r->error_message ?: $summary) ?: ('The step did not pass its quality gate' . ($metrics ? ' (stored result: ' . implode(', ', array_map(fn ($m) => strtolower($m['label']) . ' ' . $m['value'], array_slice($metrics, 0, 3))) . ')' : '') . '.')),
                'received' => null, 'tables' => [], 'graph_queries' => 0,
            ];
        }

        // Each finished cycle's report: the audit row written right after its last step.
        $finals = [];
        if (Schema::hasTable('ai_audit_logs') && $step5End !== []) {
            $auditRows = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', 'module.fees.pipeline_final')->orderByDesc('id')->limit(80)->get();
            foreach ($step5End as $cycle => $end) {
                $best = null;
                foreach ($auditRows as $a) {
                    $t = strtotime((string) $a->created_at);
                    if ($t >= $end - 5 && $t <= $end + 120 && ($best === null || $t < strtotime((string) $best->created_at))) {
                        $best = $a;
                    }
                }
                if (! $best) {
                    continue;
                }
                $s = (json_decode((string) $best->payload, true) ?: [])['summary'] ?? [];
                $finals[] = [
                    'pipeline_run_id' => $cycle, 'generated_at' => $best->created_at, 'status' => (string) ($s['outcome'] ?? 'completed'), 'duration_ms' => $best->duration_ms,
                    'headline' => $s['headline'] ?? null,
                    'next_action' => ! empty($s['awaiting_approval']) ? 'An administrator must approve the prepared reminders before anything is sent.' : null,
                    'severity' => null,
                    'report' => array_filter($s, static fn ($v) => is_int($v) || is_string($v)),
                    'recommendations' => (int) ($s['reminders_drafted'] ?? 0), 'unresolved' => (int) ($s['pending_retries'] ?? 0),
                ];
            }
        }

        return ['agents' => $agents, 'steps' => $steps, 'finals' => $finals, 'running' => $this->running($inst, $steps, $byStep)];
    }

    /**
     * A cycle holds `fees_seq_lease:{inst}` while it runs. The agent it is on is the one after the last stored step
     * of the newest cycle.
     *
     * @param  array<int, array<string, mixed>>  $steps  newest first
     * @return array<string, mixed>|null
     */
    private function running(int $inst, array $steps, array $byStep): ?array
    {
        if (! Cache::has('fees_seq_lease:' . $inst)) {
            return null;
        }
        $last = $steps[0] ?? null;
        // The lease is released a moment after the last agent stores its row; that gap is the end of the cycle, not a new Agent 1.
        if ($last && $last['step'] >= count($byStep) && ! empty($last['finished_at']) && time() - (int) strtotime((string) $last['finished_at']) < 8) {
            return null;
        }
        $next = $last && $last['step'] < count($byStep) ? $last['step'] + 1 : 1;
        $cycle = $last && $last['step'] < count($byStep) ? $last['pipeline_run_id'] : null;

        return [
            'pipeline_run_id' => $cycle, 'step' => $next, 'agent_id' => $byStep[$next]['agent_id'] ?? null, 'agent_name' => $byStep[$next]['name'] ?? null,
            'since' => $last['finished_at'] ?? null,
        ];
    }

    /** The five agents, from the backend registry itself (cached briefly: the overview reads live metrics). */
    private function roster(int $inst): array
    {
        try {
            $agents = Cache::remember('fees_agent_roster:' . $inst, 600, function () use ($inst) {
                $overview = $this->eso->getExpertSystemOverview($inst, null)['agents'] ?? [];
                $out = [];
                foreach ($overview as $a) {
                    $out[] = ['order' => (int) $a['order'], 'agent_id' => (string) $a['agent_id'], 'name' => (string) $a['name']];
                }
                usort($out, static fn ($x, $y) => $x['order'] <=> $y['order']);

                return $out;
            });

            return $agents;
        } catch (Throwable) {
            return [];
        }
    }
}
