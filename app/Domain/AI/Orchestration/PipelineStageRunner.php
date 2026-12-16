<?php

namespace App\Domain\AI\Orchestration;

use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs a module's agent pipeline ONE STAGE AT A TIME on behalf of the central orchestrator, through the pipeline's own
 * `runStep()` (the very code its screen and its automation use; no business logic lives here).
 *
 * What this adds on top of a single opaque `runPipeline()` call:
 *  - a durable ledger of every stage (PipelineStageLedger), written before and after each stage, so a crash, a cache
 *    flush or a restart resumes at the right stage instead of starting over;
 *  - the pipeline's own run state is snapshotted after every stage and restored if the cache lost it, so completed
 *    stages are never repeated;
 *  - a hand-off record between consecutive stages (from the pipeline's own validated hand-off, not invented);
 *  - a lock per run + agent so the same stage cannot run twice concurrently;
 *  - a diagnosed cause (FailureDiagnosis) for any failure, and a precise question when an input is missing;
 *  - an honest final status: a delivery batch still waiting for an administrator is `awaiting_approval`, never
 *    `completed`.
 *
 * Only pipelines that expose runStep() and whose run-state cache key is known are staged; everything else keeps its
 * existing single-call behaviour.
 */
final class PipelineStageRunner
{
    /** Stacks run stage by stage. Extend one module at a time, after it has been verified. */
    public const STAGED = [
        'pipeline:fees-stack' => [
            'steps' => 5,
            // The module's own per-institute cycle lease: an orchestrated run never overlaps its automation's cycle.
            'lease' => 'fees_seq_lease:{inst}',
            'names' => [
                1 => 'Fee Position & Arrears Reader',
                2 => 'Collection Evidence & Reminder History Analyst',
                3 => 'Fee Reminder Drafter',
                4 => 'Reminder Delivery Agent',
                5 => 'Automation Summary Agent',
            ],
            // What a stage that waits for a person means in this module (display wording only; the gate is the module's own).
            'approvals' => [
                4 => [
                    'what' => 'Real parent reminders',
                    'after' => 'The Reminder Delivery Agent sends exactly this batch once and records what each provider accepted or rejected. Nothing is sent before then, and the same batch is never sent twice.',
                    'approve_via' => 'fees_delivery',
                ],
            ],
        ],
    ];

    /**
     * The stage definitions of a ModuleAgentPipeline, read from the pipeline's own agents() (names and approval wording are
     * display text only). Null when the pipeline's run state cannot be located, so it keeps its single-call behaviour.
     *
     * @return array{steps: int, defs: array<int, array<string, mixed>>}|null
     */
    public static function definitionsFor(ModuleAgentPipeline $pipeline): ?array
    {
        $agents = $pipeline->agents();
        $steps = count($agents);
        if ($steps < 1 || self::stateKey($pipeline, 1, 'x') === null) {
            return null;
        }
        $defs = [];
        foreach ($agents as $n => $agent) {
            $defs[(int) $n] = array_filter([
                'name' => (string) ($agent['name'] ?? ('Agent ' . $n)),
                'agent_id' => $agent['agent_id'] ?? null,
            ], static fn ($v) => $v !== null);
        }

        return ['steps' => $steps, 'defs' => $defs];
    }

    /** Options an administrator's answer may supply, and the question that asks for each. */
    public const ANSWERABLE = [
        'academic_year' => 'Which academic year should this run use? (Fees belong to one academic year, for example 2025.)',
    ];

    private const SNAPSHOT_MAX_BYTES = 600000;
    private const LOCK_SECONDS = 900;

    /** @param \Closure(object,int,string): ?string|null $stateKey where a pipeline keeps its own run state (tests inject one) */
    public function __construct(private readonly PipelineStageLedger $ledger = new PipelineStageLedger(), private readonly ?\Closure $stateKey = null)
    {
    }

    private function key(object $svc, int $inst, string $runId): ?string
    {
        return $this->stateKey !== null ? ($this->stateKey)($svc, $inst, $runId) : self::stateKey($svc, $inst, $runId);
    }

    public static function isStaged(string $stackKey): bool
    {
        return array_key_exists($stackKey, self::STAGED);
    }

    /** The pipeline's run-state cache key, or null when this pipeline's state cannot be located (then it is not staged). */
    public static function stateKey(object $svc, int $inst, string $runId): ?string
    {
        if ($svc instanceof ModuleAgentPipeline) {
            return $svc->module() . '_pipeline:' . $inst . ':' . $runId;
        }
        if ($svc instanceof SweepStageAdapter || $svc instanceof \App\Domain\AI\ModuleAutomation\BlueprintStageEngine) {
            return $svc->stateKey($inst, $runId);
        }
        if ($svc instanceof \App\Services\Fees\FeesAgentPipelineService) {
            return 'fees_pipeline_run:' . $inst . ':' . preg_replace('/[^a-f0-9-]/', '', $runId);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $options  the module's own options (academic_year, standard_id, limit, persist ...)
     * @param  array<int, array<string, mixed>>  $stageDefs  [n => ['name' =>, 'agent_id' =>]] (display names only)
     * @return array{status: string, summary: string, result: array<string, mixed>, agent_run_id: null, counters: array<string, int>, error: string|null, non_retryable?: bool}
     */
    public function run(string $agentKey, string $title, object $svc, McpRequestContext $scope, array $options, string $runReference, int $stepCount, array $stageDefs = [], ?string $leaseKey = null): array
    {
        $inst = $scope->selectedInstituteId;
        $lockKey = 'orch_stage_lock:' . $inst . ':' . md5($runReference . '|' . $agentKey);
        if (! Cache::add($lockKey, 1, self::LOCK_SECONDS)) {
            return $this->outcome('failed', $title . ' is already being executed for this run; it was not started a second time.', [], 'Duplicate execution prevented.', ['non_retryable' => true]);
        }

        // A ModuleAgentPipeline shares ONE atomic, owner-checked lock with its own automation cycle (same module + institute only).
        $moduleLock = null;
        if ($svc instanceof ModuleAgentPipeline || $svc instanceof SweepStageAdapter || $svc instanceof \App\Domain\AI\ModuleAutomation\BlueprintStageEngine) {
            $module = $svc instanceof SweepStageAdapter ? $svc->module . '_sweep' : ($svc instanceof \App\Domain\AI\ModuleAutomation\BlueprintStageEngine ? $svc->module : $svc->module());
            $moduleLock = Cache::lock(ModuleAgentPipeline::execLockName($module, $inst), self::LOCK_SECONDS, 'orch|' . $runReference . '|' . $agentKey);
            if (! $moduleLock->get()) {
                Cache::forget($lockKey);

                return $this->outcome('failed', $title . ' has a cycle running for this institute (its own automation, or another run). This run did not start a second one.', [], 'A cycle for this institute is already running.', ['non_retryable' => false]);
            }
        }

        $lease = $leaseKey !== null ? str_replace('{inst}', (string) $inst, $leaseKey) : null;
        if ($lease !== null && ! Cache::add($lease, 1, self::LOCK_SECONDS)) {
            $moduleLock?->release();
            Cache::forget($lockKey);

            return $this->outcome('failed', $title . ' has a cycle running for this institute (its own automation, or another run). This run did not start a second one.', [], 'A cycle for this institute is already running.', ['non_retryable' => false]);
        }

        try {
            return $this->drive($agentKey, $title, $svc, $scope, $options, $runReference, $stepCount, $stageDefs);
        } finally {
            Cache::forget($lockKey);
            $moduleLock?->release();
            if ($lease !== null) {
                Cache::forget($lease);
            }
        }
    }

    private function drive(string $agentKey, string $title, object $svc, McpRequestContext $scope, array $options, string $runReference, int $stepCount, array $stageDefs): array
    {
        $inst = $scope->selectedInstituteId;
        $ledger = $this->ledger->load($inst, $runReference, $agentKey) ?? [];
        $ledger += ['stages' => [], 'pipeline_run_id' => null, 'next_step' => 1, 'input_answers' => [], 'resumes' => 0];
        unset($ledger['input_request']);
        // Real agent names for stages that have not run yet, so a waiting stage is shown by name, not as "Agent 3".
        foreach ($stageDefs as $num => $def) {
            if (! empty($def['name'])) {
                $ledger['names'][(int) $num] = (string) $def['name'];
            }
        }

        foreach ((array) $ledger['input_answers'] as $field => $value) {
            if (array_key_exists($field, self::ANSWERABLE) && $value !== null && $value !== '') {
                $options[$field] = $value;
                if ($field === 'academic_year') {
                    $options['explicit_academic_year'] = true;
                }
            }
        }
        $options['persist'] = $options['persist'] ?? false;
        unset($options['step']);

        // Where to start: the first stage that is not finished. A stage that stopped at a person (approval) is re-checked.
        $start = 1;
        foreach (range(1, $stepCount) as $n) {
            $s = $ledger['stages'][$n] ?? null;
            if ($s && $s['status'] === 'completed') {
                $start = $n + 1;
            } else {
                break;
            }
        }
        $awaiting = null;
        foreach ((array) $ledger['stages'] as $n => $s) {
            if (($s['status'] ?? '') === 'awaiting_approval') {
                $awaiting = (int) $n;
                break;
            }
        }
        if ($awaiting !== null) {
            $start = min($start, $awaiting);
        }
        $start = max(1, min($start, $stepCount));

        $notes = [];
        $runId = $ledger['pipeline_run_id'];
        if ($start > 1) {
            $key = $runId ? $this->key($svc, $inst, (string) $runId) : null;
            $state = $key ? Cache::get($key) : null;
            if (! is_array($state)) {
                $snap = $ledger['snapshot'] ?? null;
                $restored = is_string($snap) ? json_decode($snap, true) : null;
                if ($key && is_array($restored)) {
                    $restored['user'] = $scope->userId; // the resuming worker acts for the run's owner
                    Cache::put($key, $restored, 3600);
                    $state = $restored;
                    $notes[] = 'The pipeline\'s saved state had expired; it was restored from the last checkpoint.';
                } else {
                    // No state to continue from: the only honest option is to run from the first stage again.
                    $notes[] = 'No checkpoint state was available, so the run started again from stage 1.';
                    $ledger['stages'] = [];
                    $ledger['pipeline_run_id'] = $runId = null;
                    $start = 1;
                }
            }
            if ($start > 1 && is_array($state) && ($state['next_step'] ?? null) !== $start) {
                $state['next_step'] = $start;   // re-open the stage that was waiting for a person
                $state['user'] = $scope->userId;
                Cache::put($key, $state, 3600);
            }
        }
        if ($start === 1) {
            $ledger['stages'] = [];
            $ledger['pipeline_run_id'] = $runId = null;
            unset($ledger['snapshot']);
        } else {
            $ledger['resumes'] = (int) $ledger['resumes'] + 1;
        }
        $ledger['notes'] = $notes;

        $last = [];
        $approval = null;
        for ($n = $start; $n <= $stepCount; $n++) {
            $def = $stageDefs[$n] ?? [];
            $stage = ($ledger['stages'][$n] ?? []) + ['step' => $n, 'agent_name' => $def['name'] ?? ('Agent ' . $n)];
            $stage['status'] = 'running';
            $stage['started_at'] = now()->toIso8601String();
            $stage['error'] = null;
            $ledger['stages'][$n] = $stage;
            $ledger['next_step'] = $n;
            $this->ledger->save($inst, $runReference, $agentKey, $ledger);

            $t = microtime(true);
            try {
                $r = $svc->runStep($inst, $scope, $n, $options + ($runId ? ['run_id' => $runId] : []));
            } catch (Throwable $e) {
                $r = ['success' => false, 'error' => $e->getMessage()];
            }
            $ms = (int) round((microtime(true) - $t) * 1000);
            $stage['duration_ms'] = $ms;
            $stage['finished_at'] = now()->toIso8601String();

            if (! empty($r['run_id'])) {
                $runId = (string) $r['run_id'];
                $ledger['pipeline_run_id'] = $runId;
            }

            if (! ($r['success'] ?? false)) {
                $message = (string) ($r['error'] ?? $r['message'] ?? 'The stage failed.');
                // A gate failure carries the exact checks that failed; say which, instead of only that "a gate failed".
                foreach ((array) ($r['details'] ?? []) as $k => $v) {
                    if (is_string($k) && str_starts_with($k, 'gate') && is_array($v)) {
                        foreach ((array) ($v['checks'] ?? []) as $c) {
                            if (is_array($c) && ($c['status'] ?? '') === 'failed' && ! empty($c['message'])) {
                                $message .= ' ' . $c['message'];
                            }
                        }
                    }
                }
                $diag = FailureDiagnosis::classify($message);
                $askable = in_array($diag['cause'], ['missing_input', 'no_data'], true) && stripos($message, 'academic year') !== false;
                $stage['status'] = $askable ? 'awaiting_input' : 'failed';
                $stage['error'] = $message;
                $stage['diagnosis'] = $diag;
                $ledger['stages'][$n] = $stage;
                $ledger['next_step'] = $n;
                $input = null;
                if ($askable) {
                    $input = ['field' => 'academic_year', 'question' => self::ANSWERABLE['academic_year'], 'stage' => $n, 'agent' => $stage['agent_name'], 'why' => $message];
                    $ledger['input_request'] = $input;
                }
                $this->ledger->save($inst, $runReference, $agentKey, $ledger);
                if ($input !== null) {
                    return $this->outcome('awaiting_input', sprintf('%s is waiting for an answer: %s', $title, $input['question']), $this->meta($ledger, $stepCount, $diag, $input, null, $title), $message, ['summary_override' => true]);
                }

                return $this->outcome('failed', sprintf('%s stopped at stage %d (%s): %s', $title, $n, $stage['agent_name'], $message), $this->meta($ledger, $stepCount, $diag, null, null, $title), $message,
                    ['non_retryable' => ! $diag['recoverable'] || in_array($diag['cause'], ['handoff_failed', 'gate_failed'], true)]);
            }

            // Stage succeeded: durable checkpoint = ledger + snapshot of the pipeline's own run state.
            $stage['status'] = 'completed';
            $sr = (array) ($r['step_result'] ?? []);
            $stage['agent_id'] = $sr['agent_id'] ?? ($def['agent_id'] ?? null);
            $stage['agent_name'] = (string) ($sr['agent_name'] ?? $stage['agent_name']);
            $stage['gate'] = $sr['gate'] ?? null;
            $stage['gate_score'] = $sr['gate_score'] ?? null;
            $stage['summary'] = (string) ($r['next']['message'] ?? $sr['summary'] ?? ($sr['output']['message'] ?? ''));
            $next = $r['next'] ?? null;
            $stage['handoff'] = is_array($next) ? [
                'to_stage' => $next['agent'] ?? ($n + 1),
                'to_agent' => $next['name'] ?? ($stageDefs[$n + 1]['name'] ?? null),
                'message' => $next['message'] ?? null,
                'validated' => $r['handoff']['valid'] ?? ($r['handoff']['status'] ?? null),
            ] : null;
            $ledger['stages'][$n] = $stage;

            $waits = ($sr['output']['awaiting_approval'] ?? false) === true;
            if ($waits) {
                $stage['status'] = 'awaiting_approval';
                $out = (array) ($sr['output'] ?? []);
                $text = (array) ($def['approval'] ?? []);
                $approval = [
                    'stage' => $n,
                    'agent' => $stage['agent_name'],
                    'needs_approval_for' => ($text['what'] ?? 'A step that needs an administrator') . ' via ' . implode(', ', array_map('strval', (array) ($out['enabled_channels'] ?? []))) . ' for ' . (int) ($out['records_received'] ?? 0) . ' recipient(s)',
                    'why' => (string) ($out['message'] ?? 'This step acts outside the system and must be approved by an administrator.'),
                    'after_approval' => (string) ($text['after'] ?? 'The step runs once for exactly what was previewed.'),
                    'approve_via' => $text['approve_via'] ?? null,
                    'pipeline_run_id' => $runId,
                    'payload_fingerprint' => $out['payload_fingerprint'] ?? null,
                    // What exactly will be approved, when the stage can show it (generated automations show their draft).
                    'preview' => isset($out['draft']) && is_array($out['draft']) ? array_intersect_key($out['draft'], ['title' => 1, 'summary' => 1]) : null,
                ];
                $ledger['stages'][$n] = $stage;
                $ledger['approval'] = $approval;
            } elseif (($ledger['approval']['stage'] ?? null) === $n) {
                unset($ledger['approval']);
            }

            $ledger['next_step'] = $n + 1;
            $key = $runId ? $this->key($svc, $inst, $runId) : null;
            $snap = $key ? Cache::get($key) : null;
            if (is_array($snap)) {
                $json = json_encode($snap);
                if ($json !== false && strlen($json) <= self::SNAPSHOT_MAX_BYTES) {
                    $ledger['snapshot'] = $json;
                } else {
                    unset($ledger['snapshot']);
                    $ledger['snapshot_skipped'] = 'run state too large to checkpoint';
                }
            }
            $this->ledger->save($inst, $runReference, $agentKey, $ledger);

            $last = $r;
            if (! empty($r['report_complete'])) {
                break;
            }
        }

        $ledger['finished_at'] = now()->toIso8601String();
        $ledger['approval'] = $approval ?? ($ledger['approval'] ?? null);
        if ($approval === null) {
            unset($ledger['approval']);
        }
        $this->ledger->save($inst, $runReference, $agentKey, $ledger);

        $headline = (string) ($last['summary']['headline'] ?? $last['final']['headline'] ?? $last['message'] ?? sprintf('%s finished.', $title));
        $meta = $this->meta($ledger, $stepCount, null, null, $approval, $title);

        if ($approval !== null) {
            return $this->outcome('awaiting_approval', sprintf('%s is ready but waiting for approval: %s', $title, $approval['needs_approval_for']), $meta + ['final' => $last], $approval['why'], ['result' => $last]);
        }

        return $this->outcome('completed', $headline, $meta + ['final' => $last], null, ['result' => $last]);
    }

    /** @return array<string, mixed> the block the dashboard reads from the task's result */
    private function meta(array $ledger, int $stepCount, ?array $diag, ?array $input, ?array $approval, string $title): array
    {
        $stages = [];
        foreach (range(1, $stepCount) as $n) {
            $s = $ledger['stages'][$n] ?? null;
            $stages[] = $s ? array_intersect_key($s, array_flip(['step', 'agent_name', 'agent_id', 'status', 'started_at', 'finished_at', 'duration_ms', 'summary', 'gate', 'gate_score', 'handoff', 'error', 'diagnosis']))
                : ['step' => $n, 'agent_name' => (string) (($ledger['names'][$n] ?? null) ?: 'Agent ' . $n), 'status' => 'waiting'];
        }

        return ['_orchestration' => array_filter([
            'pipeline' => $title,
            'pipeline_run_id' => $ledger['pipeline_run_id'] ?? null,
            'stages' => $stages,
            'stage_count' => $stepCount,
            'completed_stages' => count(array_filter($stages, static fn ($s) => $s['status'] === 'completed')),
            'next_step' => $ledger['next_step'] ?? null,
            'resumes' => (int) ($ledger['resumes'] ?? 0),
            'notes' => $ledger['notes'] ?? [],
            'diagnosis' => $diag,
            'input_request' => $input,
            'approval' => $approval,
        ], static fn ($v) => $v !== null && $v !== [])];
    }

    /** @param array<string, mixed> $extra */
    private function outcome(string $status, string $summary, array $meta, ?string $error, array $extra = []): array
    {
        $result = $extra['result'] ?? [];
        unset($extra['result'], $extra['summary_override']);
        $payload = is_array($result) ? $result : [];

        return [
            'status' => $status,
            'summary' => $summary,
            'result' => $meta + $payload,
            'agent_run_id' => null,
            'counters' => ['stages_completed' => (int) ($meta['_orchestration']['completed_stages'] ?? 0), 'steps_executed' => (int) ($meta['_orchestration']['completed_stages'] ?? 0)],
            'error' => $error,
        ] + $extra;
    }
}
