<?php

namespace App\Services\AI\Pipeline;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads back what the Users / Attendance pipelines persisted, for the dashboards.
 *
 * Source of truth is `ai_audit_logs` (`module.<m>.pipeline_step` / `pipeline_final`, written by
 * ModuleAgentPipeline) joined to the live approval records. Every read is filtered to the
 * caller's institute. Nothing is computed that was not stored, and an approval's status is read
 * from `workflow_approvals` NOW, not from the snapshot taken when the draft was made.
 */
class PipelineHistoryService
{
    /** Final outputs, newest first, each with its steps and (Attendance) live approval status. */
    public function outputs(ModuleAgentPipeline $pipeline, int $inst, int $limit = 5): array
    {
        if (! Schema::hasTable('ai_audit_logs')) {
            return [];
        }

        $m = $pipeline->auditModule();
        $rows = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)
            ->where('event_type', "module.{$m}.pipeline_final")
            ->orderByDesc('id')->limit(min(max($limit, 1), 20))->get();

        $users = $this->userNames($inst, $rows->pluck('actor_id')->filter()->all());
        $out = [];

        foreach ($rows as $row) {
            $p = json_decode((string) $row->payload, true) ?: [];
            $final = $p['final'] ?? [];
            $steps = $this->stepsOf($m, $inst, (string) ($p['pipeline_run_id'] ?? ''));

            if (! empty($final['drafts'])) {
                $final['drafts'] = $this->liveApprovals($inst, $final['drafts']);
            }

            $out[] = [
                'audit_id' => (int) $row->id,
                'pipeline_run_id' => $p['pipeline_run_id'] ?? null,
                'generated_at' => $row->created_at,
                'started_by' => ['id' => $row->actor_id ? (int) $row->actor_id : null, 'name' => $users[$row->actor_id] ?? null],
                'status' => $p['status'] ?? 'completed',
                'academic_year' => $p['academic_year'] ?? null,
                'duration_ms' => $row->duration_ms,
                'options' => $p['options'] ?? [],
                'agent_run_ids' => $p['agent_run_ids'] ?? [],
                'gates' => $p['gates'] ?? [],
                'final' => $final,
                'steps' => $steps,
            ];
        }

