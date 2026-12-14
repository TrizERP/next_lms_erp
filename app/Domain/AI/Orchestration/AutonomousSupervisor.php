<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\Mcp\McpRequestContext;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The autonomous part of the orchestrator. One tick, run every minute by the scheduler, does three things:
 *
 *   1. runs queued orchestration requests (as the person who submitted them, in their institute only),
 *   2. recovers requests whose worker died (retry once, then fail them), and
 *   3. watches the fleet: notes when a module pipeline starts failing or stalls, and makes sure the existing
 *      pipeline worker is alive while any automation is active.
 *
 * It never starts, stops or edits an existing agent's automation, and it never writes outside the audit log.
 */
final class AutonomousSupervisor
{
    /** Queued requests run per tick, so one tick cannot hold the scheduler for long. */
    public const MAX_PER_TICK = 2;

    private const WATCH_KEY = 'orch_fleet:health:';

    /** @var Closure(): bool */
    private Closure $ensureWorker;

    /** @var Closure(string, McpRequestContext, array): array */
    private Closure $runner;

    private AutonomousMode $mode;

    /** @var Closure(int): array<int, array<string, mixed>> */
    private Closure $healthSource;

    /** @var Closure(int, string): ?array */
    private Closure $diagnose;

    /** @var Closure(int, string): bool */
    private Closure $repairIndex;

    /** @var Closure(): bool */
    private Closure $workerAlive;

    /** @var Closure(int, string): array<string, mixed> */
    private Closure $resumeCycle;
    private Closure $clearLease;

    private const FAIL_KEY = 'orch_fleet:failing:';

    /** A pipeline keeps retrying on its own schedule; it is escalated once it has failed this many checks in a row. */
    public const FAIL_ESCALATE_AFTER = 3;

    /** Worker alive but this many intervals behind on one pipeline: something is wrong with the worker, not the pipeline. */
    public const WORKER_BEHIND_INTERVALS = 10;

    /** Recovery runs allowed per agent in the window, and the pause between them. */
    public const RECOVERY_BUDGET = 3;
    public const RECOVERY_WINDOW = 21600;
    public const RECOVERY_BACKOFF = 600;

    public function __construct(
        private readonly OrchestrationQueue $queue,
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly FleetMonitor $fleet,
        private readonly AiAuditLogger $audit,
        ?Closure $ensureWorker = null,
        ?Closure $runner = null,
        ?AutonomousMode $mode = null,
        ?Closure $healthSource = null,
        ?Closure $diagnose = null,
        ?Closure $repairIndex = null,
        ?Closure $workerAlive = null,
        private readonly ?GoalOrchestrator $goal = null,
        ?Closure $resumeCycle = null,
        ?Closure $clearLease = null,
    ) {
        $this->clearLease = $clearLease ?? fn (int $inst, string $key): bool => $this->fleet->clearStaleLease($key, $inst);
        $this->resumeCycle = $resumeCycle ?? fn (int $inst, string $key): array => $this->fleet->resumePipelineCycle($key, $inst);
        $this->diagnose = $diagnose ?? fn (int $inst, string $key): ?array => $this->fleet->diagnosePipeline($key, $inst);
        $this->repairIndex = $repairIndex ?? fn (int $inst, string $key): bool => $this->fleet->repairPipelineIndex($key, $inst);
        $this->workerAlive = $workerAlive ?? static function (): bool {
            $beat = Cache::get(BackgroundTick::HEARTBEAT_KEY);

            return $beat !== null && BackgroundTick::pidAlive((int) $beat);
        };
        $this->mode = $mode ?? new AutonomousMode();
        $this->healthSource = $healthSource ?? fn (int $inst): array => $this->fleet->pipelineHealth($inst);
        $this->runner = $runner ?? function (string $request, McpRequestContext $scope, array $options): array {
            $ticket = $options['adopt']['run_reference'] ?? null;
            $checkpoint = $ticket !== null ? $this->orchestrator->checkpointOf((string) $ticket, $scope->selectedInstituteId) : null;

            // A worker died part-way: continue from its last checkpoint instead of starting the run again.
            if ($checkpoint !== null) {
                return isset($checkpoint['goal']) && $this->goal !== null
                    ? $this->goal->resume((string) $ticket, $scope)
                    : $this->orchestrator->resume((string) $ticket, $scope);
            }

            return ! empty($options['goal']) && $this->goal !== null
                ? $this->goal->run($request, $scope, $options)
                : $this->orchestrator->orchestrate($request, $scope, $options);
        };
        $this->ensureWorker = $ensureWorker ?? static fn (): bool => BackgroundTick::ensureWorker();
    }

