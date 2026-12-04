<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\AutonomousMode;
use App\Domain\AI\Orchestration\AutonomousSupervisor;
use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\Support\AiAuditLogger;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * Recovery of the nine worker-owned pipelines. Array cache and stubbed closures: no database write, nothing is run.
 */
class PipelineRecoveryTest extends TestCase
{
    private const INST = 515151;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    /** @return array{0: AutonomousSupervisor, 1: AutonomousMode, 2: object} */
    private function build(array $row, array $diag, bool $workerAlive): array
    {
        $log = (object) ['workers' => 0, 'repairs' => 0, 'runs' => 0];
        $mode = new AutonomousMode();
        $mode->start(new McpRequestContext(7, 'admin', self::INST, [self::INST], 1, 1, 2025, null, true, false));

        $sup = new AutonomousSupervisor(
            new OrchestrationQueue(), app(WorkflowOrchestrator::class), app(FleetMonitor::class),
            Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing(),
            function () use ($log) { $log->workers++; return true; },
            function () use ($log) { $log->runs++; return ['status' => 'completed']; },
            $mode,
            static fn (int $i): array => [$row],
            static fn (int $i, string $k): ?array => $diag,
            function () use ($log) { $log->repairs++; return true; },
            static fn (): bool => $workerAlive,
        );

        return [$sup, $mode, $log];
    }

    private function row(string $health, array $auto = [], ?string $detail = null): array
    {
        return ['agent_key' => 'pipeline:exam-flow', 'name' => 'Exam Flow Pipeline', 'health' => $health, 'source' => 'module_pipeline', 'run_mode' => null,
            'detail' => $detail, 'automation' => $auto + ['interval_seconds' => 300, 'next_run_at' => now()->subHour()->toIso8601String()]];
    }

    private function cycle(AutonomousSupervisor $sup, AutonomousMode $mode): array
    {
        $s = Cache::get('orch_auto:' . self::INST);
        $s['next_run_at'] = now()->subSecond()->toIso8601String();
        Cache::forever('orch_auto:' . self::INST, $s);

        return $sup->tick(false)['autonomous'][0];
    }

    public function test_pipeline_missing_from_the_schedule_index_is_repaired_once_then_waits(): void
    {
        [$sup, $mode, $log] = $this->build($this->row('stalled'), ['active' => true, 'has_credentials' => true, 'indexed' => false], true);

        $out = $this->cycle($sup, $mode);
        $this->assertSame('repair_schedule_index', $out['actions'][0]['action']);
        $this->assertSame(1, $log->repairs);
        $this->assertSame(0, $log->runs, 'the orchestrator never runs a worker-owned pipeline');

        $again = $this->cycle($sup, $mode);
        $this->assertSame([], $again['actions'], 'backoff: it gives the worker time to pick it up');
        $this->assertSame(1, $log->repairs);
    }

    public function test_dead_worker_is_restarted_for_a_stalled_pipeline(): void
    {
        [$sup, $mode, $log] = $this->build($this->row('stalled'), ['active' => true, 'has_credentials' => true, 'indexed' => true], false);

        $out = $this->cycle($sup, $mode);
        $this->assertSame('restart_worker', $out['actions'][0]['action']);
        $this->assertGreaterThanOrEqual(1, $log->workers);
        $this->assertSame(0, $log->runs);
    }

    public function test_pipeline_without_stored_credentials_is_escalated_not_touched(): void
    {
        [$sup, $mode, $log] = $this->build($this->row('stalled'), ['active' => true, 'has_credentials' => false, 'indexed' => true], true);

        $out = $this->cycle($sup, $mode);
        $this->assertSame([], $out['actions']);
        $this->assertStringContainsString('Stop, then Start', $out['escalations'][0]['reason']);
        $this->assertSame([0, 0, 0], [$log->workers, $log->repairs, $log->runs]);
    }

    public function test_live_worker_gets_time_to_catch_up_then_the_stall_is_escalated(): void
    {
        $diag = ['active' => true, 'has_credentials' => true, 'indexed' => true];
        [$sup, $mode] = $this->build($this->row('stalled', ['next_run_at' => now()->subMinutes(30)->toIso8601String()]), $diag, true);
        $out = $this->cycle($sup, $mode);
        $this->assertSame([], $out['actions']);
        $this->assertSame([], $out['escalations'], 'busy with another cycle: wait');

        Cache::flush();
        [$sup, $mode] = $this->build($this->row('stalled', ['next_run_at' => now()->subHours(6)->toIso8601String()]), $diag, true);
        $out = $this->cycle($sup, $mode);
        $this->assertStringContainsString('Check the worker log', $out['escalations'][0]['reason']);
    }

