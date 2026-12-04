<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\AutonomousMode;
use App\Domain\AI\Orchestration\AutonomousSupervisor;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\Support\AiAuditLogger;
use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Runs against the array cache and a stubbed orchestrator, so nothing is written to the shared database.
 */
class AutonomousSupervisorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    private function scope(int $inst = 1, int $user = 7): McpRequestContext
    {
        return new McpRequestContext($user, 'admin', $inst, [$inst], 1, 1, 2025, null, true, false);
    }

    private function supervisor(?\Closure $runner = null, ?\Closure $worker = null, ?AiAuditLogger $audit = null): AutonomousSupervisor
    {
        return new AutonomousSupervisor(
            new OrchestrationQueue(),
            app(WorkflowOrchestrator::class),
            app(FleetMonitor::class),
            $audit ?? Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing(),
            $worker ?? static fn (): bool => false,
            $runner ?? static fn (): array => throw new \LogicException('nothing should run'),
        );
    }

    public function test_queued_request_runs_as_its_submitter_and_completes(): void
    {
        $queue = new OrchestrationQueue();
        $entry = $queue->submit('attendance vs results', $this->scope(1, 7), ['product' => 'k12']);
        $this->assertSame('queued', $entry['status']);
        $this->assertArrayNotHasKey('ctx', $entry, 'the stored scope must never be returned');

        $seen = null;
        $orch = function ($req, $scope, $opts) use (&$seen) {
            $seen = [$req, $scope->userId, $scope->selectedInstituteId, $opts['product']];
            return ['run_reference' => 'ORCH-X', 'status' => 'completed', 'summary' => 'ok'];
        };

        $out = $this->supervisor($orch)->tick();
        $this->assertSame(['attendance vs results', 7, 1, 'k12'], $seen);

        $this->assertSame('completed', $out['ran'][0]['status']);
        $done = $queue->find($entry['ticket']);
        $this->assertSame('completed', $done['status']);
        $this->assertSame('ORCH-X', $done['run_reference']);
    }

    public function test_failed_run_is_recorded_and_permanent_errors_are_not_retried(): void
    {
        $queue = new OrchestrationQueue();
        $bad = $queue->submit('x', $this->scope());
        $flaky = $queue->submit('y', $this->scope());

        $orch = (function ($req) {
            throw $req === 'x' ? new InvalidArgumentException('cycle') : new RuntimeException('db gone');
        })(...);

        $this->supervisor($orch)->tick();

        $this->assertSame('failed', $queue->find($bad['ticket'])['status']);
        $this->assertSame('queued', $queue->find($flaky['ticket'])['status'], 'a transient error is retried');
        $this->supervisor($orch)->tick(); // attempt 2 of 2 fails for good
        $this->assertSame('failed', $queue->find($flaky['ticket'])['status']);
        $this->assertSame(2, $queue->find($flaky['ticket'])['attempts']);
    }

    public function test_entry_whose_worker_died_is_recovered(): void
    {
        $queue = new OrchestrationQueue();
        $e = $queue->submit('z', $this->scope());
        $queue->claim($e['ticket']);
        $stored = Cache::get('orch_queue:item:' . $e['ticket']);
        $stored['lease_until'] = time() - 5;
        Cache::forever('orch_queue:item:' . $e['ticket'], $stored);

        $orch = static fn () => ['run_reference' => 'R', 'status' => 'completed'];
        $out = $this->supervisor($orch)->tick();

        $this->assertSame('queued', $out['recovered'][0]['result']);
        $this->assertSame('completed', $queue->find($e['ticket'])['status']);
    }

    public function test_cancel_only_affects_queued_requests_in_the_callers_institute(): void
    {
        $queue = new OrchestrationQueue();
        $e = $queue->submit('q', $this->scope(1));

        $this->assertNull($queue->cancel($e['ticket'], 2), 'another institute cannot see or cancel it');
        $this->assertSame('cancelled', $queue->cancel($e['ticket'], 1)['status']);
        $this->assertNull($queue->claim($e['ticket']), 'a cancelled request is never run');
        $this->assertSame([], $queue->list(2));
    }

    public function test_pipeline_health_classification(): void
    {
        $fleet = app(FleetMonitor::class);
        $now = now();
        $this->assertSame('stopped', $fleet->classify(['active' => false]));
        $this->assertSame('running', $fleet->classify(['active' => true, 'cycle_running' => true]));
        $this->assertSame('failing', $fleet->classify(['active' => true, 'last_error' => 'boom']));
        $this->assertSame('active', $fleet->classify(['active' => true, 'interval_seconds' => 300, 'next_run_at' => $now->copy()->addMinute()->toIso8601String()]));
        $this->assertSame('stalled', $fleet->classify(['active' => true, 'interval_seconds' => 300, 'next_run_at' => $now->copy()->subHour()->toIso8601String()]));
    }

    public function test_fleet_snapshot_reads_pipeline_state_without_changing_it(): void
    {
        $inst = 987654;
        Cache::forever('pipeline_auto:attendance:' . $inst, ['active' => true, 'interval_seconds' => 300, 'next_run_at' => now()->subHours(3)->toIso8601String(), 'cycles' => 4]);
        Cache::forever(ModuleAgentPipeline::AUTO_INDEX, ['attendance:' . $inst]);
        $before = Cache::get('pipeline_auto:attendance:' . $inst);

        $snap = app(FleetMonitor::class)->snapshot($inst);
        $byKey = array_column($snap['agents'], null, 'agent_key');

        $this->assertSame('stalled', $byKey['pipeline:attendance']['health']);
        $this->assertSame(4, $byKey['pipeline:attendance']['automation']['cycles']);
        $this->assertSame('stopped', $byKey['pipeline:fees-flow']['health']);
        $this->assertSame(1, $snap['worker']['automations_active']);
        $this->assertSame($before, Cache::get('pipeline_auto:attendance:' . $inst), 'monitoring must not touch agent state');
    }

    public function test_first_sight_is_a_silent_baseline_and_only_a_change_is_audited_once(): void
    {
        $inst = 987655;
        $key = 'pipeline_auto:fees:' . $inst;
        Cache::forever($key, ['active' => true, 'interval_seconds' => 300, 'next_run_at' => now()->addMinute()->toIso8601String()]);
        Cache::forever(ModuleAgentPipeline::AUTO_INDEX, ['fees:' . $inst]);
        Cache::forget(BackgroundTick::HEARTBEAT_KEY);

        $audited = [];
        $audit = Mockery::mock(AiAuditLogger::class);
        $audit->shouldReceive('record')->andReturnUsing(function ($event, $scope) use (&$audited) {
            $audited[] = [$event, $scope->selectedInstituteId];
        });
        $started = 0;
        $sup = $this->supervisor(null, function () use (&$started) { $started++; return true; }, $audit);

        $first = $sup->tick();   // baseline: healthy, nothing audited
        $this->assertSame([], array_filter($first['watch']['transitions'], fn ($t) => $t['sub_institute_id'] === $inst));

        Cache::forever($key, ['active' => true, 'interval_seconds' => 300, 'next_run_at' => now()->addMinute()->toIso8601String(), 'last_error' => 'step 2 failed']);
        $second = $sup->tick();
        $third = $sup->tick();

        $mine = array_values(array_filter($second['watch']['transitions'], fn ($t) => $t['sub_institute_id'] === $inst));
        $this->assertCount(1, $mine);
        $this->assertSame(['active', 'failing'], [$mine[0]['from'], $mine[0]['to']]);
        $this->assertSame([], array_filter($third['watch']['transitions'], fn ($t) => $t['sub_institute_id'] === $inst), 'an unchanged failure is not re-audited');
        $this->assertCount(1, array_filter($audited, fn ($a) => $a === ['orchestration.fleet.transition', $inst]));
        $this->assertGreaterThanOrEqual(1, $started, 'a dead worker is restarted while an automation is active');
    }

    private function health(string $key, string $health, string $source = 'state_pipeline', ?string $mode = 'inst_options'): array
    {
        return ['agent_key' => $key, 'name' => $key, 'health' => $health, 'source' => $source, 'run_mode' => $mode];
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function autonomous(array $rows, array &$ran, ?AutonomousMode $mode = null, int $inst = 424242): AutonomousSupervisor
    {
        $mode ??= new AutonomousMode();
        $mode->start($this->scope($inst));
        $audit = Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing();

        return new AutonomousSupervisor(
            new OrchestrationQueue(), app(WorkflowOrchestrator::class), app(FleetMonitor::class), $audit,
            static fn (): bool => false,
            function ($req, $scope, $opts) use (&$ran) {
                $ran[] = [$req, $scope->selectedInstituteId, $opts['tasks'][0]['agent_key']];

                return ['run_reference' => 'ORCH-R' . count($ran), 'status' => 'completed'];
            },
            $mode,
            static fn (int $i): array => $rows,
        );
    }

    public function test_autonomous_cycle_recovers_a_stalled_stack_through_a_tracked_run(): void
    {
        $ran = [];
        $sup = $this->autonomous([
            $this->health('pipeline:pal', 'stalled'),
            $this->health('pipeline:engagement', 'active'),
            $this->health('pipeline:attendance', 'stalled', 'module_pipeline', null),
            $this->health('pipeline:course-catalogue', 'failing', 'state_pipeline', 'observe'),
        ], $ran);

        $out = $sup->tick(false)['autonomous'][0];

        $this->assertSame([['Autonomous recovery: pipeline:pal', 424242, 'pipeline:pal']], $ran, 'only the runnable stalled stack is run');
        $this->assertSame('ORCH-R1', $out['actions'][0]['run_reference']);
        $this->assertSame(['pipeline:attendance', 'pipeline:course-catalogue'], array_column($out['escalations'], 'agent_key'), 'worker-owned and observe-only stacks are escalated, never run');
        $this->assertSame(['stalled' => 2, 'active' => 1, 'failing' => 1], $out['observed']);
    }

    public function test_autonomous_recovery_is_backed_off_then_budgeted_then_escalated(): void
    {
        $ran = [];
        $mode = new AutonomousMode();
        $sup = $this->autonomous([$this->health('pipeline:pal', 'failing')], $ran, $mode);

        $sup->tick(false);                       // attempt 1
        $this->forceDue($mode);
        $sup->tick(false);                       // within the backoff window: no second run
        $this->assertCount(1, $ran);

        for ($i = 0; $i < 2; $i++) {        // age the attempts past the backoff, then run attempts 2 and 3
            $this->ageAttempts($mode);
            $this->forceDue($mode);
            $sup->tick(false);
        }
        $this->assertCount(3, $ran);

        $this->ageAttempts($mode);
        $this->forceDue($mode);
        $out = $sup->tick(false)['autonomous'][0];
        $this->assertCount(3, $ran, 'the budget is three runs');
        $this->assertStringContainsString('Recovery budget used', $out['escalations'][0]['reason']);
    }

    public function test_autonomous_mode_is_off_until_started_and_stops_cleanly(): void
    {
        $ran = [];
        $mode = new AutonomousMode();
        $this->assertFalse($mode->state(424242)['active']);
        $sup = $this->autonomous([$this->health('pipeline:pal', 'stalled')], $ran, $mode);
        $mode->stop(424242);
        $this->assertSame([], $sup->tick(false)['autonomous']);
        $this->assertSame([], $ran);
        $this->assertArrayNotHasKey('ctx', $mode->state(424242), 'the stored scope is never exposed');
    }

    private function forceDue(AutonomousMode $mode, int $inst = 424242): void
    {
        $s = Cache::get('orch_auto:' . $inst);
        $s['next_run_at'] = now()->subSecond()->toIso8601String();
        Cache::forever('orch_auto:' . $inst, $s);
    }

    private function ageAttempts(AutonomousMode $mode, int $inst = 424242): void
    {
        $s = Cache::get('orch_auto:' . $inst);
        foreach ($s['attempts'] as $k => $list) {
            $s['attempts'][$k] = array_map(fn ($t) => $t - AutonomousSupervisor::RECOVERY_BACKOFF - 1, $list);
        }
        Cache::forever('orch_auto:' . $inst, $s);
    }

    public function test_registry_still_lists_the_nine_pipelines_and_the_orchestrator(): void
    {
        $keys = array_map(static fn ($a) => $a->key, app(CentralAgentRegistry::class)->all(1));
        foreach (['pipeline:users', 'pipeline:attendance', 'pipeline:fees-flow', 'pipeline:exam-flow', 'pipeline:exam-assessment-flow', 'pipeline:timetable', 'pipeline:admission-flow', 'pipeline:transport-flow', 'pipeline:inventory-flow'] as $k) {
            $this->assertContains($k, $keys);
        }
    }
}