        return $out;
    }

    /**
     * Per-agent execution history: first / latest execution, who started it, volumes and outcome.
     *
     * @param  array<int, array<string, mixed>>  $agents  the pipeline's `agents()` descriptors
     */
    public function roster(ModuleAgentPipeline $pipeline, int $inst): array
    {
        $m = $pipeline->auditModule();
        $hist = [];

        if (Schema::hasTable('ai_audit_logs')) {
            $agg = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', "module.{$m}.pipeline_step")
                ->groupBy('related_type')->selectRaw('related_type AS agent_id, COUNT(*) AS runs, MIN(created_at) AS first_at, MAX(created_at) AS last_at, MAX(id) AS last_id')
                ->get()->keyBy('agent_id');

            $last = DB::table('ai_audit_logs')->whereIn('id', $agg->pluck('last_id')->all() ?: [0])->get()->keyBy('related_type');
            $users = $this->userNames($inst, $last->pluck('actor_id')->filter()->all());

            foreach ($agg as $agentId => $a) {
                $l = $last[$agentId] ?? null;
                $p = $l ? (json_decode((string) $l->payload, true) ?: []) : [];
                $hist[$agentId] = [
                    'runs' => (int) $a->runs, 'first_run_at' => $a->first_at, 'last_run_at' => $a->last_at,
                    'last_status' => $l && $l->outcome === 'success' ? 'completed' : 'failed',
                    'last_duration_ms' => $l->duration_ms ?? null,
                    'last_records' => $p['records'] ?? null,
                    'last_gate' => isset($p['gate']) ? ['score' => $p['gate']['score'] ?? null, 'status' => $p['gate']['status'] ?? null, 'checks' => $p['gate']['checks'] ?? []] : null,
                    'last_started_by' => ['id' => $l && $l->actor_id ? (int) $l->actor_id : null, 'name' => $users[$l->actor_id ?? 0] ?? null],
                    'last_pipeline_run_id' => $p['pipeline_run_id'] ?? null,
                    'last_input' => $p['input'] ?? null,
                    'last_tables_read' => $p['sources'] ?? [],
                    'last_summary' => array_map(static fn ($x) => ['label' => $x['label'], 'value' => $x['value']], array_slice($p['metrics'] ?? [], 0, 6)),
                ];
            }
        }

        $roster = [];
        foreach ($pipeline->agents() as $n => $agent) {
            $roster[] = [
                'order' => $n, 'agent_id' => $agent['agent_id'], 'name' => $agent['name'], 'purpose' => $agent['purpose'],
                'tables' => $agent['tables'], 'graph' => $agent['graph'], 'tools' => $agent['tools'],
                'passes_to' => $agent['passes_to'], 'gate_name' => $agent['gate_name'],
            ] + ($hist[$agent['agent_id']] ?? ['runs' => 0, 'first_run_at' => null, 'last_run_at' => null, 'last_status' => 'never_run']);
        }

        return $roster;
    }

    /**
     * Every executed agent step of this institute, newest first — the run log of a pipeline, taken from the same
     * stored rows for cycles the browser ran and cycles the background worker ran — and the final report of each cycle.
     *
     * @return array{steps: array<int, array<string, mixed>>, finals: array<int, array<string, mixed>>}
     */
    public function history(ModuleAgentPipeline $pipeline, int $inst, int $limit = 200): array
    {
        if (! Schema::hasTable('ai_audit_logs')) {
            return ['steps' => [], 'finals' => [], 'running' => null];
        }
        $m = $pipeline->auditModule();
        // The stored payload carries every result table of the step (large, and the remote database is slow to ship it).
        // The log needs only the headline fields, so the database extracts just those.
        $rows = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', "module.{$m}.pipeline_step")
            ->selectRaw("id, related_id, related_type, message, outcome, duration_ms, actor_id, created_at,
                JSON_UNQUOTE(JSON_EXTRACT(payload, '$.pipeline_run_id')) AS j_run, JSON_EXTRACT(payload, '$.academic_year') AS j_year,
                JSON_EXTRACT(payload, '$.records') AS j_records, JSON_EXTRACT(payload, '$.metrics') AS j_metrics,
                JSON_EXTRACT(payload, '$.findings') AS j_findings, JSON_EXTRACT(payload, '$.sources') AS j_sources,
                JSON_EXTRACT(payload, '$.gate') AS j_gate, JSON_UNQUOTE(JSON_EXTRACT(payload, '$.received.message')) AS j_received,
                JSON_EXTRACT(payload, '$.tables[*].title') AS j_ttitles, JSON_EXTRACT(payload, '$.tables[*].total') AS j_ttotals,
                JSON_EXTRACT(payload, '$.actions[*].type') AS j_atypes")
            ->orderByDesc('id')->limit(min(max($limit, 1), 500))->get();
        $users = $this->userNames($inst, $rows->pluck('actor_id')->filter()->all());

        $steps = [];
        foreach ($rows as $r) {
            $dec = static fn ($v) => $v === null ? null : json_decode((string) $v, true);
            $titles = $dec($r->j_ttitles) ?: [];
            $totals = $dec($r->j_ttotals) ?: [];
            $p = [
                'pipeline_run_id' => $r->j_run, 'academic_year' => $dec($r->j_year), 'records' => $dec($r->j_records), 'metrics' => $dec($r->j_metrics) ?: [],
                'findings' => $dec($r->j_findings) ?: [], 'sources' => $dec($r->j_sources) ?: [], 'gate' => $dec($r->j_gate),
                'received' => $r->j_received !== null ? ['message' => $r->j_received] : null,
                'tables' => array_map(static fn ($t, $n) => ['title' => $t, 'total' => $n], $titles, array_pad($totals, count($titles), 0)),
                'actions' => array_map(static fn ($t) => ['type' => $t], $dec($r->j_atypes) ?: []),
            ];
            $ms = (int) $r->duration_ms;
            $end = strtotime((string) $r->created_at);
            $gate = $p['gate'] ?? null;
            $failed = null;
            foreach (($gate['checks'] ?? []) as $name => $c) {
                if (($c['status'] ?? '') !== 'passed') {
                    $failed = str_replace('_', ' ', (string) $name) . ' — ' . ($c['message'] ?? '');
                    break;
                }
            }
            $steps[] = [
                'pipeline_run_id' => $p['pipeline_run_id'] ?? null, 'step' => (int) $r->related_id, 'agent_id' => $r->related_type, 'agent_name' => $r->message,
                'status' => $r->outcome === 'success' ? 'success' : 'failure',
                'started_at' => $end ? date('Y-m-d H:i:s', $end - (int) round($ms / 1000)) : null, 'finished_at' => $r->created_at, 'duration_ms' => $ms,
                'started_by' => ['id' => $r->actor_id ? (int) $r->actor_id : null, 'name' => $users[$r->actor_id] ?? null],
                'academic_year' => $p['academic_year'] ?? null, 'records' => $p['records'] ?? null, 'metrics' => $p['metrics'] ?? [], 'findings' => $p['findings'] ?? [],
                'sources' => $p['sources'] ?? [], 'gate' => $gate ? ['name' => $gate['name'] ?? null, 'score' => $gate['score'] ?? null, 'status' => $gate['status'] ?? null, 'passed_checks' => $gate['passed_checks'] ?? null, 'total_checks' => $gate['total_checks'] ?? null] : null,
                'error' => $failed, 'received' => $p['received']['message'] ?? null,
                'tables' => array_map(static fn ($t) => ['title' => $t['title'] ?? '', 'total' => $t['total'] ?? 0], $p['tables'] ?? []),
                'graph_queries' => count(array_filter($p['actions'] ?? [], static fn ($a) => ($a['type'] ?? '') === 'graph')),
            ];
        }

        $finalRows = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', "module.{$m}.pipeline_final")->orderByDesc('id')->limit(50)->get();
        $finals = [];
        foreach ($finalRows as $r) {
            $p = json_decode((string) $r->payload, true) ?: [];
            $f = $p['final'] ?? [];
            $finals[] = [
                'pipeline_run_id' => $p['pipeline_run_id'] ?? null, 'generated_at' => $r->created_at, 'status' => $p['status'] ?? 'completed', 'duration_ms' => $r->duration_ms,
                'headline' => $f['headline'] ?? null, 'next_action' => $f['next_action'] ?? null, 'severity' => $f['severity'] ?? null, 'report' => $f['report'] ?? null,
                'recommendations' => count($f['recommendations'] ?? []), 'unresolved' => count($f['unresolved'] ?? []),
            ];
        }

        // A cycle that holds the lease is running: the agent it is on is the one after its last stored step.
        $auto = $pipeline->autoState($inst);
        $running = null;
        if (! empty($auto['cycle_running'])) {
            $runId = $auto['running_run_id'] ?? null;
            $done = count(array_filter($steps, static fn ($s) => $runId !== null && $s['pipeline_run_id'] === $runId));
            $next = isset($auto['current_agent']) && is_int($auto['current_agent']) ? $auto['current_agent'] : ($done + 1);
            $agent = $pipeline->agents()[$next] ?? null;
            $lastOfRun = null;
            foreach ($steps as $s) {
                if ($runId !== null && $s['pipeline_run_id'] === $runId) {
                    $lastOfRun = $s;
                    break;
                }
            }
            if ($agent) {
                $running = [
                    'pipeline_run_id' => $runId,
                    'step' => $next,
                    'agent_id' => $agent['agent_id'],
                    'agent_name' => $agent['name'],
                    'since' => $lastOfRun['finished_at'] ?? null,
                    'activity' => $auto['current_activity'] ?? null,
                ];
            }
        }

        $analytics = $this->summarizeHistoryAnalytics($pipeline, $steps, $finals);

        return ['steps' => $steps, 'finals' => $finals, 'running' => $running, 'analytics' => $analytics];
    }

    /**
     * Aggregate execution metrics for Run Log and Analytics views.
     *
     * @param  list<array<string, mixed>>  $steps
     * @param  list<array<string, mixed>>  $finals
     * @return array<string, mixed>
     */
    private function summarizeHistoryAnalytics(ModuleAgentPipeline $pipeline, array $steps, array $finals): array
    {
        $totalSteps = count($steps);
        $passedSteps = 0;
        $failedSteps = 0;
        $totalDuration = 0;
        $byAgent = [];

        foreach ($pipeline->agents() as $order => $agent) {
            $byAgent[$agent['agent_id']] = [
                'order' => $order,
                'agent_id' => $agent['agent_id'],
                'agent_name' => $agent['name'],
                'runs' => 0,
                'success' => 0,
                'failed' => 0,
                'total_duration_ms' => 0,
                'avg_duration_ms' => 0,
            ];
        }

        foreach ($steps as $s) {
            $ok = ($s['status'] ?? '') === 'success';
            $ms = (int) ($s['duration_ms'] ?? 0);
            $totalDuration += $ms;
            $ok ? $passedSteps++ : $failedSteps++;

            $aid = (string) ($s['agent_id'] ?? '');
            if ($aid !== '') {
                if (! isset($byAgent[$aid])) {
                    $byAgent[$aid] = [
                        'order' => (int) ($s['step'] ?? 0),
                        'agent_id' => $aid,
                        'agent_name' => (string) ($s['agent_name'] ?? $aid),
                        'runs' => 0,
                        'success' => 0,
                        'failed' => 0,
                        'total_duration_ms' => 0,
                        'avg_duration_ms' => 0,
                    ];
                }
                $byAgent[$aid]['runs']++;
                $ok ? $byAgent[$aid]['success']++ : $byAgent[$aid]['failed']++;
                $byAgent[$aid]['total_duration_ms'] += $ms;
            }
        }

        foreach ($byAgent as &$item) {
            $item['avg_duration_ms'] = $item['runs'] > 0 ? (int) round($item['total_duration_ms'] / $item['runs']) : 0;
        }
        unset($item);

        return [
            'total_runs' => count($finals),
            'total_steps' => $totalSteps,
            'passed_steps' => $passedSteps,
            'failed_steps' => $failedSteps,
            'avg_step_duration_ms' => $totalSteps > 0 ? (int) round($totalDuration / $totalSteps) : 0,
            'agents' => array_values($byAgent),
        ];
    }

    /**
     * One run exactly as stored: every agent that has finished, with the records it read, its metrics, tables,
     * graph and SQL actions, gate checks and what it received — plus whether the cycle is still going.
     * Works for cycles the browser drove and for cycles the background worker ran, because both write the same rows.
     * With no $runId, the newest run of this institute.
     *
     * @return array<string, mixed>|null
     */
    public function run(ModuleAgentPipeline $pipeline, int $inst, ?string $runId = null): ?array
    {
        if (! Schema::hasTable('ai_audit_logs')) {
            return null;
        }
        $m = $pipeline->auditModule();
        $stepEvent = "module.{$m}.pipeline_step";

        if ($runId === null || $runId === '') {
            $newest = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', $stepEvent)->orderByDesc('id')->first();
            if (! $newest) {
                return null;
            }
            $runId = (string) ((json_decode((string) $newest->payload, true) ?: [])['pipeline_run_id'] ?? '');
        }
        if ($runId === '') {
            return null;
        }
        $like = '%"pipeline_run_id":"' . addcslashes($runId, '%_\\') . '"%';

        $rows = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', $stepEvent)->where('payload', 'like', $like)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $users = $this->userNames($inst, $rows->pluck('actor_id')->filter()->all());
        $steps = [];
        foreach ($rows as $r) {
            $p = json_decode((string) $r->payload, true) ?: [];
            $ms = (int) $r->duration_ms;
            $end = strtotime((string) $r->created_at);
            $steps[] = [
                'step' => (int) $r->related_id, 'agent_id' => $r->related_type, 'agent_name' => $r->message,
                'status' => $r->outcome === 'success' ? 'completed' : 'failed',
                'started_at' => $end ? date('Y-m-d H:i:s', $end - (int) round($ms / 1000)) : null, 'finished_at' => $r->created_at, 'duration_ms' => $ms,
                'tool' => $p['tool'] ?? null, 'input' => $p['input'] ?? [], 'records' => $p['records'] ?? null, 'metrics' => $p['metrics'] ?? [],
                'findings' => $p['findings'] ?? [], 'sources' => $p['sources'] ?? [], 'actions' => $p['actions'] ?? [], 'tables' => $p['tables'] ?? [],
                'gate' => $p['gate'] ?? null, 'received' => $p['received'] ?? null, 'agent_run_id' => $p['agent_run_id'] ?? null,
            ];
        }

        $finalRow = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', "module.{$m}.pipeline_final")->where('payload', 'like', $like)->orderByDesc('id')->first();
        $final = $finalRow ? ((json_decode((string) $finalRow->payload, true) ?: [])['final'] ?? null) : null;
        $first = $rows->first();
        $last = $rows->last();
        $lastFailed = $last->outcome !== 'success';

        return [
            'pipeline_run_id' => $runId,
            'started_at' => $steps[0]['started_at'],
            'last_activity_at' => $finalRow->created_at ?? $last->created_at,
            'started_by' => ['id' => $first->actor_id ? (int) $first->actor_id : null, 'name' => $users[$first->actor_id] ?? null],
            'academic_year' => (json_decode((string) $first->payload, true) ?: [])['academic_year'] ?? null,
            'steps' => $steps,
            'final' => $final,
            'complete' => $finalRow !== null,
            'failed' => $lastFailed,
            'step_count' => $pipeline->stepCount(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function stepsOf(string $m, int $inst, string $pipelineRunId): array
    {
        if ($pipelineRunId === '') {
            return [];
        }

        return DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', "module.{$m}.pipeline_step")
            ->where('payload', 'like', '%"pipeline_run_id":"' . addcslashes($pipelineRunId, '%_\\') . '"%')
            ->orderBy('id')->get()->map(function ($r) {
                $p = json_decode((string) $r->payload, true) ?: [];

                return [
                    'step' => (int) $r->related_id, 'agent_id' => $r->related_type, 'agent_name' => $r->message,
                    'status' => $r->outcome === 'success' ? 'completed' : 'failed', 'started_at' => $r->created_at,
                    'duration_ms' => $r->duration_ms, 'records' => $p['records'] ?? null,
                    'gate_score' => $p['gate']['score'] ?? null, 'tool' => $p['tool'] ?? null,
                    'agent_run_id' => $p['agent_run_id'] ?? null, 'tables_read' => $p['sources'] ?? [],
                    'checks' => $p['gate']['checks'] ?? [],
                ];
            })->all();
    }

    /** Replace each draft's stored approval snapshot with the approval's CURRENT state. */
    private function liveApprovals(int $inst, array $drafts): array
    {
        $runIds = array_values(array_filter(array_column($drafts, 'workflow_run_id')));
        if ($runIds === [] || ! Schema::hasTable('workflow_approvals')) {
            return $drafts;
        }

        $runs = DB::table('workflow_runs')->where('sub_institute_id', $inst)->whereIn('id', $runIds)->get()->keyBy('id');
        $approvals = DB::table('workflow_approvals')->where('sub_institute_id', $inst)->whereIn('run_id', $runIds)->orderBy('id')->get()->groupBy('run_id');
        $recs = DB::table('ai_recommendations')->where('sub_institute_id', $inst)->whereIn('id', $runs->pluck('recommendation_id')->filter()->all() ?: [0])->pluck('status', 'id');
        $deciders = $this->userNames($inst, $approvals->flatten()->pluck('decided_by')->filter()->all());

        foreach ($drafts as $i => $d) {
            $run = $runs[$d['workflow_run_id'] ?? 0] ?? null;
            if (! $run) {
                continue;
            }
            $a = ($approvals[$run->id] ?? collect())->last();
            $drafts[$i]['workflow_status'] = $run->status;
            $drafts[$i]['recommendation_status'] = $recs[$run->recommendation_id] ?? null;
            $drafts[$i]['approval_id'] = $a->id ?? null;
            $drafts[$i]['approval_status'] = $a->status ?? null;
            $drafts[$i]['approval_expires_at'] = $a->expires_at ?? null;
            $drafts[$i]['approval_decided_by'] = $a && $a->decided_by ? ['id' => (int) $a->decided_by, 'name' => $deciders[$a->decided_by] ?? null] : null;
            $drafts[$i]['approval_decided_at'] = $a->decided_at ?? null;
            $drafts[$i]['approval_comment'] = $a->comment ?? null;
        }

        return $drafts;
    }

    /** @return array<int, string> */
    private function userNames(int $inst, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        return DB::table('tbluser')->where('sub_institute_id', $inst)->whereIn('id', $ids)
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => trim($u->first_name . ' ' . $u->last_name)])->all();
    }
}