    public function test_failing_pipeline_retries_itself_and_is_escalated_only_after_three_checks(): void
    {
        [$sup, $mode, $log] = $this->build($this->row('failing', [], 'step 2 failed'), ['active' => true, 'has_credentials' => true, 'indexed' => true], true);

        $this->assertSame([], $this->cycle($sup, $mode)['escalations']);
        $this->assertSame([], $this->cycle($sup, $mode)['escalations']);
        $third = $this->cycle($sup, $mode);
        $this->assertStringContainsString('step 2 failed', $third['escalations'][0]['reason']);
        $this->assertSame([0, 0, 0], [$log->workers, $log->repairs, $log->runs]);
    }

    public function test_a_recovered_pipeline_resets_its_failure_count(): void
    {
        [$sup, $mode] = $this->build($this->row('failing', [], 'x'), ['active' => true, 'has_credentials' => true, 'indexed' => true], true);
        $this->cycle($sup, $mode);
        $this->cycle($sup, $mode);
        $this->assertSame(2, Cache::get('orch_fleet:failing:' . self::INST . ':pipeline:exam-flow'));

        [$healthy] = $this->build($this->row('active'), ['active' => true, 'has_credentials' => true, 'indexed' => true], true);
        $healthy->tick(false);
        $s = Cache::get('orch_auto:' . self::INST);
        $s['next_run_at'] = now()->subSecond()->toIso8601String();
        Cache::forever('orch_auto:' . self::INST, $s);
        $healthy->tick(false);
        $this->assertNull(Cache::get('orch_fleet:failing:' . self::INST . ':pipeline:exam-flow'));
    }

    public function test_preview_reports_the_repair_it_would_make_and_changes_nothing(): void
    {
        $inst = self::INST;
        Cache::forever('pipeline_auto:exam:' . $inst, ['active' => true, 'interval_seconds' => 300, 'next_run_at' => now()->subHours(3)->toIso8601String(),
            'ctx' => ['user' => 7, 'role' => 'admin', 'profile' => 1, 'client' => 1, 'term' => null]]);
        Cache::forget(ModuleAgentPipeline::AUTO_INDEX);
        $before = Cache::get('pipeline_auto:exam:' . $inst);

        $sup = new AutonomousSupervisor(
            new OrchestrationQueue(), app(WorkflowOrchestrator::class), app(FleetMonitor::class), Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing(),
            null, null, new AutonomousMode(), null, null, null, static fn (): bool => true,
        );
        $preview = $sup->preview($inst);
        $row = array_column($preview['watching'], null, 'agent_key')['pipeline:exam-flow'];

        $this->assertSame('stalled', $row['health']);
        $this->assertSame('would_repair', $row['plan']);
        $this->assertStringContainsString('schedule index', $row['note']);
        $this->assertSame($before, Cache::get('pipeline_auto:exam:' . $inst));
        $this->assertNull(Cache::get(ModuleAgentPipeline::AUTO_INDEX), 'a preview repairs nothing');
        $this->assertSame([], (new AutonomousMode())->attempts($inst, 'pipeline:exam-flow', 21600));
    }

    public function test_real_pipeline_diagnosis_and_index_repair_touch_nothing_else(): void
    {
        $inst = self::INST;
        $state = ['active' => true, 'interval_seconds' => 120, 'next_run_at' => now()->subHours(2)->toIso8601String(),
            'ctx' => ['user' => 7, 'role' => 'admin', 'profile' => 1, 'client' => 1, 'term' => null], 'options' => ['limit' => 5], 'cycles' => 9];
        Cache::forever('pipeline_auto:attendance:' . $inst, $state);
        Cache::forget(ModuleAgentPipeline::AUTO_INDEX);

        $fleet = app(FleetMonitor::class);
        $this->assertSame(['active' => true, 'has_credentials' => true, 'indexed' => false], $fleet->diagnosePipeline('pipeline:attendance', $inst));

        $this->assertTrue($fleet->repairPipelineIndex('pipeline:attendance', $inst));
        $this->assertContains('attendance:' . $inst, Cache::get(ModuleAgentPipeline::AUTO_INDEX));
        $this->assertSame($state, Cache::get('pipeline_auto:attendance:' . $inst), 'interval, options, credentials and schedule are unchanged');
        $this->assertTrue($fleet->diagnosePipeline('pipeline:attendance', $inst)['indexed']);

        Cache::forever('pipeline_auto:attendance:' . $inst, ['active' => false] + $state);
        $this->assertFalse($fleet->repairPipelineIndex('pipeline:attendance', $inst), 'a stopped automation is never put back on');
        $this->assertNull($fleet->diagnosePipeline('pipeline:not-a-pipeline', $inst));
    }
}
