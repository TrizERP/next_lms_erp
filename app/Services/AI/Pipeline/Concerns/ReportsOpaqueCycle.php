<?php

namespace App\Services\AI\Pipeline\Concerns;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cycle reporting for the automations that run a whole cycle inside ONE method (PAL, Engagement, Curriculum Planning,
 * LMS Exam Assessment, Teach/Learn, Course Catalogue, the Fees governed sweep).
 *
 * Behaviour-neutral: the wrapper calls the module's own method unchanged and returns its result untouched. It only
 * records (in the cache, never the database) that a cycle began, when it ended and which stages the module itself
 * reported in its result. Nothing is invented:
 *  - while the cycle runs, the stage it is on is NOT known (the module does not say), and the report says so;
 *  - when it ends, the stages are exactly the steps the module returned;
 *  - a cycle that began and never ended for a long time is reported as possibly abandoned.
 * These automations keep no stage checkpoint, so a cut-off cycle cannot be continued mid-way: `can_resume` is always
 * false and recovery is the module's own scheduler starting a fresh cycle.
 */
trait ReportsOpaqueCycle
{
    /** A single-call cycle gets this long before it is reported as possibly abandoned. */
    public const OPAQUE_STALE_SECONDS = 1800;

    /** @var array<int, string> the run id this process is executing, per institute: only that cycle may report stages */
    private array $opaqueOwned = [];

    private function opaqueKey(int $inst): string
    {
        return 'orch_opaque_cycle:' . md5(static::class) . ':' . $inst;
    }

    /**
     * @param  callable(): array<string, mixed>  $run  the module's own cycle, unchanged
     * @return array<string, mixed>
     */
    protected function observeCycle(int $inst, callable $run): array
    {
        $key = $this->opaqueKey($inst);
        $prev = Cache::get($key);
        // Another cycle of this module is already in flight: run as before, do not overwrite its record.
        if (is_array($prev) && ($prev['status'] ?? '') === 'executing' && time() - (int) ($prev['at'] ?? 0) <= self::OPAQUE_STALE_SECONDS) {
            return $run();
        }

        $runId = bin2hex(random_bytes(8));
        $started = Carbon::now()->toIso8601String();
        try {
            Cache::put($key, ['run_id' => $runId, 'status' => 'executing', 'started_at' => $started, 'at' => time()], 7200);
            $this->opaqueOwned[$inst] = $runId;
        } catch (Throwable) {
        }

        try {
            $result = $run();
        } catch (Throwable $e) {
            unset($this->opaqueOwned[$inst]);
            $this->closeOpaque($key, $runId, $started, 'failed', [], mb_substr($e->getMessage(), 0, 300));

            throw $e;
        }
        unset($this->opaqueOwned[$inst]);

        $status = (string) ($result['status'] ?? '');
        if ($status === 'locked') {
            // Another process holds this module's own lock; that run is not ours to report.
            Cache::forget($key);

            return $result;
        }
        $stages = $this->opaqueStages($result);
        $bad = in_array($status, ['failed', 'error'], true) || array_filter($stages, static fn (array $s): bool => $s['status'] !== 'completed') !== [];
        $this->closeOpaque($key, $runId, $started, $bad ? 'failed' : 'completed', $stages, $bad ? (string) ($result['message'] ?? $result['error'] ?? '') ?: null : null);

        return $result;
    }

    /** @return array<int, array{step: int, name: string, status: string, duration_ms: int|null}> exactly what the module returned */
    private function opaqueStages(array $result): array
    {
        $steps = $result['steps'] ?? $result['pipeline_execution']['steps'] ?? [];
        $out = [];
        foreach (is_array($steps) ? array_values($steps) : [] as $i => $s) {
            if (! is_array($s)) {
                continue;
            }
            $out[] = [
                'step' => (int) ($s['step'] ?? $i + 1),
                'name' => (string) ($s['agent_name'] ?? $s['name'] ?? 'Agent ' . ($i + 1)),
                'status' => in_array((string) ($s['status'] ?? ''), ['success', 'completed', 'passed'], true) ? 'completed' : 'failed',
                'duration_ms' => isset($s['duration_ms']) ? (int) $s['duration_ms'] : null,
            ];
        }

        return $out;
    }

    private function closeOpaque(string $key, string $runId, string $started, string $status, array $stages, ?string $error): void
    {
        try {
            Cache::forever($key, ['run_id' => $runId, 'status' => $status, 'started_at' => $started, 'finished_at' => Carbon::now()->toIso8601String(), 'at' => time(), 'stages' => $stages, 'error' => $error]);
        } catch (Throwable) {
        }
    }

