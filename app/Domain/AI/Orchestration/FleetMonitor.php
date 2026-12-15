<?php

namespace App\Domain\AI\Orchestration;

use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use Carbon\Carbon;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only, live view of every existing agent, read straight from the store each one already writes to.
 *
 * Nothing is copied, so nothing can drift: the module pipelines are read from their own automation state, the
 * governed agents from ai_agent_runs. The monitor never starts, stops or runs an agent.
 */
final class FleetMonitor
{
    /** A cycle overdue by more than this many intervals is reported as stalled. */
    private const STALL_INTERVALS = 3;

    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly Container $container,
        private readonly StatePipelineCatalog $states,
    ) {
    }

    /** @return array<string, mixed> */
    public function snapshot(int $inst): array
    {
        $agents = [];
        foreach ($this->registry->all($inst) as $d) {
            if ($d->key === CentralAgentRegistry::MASTER_AGENT_KEY) {
                continue;
            }
            $agents[] = match ($d->source) {
                'module_pipeline' => $this->pipeline($d, $inst),
                'state_pipeline' => $this->statePipeline($d, $inst),
                'ai_agents' => $this->manifest($d, $inst),
                default => $this->passive($d),
            };
        }

        $beat = Cache::get(BackgroundTick::HEARTBEAT_KEY);
        $history = [];
        try {
            $history = (array) $this->container->make(AutonomousMode::class)->state($inst)['history'];
        } catch (Throwable) {
        }
        foreach ($agents as $i => $a) {
            $agents[$i]['recovery'] = self::recoveryView($a, $beat !== null, $history, self::manualRecord($inst, (string) ($a['agent_key'] ?? '')), time());
            $agents[$i]['metrics'] = $this->agentMetrics($agents[$i]);
        }

        $counts = [];
        foreach ($agents as $a) {
            $counts[$a['health']] = ($counts[$a['health']] ?? 0) + 1;
        }

        return [
            'sub_institute_id' => $inst,
            'generated_at' => now()->toIso8601String(),
            'worker' => [
                'alive' => $beat !== null,
                'pid' => $beat !== null ? (int) $beat : null,
                'automations_active' => $this->activeAutomations($inst),
            ],
            'counts' => $counts,
            'modules' => $this->moduleSummaries($agents),
            'agents' => $agents,
        ];
    }

    /** Invalidate the short-lived fleet cache so AI Overview reflects module changes immediately. */
    public static function flushSnapshot(int $inst): void
    {
        try {
            Cache::forget('orch_fleet_snapshot:' . $inst);
        } catch (Throwable) {
        }
    }

    /**
     * The same snapshot, reused for a few seconds. The console, the module view and the agent drawer all poll, and a
     * snapshot reads every agent's own store; sharing one read keeps a slow backend from queueing behind its own
     * dashboard. Read-only views only: the supervisor and anything that must see a change uses snapshot().
     *
     * @return array<string, mixed>
     */
    public function snapshotCached(int $inst, int $ttlSeconds = 5): array
    {
        return Cache::remember('orch_fleet_snapshot:' . $inst, $ttlSeconds, fn () => $this->snapshot($inst));
    }

    /** @var array<int, AgentDescriptor>|null */
    private ?array $pipelineDescriptors = null;

    /** @return array<int, AgentDescriptor> */
    private function watchedDescriptors(): array
    {
        return $this->pipelineDescriptors ??= array_values(array_filter(
            $this->registry->all(null),
            static fn (AgentDescriptor $d) => in_array($d->source, ['module_pipeline', 'state_pipeline'], true)
        ));
    }

    private function modulePipeline(string $agentKey): ?ModuleAgentPipeline
    {
        foreach ($this->watchedDescriptors() as $d) {
            if ($d->key === $agentKey && $d->source === 'module_pipeline' && $d->available) {
                try {
                    return $this->container->make($d->runnerClass);
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /** @return array{active: bool, has_credentials: bool, indexed: bool}|null null when the pipeline cannot be inspected */
    public function diagnosePipeline(string $agentKey, int $inst): ?array
    {
        return $this->modulePipeline($agentKey)?->autoDiagnosis($inst);
    }

    public function repairPipelineIndex(string $agentKey, int $inst): bool
    {
        return $this->modulePipeline($agentKey)?->repairAutoIndex($inst) ?? false;
    }

    /**
     * Save an Admin's answer to the input an existing module automation is stuck on.
     *
     * @return array<string, mixed>
     */
    public function answerAutomationInput(string $agentKey, int $inst, string $field, string $value): array
    {
        $p = $this->modulePipeline($agentKey);
        if ($p === null) {
            return ['saved' => false, 'reason' => 'This automation does not take an answer here.'];
        }

        return $p->answerAutoInput($inst, $field, $value);
    }

    /**
     * The one safe recovery step for an automation, chosen from facts only. Same order as the supervisor: a cut-off cycle that can be
     * continued is continued from its last finished stage; otherwise a module pipeline whose worker is not running gets the worker.
     * Anything else has no automatic route and is left to a person.
     *
     * @param array<string, mixed> $execution an automation's runtimeProgress()
     * @return 'resume'|'start_worker'|'none'
     */
    public static function recoveryAction(array $execution, bool $workerAlive, string $source): string
    {
        if (! empty($execution['interrupted']) && empty($execution['opaque']) && ! empty($execution['can_resume'])) {
            return 'resume';
        }

        if (! empty($execution['stale_lease']) && empty($execution['opaque'])) {
            return 'clear_lease';
        }

        return $source === 'module_pipeline' && ! $workerAlive ? 'start_worker' : 'none';
    }

    private static function manualKey(int $inst, string $agentKey): string
    {
        return 'orch_recovery:' . $inst . ':' . $agentKey;
    }

    /** @return array<string, mixed>|null the last admin-pressed recovery for this automation (24 h), if any */
    public static function manualRecord(int $inst, string $agentKey): ?array
    {
        try {
            $r = Cache::get(self::manualKey($inst, $agentKey));
        } catch (Throwable) {
            return null;
        }

        return is_array($r) ? $r : null;
    }

    /**
     * Decide from evidence only whether a recovery the admin pressed worked. A request being accepted is never evidence.
     * Returns state verifying|verified|failed, a reason, and the checks that were made.
     *
     * @param array<string, mixed> $record  action, at, done, run_id, baseline_completed, baseline_stage_at, stages_run, ok
     * @param array<string, mixed> $execution  the automation's current runtimeProgress
     * @return array{state: string, reason: string, checks: array<int, array{name: string, ok: bool|null}>}
     */
    public static function verifyRecovery(array $record, array $execution, bool $workerAlive, int $now): array
    {
        $action = (string) ($record['action'] ?? '');
        $at = (int) ($record['at'] ?? 0);
        $age = max(0, $now - $at);
        $checks = [];
        $fail = static function (string $why) use (&$checks) { return ["state" => "failed", "reason" => $why, "checks" => $checks]; };

        if (empty($record['done'])) {
            return $fail((string) ($record['reason'] ?? 'The action was not carried out.'));
        }
        $lastStageAt = isset($execution['last_stage_at']) ? (int) (is_numeric($execution['last_stage_at']) ? $execution['last_stage_at'] : strtotime((string) $execution['last_stage_at'])) : 0;
        $runId = $execution['run_id'] ?? null;
        $sameRun = empty($record['run_id']) || $runId === null || (string) $record['run_id'] === (string) $runId;
        $progressed = $lastStageAt > $at || (int) ($execution['completed'] ?? 0) > (int) ($record['baseline_completed'] ?? 0);

        if ($action === 'start_worker') {
            $checks[] = ['name' => 'Worker heartbeat is alive', 'ok' => $workerAlive];
            if (! $workerAlive) {
                return $age > self::VERIFY_WINDOW ? $fail('The worker did not report a heartbeat within ' . self::VERIFY_WINDOW . ' seconds.') : ['state' => 'verifying', 'reason' => 'Waiting for the worker heartbeat.', 'checks' => $checks];
            }
            $checks[] = ['name' => 'A stage or cycle was recorded after the start', 'ok' => $progressed ?: null];
            if ($progressed || ! empty($execution['active_cycle'])) {
                return ['state' => 'verified', 'reason' => 'The worker is alive and the automation recorded progress after the start.', 'checks' => $checks];
            }

            // The worker is up, but a module only moves when its own schedule is due, so give it a longer window before calling it failed.
            return $age > self::VERIFY_WINDOW * 5
                ? $fail('The worker is alive but this automation has recorded no progress since it was started.')
                : ['state' => 'verifying', 'reason' => 'The worker is alive; waiting for this automation\'s next scheduled stage.', 'checks' => $checks];
        }

        if ($action === 'resume') {
            $checks[] = ['name' => 'The same run was continued', 'ok' => $sameRun];
            $checks[] = ['name' => 'Stages ran after the resume', 'ok' => ! empty($record['stages_run'])];
            if (! $sameRun) {
                return $fail('A different run is now reported for this automation than the one that was resumed.');
            }
            if (empty($record['ok']) || empty($record['stages_run'])) {
                return $fail((string) ($record['reason'] ?? 'No stage ran after the resume.'));
            }
            if (! empty($execution['interrupted'])) {
                return $fail('The cycle is still reported as interrupted after the resume.');
            }

            return ['state' => 'verified', 'reason' => 'Stages ran on the same run after the resume and the cycle is no longer interrupted.', 'checks' => $checks];
        }

        if ($action === 'clear_lease') {
            $checks[] = ['name' => 'The lease is gone', 'ok' => empty($execution['stale_lease'])];

            return empty($execution['stale_lease']) ? ['state' => 'verified', 'reason' => 'The stale lease is gone; the next scheduled cycle can start.', 'checks' => $checks] : $fail('A stale lease is still reported.');
        }

        return $fail('Unknown recovery action.');
    }

    private const VERIFY_WINDOW = 120;

    /**
     * Run that one recovery step on request of an administrator (the supervisor's own mechanisms, nothing new). Starting the worker
     * is the existing BackgroundTick::ensureWorker(); resuming is the automation's own runStep() from its checkpoint.
     *
     * @return array<string, mixed>
     */
    public function recoverAutomation(string $agentKey, int $inst): array
    {
        $descriptor = null;
        foreach ($this->watchedDescriptors() as $d) {
            if ($d->key === $agentKey && $d->available) {
                $descriptor = $d;
                break;
            }
        }
        if ($descriptor === null) {
            return ['action' => 'none', 'done' => false, 'reason' => 'This is not an automation the orchestrator can recover.'];
        }
        $beat = Cache::get(BackgroundTick::HEARTBEAT_KEY);
        $alive = $beat !== null && BackgroundTick::pidAlive((int) $beat);
        $action = self::recoveryAction($this->execution($agentKey, $inst) ?? [], $alive, $descriptor->source);

        $before = $this->execution($agentKey, $inst) ?? [];
        $result = null;
        if ($action === 'resume') {
            $r = $this->resumePipelineCycle($agentKey, $inst);
            $result = ['action' => 'resume', 'done' => ! empty($r['resumed']) && ! empty($r['ok']), 'detail' => $r,
                'reason' => ! empty($r['ok']) ? 'Continued from the last finished stage.' : (string) ($r['error'] ?? $r['reason'] ?? 'The resume did not complete.')];
            $result['stages_run'] = (array) ($r['stages_run'] ?? []);
            $result['ok'] = ! empty($r['ok']);
        } elseif ($action === 'start_worker') {
            $started = BackgroundTick::ensureWorker();
            $result = ['action' => 'start_worker', 'done' => $started,
                'reason' => $started ? 'The pipeline worker was started. It counts as recovered only once its heartbeat and a stage are reported.' : 'The worker could not be started from here (it may already be starting). Start it on the server with: php artisan ai:pipeline-worker'];
        } elseif ($action === 'clear_lease') {
            $svc = $this->cycleReporter($agentKey);
            $c = $svc !== null && method_exists($svc, 'clearStaleLease') ? $svc->clearStaleLease($inst) : ['cleared' => false, 'reason' => 'This automation cannot release a lease.'];
            $result = ['action' => 'clear_lease', 'done' => ! empty($c['cleared']), 'reason' => (string) $c['reason']];
        }
        if ($result !== null) {
            $record = ['action' => $result['action'], 'at' => time(), 'done' => $result['done'], 'reason' => $result['reason'],
                'run_id' => $before['run_id'] ?? null, 'baseline_completed' => (int) ($before['completed'] ?? 0),
                'baseline_stage_at' => $before['last_stage_at'] ?? null, 'stages_run' => $result['stages_run'] ?? [], 'ok' => $result['ok'] ?? $result['done']];
            try {
                Cache::put(self::manualKey($inst, $agentKey), $record, 86400);
            } catch (Throwable) {
                // The recovery itself already happened; only its record is lost.
            }

            return $result;
        }

        return ['action' => 'none', 'done' => false, 'reason' => 'No safe automatic recovery exists for this automation. Open its module screen, or see the cause shown for it.'];
    }

    /** The automation (module pipeline or state stack) that reports its own cycle progress, or null. */
    private function cycleReporter(string $agentKey): ?object
    {
        foreach ($this->watchedDescriptors() as $d) {
            if ($d->key !== $agentKey || ! $d->available) {
                continue;
            }
            try {
                $svc = $this->container->make($d->runnerClass);

                return method_exists($svc, 'runtimeProgress') ? $svc : null;
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null null when this automation does not report its cycle (shown as "not reported") */
    private function execution(string $agentKey, int $inst): ?array
    {
        try {
            $progress = $this->cycleReporter($agentKey)?->runtimeProgress($inst);
            if ($this->isEmptyOpaqueProgress($progress)) {
                $fallbackKey = match ($agentKey) {
                    'pipeline:teach-learn' => 'pipeline:course-catalogue',
                    'pipeline:course-catalogue' => 'pipeline:teach-learn',
                    default => null,
                };
                if ($fallbackKey !== null) {
                    $fallback = $this->cycleReporter($fallbackKey)?->runtimeProgress($inst);
                    if (! $this->isEmptyOpaqueProgress($fallback)) {
                        return $fallback;
                    }
                }
            }

            return $progress;
        } catch (Throwable) {
            return null;
        }
    }

    private function isEmptyOpaqueProgress(?array $progress): bool
    {
        if (! is_array($progress)) {
            return true;
        }

        return empty($progress['active_cycle'])
            && ($progress['last_cycle'] ?? null) === null
            && (int) ($progress['total'] ?? 0) === 0;
    }

    /**
     * Normalized live execution metrics for one agent row (Running, Completed, Pending, Failed,
     * Progress %, Last execution, Next execution, Current workflow stage).
     *
     * @return array<string, mixed>
     */
    private function agentMetrics(array $a): array
    {
        $exec = is_array($a['execution'] ?? null) ? $a['execution'] : [];
        $auto = is_array($a['automation'] ?? null) ? $a['automation'] : [];
        $stages = (array) ($exec['stages'] ?? []);
        $lastCycle = is_array($exec['last_cycle'] ?? null) ? $exec['last_cycle'] : null;

        $total = (int) ($exec['total'] ?? count($stages));
        $running = 0;
        $completed = 0;
        $failed = 0;
        $pending = 0;
        $currentStage = $exec['next_agent'] ?? null;

        if ($stages !== []) {
            foreach ($stages as $st) {
                $status = (string) ($st['status'] ?? 'waiting');
                if ($status === 'running') {
                    $running++;
                    $currentStage = $st['name'] ?? $currentStage;
                } elseif ($status === 'completed') {
                    $completed++;
                } elseif (in_array($status, ['failed', 'error'], true)) {
                    $failed++;
                    $currentStage ??= $st['name'] ?? null;
                } else {
                    $pending++;
                }
            }
        } elseif ($lastCycle !== null && empty($exec['active_cycle'])) {
            $lcStages = (array) ($lastCycle['stages'] ?? []);
            $total = (int) ($lastCycle['total'] ?? count($lcStages));
            $completed = (int) ($lastCycle['completed'] ?? 0);
            if ($lcStages !== []) {
                foreach ($lcStages as $st) {
                    $sStatus = (string) ($st['status'] ?? '');
                    if (in_array($sStatus, ['failed', 'error'], true)) {
                        $failed++;
                        $currentStage ??= $st['name'] ?? null;
                    }
                }
            }
            if ($failed === 0 && ($lastCycle['status'] ?? '') === 'failed') {
                $failed = max(1, $total - $completed);
            }
            $pending = max(0, $total - $completed - $failed);
        } elseif ($total > 0) {
            $completed = (int) ($exec['completed'] ?? 0);
            if (! empty($exec['running'])) {
                $running = 1;
            }
            $failed = in_array($a['health'] ?? '', ['failing'], true) ? max(1, $total - $completed - $running) : 0;
            $pending = max(0, $total - $completed - $running - $failed);
        }

        if ($currentStage === null && ! empty($exec['current_stage']) && isset($stages[(int) $exec['current_stage'] - 1]['name'])) {
            $currentStage = (string) $stages[(int) $exec['current_stage'] - 1]['name'];
        }
        if ($currentStage === null && $stages !== []) {
            foreach ($stages as $st) {
                if (in_array((string) ($st['status'] ?? ''), ['waiting', 'pending', 'running'], true)) {
                    $currentStage = (string) ($st['name'] ?? '');
                    break;
                }
            }
        }
        if (($a['health'] ?? '') === 'failing' && $failed === 0) {
            $failed = 1;
        }
        if (($a['health'] ?? '') === 'running' && $running === 0) {
            $running = 1;
        }

        return [
            'running' => $running,
            'completed' => $completed,
            'pending' => $pending,
            'failed' => $failed,
            'total_stages' => $total,
            'progress_percent' => $total > 0 ? (int) min(100, round(($completed / $total) * 100)) : null,
            'last_execution' => $auto['last_cycle_at'] ?? ($lastCycle['finished_at'] ?? ($a['last_run_at'] ?? null)),
            'next_execution' => $auto['next_run_at'] ?? null,
            'current_stage' => $currentStage,
        ];
    }

    /**
     * Module-level rollups from the centralized fleet rows so AI Overview displays accurate per-module
     * Running, Completed, Pending, Failed, Progress %, Last/Next execution, and Current stage.
     *
     * @param  array<int, array<string, mixed>>  $agents
     * @return array<string, array<string, mixed>>
     */
    private function moduleSummaries(array $agents): array
    {
        $priority = ['failing' => 0, 'stalled' => 1, 'running' => 2, 'active' => 3, 'stopped' => 4, 'idle' => 5, 'unavailable' => 6];
        $grouped = [];
        $hasCourseCatalogue = in_array('pipeline:course-catalogue', array_column($agents, 'agent_key'), true);

        foreach ($agents as $a) {
            $mod = (string) ($a['module'] ?? 'other');
            $m = (array) ($a['metrics'] ?? []);
            if (! isset($grouped[$mod])) {
                $grouped[$mod] = [
                    'module' => $mod,
                    'health' => $a['health'] ?? 'idle',
                    'active' => false,
                    'auto_registered' => false,
                    'agent_count' => 0,
                    'running' => 0,
                    'completed' => 0,
                    'pending' => 0,
                    'failed' => 0,
                    'total_stages' => 0,
                    'progress_percent' => null,
                    'last_execution' => null,
                    'next_execution' => null,
                    'current_stage' => null,
                ];
            }

            $grouped[$mod]['agent_count']++;
            $skipMirrorMetrics = $hasCourseCatalogue && ($a['agent_key'] ?? '') === 'pipeline:teach-learn';
            if (! $skipMirrorMetrics) {
                $grouped[$mod]['running'] += (int) ($m['running'] ?? 0);
                $grouped[$mod]['completed'] += (int) ($m['completed'] ?? 0);
                $grouped[$mod]['pending'] += (int) ($m['pending'] ?? 0);
                $grouped[$mod]['failed'] += (int) ($m['failed'] ?? 0);
                $grouped[$mod]['total_stages'] += (int) ($m['total_stages'] ?? 0);
            }

            if (! empty($a['automation']['active'])) {
                $grouped[$mod]['active'] = true;
                $grouped[$mod]['auto_registered'] = true;
            } elseif (($a['automation'] ?? null) !== null) {
                $grouped[$mod]['auto_registered'] = true;
            }

            $h = (string) ($a['health'] ?? 'idle');
            if (($priority[$h] ?? 99) < ($priority[$grouped[$mod]['health']] ?? 99)) {
                $grouped[$mod]['health'] = $h;
            }

            if (! empty($m['last_execution']) && ($grouped[$mod]['last_execution'] === null || strcmp((string) $m['last_execution'], (string) $grouped[$mod]['last_execution']) > 0)) {
                $grouped[$mod]['last_execution'] = $m['last_execution'];
            }
            if (! empty($m['next_execution']) && ($grouped[$mod]['next_execution'] === null || strcmp((string) $m['next_execution'], (string) $grouped[$mod]['next_execution']) < 0)) {
                $grouped[$mod]['next_execution'] = $m['next_execution'];
            }
            if ($grouped[$mod]['current_stage'] === null && ! empty($m['current_stage'])) {
                $grouped[$mod]['current_stage'] = $m['current_stage'];
            }
        }

        foreach ($grouped as $mod => $g) {
            if ($g['total_stages'] > 0) {
                $grouped[$mod]['progress_percent'] = (int) min(100, round(($g['completed'] / $g['total_stages']) * 100));
            }
        }

        return $grouped;
    }

    /**
     * Continue a cut-off cycle of an existing automation at the stage it stopped at (its own runStep, nothing new).
     *
     * @return array<string, mixed>
     */
    public function resumePipelineCycle(string $agentKey, int $inst): array
    {
        $svc = $this->cycleReporter($agentKey);
        if ($svc === null || ! method_exists($svc, 'resumeInterruptedCycle')) {
            return ['resumed' => false, 'reason' => 'This automation does not report its cycle, so it cannot be continued from a checkpoint.'];
        }

        return $svc->resumeInterruptedCycle($inst);
    }

    /** Release a lease nothing is using (the automation itself refuses unless it is old and no stage was recorded). */
    public function clearStaleLease(string $agentKey, int $inst): bool
    {
        $svc = $this->cycleReporter($agentKey);

        return $svc !== null && method_exists($svc, 'clearStaleLease') && ! empty($svc->clearStaleLease($inst)['cleared']);
    }

    /**
     * Health of the continuously running pipelines only, for the supervisor's per-minute watch. Descriptors are
     * built once and reused for every institute, and the governed-agent run history is not read at all.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pipelineHealth(int $inst): array
    {
        $out = [];
        foreach ($this->watchedDescriptors() as $d) {
            $out[] = $d->source === 'module_pipeline' ? $this->pipeline($d, $inst) : $this->statePipeline($d, $inst);
        }

        return $out;
    }

    /** Active module automations for one institute (cache index, no agent is run). */
    public function activeAutomations(?int $inst = null): int
    {
        $n = 0;
        foreach ($this->autoIndex() as $entry) {
            [, $i] = array_pad(explode(':', (string) $entry, 2), 2, null);
            if ($inst === null || (int) $i === $inst) {
                $n++;
            }
        }

        return $n;
    }

    /** @return array<int, int> institutes that have at least one active automation */
    public function activeInstitutes(): array
    {
        $out = [];
        foreach ($this->autoIndex() as $entry) {
            [, $i] = array_pad(explode(':', (string) $entry, 2), 2, null);
            if ($i) {
                $out[(int) $i] = (int) $i;
            }
        }
        foreach ($this->states->activeInstitutes() as $i) {
            $out[$i] = $i;
        }

        return array_values($out);
    }

    private function autoIndex(): array
    {
        $i = Cache::get(ModuleAgentPipeline::AUTO_INDEX, []);

        return is_array($i) ? $i : [];
    }

    private function pipeline(AgentDescriptor $d, int $inst): array
    {
        $row = $this->base($d);
        if (! $d->available) {
            return $row + ['health' => 'unavailable', 'detail' => $d->unavailableReason];
        }

        try {
            /** @var ModuleAgentPipeline $p */
            $p = $this->container->make($d->runnerClass);
            $s = $p->autoState($inst);
        } catch (Throwable $e) {
            return $row + ['health' => 'unavailable', 'detail' => $e->getMessage()];
        }

        $health = $this->classify($s);
        $exec = $this->execution($d->key, $inst);
        if ($exec && (! empty($exec['stale_lease']) || (! empty($exec['interrupted']) && empty($exec['opaque']))) && in_array($health, ['running', 'active'], true)) {
            // A lease with no stage recorded, or a cut-off cycle, is not "running": an enabled flag or an old lease proves nothing.
            $health = 'stalled';
        }

        return $row + [
            'health' => $health,
            'execution' => $exec,
            'automation' => [
                'active' => $s['active'],
                'interval_seconds' => $s['interval_seconds'],
                'cycle_running' => $s['cycle_running'],
                'cycles' => $s['cycles'],
                'last_cycle_at' => $s['last_cycle_at'],
                'last_cycle_status' => $s['last_cycle_status'],
                'last_error' => $s['last_error'],
                'next_run_at' => $s['next_run_at'],
            ],
            'detail' => $s['last_error'],
        ];
    }

    private function statePipeline(AgentDescriptor $d, int $inst): array
    {
        $row = $this->base($d) + ['stack' => 'state_pipeline', 'run_mode' => StatePipelineCatalog::STACKS[$d->key]['invoke'] ?? null];
        if (! $d->available) {
            return $row + ['health' => 'unavailable', 'detail' => $d->unavailableReason];
        }

        $observed = $this->states->observe($d->key, $inst);
        $exec = $this->execution($d->key, $inst);
        if ($exec) {
            $observed['execution'] = $exec;
            if (! empty($exec['interrupted']) && empty($exec['opaque']) && in_array($observed['health'] ?? '', ['running', 'active'], true)) {
                $observed['health'] = 'stalled';
            }
            if (! empty($exec['running']) && ($observed['health'] ?? '') === 'active') {
                $observed['health'] = 'running';
            }
        }

        return $row + $observed;
    }

    /**
     * What recovery means for ONE agent right now, from facts only: its own report, whether the pipeline worker is alive, and what
     * the supervisor actually did (its audit history, newest first). Pure. Null when nothing needs recovering and nothing was done.
     *
     * Status: in_progress (the automation itself says a resume is running), succeeded (the last action finished and the agent is
     * healthy again), failed (the last action failed), awaiting_admin (a person must act or answer), eligible (a safe automatic
     * route exists), required (a problem with no automatic route). "Recovered" is never claimed from an action alone.
     *
     * @param array<string, mixed>             $row     a fleet row
     * @param array<int, array<string, mixed>> $history supervisor cycle summaries, newest first
     * @return array<string, mixed>|null
     */
    public static function recoveryView(array $row, bool $workerAlive, array $history, ?array $manual = null, ?int $now = null): ?array
    {
        $key = (string) ($row['agent_key'] ?? '');
        $x = (array) ($row['execution'] ?? []);
        $health = (string) ($row['health'] ?? '');
        $problem = in_array($health, ['stalled', 'failing'], true);

        $events = [];
        foreach ($history as $cycle) {
            foreach ((array) ($cycle['actions'] ?? []) as $a) {
                if (($a['agent_key'] ?? null) === $key) {
                    $events[] = ['at' => $cycle['at'] ?? null, 'action' => $a['action'] ?? null, 'status' => $a['status'] ?? null,
                        'from_stage' => $a['from_stage'] ?? null, 'stages_run' => $a['stages_run'] ?? [], 'finished' => ! empty($a['finished']), 'error' => $a['error'] ?? null];
                }
            }
            foreach ((array) ($cycle['escalations'] ?? []) as $e) {
                if (($e['agent_key'] ?? null) === $key) {
                    $events[] = ['at' => $cycle['at'] ?? null, 'action' => 'escalated', 'status' => 'needs_person', 'from_stage' => null, 'stages_run' => [], 'error' => $e['reason'] ?? null];
                }
            }
        }
        $now ??= time();
        $verification = null;
        if ($manual !== null && ! empty($manual['action'])) {
            $verification = self::verifyRecovery($manual, $x, $workerAlive, $now);
            array_unshift($events, ['at' => date('c', (int) ($manual['at'] ?? $now)), 'action' => 'manual_' . $manual['action'], 'by' => 'admin',
                'status' => ['verified' => 'done', 'verifying' => 'verifying', 'failed' => 'failed'][$verification['state']],
                'from_stage' => null, 'stages_run' => (array) ($manual['stages_run'] ?? []), 'error' => $verification['state'] === 'failed' ? $verification['reason'] : null]);
        }
        $events = array_slice($events, 0, 5);
        $inProgress = ! empty($x['recovery_in_progress']);
        if (! $problem && ! $inProgress && $events === []) {
            return null;
        }

        $err = (string) ($row['automation']['last_error'] ?? $x['last_outcome']['error'] ?? $row['detail'] ?? '');
        $cause = null;
        $label = null;
        $reason = null;
        $safe = false;
        $status = 'required';
        $action = null;

        if (! empty($x['pending_input'])) {
            [$cause, $label, $reason, $status] = ['missing_input', 'Missing input', (string) ($x['pending_input']['question'] ?? 'An Admin answer is needed.'), 'awaiting_admin'];
        } elseif (! empty($x['stale_lease'])) {
            [$cause, $label, $reason] = ['no_progress', 'No progress', 'A cycle holds the lease but has recorded no stage for ' . intdiv((int) ($x['idle_seconds'] ?? 0), 60) . ' min.'];
            $action = 'The lease expires on its own; the module\'s schedule then starts a fresh cycle.';
        } elseif (! empty($x['interrupted']) && empty($x['opaque'])) {
            [$cause, $label] = ['no_progress', 'Cycle cut off'];
            $reason = sprintf('Cut off before stage %d of %d (%s); %d stage(s) finished.', (int) ($x['current_stage'] ?? 0), (int) ($x['total'] ?? 0), (string) ($x['next_agent'] ?? 'next agent'), (int) ($x['completed'] ?? 0));
            $safe = ! empty($x['can_resume']);
            $status = $safe ? 'eligible' : 'awaiting_admin';
            $action = $safe ? 'Continue from the last finished stage; finished stages are not repeated.' : 'No stored starter: Stop, then Start the automation in its module.';
        } elseif (! empty($x['interrupted'])) {
            [$cause, $label, $reason] = ['no_progress', 'Possibly abandoned', 'A whole-cycle run began and has not ended for a long time. This automation keeps no stage checkpoint.'];
            $action = 'Cannot be continued mid-cycle; the module\'s own schedule starts the next cycle.';
        } elseif ($health === 'stalled' && ($row['source'] ?? '') === 'module_pipeline' && ! $workerAlive) {
            [$cause, $label, $reason, $safe, $status] = ['worker_stopped', 'Pipeline worker not running', 'The pipeline worker is not running, so this automation is not being ticked. Nothing is wrong with the automation itself.', true, 'eligible'];
            $action = 'Start the pipeline worker; the automation then continues on its own schedule.';
        } elseif ($problem && $err !== '') {
            $d = FailureDiagnosis::classify($err);
            [$cause, $label, $reason] = [$d['cause'], $d['label'], $d['reason']];
            $safe = in_array($d['auto'], ['retry', 'resume'], true);
            $status = $safe ? 'eligible' : ($d['cause'] === 'unknown' ? 'required' : 'awaiting_admin');
            $action = $d['action'] ?? null;
        } elseif ($problem && $health === 'stalled' && ! empty($row['automation']['last_cycle_at'])) {
            // A state-table automation that is switched on but has not cycled: say exactly what the table shows.
            $au = (array) $row['automation'];
            [$cause, $label] = ['no_cycle', 'Switched on, but not cycling'];
            $reason = sprintf('It is switched on (every %d s) but its last cycle was %s (%s) and no newer cycle is recorded. Whatever ticks it, such as the Laravel scheduler, is not running or is not reaching it. This is read from its state table; the scheduler itself was not inspected.',
                (int) ($au['interval_seconds'] ?? 0), (string) $au['last_cycle_at'], (string) ($au['last_cycle_status'] ?? 'unknown'));
            $action = 'Check that the scheduler that ticks this automation is running on the server, or use Run now / Stop then Start in its module screen. The Orchestrator does not start schedulers.';
        } elseif ($problem && ! empty($row['last_run']['status'])) {
            // A governed agent whose last run failed and stored no message: name the run, how it ended and when, not "no reason".
            $lr = (array) $row['last_run'];
            [$cause, $label] = ['last_run_failed', 'Last run ' . str_replace('_', ' ', (string) $lr['status'])];
            $reason = sprintf('Its last run (%s, %s) ended as "%s"%s%s and stored no error message. Nothing has run since; it runs only when asked (chat, its module screen, or a queued plan).',
                (string) ($lr['run_reference'] ?? 'unknown'), (string) ($lr['trigger_type'] ?? 'unknown trigger'), str_replace('_', ' ', (string) $lr['status']),
                ! empty($lr['duration_ms']) ? ' after ' . (int) round(((int) $lr['duration_ms']) / 1000) . ' s' : '',
                ! empty($lr['finished_at']) ? ' at ' . $lr['finished_at'] : '');
            $action = 'Open that run in the run history to read its steps, then run the agent again from its module screen or chat when ready.';
        } elseif ($problem) {
            [$cause, $label, $reason] = ['unknown', 'Not reported', 'The agent is ' . $health . ' and reported no reason.'];
        }

        $last = $events[0] ?? null;
        if ($verification !== null && $verification['state'] === 'verifying') {
            $status = 'verifying';
        } elseif ($inProgress) {
            $status = 'in_progress';
        } elseif ($verification !== null && $verification['state'] === 'verified' && ! $problem) {
            $status = 'succeeded';
        } elseif ($verification !== null && $verification['state'] === 'failed') {
            $status = 'failed';
        } elseif ($last && ! $problem && ($last['status'] ?? null) === 'done') {
            $status = 'succeeded';
        } elseif ($last && ($last['status'] ?? null) === 'failed') {
            $status = 'failed';
        } elseif (! $problem) {
            $status = 'none';
        }

        $stages = (array) ($x['stages'] ?? []);
        $lastDone = null;
        foreach ($stages as $st) {
            if (($st['status'] ?? '') === 'completed') {
                $lastDone = $st['name'] ?? null;
            }
        }

        $failedStage = null;
        foreach ($stages as $st) {
            if (in_array($st['status'] ?? '', ['failed', 'error'], true)) {
                $failedStage = $st['name'] ?? null;
            }
        }
        $failedStage ??= ! empty($x['interrupted']) || ! empty($x['stale_lease']) || $problem ? ($x['next_agent'] ?? null) : null;
        $lastAt = $x['last_stage_at'] ?? null;
        $env = ['os' => PHP_OS_FAMILY, 'where' => 'the server that runs this API'];
        // An action is proposed only for an agent that has a problem. A healthy, running agent never gets a "Start the worker" button
        // merely because the worker heartbeat is absent: its cycle is being run by something else.
        $needsAction = $problem || ! empty($x['interrupted']) || ! empty($x['stale_lease']);
        $act = $needsAction ? self::recoveryAction($x, $workerAlive, (string) ($row['source'] ?? '')) : 'none';
        $proposed = match (true) {
            $act === 'resume' => ['kind' => 'resume', 'label' => 'Continue from the last finished stage',
                'impact' => 'Runs only the remaining stages of this same run. Finished stages are not repeated; the module\'s own approval rules still apply.', 'environment' => null],
            $act === 'start_worker' => ['kind' => 'start_worker', 'label' => 'Start the pipeline worker',
                'impact' => 'Starts one background process (php artisan ai:pipeline-worker) that ticks every module automation on its own schedule, for all institutes. No stage runs until a schedule is due.', 'environment' => $env],
            $act === 'clear_lease' => ['kind' => 'clear_lease', 'label' => 'Release the unused lease',
                'impact' => 'Frees a lock that no stage is using so the next scheduled cycle can start. Nothing is run or written.', 'environment' => null],
            $cause === 'missing_input' => ['kind' => 'provide_input', 'label' => 'Provide the missing input', 'impact' => 'The paused stage continues once the answer is submitted.', 'environment' => null],
            default => null,
        };
        $checking = match (true) {
            $status === 'verifying' => $verification['reason'] ?? 'Checking for real progress.',
            $inProgress => 'Continuing the cut-off cycle; checking each stage as it finishes.',
            $status === 'awaiting_admin' => 'Waiting for an Admin; nothing is retried automatically.',
            $proposed !== null && $act !== 'none' => 'Waiting for an Admin to approve: ' . $proposed['label'] . '.',
            default => null,
        };

        return [
            'status' => $status,
            'failed_stage' => $failedStage,
            'last_progress_at' => $lastAt,
            'proposed' => $proposed,
            'checking' => $checking,
            'verification' => $verification,
            'in_progress' => $inProgress,
            'cause' => $cause,
            'cause_label' => $label,
            'reason' => $reason,
            'safe' => $safe,
            'last_completed_stage' => $lastDone,
            'action' => $action,
            'history' => $events,
        ];
    }

    /** @param array<string, mixed> $s a pipeline's autoState() */
    public function classify(array $s): string
    {
        if (empty($s['active'])) {
            return 'stopped';
        }
        if (! empty($s['cycle_running'])) {
            return 'running';
        }
        if (! empty($s['last_error']) || in_array($s['last_cycle_status'] ?? null, ['failed', 'error'], true)) {
            return 'failing';
        }
        $next = $s['next_run_at'] ?? null;
        $interval = max(60, (int) ($s['interval_seconds'] ?? 300));
        if ($next && Carbon::parse($next)->addSeconds($interval * self::STALL_INTERVALS)->lt(Carbon::now())) {
            return 'stalled';
        }

        return 'active';
    }

    private function manifest(AgentDescriptor $d, int $inst): array
    {
        $row = $this->base($d);
        if (! $d->available) {
            return $row + ['health' => 'unavailable', 'detail' => $d->unavailableReason];
        }

        $last = null;
        try {
            if (Schema::hasTable('ai_agent_runs')) {
                $last = DB::table('ai_agent_runs')
                    ->where('sub_institute_id', $inst)
                    ->where('agent_key', $d->key)
                    ->orderByDesc('id')
                    ->first(['run_reference', 'status', 'trigger_type', 'error_message', 'started_at', 'finished_at', 'duration_ms']);
            }
        } catch (Throwable) {
        }

        if (! $last) {
            return $row + ['health' => 'idle', 'last_run' => null, 'detail' => null];
        }

        $health = match ((string) $last->status) {
            'running', 'queued' => 'running',
            'failed', 'timed_out', 'rejected' => 'failing',
            default => 'idle',
        };

        return $row + [
            'health' => $health,
            'last_run' => [
                'run_reference' => $last->run_reference,
                'status' => $last->status,
                'trigger_type' => $last->trigger_type,
                'started_at' => $last->started_at,
                'finished_at' => $last->finished_at,
                'duration_ms' => $last->duration_ms,
            ],
            'detail' => $last->error_message,
        ];
    }

    private function passive(AgentDescriptor $d): array
    {
        return $this->base($d) + [
            'health' => $d->available ? 'idle' : 'unavailable',
            'detail' => $d->unavailableReason,
        ];
    }

    /** Who drives this agent day to day. */
    private static function control(string $source): string
    {
        return match ($source) {
            'module_pipeline', 'state_pipeline' => 'module_automation',
            'ai_agents', 'code_agent' => 'governed_agent',
            'brain_intelligence' => 'analytics',
            default => 'orchestrator',
        };
    }

    private function base(AgentDescriptor $d): array
    {
        return [
            'agent_key' => $d->key,
            'name' => $d->name,
            'module' => $d->module,
            'product' => $d->product,
            'source' => $d->source,
            'purpose' => $d->purpose,
            'control' => self::control($d->source),
            'depends_on' => $d->dependencies,
        ];
    }
}
