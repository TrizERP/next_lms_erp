<?php

namespace App\Services\AI\Pipeline\Concerns;

use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lets an EXISTING module automation tell the central orchestrator what its current cycle is really doing, and lets the
 * orchestrator continue a cycle that was cut off (worker killed, server restarted) from the stage it stopped at.
 *
 * It adds no business logic and no new loop: stages are the pipeline's own `runStep()`, the state it reads is the
 * pipeline's own run state, and the only thing it writes is one small progress marker (run id, next stage, time of the
 * last finished stage) so "idle for N minutes" is a measurement, not a guess.
 *
 * A cycle counts as interrupted only when its next stage has not started for longer than the longest a single stage may
 * run, the cycle is not holding a live lease, and the run is an unattended (automatic) one. Anything else is "running".
 */
trait ReportsCycleProgress
{
    /** A stage may run up to 600 s (set_time_limit); past this with no new stage the cycle is treated as cut off. */
    public const STALE_STAGE_SECONDS = 700;

    /** A lease with no stage recorded yet counts as "starting" for this long; after it, "running" is no longer claimed. */
    public const STARTING_GRACE_SECONDS = 120;

    /** Where this pipeline keeps the state of one run. */
    abstract protected function cycleStateKey(int $inst, string $runId): string;

    /** @return array<int, string> stage number => agent name */
    abstract protected function cycleStageNames(): array;

    /** Who an unattended cycle runs as (the person who started the automation), or null when unknown. */
    abstract protected function cycleContext(int $inst): ?McpRequestContext;

    /** Whether a cycle is genuinely executing right now (it holds the live lease). */
    abstract protected function cycleLeaseHeld(int $inst): bool;

    /** Take the cycle lease for a resume; false when another cycle holds it. */
    abstract protected function takeCycleLease(int $inst): bool;

    abstract protected function releaseCycleLease(int $inst): void;

    /** Input the automation is stuck on (e.g. an academic year), from its own last failure; null when none. */
    protected function cyclePendingInput(int $inst): ?array
    {
        return null;
    }

    /** How the automation's last finished cycle ended, from its own state; null when it keeps no such record. */
    protected function cycleLastOutcome(int $inst): ?array
    {
        return null;
    }

    /** An approval the cycle is waiting on, from the run state; null when none. */
    protected function cyclePendingApproval(array $state): ?array
    {
        return null;
    }

    /** How long ago the live lease was taken or last renewed, in seconds; null when the pipeline cannot tell. */
    protected function cycleLeaseAge(int $inst): ?int
    {
        return null;
    }

    private function resumeFlagKey(int $inst): string
    {
        return 'orch_resume_active:' . md5(static::class) . ':' . $inst;
    }

    /** The run an in-flight cycle is on, when the pipeline knows it independent of the marker. */
    protected function cycleLeasedRunId(int $inst): ?string
    {
        return null;
    }

    private function cycleProgressKey(int $inst): string
    {
        return 'orch_cycle_progress:' . md5(static::class) . ':' . $inst;
    }

    /** Called after every stage that hands on, so the idle time since the last finished stage is measured. */
    protected function markCycleProgress(int $inst, string $runId, ?int $nextStep): void
    {
        Cache::put($this->cycleProgressKey($inst), ['run_id' => $runId, 'next_step' => $nextStep, 'at' => time()], 7200);
    }

    /**
     * What the current (or latest unfinished) cycle is doing, from the pipeline's own run state. Read-only.
     *
     * @return array<string, mixed>
     */
    public function runtimeProgress(int $inst): array
    {
        $marker = Cache::get($this->cycleProgressKey($inst));
        $marker = is_array($marker) ? $marker : [];
        $runId = $this->cycleLeasedRunId($inst) ?? ($marker['run_id'] ?? null);
        $state = $runId ? Cache::get($this->cycleStateKey($inst, (string) $runId)) : null;
        $names = $this->cycleStageNames();
        $leased = $this->cycleLeaseHeld($inst);

        $recovering = $leased && (bool) Cache::get($this->resumeFlagKey($inst));

        if (! is_array($state)) {
            // A lease alone is not progress. It is "starting" only while it is fresh; an old lease with no stage recorded is a stuck
            // or abandoned cycle, and is reported as such instead of "running".
            $age = $leased ? $this->cycleLeaseAge($inst) : null;
            $starting = $leased && ($age === null || $age <= self::STARTING_GRACE_SECONDS);
            $stale = $leased && ! $starting;

            return ['reported' => true, 'active_cycle' => false, 'running' => $starting, 'starting' => $starting, 'stale_lease' => $stale,
                'run_id' => $runId, 'stages' => [], 'total' => count($names), 'completed' => 0,
                'current_stage' => null, 'next_agent' => null, 'interrupted' => false, 'idle_seconds' => $stale ? $age : null, 'last_stage_at' => null, 'can_resume' => false,
                'recovery_in_progress' => $recovering,
                'pending_input' => $this->cyclePendingInput($inst), 'last_outcome' => $this->cycleLastOutcome($inst), 'pending_approval' => null];
        }

        $next = isset($state['next_step']) && is_int($state['next_step']) ? $state['next_step'] : null;
        $byStep = [];
        foreach ((array) ($state['steps'] ?? []) as $rec) {
            if (is_array($rec) && isset($rec['step'])) {
                $byStep[(int) $rec['step']] = $rec;
            }
        }

        $at = isset($marker['at']) && ($marker['run_id'] ?? null) === $runId ? (int) $marker['at'] : null;
        $idle = $at !== null ? max(0, time() - $at) : null;
        $unfinished = $next !== null;
        $auto = ! empty($state['auto']) || ! empty($state['options']['auto']);
        $interrupted = $unfinished && $auto && ! $leased && $idle !== null && $idle > self::STALE_STAGE_SECONDS && ($marker['next_step'] ?? null) === $next;
        // Running: it holds the live lease, or its last stage finished recently enough that the next one is still in flight.
        $running = $unfinished && ($leased || ($idle !== null && $idle <= self::STALE_STAGE_SECONDS));

        $stages = [];
        $completed = 0;
        foreach ($names as $n => $name) {
            $rec = $byStep[$n] ?? null;
            if ($rec) {
                $status = ($rec['status'] ?? '') === 'success' ? 'completed' : 'failed';
                $status === 'completed' && $completed++;
            } elseif ($next === $n) {
                $status = $interrupted ? 'interrupted' : ($running ? 'running' : 'waiting');
            } else {
                $status = 'waiting';
            }
            $stages[] = [
                'step' => $n,
                'name' => (string) ($rec['agent_name'] ?? $name),
                'status' => $status,
                'duration_ms' => $rec['duration_ms'] ?? null,
                'finished_at' => $rec['finished_at'] ?? null,
                'gate_score' => $rec['gate_score'] ?? null,
            ];
        }

        return [
            'reported' => true,
            'active_cycle' => $unfinished,
            'running' => $running,
            'run_id' => $runId,
            'stages' => $stages,
            'total' => count($names),
            'completed' => $completed,
            'current_stage' => $next,
            'next_agent' => $next !== null ? ($names[$next] ?? null) : null,
            'interrupted' => $interrupted,
            'idle_seconds' => $idle,
            'last_stage_at' => $at !== null ? Carbon::createFromTimestamp($at)->toIso8601String() : null,
            'can_resume' => $interrupted && $this->cycleContext($inst) !== null,
            'finished' => ! $unfinished,
            'recovery_in_progress' => $recovering,
            'pending_input' => $this->cyclePendingInput($inst),
            'last_outcome' => $this->cycleLastOutcome($inst),
            'pending_approval' => $this->cyclePendingApproval($state),
        ];
    }