    /** @return array<string, mixed> what this tick did */
    public function tick(bool $watchFleet = true): array
    {
        $lock = Cache::lock('orch_supervisor:tick', 600);
        if (! $lock->get()) {
            return ['skipped' => 'another tick is running'];
        }

        try {
            $recovered = $this->recover();
            $ran = $this->drain();
            $watch = $watchFleet ? $this->watch() : [];
            $autonomous = $this->autonomousCycles();

            return ['recovered' => $recovered, 'ran' => $ran, 'watch' => $watch, 'autonomous' => $autonomous];
        } finally {
            $lock->release();
        }
    }

    /** @return array<int, array<string, string>> */
    private function recover(): array
    {
        $out = [];
        foreach ($this->queue->expired() as $e) {
            $out[] = [
                'ticket' => $e['ticket'],
                'result' => $this->queue->requeueOrFail($e['ticket'], 'The worker running this request stopped before it finished.'),
            ];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function drain(): array
    {
        $out = [];
        foreach ($this->queue->pending(self::MAX_PER_TICK) as $pending) {
            $e = $this->queue->claim($pending['ticket']);
            if ($e === null) {
                continue;
            }
            $out[] = $this->runEntry($e);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function runEntry(array $e): array
    {
        @set_time_limit(OrchestrationQueue::RUN_TIMEOUT_SECONDS);
        $scope = $this->queue->scopeOf($e);

        try {
            // The run continues the queued row (same run_reference), so its checkpoints belong to this ticket.
            $options = (array) $e['options'] + ['adopt' => ['run_reference' => $e['ticket']]];
            $run = ($this->runner)((string) $e['request'], $scope, $options);
            $status = (string) ($run['status'] ?? 'completed');
            $failed = $status === 'failed';
            $this->queue->finish($e['ticket'], $failed ? 'failed' : 'completed', $run['run_reference'] ?? null, $failed ? (string) ($run['summary'] ?? 'Run failed.') : null);

            return ['ticket' => $e['ticket'], 'status' => $failed ? 'failed' : 'completed', 'run_reference' => $run['run_reference'] ?? null];
        } catch (Throwable $t) {
            // A request the planner refuses (bad tasks, no permitted agent) will never succeed, so it is not retried.
            $permanent = $t instanceof \InvalidArgumentException;
            if ($permanent) {
                $this->queue->finish($e['ticket'], 'failed', null, $t->getMessage());
                $result = 'failed';
            } else {
                $result = $this->queue->requeueOrFail($e['ticket'], $t->getMessage());
            }
            Log::warning('Orchestration queue request ' . $e['ticket'] . ' did not finish: ' . $t->getMessage());

            return ['ticket' => $e['ticket'], 'status' => $result, 'error' => $t->getMessage()];
        }
    }

    /** @return array<string, mixed> */
    private function watch(): array
    {
        $changes = [];
        $institutes = $this->fleet->activeInstitutes();

        foreach ($institutes as $inst) {
            foreach ($this->fleet->pipelineHealth($inst) as $a) {
                if (! in_array($a['source'], ['module_pipeline', 'state_pipeline'], true)) {
                    continue;
                }
                $key = self::WATCH_KEY . $inst . ':' . $a['agent_key'];
                $before = Cache::get($key);
                if ($before === $a['health']) {
                    continue;
                }
                Cache::forever($key, $a['health']);

                // First sight only records a baseline: a pipeline that was already failing before the orchestrator
                // arrived is shown on the dashboard, not reported as a new event.
                if ($before === null) {
                    continue;
                }

                // Only a move into a problem state is worth an audit row; first sight of a healthy agent is not.
                if (in_array($a['health'], ['failing', 'stalled'], true)) {
                    $changes[] = ['sub_institute_id' => $inst, 'agent_key' => $a['agent_key'], 'from' => $before, 'to' => $a['health']];
                    $this->noteTransition($inst, $a, $before);
                }
            }
        }

        $workerStarted = false;
        // The worker only drives the ModuleAgentPipeline automations; the table-state stacks run on their own schedulers.
        if ($this->fleet->activeAutomations() > 0 && ! ($this->workerAlive)()) {
            try {
                $workerStarted = (bool) ($this->ensureWorker)();
            } catch (Throwable $t) {
                Log::warning('Orchestrator could not start the pipeline worker: ' . $t->getMessage());
            }
        }

        return ['institutes' => count($institutes), 'transitions' => $changes, 'worker_started' => $workerStarted];
    }

    /** @return array<int, array<string, mixed>> one summary per institute whose cycle ran */
    private function autonomousCycles(): array
    {
        $out = [];
        foreach ($this->mode->due() as $inst) {
            $scope = $this->mode->scopeOf($inst);
            if ($scope === null) {
                $this->mode->stop($inst);
                continue;
            }
            try {
                $out[] = $this->cycle($inst, $scope);
            } catch (Throwable $t) {
                Log::warning('Autonomous orchestration cycle failed for institute ' . $inst . ': ' . $t->getMessage());
            }
        }

        return $out;
    }

    /**
     * One autonomous cycle: observe the institute's pipelines, recover what can be recovered through a tracked
     * orchestration run, and escalate what cannot. Pipelines owned by the ModuleAgentPipeline worker are never run
     * here (the worker is kept alive instead), and observe-only stacks are never run at all.
     *
     * @return array<string, mixed>
     */
    private function cycle(int $inst, McpRequestContext $scope): array
    {
        $counts = [];
        $actions = [];
        $escalations = [];

        foreach (($this->healthSource)($inst) as $a) {
            $counts[$a['health']] = ($counts[$a['health']] ?? 0) + 1;
            if ($a['source'] === 'module_pipeline') {
                $streakKey = self::FAIL_KEY . $inst . ':' . $a['agent_key'];
                $a['health'] === 'failing' ? Cache::put($streakKey, (int) Cache::get($streakKey, 0) + 1, 86400) : Cache::forget($streakKey);
            }
            if (! in_array($a['health'], ['stalled', 'failing'], true)) {
                continue;
            }
            $key = $a['agent_key'];
            $base = ['agent_key' => $key, 'name' => $a['name'], 'health' => $a['health']];

            $decision = $this->decide($inst, $a);
            if ($decision['kind'] === 'escalate') {
                $escalations[] = $base + ['reason' => $decision['reason']];
                continue;
            }
            if ($decision['kind'] === 'wait') {
                continue;
            }
            if ($decision['kind'] === 'resume') {
                $this->mode->recordAttempt($inst, $key);
                try {
                    $r = ($this->resumeCycle)($inst, $key);
                    $actions[] = $base + ['action' => 'resume_cycle', 'status' => ! empty($r['resumed']) && ! empty($r['ok']) ? 'done' : (! empty($r['resumed']) ? 'failed' : 'no_change'),
                        'from_stage' => $r['from_stage'] ?? null, 'stages_run' => $r['stages_run'] ?? [], 'finished' => $r['finished'] ?? false, 'error' => $r['error'] ?? ($r['reason'] ?? null)];
                } catch (Throwable $t) {
                    $actions[] = $base + ['action' => 'resume_cycle', 'status' => 'failed', 'error' => $t->getMessage()];
                }
                continue;
            }
            if ($decision['kind'] === 'clear_lease') {
                $this->mode->recordAttempt($inst, $key);
                try {
                    $actions[] = $base + ['action' => 'clear_lease', 'status' => (bool) ($this->clearLease)($inst, $key) ? 'done' : 'no_change'];
                } catch (Throwable $t) {
                    $actions[] = $base + ['action' => 'clear_lease', 'status' => 'failed', 'error' => $t->getMessage()];
                }
                continue;
            }
            if (in_array($decision['kind'], ['worker', 'reindex'], true)) {
                $this->mode->recordAttempt($inst, $key);
                $label = $decision['kind'] === 'worker' ? 'restart_worker' : 'repair_schedule_index';
                try {
                    $done = $decision['kind'] === 'worker' ? (bool) ($this->ensureWorker)() : (bool) ($this->repairIndex)($inst, $key);
                    $actions[] = $base + ['action' => $label, 'status' => $done ? 'done' : 'no_change'];
                } catch (Throwable $t) {
                    $actions[] = $base + ['action' => $label, 'status' => 'failed', 'error' => $t->getMessage()];
                }
                continue;
            }

            $this->mode->recordAttempt($inst, $key);
            try {
                $run = ($this->runner)('Autonomous recovery: ' . $a['name'], $scope, [
                    'product' => 'k12',
                    'tasks' => [['task_id' => 'recover', 'agent_key' => $key, 'input' => []]],
                ]);
                $actions[] = $base + ['action' => 'recovery_run', 'run_reference' => $run['run_reference'] ?? null, 'status' => $run['status'] ?? 'unknown'];
            } catch (Throwable $t) {
                $actions[] = $base + ['action' => 'recovery_run', 'status' => 'failed', 'error' => $t->getMessage()];
            }
        }

        $summary = ['at' => now()->toIso8601String(), 'observed' => $counts, 'actions' => $actions, 'escalations' => $escalations];

        if ($actions !== [] || $escalations !== []) {
            try {
                $this->audit->record('orchestration.autonomous.cycle', $scope, [
                    'actor_type' => 'agent',
                    'actor_label' => 'Master AI Orchestration Agent',
                    'outcome' => $escalations === [] ? 'success' : 'failure',
                    'message' => sprintf('Autonomous cycle: %d recovery run(s), %d escalation(s).', count($actions), count($escalations)),
                    'payload' => $summary,
                ]);
            } catch (Throwable) {
            }
        }
        $this->mode->finishCycle($inst, $summary);

        return ['sub_institute_id' => $inst] + $summary;
    }
    /**
     * What a cycle would do about ONE stalled or failing agent. Pure: it reads the attempt log and changes nothing,
     * so the cycle and the dashboard preview can never disagree.
     *
     * @param array<string, mixed> $a a fleet row
     * @return array{kind: 'run'|'wait'|'escalate'|'worker'|'reindex'|'resume', reason: string}
     */
    private function decide(int $inst, array $a): array
    {
        $interrupted = $this->decideInterrupted($inst, $a);
        if ($interrupted !== null) {
            return $interrupted;
        }
        $x = (array) ($a['execution'] ?? []);
        if (! empty($x['stale_lease']) && empty($x['opaque'])) {
            // A lease held with no stage ever recorded: nothing is running. Releasing it lets the module's own schedule start the next cycle.
            $recent = $this->mode->attempts($inst, $a['agent_key'], self::RECOVERY_WINDOW);
            if (count($recent) >= self::RECOVERY_BUDGET) {
                return ['kind' => 'escalate', 'reason' => sprintf('A lease has been held with no stage recorded and releasing it did not help (%d tries in %dh). Needs a person.', count($recent), self::RECOVERY_WINDOW / 3600)];
            }
            if ($recent !== [] && time() - max($recent) < self::RECOVERY_BACKOFF) {
                return ['kind' => 'wait', 'reason' => 'Lease released recently; waiting for the next scheduled cycle.'];
            }

            return ['kind' => 'clear_lease', 'reason' => 'A lease is held but no stage has been recorded for a long time, so nothing is running. Would release it (nothing is run or written).'];
        }
        if ($a['source'] === 'module_pipeline') {
            return $this->decidePipeline($inst, $a);
        }
        if (($a['run_mode'] ?? null) === 'observe') {
            return ['kind' => 'escalate', 'reason' => 'Observe-only stack: it has no safe one-shot run.'];
        }

        $recent = $this->mode->attempts($inst, $a['agent_key'], self::RECOVERY_WINDOW);
        if (count($recent) >= self::RECOVERY_BUDGET) {
            return ['kind' => 'escalate', 'reason' => sprintf('Recovery budget used (%d runs in %dh); needs a person.', count($recent), self::RECOVERY_WINDOW / 3600)];
        }
        if ($recent !== [] && time() - max($recent) < self::RECOVERY_BACKOFF) {
            return ['kind' => 'wait', 'reason' => 'Re-run recently; waiting before trying again.'];
        }

        return ['kind' => 'run', 'reason' => 'Stalled stack with a safe entry point: would be re-run as a tracked run.'];
    }

    /**
     * A cycle that was cut off part-way (worker killed, server restarted) is continued from the stage it stopped at,
     * through the automation's own runStep(): finished stages are not repeated and no second cycle is started. Same
     * attempt budget and back-off as every other recovery. Null when the agent has no interrupted cycle.
     *
     * @param array<string, mixed> $a
     * @return array{kind: string, reason: string}|null
     */
    private function decideInterrupted(int $inst, array $a): ?array
    {
        $x = (array) ($a['execution'] ?? []);
        if (empty($x['interrupted']) || ! empty($x['opaque'])) {
            // A single-call automation keeps no stage checkpoint: nothing to continue, its own schedule decides.
            return null;
        }
        $at = (int) ($x['current_stage'] ?? 0);
        $where = sprintf('stage %d of %d (%s)', $at, (int) ($x['total'] ?? 0), (string) ($x['next_agent'] ?? 'next agent'));
        if (empty($x['can_resume'])) {
            return ['kind' => 'escalate', 'reason' => sprintf('The cycle was cut off before %s and cannot be continued unattended (no stored starter). Press Stop, then Start in the module.', $where)];
        }
        $recent = $this->mode->attempts($inst, $a['agent_key'], self::RECOVERY_WINDOW);
        if (count($recent) >= self::RECOVERY_BUDGET) {
            return ['kind' => 'escalate', 'reason' => sprintf('Cut off before %s; the resume budget is used (%d in %dh). Needs a person.', $where, count($recent), self::RECOVERY_WINDOW / 3600)];
        }
        if ($recent !== [] && time() - max($recent) < self::RECOVERY_BACKOFF) {
            return ['kind' => 'wait', 'reason' => 'Resumed recently; waiting before trying again.'];
        }

        return ['kind' => 'resume', 'reason' => sprintf('The cycle was cut off before %s and has been idle %d min. Would continue it from that stage; finished stages are kept and not repeated.', $where, intdiv((int) ($x['idle_seconds'] ?? 0), 60))];
    }

    /**
     * A module pipeline is owned by the pipeline worker, so the orchestrator never runs its cycle. It diagnoses why it
     * is not being ticked and repairs only that cause (worker down, dropped out of the schedule index), within the same
     * attempt budget as every other recovery. A pipeline that fails retries itself on its interval, so it is only
     * escalated once it keeps failing.
     *
     * @param array<string, mixed> $a
     * @return array{kind: string, reason: string}
     */
    private function decidePipeline(int $inst, array $a): array
    {
        $key = $a['agent_key'];

        if (($a['health'] ?? '') === 'failing') {
            $streak = (int) Cache::get(self::FAIL_KEY . $inst . ':' . $key, 0);
            $why = trim((string) ($a['detail'] ?? ''));
            if ($streak >= self::FAIL_ESCALATE_AFTER) {
                return ['kind' => 'escalate', 'reason' => sprintf('Failed %d checks in a row and retries on its own schedule without success%s. Needs a person.', $streak, $why !== '' ? ': ' . $why : '')];
            }

            return ['kind' => 'wait', 'reason' => sprintf('Failing; it retries itself on its own schedule. Escalates after %d failed checks in a row (%d so far).', self::FAIL_ESCALATE_AFTER, $streak)];
        }

        $diag = ($this->diagnose)($inst, $key);
        if ($diag === null) {
            return ['kind' => 'escalate', 'reason' => 'The pipeline could not be inspected.'];
        }
        if (! $diag['has_credentials']) {
            return ['kind' => 'escalate', 'reason' => 'It was switched on without stored credentials, so no background cycle can run it. Press Stop, then Start in the module.'];
        }

        $recent = $this->mode->attempts($inst, $key, self::RECOVERY_WINDOW);
        if (count($recent) >= self::RECOVERY_BUDGET) {
            return ['kind' => 'escalate', 'reason' => sprintf('Repair budget used (%d attempts in %dh); needs a person.', count($recent), self::RECOVERY_WINDOW / 3600)];
        }
        if ($recent !== [] && time() - max($recent) < self::RECOVERY_BACKOFF) {
            return ['kind' => 'wait', 'reason' => 'Repaired recently; waiting to see whether the worker picks it up.'];
        }

        if (! $diag['indexed']) {
            return ['kind' => 'reindex', 'reason' => 'It is switched on but missing from the schedule index the worker reads, so it was never ticked. Would put it back (nothing else changes).'];
        }
        if (! ($this->workerAlive)()) {
            return ['kind' => 'worker', 'reason' => 'The pipeline worker is not running. Would start it (it only runs automations a person already started).'];
        }

        $auto = (array) ($a['automation'] ?? []);
        $interval = max(60, (int) ($auto['interval_seconds'] ?? 300));
        $overdue = ! empty($auto['next_run_at']) ? time() - strtotime((string) $auto['next_run_at']) : 0;
        if ($overdue > $interval * self::WORKER_BEHIND_INTERVALS) {
            return ['kind' => 'escalate', 'reason' => sprintf('The worker is alive but has not run this pipeline for %d minutes. Check the worker log.', intdiv($overdue, 60))];
        }

        return ['kind' => 'wait', 'reason' => 'The worker is alive; it may be busy with another cycle and will catch up.'];
    }

    /**
     * What the next autonomous cycle would do for this institute, right now. Reads the live fleet and the attempt
     * log; runs nothing and records nothing.
     *
     * @return array<string, mixed>
     */
    public function preview(int $inst): array
    {
        $snapshot = $this->fleet->snapshotCached($inst);
        $watching = [];
        $counts = ['ok' => 0, 'would_run' => 0, 'would_repair' => 0, 'wait' => 0, 'escalate' => 0];

        foreach ($snapshot['agents'] as $a) {
            if (! in_array($a['source'], ['module_pipeline', 'state_pipeline'], true)) {
                continue;
            }
            $plan = 'ok';
            $note = null;
            if (in_array($a['health'], ['stalled', 'failing'], true)) {
                $d = $this->decide($inst, $a);
                $plan = ['run' => 'would_run', 'worker' => 'would_repair', 'reindex' => 'would_repair', 'resume' => 'would_repair', 'clear_lease' => 'would_repair', 'wait' => 'wait', 'escalate' => 'escalate'][$d['kind']];
                $note = $d['reason'];
            }
            $counts[$plan]++;
            $watching[] = [
                'agent_key' => $a['agent_key'], 'name' => $a['name'], 'module' => $a['module'], 'source' => $a['source'],
                'health' => $a['health'], 'plan' => $plan, 'note' => $note ?? ($a['detail'] ?? null),
                'last_cycle_at' => $a['automation']['last_cycle_at'] ?? ($a['outputs']['last_cycle_at'] ?? null),
                'next_run_at' => $a['automation']['next_run_at'] ?? null,
            ];
        }
        usort($watching, static fn ($x, $y) => [$x['plan'] === 'ok', $x['module']] <=> [$y['plan'] === 'ok', $y['module']]);

        return [
            'generated_at' => $snapshot['generated_at'],
            'worker' => $snapshot['worker'],
            'counts' => $counts,
            'watching' => $watching,
        ];
    }

    private function noteTransition(int $inst, array $agent, ?string $before): void
    {
        try {
            $scope = new McpRequestContext(0, 'system', $inst, [$inst], null, null, null, null, true, false);
            $this->audit->record('orchestration.fleet.transition', $scope, [
                'actor_type' => 'agent',
                'actor_label' => 'Master AI Orchestration Agent',
                'outcome' => 'failure',
                'message' => sprintf('%s moved from %s to %s.', $agent['name'], $before ?? 'unknown', $agent['health']),
                'payload' => [
                    'agent_key' => $agent['agent_key'],
                    'from' => $before,
                    'to' => $agent['health'],
                    'detail' => $agent['detail'] ?? null,
                ],
            ]);
        } catch (Throwable) {
        }
    }
}