    /**
     * Called by the module itself at the start of each of its OWN agents (the existing "STEP n" boundaries). It records, in the
     * cache only, that agent n is now executing and closes the previous one from the result that agent already produced.
     * Never throws and never changes what the module does: outside an observed cycle it does nothing.
     *
     * @param array<int, string>        $names the module's own agents in their own order, 1-based
     * @param array<string, mixed>      $steps the module's `$steps` so far (the previous agent's own outcome is read from it)
     */
    protected function reportStage(int $inst, int $step, array $names, array $steps = []): void
    {
        try {
            $key = $this->opaqueKey($inst);
            $m = Cache::get($key);
            if (! is_array($m) || ($m['status'] ?? '') !== 'executing' || ($this->opaqueOwned[$inst] ?? null) !== ($m['run_id'] ?? null)) {
                return;
            }
            $now = Carbon::now()->toIso8601String();
            $live = (array) ($m['live'] ?? []);
            $pass = (int) ($m['pass'] ?? 1);
            if ($step === 1 && $live !== []) {
                $pass++;          // the module's sweep moved on to its next standard: the same agents run again
                $live = [];
            }
            // The agent that was running has returned: take its own outcome, never assume it.
            foreach ($live as $n => $st) {
                if (($st['status'] ?? '') === 'running' && (int) $n < $step) {
                    $own = (array) ($steps['step_' . $n] ?? []);
                    $ok = in_array((string) ($own['status'] ?? ''), ['success', 'completed', 'passed'], true);
                    $live[$n]['status'] = $ok ? 'completed' : 'failed';
                    $live[$n]['finished_at'] = $now;
                    $live[$n]['duration_ms'] = isset($own['duration_ms']) ? (int) $own['duration_ms'] : null;
                }
            }
            $live[$step] = ['status' => 'running', 'started_at' => $now, 'finished_at' => null, 'duration_ms' => null];
            $m['live'] = $live;
            $m['names'] = array_values($names);
            $m['pass'] = $pass;
            $m['at'] = time();
            Cache::put($key, $m, 7200);
        } catch (Throwable) {
        }
    }

    /** @return array{stages: array<int, array<string, mixed>>, current: int|null, next: string|null, completed: int, last_at: string|null, pass: int} */
    private function liveStages(array $m): array
    {
        $names = array_values((array) ($m['names'] ?? []));
        $live = (array) ($m['live'] ?? []);
        $stages = [];
        $current = null;
        $last = null;
        foreach ($names as $i => $name) {
            $n = $i + 1;
            $st = $live[$n] ?? null;
            $status = $st['status'] ?? 'waiting';
            if ($status === 'running') {
                $current = $n;
            }
            $stages[] = ['step' => $n, 'name' => (string) $name, 'status' => $status, 'duration_ms' => $st['duration_ms'] ?? null,
                'started_at' => $st['started_at'] ?? null, 'finished_at' => $st['finished_at'] ?? null];
            $last = ($st['finished_at'] ?? null) ?: $last;
        }

        return [
            'stages' => $stages,
            'current' => $current,
            'next' => $current !== null && isset($names[$current]) ? (string) $names[$current] : null,
            'completed' => count(array_filter($stages, static fn (array $x): bool => $x['status'] === 'completed')),
            'last_at' => $last,
            'pass' => (int) ($m['pass'] ?? 1),
        ];
    }

    /**
     * What the latest cycle is doing / did, in the same shape the fleet reads from every automation.
     *
     * @return array<string, mixed>
     */
    public function runtimeProgress(int $inst): array
    {
        $m = Cache::get($this->opaqueKey($inst));
        $m = is_array($m) ? $m : [];
        $executing = ($m['status'] ?? '') === 'executing';
        $idle = isset($m['at']) ? max(0, time() - (int) $m['at']) : null;
        $abandoned = $executing && $idle !== null && $idle > self::OPAQUE_STALE_SECONDS;
        $stages = (array) ($m['stages'] ?? []);
        $live = $executing && ! empty($m['live']) ? $this->liveStages($m) : null;

        return [
            'reported' => true,
            'opaque' => true,
            'stage_reporting' => $live !== null,
            'pass' => $live['pass'] ?? null,
            'active_cycle' => $executing,
            'running' => $executing && ! $abandoned,
            'run_id' => $m['run_id'] ?? null,
            'stages' => $live['stages'] ?? [],
            'total' => $live ? count($live['stages']) : count($stages),
            'completed' => $live['completed'] ?? 0,
            'current_stage' => $live['current'] ?? null,
            'next_agent' => $live['next'] ?? null,
            'interrupted' => $abandoned,
            'idle_seconds' => $executing ? $idle : null,
            'last_stage_at' => $live['last_at'] ?? null,
            'can_resume' => false,
            'resume_note' => 'This automation runs a whole cycle in one call and keeps no stage checkpoint, so a cut-off cycle cannot be continued mid-way. Its own scheduler starts a fresh cycle.',
            'pending_input' => null,
            'pending_approval' => null,
            'started_at' => $m['started_at'] ?? null,
            'last_cycle' => $executing || $m === [] ? null : [
                'status' => $m['status'],
                'finished_at' => $m['finished_at'] ?? null,
                'stages' => $stages,
                'completed' => count(array_filter($stages, static fn (array $s): bool => $s['status'] === 'completed')),
                'total' => count($stages),
                'error' => $m['error'] ?? null,
            ],
        ];
    }
}