    /**
     * Release a lease that nothing is using. Safe only when the lease is old and no run state exists (no stage was ever
     * recorded, and each stage records state before it runs), so no stage can be executing. Never touches a live cycle.
     *
     * @return array{cleared: bool, reason: string}
     */
    public function clearStaleLease(int $inst): array
    {
        $p = $this->runtimeProgress($inst);
        if (empty($p['stale_lease'])) {
            return ['cleared' => false, 'reason' => ! empty($p['running']) ? 'A cycle is running or starting, so its lease was left alone.' : 'There is no stale lease to clear.'];
        }
        $this->releaseCycleLease($inst);
        $after = $this->runtimeProgress($inst);

        return ! empty($after['stale_lease'])
            ? ['cleared' => false, 'reason' => 'The lease could not be released.']
            : ['cleared' => true, 'reason' => 'The unused lease was released; the module\'s own schedule starts the next cycle.'];
    }

    /**
     * Continue a cut-off cycle at the stage it stopped at, through the pipeline's own runStep(). Finished stages are not
     * run again (their output is in the run state) and nothing starts a second cycle. Refuses unless the cycle is
     * genuinely interrupted.
     *
     * @return array<string, mixed>
     */
    public function resumeInterruptedCycle(int $inst): array
    {
        $p = $this->runtimeProgress($inst);
        if (empty($p['interrupted'])) {
            return ['resumed' => false, 'reason' => 'No interrupted cycle: ' . (! empty($p['running']) ? 'it is still running.' : 'nothing is waiting to continue.')];
        }
        $ctx = $this->cycleContext($inst);
        if ($ctx === null) {
            return ['resumed' => false, 'reason' => 'The automation has no stored starter, so it cannot be continued unattended. Press Stop, then Start in the module.'];
        }
        if (! $this->takeCycleLease($inst)) {
            return ['resumed' => false, 'reason' => 'Another cycle holds the lease; waiting for it to finish or expire.'];
        }

        $from = (int) $p['current_stage'];
        $runId = (string) $p['run_id'];
        $result = [];
        $done = [];
        // Visible to the fleet monitor for exactly as long as the resume runs, so "recovery in progress" is a fact, not a guess.
        Cache::put($this->resumeFlagKey($inst), ['run_id' => $runId, 'at' => time()], 900);
        try {
            for ($n = $from; $n <= (int) $p['total']; $n++) {
                $result = $this->runStep($inst, $ctx, $n, ['auto' => true, 'lease_held' => true, 'run_id' => $runId]);
                if (! ($result['success'] ?? false)) {
                    break;
                }
                $done[] = $n;
                if (! empty($result['report_complete'])) {
                    break;
                }
            }
        } catch (Throwable $e) {
            return ['resumed' => true, 'from_stage' => $from, 'stages_run' => $done, 'ok' => false, 'error' => $e->getMessage(), 'run_id' => $runId];
        } finally {
            Cache::forget($this->resumeFlagKey($inst));
            $this->releaseCycleLease($inst);
        }

        $ok = (bool) ($result['success'] ?? false);

        return [
            'resumed' => true,
            'from_stage' => $from,
            'stages_run' => $done,
            'ok' => $ok,
            'finished' => ! empty($result['report_complete']),
            'error' => $ok ? null : (string) ($result['error'] ?? $result['message'] ?? 'The stage failed.'),
            'run_id' => $runId,
        ];
    }
}
