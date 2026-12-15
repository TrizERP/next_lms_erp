<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\AutonomousMode;
use App\Domain\AI\Orchestration\AutonomousSupervisor;
use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\Support\AiAuditLogger;
use App\Mcp\ToolRegistry;
use App\Services\AI\Pipeline\Concerns\ReportsOpaqueCycle;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * An EXISTING module automation (the real ModuleAgentPipeline start/cycle/lease/runStep code, with three scripted
 * agents) reports its own cycle to the orchestrator, and a cut-off cycle is continued from the stage it stopped at.
 * Throwaway in-memory SQLite + array cache; no shared database, no agent, no message.
 */
final class ExistingAutomationRuntimeInMemoryTest extends TestCase
{
    private const INST = 259;

    private \Illuminate\Foundation\Application $app;
    private ScriptedPipeline $p;
    private McpRequestContext $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 4));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->app = $app;
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'This test must never touch the shared database.');
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->integer('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });

        $this->ctx = new McpRequestContext(7, 'admin', self::INST, [self::INST], null, null, 2025, null, true, false);
        $this->p = new ScriptedPipeline(Mockery::mock(ToolRegistry::class));
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    /** Start the automation and run stages 1..$upTo exactly as a worker would, then stop (the worker "dies"). */
    private function runUntil(int $upTo): string
    {
        $this->p->startAuto(self::INST, $this->ctx, 60, ['persist' => false]);
        $runId = null;
        for ($n = 1; $n <= $upTo; $n++) {
            $r = $this->p->runStep(self::INST, $this->ctx, $n, ['auto' => true, 'persist' => false] + ($runId ? ['run_id' => $runId] : []));
            $this->assertTrue($r['success'], json_encode($r));
            $runId = $r['run_id'];
        }
        // A worker that dies mid-cycle leaves its lease behind; model that.
        return $runId;
    }

    private function ageProgress(int $seconds): void
    {
        $key = 'orch_cycle_progress:' . md5(ScriptedPipeline::class) . ':' . self::INST;
        $m = Cache::get($key);
        $m['at'] = time() - $seconds;
        Cache::put($key, $m, 7200);
        // Time passed: the dead worker's 15-minute lease has run out too (a live one would still be held).
        $autoKey = 'pipeline_auto:scripted:' . self::INST;
        $auto = Cache::get($autoKey);
        $auto['lease']['until'] = time() - 1;
        Cache::forever($autoKey, $auto);
    }

    public function test_a_cycle_in_flight_reports_its_real_stages_and_who_is_next(): void
    {
        $this->runUntil(2);
        $x = $this->p->runtimeProgress(self::INST);

        $this->assertTrue($x['active_cycle']);
        $this->assertSame(['completed', 'completed', 'running'], array_column($x['stages'], 'status'));
        $this->assertSame('Third agent', $x['next_agent']);
        $this->assertSame(2, $x['completed']);
        $this->assertFalse($x['interrupted'], 'a stage that finished a moment ago is not an interruption');
        $this->assertTrue($x['running']);
    }

    public function test_a_cycle_idle_past_the_longest_stage_is_interrupted_and_a_fresh_one_is_not_resumed(): void
    {
        $this->runUntil(2);

        $fresh = $this->p->resumeInterruptedCycle(self::INST);
        $this->assertFalse($fresh['resumed']);
        $this->assertSame([1 => 1, 2 => 1], $this->p->calls, 'nothing was run');

        $this->ageProgress(ModuleAgentPipeline::STALE_STAGE_SECONDS + 60);
        $x = $this->p->runtimeProgress(self::INST);
        $this->assertTrue($x['interrupted']);
        $this->assertSame(['completed', 'completed', 'interrupted'], array_column($x['stages'], 'status'));
        $this->assertTrue($x['can_resume']);
    }

    public function test_resume_continues_at_the_stopped_stage_without_repeating_work_and_the_next_cycle_can_start(): void
    {
        $this->runUntil(2);
        $this->ageProgress(ModuleAgentPipeline::STALE_STAGE_SECONDS + 60);

        $out = $this->p->resumeInterruptedCycle(self::INST);

        $this->assertTrue($out['resumed']);
        $this->assertSame(3, $out['from_stage']);
        $this->assertSame([3], $out['stages_run']);
        $this->assertTrue($out['finished']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $this->p->calls, 'stages 1 and 2 were not executed again');

        $auto = $this->p->autoState(self::INST);
        $this->assertSame('completed', $auto['last_cycle_status']);
        $this->assertFalse($auto['cycle_running'], 'the lease is released so the normal schedule continues');
        $this->assertNotNull($auto['next_run_at']);
        $x = $this->p->runtimeProgress(self::INST);
        $this->assertFalse($x['interrupted']);
        $this->assertSame(['completed', 'completed', 'completed'], array_column($x['stages'], 'status'));

        $again = $this->p->resumeInterruptedCycle(self::INST);
        $this->assertFalse($again['resumed'], 'a finished cycle is never resumed twice');
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $this->p->calls);
    }

    public function test_a_stage_that_fails_on_resume_is_reported_and_nothing_else_runs(): void
    {
        $this->runUntil(1);
        $this->ageProgress(ModuleAgentPipeline::STALE_STAGE_SECONDS + 60);
        $this->p->failAt = 2;

        $out = $this->p->resumeInterruptedCycle(self::INST);

        $this->assertTrue($out['resumed']);
        $this->assertFalse($out['ok']);
        $this->assertSame([], $out['stages_run']);
        $this->assertArrayNotHasKey(3, $this->p->calls);
        $this->assertSame('failed', $this->p->autoState(self::INST)['last_cycle_status']);
    }

    public function test_a_stopped_automation_is_never_resumed(): void
    {
        $this->runUntil(2);
        $this->ageProgress(ModuleAgentPipeline::STALE_STAGE_SECONDS + 60);
        $this->p->stopAuto(self::INST, $this->ctx);

        $out = $this->p->resumeInterruptedCycle(self::INST);
        $this->assertFalse($out['resumed']);
        $this->assertSame([1 => 1, 2 => 1], $this->p->calls);
    }

    // ---------------------------------------------------------------------------------------- supervisor

    /** @return array{0: AutonomousSupervisor, 1: object} */
    private function supervisor(array $row): array
    {
        $log = (object) ['resumed' => 0];
        $mode = new AutonomousMode();
        $mode->start($this->ctx);
        $make = static fn (string $c) => (new \ReflectionClass($c))->newInstanceWithoutConstructor();
        $sup = new AutonomousSupervisor(
            $make(OrchestrationQueue::class), $make(WorkflowOrchestrator::class), $make(FleetMonitor::class),
            Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing(),
            fn () => true, fn () => ['status' => 'completed'], $mode,
            static fn (int $i): array => [$row], static fn (int $i, string $k): ?array => ['active' => true, 'has_credentials' => true, 'indexed' => true],
            fn () => true, static fn (): bool => true, null,
            function (int $inst, string $key) use ($log): array { $log->resumed++; return $this->p->resumeInterruptedCycle($inst); }
        );

        return [$sup, $log];
    }

    private function cycle(AutonomousSupervisor $sup): array
    {
        $m = new \ReflectionMethod($sup, 'cycle');

        return $m->invoke($sup, self::INST, $this->ctx);
    }

    public function test_the_supervisor_resumes_an_interrupted_cycle_once_and_then_leaves_it_alone(): void
    {
        $this->runUntil(2);
        $this->ageProgress(ModuleAgentPipeline::STALE_STAGE_SECONDS + 60);
        $row = ['agent_key' => 'pipeline:scripted', 'name' => 'Scripted', 'health' => 'stalled', 'source' => 'module_pipeline', 'run_mode' => null, 'detail' => null,
            'execution' => $this->p->runtimeProgress(self::INST), 'automation' => ['interval_seconds' => 60, 'next_run_at' => now()->subHour()->toIso8601String()]];
        [$sup, $log] = $this->supervisor($row);

        $out = $this->cycle($sup);

        $this->assertSame('resume_cycle', $out['actions'][0]['action']);
        $this->assertSame('done', $out['actions'][0]['status']);
        $this->assertSame(3, $out['actions'][0]['from_stage']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $this->p->calls);

        $again = $this->cycle($sup);
        $this->assertSame([], $again['actions'], 'back-off: no second resume right away');
        $this->assertSame(1, $log->resumed);
    }

    public function test_an_interrupted_cycle_with_no_stored_starter_is_escalated_not_touched(): void
    {
        $row = ['agent_key' => 'pipeline:scripted', 'name' => 'Scripted', 'health' => 'stalled', 'source' => 'module_pipeline', 'run_mode' => null, 'detail' => null,
            'execution' => ['interrupted' => true, 'can_resume' => false, 'current_stage' => 3, 'total' => 3, 'next_agent' => 'Third agent', 'idle_seconds' => 1500],
            'automation' => ['interval_seconds' => 60, 'next_run_at' => now()->subHour()->toIso8601String()]];
        [$sup, $log] = $this->supervisor($row);

        $out = $this->cycle($sup);

        $this->assertSame([], $out['actions']);
        $this->assertStringContainsString('Stop, then Start', $out['escalations'][0]['reason']);
        $this->assertSame(0, $log->resumed);
    }

    // ------------------------------------------------------------------------------------------ admin input

    public function test_a_missing_academic_year_pauses_the_automation_and_the_answer_lets_its_own_cycle_continue(): void
    {
        $this->p->needYear = true;
        $this->p->startAuto(self::INST, $this->ctx, 60, ['persist' => false]);
        $r = $this->p->runAutoCycle(self::INST);
        $this->assertFalse($r['success']);

        $x = $this->p->runtimeProgress(self::INST);
        $this->assertSame('academic_year', $x['pending_input']['field']);
        $this->assertSame('missing_input', $x['last_outcome']['diagnosis']['cause']);
        $this->assertSame([], $this->p->calls, 'no agent ran with the missing input');
        $this->assertSame(0, $this->p->autoState(self::INST)['cycles'], 'the existing schedule and cycle count were not touched');

        $this->assertFalse($this->p->answerAutoInput(self::INST, 'academic_year', 'abc')['saved'], 'invalid input is refused');
        $this->assertFalse($this->p->answerAutoInput(self::INST, 'standard_id', '5')['saved'], 'only the asked field is accepted');
        $this->assertSame([], $this->p->calls);

        $this->assertTrue($this->p->answerAutoInput(self::INST, 'academic_year', '2025')['saved']);
        $this->assertNull($this->p->runtimeProgress(self::INST)['pending_input']);

        $again = $this->p->runAutoCycle(self::INST);   // exactly what the existing scheduler runs
        $this->assertTrue($again['success'] ?? false);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $this->p->calls);
        $this->assertSame('completed', $this->p->autoState(self::INST)['last_cycle_status']);
        $this->assertFalse($this->p->answerAutoInput(self::INST, 'academic_year', '2025')['saved'], 'nothing is waiting any more');
    }

    public function test_an_answer_for_an_automation_that_is_not_waiting_is_refused(): void
    {
        $this->p->startAuto(self::INST, $this->ctx, 60, ['persist' => false]);
        $this->assertFalse($this->p->answerAutoInput(self::INST, 'academic_year', '2025')['saved']);
    }

    // ---------------------------------------------------------------------- single-call automations

    public function test_a_single_call_automation_reports_a_real_cycle_and_the_stages_the_module_returned(): void
    {
        $o = new OpaqueStack();
        $o->onRun = function () use ($o): void {
            $x = $o->runtimeProgress(self::INST);
            $this->assertTrue($x['running']);
            $this->assertTrue($x['opaque']);
            $this->assertSame([], $x['stages'], 'the stage it is on is not known, so none is shown');
        };

        $result = $o->runPipeline(self::INST);

        $this->assertSame('completed', $result['status'], 'the module result is returned untouched');
        $x = $o->runtimeProgress(self::INST);
        $this->assertFalse($x['active_cycle']);
        $this->assertSame(2, $x['last_cycle']['completed']);
        $this->assertSame(['Reader', 'Drafter'], array_column($x['last_cycle']['stages'], 'name'));
        $this->assertFalse($x['can_resume']);
    }

    public function test_a_single_call_cycle_that_throws_is_recorded_as_failed_and_the_error_still_propagates(): void
    {
        $o = new OpaqueStack();
        $o->boom = true;
        try {
            $o->runPipeline(self::INST);
            $this->fail('the module error must still reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('model down', $e->getMessage());
        }
        $x = $o->runtimeProgress(self::INST);
        $this->assertSame('failed', $x['last_cycle']['status']);
        $this->assertSame('model down', $x['last_cycle']['error']);
        $this->assertFalse($x['running']);
    }

    public function test_a_single_call_cycle_that_never_ended_is_reported_as_possibly_abandoned_not_resumable(): void
    {
        $o = new OpaqueStack();
        $key = 'orch_opaque_cycle:' . md5(OpaqueStack::class) . ':' . self::INST;
        Cache::put($key, ['run_id' => 'x', 'status' => 'executing', 'started_at' => now()->toIso8601String(), 'at' => time() - 60], 7200);
        $this->assertTrue($o->runtimeProgress(self::INST)['running'], 'a cycle that began a minute ago is healthy, however slow');

        Cache::put($key, ['run_id' => 'x', 'status' => 'executing', 'started_at' => now()->toIso8601String(), 'at' => time() - ReportsOpaqueTrait::STALE - 60], 7200);
        $x = $o->runtimeProgress(self::INST);
        $this->assertTrue($x['interrupted']);
        $this->assertFalse($x['running']);
        $this->assertFalse($x['can_resume']);
        $this->assertNotEmpty($x['resume_note']);
    }

    public function test_a_module_lock_result_does_not_overwrite_another_cycles_record_and_a_running_cycle_is_not_clobbered(): void
    {
        $o = new OpaqueStack();
        $o->locked = true;
        $this->assertSame('locked', $o->runPipeline(self::INST)['status']);
        $this->assertNull($o->runtimeProgress(self::INST)['last_cycle'], 'a refused call recorded nothing');

        $key = 'orch_opaque_cycle:' . md5(OpaqueStack::class) . ':' . self::INST;
        Cache::put($key, ['run_id' => 'live', 'status' => 'executing', 'started_at' => now()->toIso8601String(), 'at' => time()], 7200);
        $o->locked = false;
        $o->runPipeline(self::INST);
        $this->assertSame('live', Cache::get($key)['run_id'], 'the in-flight cycle keeps its own record');
    }

    public function test_the_supervisor_leaves_a_single_call_automation_to_its_own_schedule_and_never_pretends_to_resume_it(): void
    {
        $row = ['agent_key' => 'pipeline:opaque', 'name' => 'Opaque', 'health' => 'stalled', 'source' => 'state_pipeline', 'run_mode' => 'inst_options', 'detail' => null,
            'execution' => ['interrupted' => true, 'opaque' => true, 'can_resume' => false, 'current_stage' => null, 'total' => 0, 'idle_seconds' => 4000],
            'automation' => ['interval_seconds' => 60, 'next_run_at' => now()->subHour()->toIso8601String()]];
        [$sup, $log] = $this->supervisor($row);

        $out = $this->cycle($sup);

        $this->assertSame(0, $log->resumed);
        $this->assertSame('recovery_run', $out['actions'][0]['action'], 'handled by the existing stalled-stack path, with its budget');
    }

    public function test_the_fees_stack_reports_an_approval_it_is_waiting_on_from_its_own_run_state(): void
    {
        $svc = (new \ReflectionClass(\App\Services\Fees\FeesAgentPipelineService::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod($svc, 'cyclePendingApproval');
        $a = $m->invoke($svc, ['run_id' => 'r1', 'payload_fingerprint' => str_repeat('a', 64), 'delivery' => ['outcome' => 'awaiting_approval'],
            'previews' => ['sms' => ['data' => ['recipient_count' => 3]], 'email' => ['data' => ['recipient_count' => 2]]]]);

        $this->assertSame(5, $a['recipients']);
        $this->assertSame(['sms', 'email'], $a['channels']);
        $this->assertSame('r1', $a['run_id']);
        $this->assertNull($m->invoke($svc, ['delivery' => ['outcome' => 'delivered']]), 'a delivered batch needs no approval');
        $this->assertNull($m->invoke($svc, []));
    }

    // ------------------------------------------------------------------- every real automation class

    /** @return array<string, array{0: string}> */
    public static function realPipelines(): array
    {
        $c = [
            \App\Services\AI\Users\UsersAgentPipelineService::class, \App\Services\AI\Attendance\AttendanceAgentPipelineService::class,
            \App\Services\AI\Fees\FeesSequencePipeline::class, \App\Services\AI\Exam\ExamSequencePipeline::class,
            \App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline::class, \App\Services\AI\Timetable\TimetableSequencePipeline::class,
            \App\Services\AI\Admission\AdmissionSequencePipeline::class, \App\Services\AI\Transport\TransportSequencePipeline::class,
            \App\Services\AI\Inventory\InventorySequencePipeline::class,
        ];

        return array_combine($c, array_map(static fn (string $x) => [$x], $c));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('realPipelines')]
    public function test_every_real_module_pipeline_reports_its_own_agents_in_their_real_order(string $class): void
    {
        /** @var ModuleAgentPipeline $svc */
        $svc = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $agents = $svc->agents();

        $x = $svc->runtimeProgress(self::INST);   // nothing is running: a real, empty answer, not an invented one

        $this->assertTrue($x['reported']);
        $this->assertFalse($x['active_cycle']);
        $this->assertSame([], $x['stages']);
        $this->assertSame(count($agents), $x['total'], "the stage count is the pipeline's own agent count");
        $m = new \ReflectionMethod($svc, 'cycleStageNames');
        $m->setAccessible(true);
        $this->assertSame(array_map(static fn (array $a) => $a['name'], array_values($agents)), array_values($m->invoke($svc)), 'names and order are the pipeline\'s own');
        $this->assertSame(range(1, count($agents)), array_keys($agents), 'stages are numbered 1..N in execution order');
    }

    public static function opaqueStacks(): array
    {
        $c = [
            \App\Services\Lms\PalAgentPipelineService::class, \App\Services\Lms\EngagementAgentPipelineService::class,
            \App\Services\Lms\CurriculumPlanningAgentPipelineService::class, \App\Services\Lms\ExamAssessmentAgentPipelineService::class,
            \App\Services\Lms\TeachLearnAgentPipelineService::class, \App\Services\Lms\CourseCatalogueHierarchyValidator::class,
            \App\Services\AI\Fees\FeesAgentPipelineService::class,
        ];

        return array_combine($c, array_map(static fn (string $x) => [$x], $c));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('opaqueStacks')]
    public function test_every_single_call_automation_is_wrapped_and_reports_honestly_when_idle(string $class): void
    {
        $svc = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $entry = $class === \App\Services\Lms\CourseCatalogueHierarchyValidator::class ? 'validateUnobserved' : 'runPipelineUnobserved';

        $this->assertTrue((new \ReflectionClass($class))->hasMethod($entry), "the module's own method is kept, unchanged, behind the wrapper");
        $x = $svc->runtimeProgress(self::INST);
        $this->assertTrue($x['reported']);
        $this->assertTrue($x['opaque']);
        $this->assertFalse($x['active_cycle']);
        $this->assertFalse($x['can_resume']);
        $this->assertNull($x['last_cycle']);
    }

    public function test_one_institute_never_sees_anothers_cycle(): void
    {
        $this->runUntil(2);

        $other = $this->p->runtimeProgress(999);
        $this->assertFalse($other['active_cycle']);
        $this->assertNull($other['run_id']);
        $this->assertFalse($this->p->resumeInterruptedCycle(999)['resumed']);
        $this->assertTrue($this->p->runtimeProgress(self::INST)['active_cycle']);
    }

    // ------------------------------------------------------------------- live stage reporting inside single-call cycles

    public function test_a_single_call_cycle_reports_each_of_its_own_agents_while_it_runs_in_the_modules_order(): void
    {
        $o = new OpaqueStack();
        $seen = [];
        $o->runStaged(self::INST, function (int $pass, int $step) use ($o, &$seen): void {
            $seen[$step] = $o->runtimeProgress(self::INST);
        });

        $a = $seen[1];
        $this->assertTrue($a['stage_reporting']);
        $this->assertTrue($a['running']);
        $this->assertSame(1, $a['current_stage']);
        $this->assertSame('Drafter', $a['next_agent']);
        $this->assertSame(0, $a['completed']);
        $this->assertSame(['running', 'waiting', 'waiting'], array_column($a['stages'], 'status'));
        $this->assertSame(['Reader', 'Drafter', 'Publisher'], array_column($a['stages'], 'name'), "the module's own order");
        $this->assertFalse($a['can_resume'], 'stage reporting is visibility, not a checkpoint');

        $b = $seen[2];
        $this->assertSame(['completed', 'running', 'waiting'], array_column($b['stages'], 'status'));
        $this->assertSame(5, $b['stages'][0]['duration_ms'], "the finished agent's own duration, not a guess");
        $this->assertNotNull($b['stages'][0]['finished_at']);
        $this->assertNotNull($b['stages'][1]['started_at']);
        $this->assertSame('Publisher', $b['next_agent']);
        $this->assertSame(1, $b['completed']);

        $c = $seen[3];
        $this->assertSame(['completed', 'completed', 'running'], array_column($c['stages'], 'status'));
        $this->assertNull($c['next_agent'], 'the last agent has no next agent');

        $done = $o->runtimeProgress(self::INST);
        $this->assertFalse($done['active_cycle']);
        $this->assertFalse($done['running']);
        $this->assertSame('completed', $done['last_cycle']['status']);
        $this->assertSame(3, $done['last_cycle']['completed'], 'once finished, the result is the one the module itself returned');
    }

    public function test_an_agent_that_failed_is_reported_failed_from_its_own_result_not_assumed_completed(): void
    {
        $o = new OpaqueStack();
        $seen = null;
        $o->runStaged(self::INST, function (int $pass, int $step) use ($o, &$seen): void {
            $step === 3 && $seen = $o->runtimeProgress(self::INST);
        }, failSecond: true);

        $this->assertSame(['completed', 'failed', 'running'], array_column($seen['stages'], 'status'));
    }

    public function test_a_sweep_that_moves_to_the_next_standard_restarts_the_agents_and_counts_the_pass(): void
    {
        $o = new OpaqueStack();
        $passes = [];
        $o->runStaged(self::INST, function (int $pass, int $step) use ($o, &$passes): void {
            $step === 1 && $passes[$pass] = $o->runtimeProgress(self::INST);
        }, passes: 2);

        $this->assertSame(1, $passes[1]['pass']);
        $this->assertSame(2, $passes[2]['pass']);
        $this->assertSame(['running', 'waiting', 'waiting'], array_column($passes[2]['stages'], 'status'), 'agents run again for the next standard');
    }

    public function test_stage_reports_outside_an_observed_cycle_or_from_a_cycle_that_does_not_own_the_record_change_nothing(): void
    {
        $o = new OpaqueStack();
        $o->poke(self::INST, 2);                                          // nothing is running
        $this->assertFalse($o->runtimeProgress(self::INST)['active_cycle']);
        $this->assertNull(Cache::get('orch_opaque_cycle:' . md5(OpaqueStack::class) . ':' . self::INST), 'no record is created');

        // Another cycle is genuinely in flight: this one runs as before and must not write into the other's record.
        $key = 'orch_opaque_cycle:' . md5(OpaqueStack::class) . ':' . self::INST;
        $other = ['run_id' => 'other-run', 'status' => 'executing', 'started_at' => now()->toIso8601String(), 'at' => time()];
        Cache::put($key, $other, 7200);
        $o->runStaged(self::INST);
        $this->assertSame($other, Cache::get($key), "the in-flight record is untouched");
    }

    public function test_stage_reports_are_per_institute(): void
    {
        $o = new OpaqueStack();
        $other = null;
        $o->runStaged(self::INST, function () use ($o, &$other): void {
            $other = $o->runtimeProgress(999);
        });
        $this->assertFalse($other['active_cycle']);
        $this->assertSame([], $other['stages']);
    }

    // ------------------------------------------------------------------- "running" must be a fact, not an old lease

    private function leaseWithNoRun(int $ageSeconds): void
    {
        Cache::forever('pipeline_auto:scripted:' . self::INST, ['active' => true, 'lease' => ['run_id' => 'x', 'until' => time() + 900 - $ageSeconds]]);
    }

    public function test_a_fresh_lease_with_no_stage_yet_is_starting_but_an_old_one_is_not_running(): void
    {
        $this->leaseWithNoRun(5);
        $fresh = $this->p->runtimeProgress(self::INST);
        $this->assertTrue($fresh['running']);
        $this->assertTrue($fresh['starting']);
        $this->assertFalse($fresh['active_cycle'], 'no stage has been recorded, so no cycle is claimed');

        $this->leaseWithNoRun(400);
        $old = $this->p->runtimeProgress(self::INST);
        $this->assertFalse($old['running'], 'an old lease alone proves nothing');
        $this->assertTrue($old['stale_lease']);
        $this->assertFalse($old['can_resume']);
    }

    public function test_a_slow_healthy_stage_holding_a_live_lease_is_still_running(): void
    {
        $runId = $this->runUntil(1);                                      // stage 2 would now be in flight on a live lease
        $this->assertNotNull($runId);
        $x = $this->p->runtimeProgress(self::INST);
        $this->assertTrue($x['running']);
        $this->assertFalse($x['interrupted']);
        $this->assertArrayNotHasKey('stale_lease', $x, 'the stale-lease verdict only applies when there is no run state at all');
    }

    public function test_recovery_in_progress_is_true_only_while_the_resume_actually_runs_then_false(): void
    {
        $this->runUntil(2);
        $this->ageProgress(900);
        $this->assertFalse($this->p->runtimeProgress(self::INST)['recovery_in_progress']);

        $during = null;
        $this->p->onExecute = function () use (&$during): void {
            $during = $this->p->runtimeProgress(self::INST)['recovery_in_progress'];
        };
        $r = $this->p->resumeInterruptedCycle(self::INST);

        $this->assertTrue($r['resumed']);
        $this->assertTrue($during, 'confirmed by the automation itself while its stage runs');
        $this->assertFalse($this->p->runtimeProgress(self::INST)['recovery_in_progress'], 'cleared as soon as the resume ends');
        $this->assertNull(Cache::get('orch_resume_active:' . md5(ScriptedPipeline::class) . ':' . self::INST));
    }

    // ------------------------------------------------------------------- the recovery view the Live tab reads

    private function row(array $o = []): array
    {
        return $o + ['agent_key' => 'pipeline:scripted', 'health' => 'stalled', 'source' => 'module_pipeline', 'execution' => [], 'automation' => ['last_error' => null], 'detail' => null];
    }

    public function test_a_healthy_agent_with_no_history_has_no_recovery_story(): void
    {
        $this->assertNull(FleetMonitor::recoveryView($this->row(['health' => 'active']), true, []));
    }

    public function test_a_stalled_pipeline_with_the_worker_down_is_a_recoverable_stop_not_a_failure(): void
    {
        $r = FleetMonitor::recoveryView($this->row(), false, []);

        $this->assertSame('worker_stopped', $r['cause']);
        $this->assertSame('eligible', $r['status']);
        $this->assertTrue($r['safe']);
        $this->assertStringContainsString('not running', $r['reason']);
        $this->assertStringContainsString('worker', $r['action']);
        // The same row with a live worker is NOT blamed on the worker.
        $this->assertNotSame('worker_stopped', FleetMonitor::recoveryView($this->row(), true, [])['cause']);
    }

    public function test_a_cut_off_cycle_is_eligible_when_it_can_resume_and_needs_a_person_when_it_cannot(): void
    {
        $x = ['interrupted' => true, 'can_resume' => true, 'current_stage' => 3, 'total' => 5, 'next_agent' => 'Third agent', 'completed' => 2,
            'stages' => [['name' => 'First agent', 'status' => 'completed'], ['name' => 'Second agent', 'status' => 'completed']]];
        $ok = FleetMonitor::recoveryView($this->row(['execution' => $x]), true, []);
        $this->assertSame('eligible', $ok['status']);
        $this->assertSame('Second agent', $ok['last_completed_stage']);
        $this->assertStringContainsString('not repeated', $ok['action']);

        $no = FleetMonitor::recoveryView($this->row(['execution' => ['can_resume' => false] + $x]), true, []);
        $this->assertSame('awaiting_admin', $no['status']);
        $this->assertFalse($no['safe']);
    }

    public function test_a_whole_cycle_automation_is_never_offered_a_mid_cycle_resume(): void
    {
        $r = FleetMonitor::recoveryView($this->row(['execution' => ['opaque' => true, 'interrupted' => true, 'can_resume' => false]]), true, []);

        $this->assertSame('required', $r['status']);
        $this->assertFalse($r['safe']);
        $this->assertStringContainsString('no stage checkpoint', $r['reason']);
        $this->assertStringContainsString('next cycle', $r['action']);
    }

    public function test_a_lease_with_no_progress_is_reported_as_no_progress_and_waits_for_the_lease_to_end(): void
    {
        $r = FleetMonitor::recoveryView($this->row(['execution' => ['stale_lease' => true, 'idle_seconds' => 600]]), true, []);

        $this->assertSame('no_progress', $r['cause']);
        $this->assertStringContainsString('10 min', $r['reason']);
    }

    public function test_a_missing_input_waits_for_the_admin_with_the_exact_question(): void
    {
        $r = FleetMonitor::recoveryView($this->row(['health' => 'failing', 'execution' => ['pending_input' => ['field' => 'academic_year', 'question' => 'Which academic year?', 'why' => 'w']]]), true, []);

        $this->assertSame('awaiting_admin', $r['status']);
        $this->assertSame('missing_input', $r['cause']);
        $this->assertSame('Which academic year?', $r['reason']);
    }

    public function test_recovery_is_in_progress_only_when_the_automation_says_so(): void
    {
        $this->assertSame('in_progress', FleetMonitor::recoveryView($this->row(['execution' => ['recovery_in_progress' => true]]), true, [])['status']);
        $this->assertNotSame('in_progress', FleetMonitor::recoveryView($this->row(['execution' => []]), true, [])['status']);
    }

    public function test_succeeded_needs_the_agent_to_be_healthy_again_and_failed_comes_from_the_supervisors_own_record(): void
    {
        $done = [['at' => '2026-12-10T10:00:00+00:00', 'actions' => [['agent_key' => 'pipeline:scripted', 'action' => 'resume_cycle', 'status' => 'done', 'from_stage' => 3, 'stages_run' => [3, 4, 5]]], 'escalations' => []]];
        $bad = [['at' => '2026-12-10T10:00:00+00:00', 'actions' => [['agent_key' => 'pipeline:scripted', 'action' => 'resume_cycle', 'status' => 'failed', 'error' => 'model down']], 'escalations' => []]];

        $this->assertSame('succeeded', FleetMonitor::recoveryView($this->row(['health' => 'active']), true, $done)['status']);
        $this->assertNotSame('succeeded', FleetMonitor::recoveryView($this->row(['health' => 'stalled']), true, $done)['status'], 'an action alone is not proof: the agent is still stalled');
        $this->assertSame('failed', FleetMonitor::recoveryView($this->row(['health' => 'stalled']), true, $bad)['status']);
        $this->assertSame(['resume_cycle'], array_column(FleetMonitor::recoveryView($this->row(['health' => 'active']), true, $done)['history'], 'action'));
    }

    public function test_only_the_agents_own_actions_and_escalations_appear_in_its_history(): void
    {
        $h = [['at' => 't1', 'actions' => [['agent_key' => 'pipeline:other', 'action' => 'restart_worker', 'status' => 'done'], ['agent_key' => 'pipeline:scripted', 'action' => 'restart_worker', 'status' => 'done']],
            'escalations' => [['agent_key' => 'pipeline:scripted', 'reason' => 'budget used']]]];
        $r = FleetMonitor::recoveryView($this->row(['health' => 'stalled']), true, $h);

        $this->assertCount(2, $r['history']);
        $this->assertSame(['restart_worker', 'escalated'], array_column($r['history'], 'action'));
    }

    public function test_every_real_module_pipeline_reports_a_resume_flag_and_a_lease_age_hook(): void
    {
        foreach (array_keys(self::realPipelines()) as $class) {
            $svc = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $x = $svc->runtimeProgress(self::INST);
            $this->assertArrayHasKey('recovery_in_progress', $x, $class);
            $this->assertFalse($x['recovery_in_progress'], $class);
        }
    }

    public static function stagedServices(): array
    {
        $c = [\App\Services\Lms\PalAgentPipelineService::class, \App\Services\Lms\EngagementAgentPipelineService::class,
            \App\Services\Lms\CurriculumPlanningAgentPipelineService::class, \App\Services\Lms\ExamAssessmentAgentPipelineService::class,
            \App\Services\Lms\TeachLearnAgentPipelineService::class];

        return array_combine($c, array_map(static fn (string $x) => [$x], $c));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stagedServices')]
    public function test_each_single_call_service_reports_exactly_its_own_three_agents_at_its_own_step_boundaries(string $class): void
    {
        $rc = new \ReflectionClass($class);
        $names = $rc->getReflectionConstant('CYCLE_AGENTS')->getValue();
        $src = (string) file_get_contents($rc->getFileName());

        $this->assertSame([1, 2, 3], array_keys($names));
        foreach ($names as $n => $name) {
            $this->assertStringContainsString("'agent_name' => '" . $name . "'", $src, "step {$n}: the reported name is the module's own agent name");
            $this->assertSame(1, preg_match_all('/\$this->reportStage\(\$subInstituteId, ' . $n . ', self::CYCLE_AGENTS, \$steps\);/', $src), "step {$n} is reported once, at its own boundary");
        }
        // The reports sit before each agent's own work, in order.
        $this->assertTrue(strpos($src, 'reportStage($subInstituteId, 1,') < strpos($src, 'reportStage($subInstituteId, 2,') && strpos($src, 'reportStage($subInstituteId, 2,') < strpos($src, 'reportStage($subInstituteId, 3,'));
        $this->assertTrue($rc->hasMethod('runPipelineUnobserved'), 'the original cycle method is unchanged behind the wrapper');
    }

    public function test_the_recovery_step_is_chosen_from_facts_resume_first_then_worker_and_never_for_a_whole_cycle_automation(): void
    {
        $cut = ['interrupted' => true, 'can_resume' => true];
        $this->assertSame('resume', FleetMonitor::recoveryAction($cut, false, 'module_pipeline'), 'continue the cycle before anything else');
        $this->assertSame('resume', FleetMonitor::recoveryAction($cut, true, 'module_pipeline'));
        $this->assertSame('start_worker', FleetMonitor::recoveryAction([], false, 'module_pipeline'));
        $this->assertSame('none', FleetMonitor::recoveryAction([], true, 'module_pipeline'), 'a live worker and nothing cut off: nothing to do');
        $this->assertSame('none', FleetMonitor::recoveryAction([], false, 'state_pipeline'), 'the worker does not drive state stacks');
        $this->assertSame('none', FleetMonitor::recoveryAction(['interrupted' => true, 'can_resume' => true, 'opaque' => true], true, 'state_pipeline'), 'no mid-cycle resume without a checkpoint');
        $this->assertSame('none', FleetMonitor::recoveryAction(['interrupted' => true, 'can_resume' => false], true, 'module_pipeline'), 'no stored starter: a person must act');
    }

    // ---- Recovery verification (isolated: pure functions + in-memory cache) ----

    public function test_a_worker_start_is_verifying_until_the_heartbeat_and_a_stage_appear_and_never_succeeds_on_acceptance_alone(): void
    {
        $rec = ['action' => 'start_worker', 'at' => 1000, 'done' => true, 'baseline_completed' => 0];
        $v = FleetMonitor::verifyRecovery($rec, [], false, 1010);
        $this->assertSame('verifying', $v['state'], 'accepted but no heartbeat yet');
        $this->assertSame('failed', FleetMonitor::verifyRecovery($rec, [], false, 1000 + 200)['state'], 'no heartbeat in time');
        $this->assertSame('verifying', FleetMonitor::verifyRecovery($rec, [], true, 1030)['state'], 'worker alive but nothing has run yet');
        $this->assertSame('verified', FleetMonitor::verifyRecovery($rec, ['completed' => 1, 'last_stage_at' => 1020], true, 1030)['state']);
        $this->assertSame('failed', FleetMonitor::verifyRecovery($rec, [], true, 1000 + 900)['state'], 'alive but the automation never progressed');
        $this->assertSame('failed', FleetMonitor::verifyRecovery(['action' => 'start_worker', 'at' => 1000, 'done' => false, 'reason' => 'could not start'], [], true, 1001)['state']);
    }

    public function test_a_resume_is_verified_only_when_stages_ran_on_the_same_run_and_the_cycle_is_no_longer_interrupted(): void
    {
        $rec = ['action' => 'resume', 'at' => 1000, 'done' => true, 'run_id' => 'r1', 'stages_run' => [3, 4], 'ok' => true];
        $this->assertSame('verified', FleetMonitor::verifyRecovery($rec, ['run_id' => 'r1', 'interrupted' => false], true, 1100)['state']);
        $this->assertSame('failed', FleetMonitor::verifyRecovery($rec, ['run_id' => 'OTHER'], true, 1100)['state'], 'wrong run');
        $this->assertSame('failed', FleetMonitor::verifyRecovery($rec, ['run_id' => 'r1', 'interrupted' => true], true, 1100)['state']);
        $this->assertSame('failed', FleetMonitor::verifyRecovery(['stages_run' => []] + $rec, ['run_id' => 'r1'], true, 1100)['state'], 'nothing ran');
        $this->assertSame('failed', FleetMonitor::verifyRecovery(['ok' => false, 'reason' => 'model down'] + $rec, ['run_id' => 'r1'], true, 1100)['state']);
    }

    public function test_the_recovery_view_shows_verifying_then_succeeded_only_from_evidence_and_records_the_manual_action_in_history(): void
    {
        $rec = ['action' => 'start_worker', 'at' => 1000, 'done' => true, 'baseline_completed' => 0];
        $r = FleetMonitor::recoveryView($this->row(['health' => 'stalled']), false, [], $rec, 1010);
        $this->assertSame('verifying', $r['status']);
        $this->assertSame('manual_start_worker', $r['history'][0]['action']);
        $this->assertSame('admin', $r['history'][0]['by']);

        $ok = FleetMonitor::recoveryView($this->row(['health' => 'active', 'execution' => ['completed' => 2, 'last_stage_at' => 1020]]), true, [], $rec, 1030);
        $this->assertSame('succeeded', $ok['status']);
        $this->assertTrue($ok['verification']['checks'][0]['ok']);

        $bad = FleetMonitor::recoveryView($this->row(['health' => 'stalled']), false, [], $rec, 5000);
        $this->assertSame('failed', $bad['status']);
    }

    public function test_the_diagnosis_names_the_stage_the_last_progress_and_the_proposed_action_with_its_impact(): void
    {
        $cut = ['interrupted' => true, 'can_resume' => true, 'current_stage' => 3, 'total' => 5, 'next_agent' => 'Collector', 'completed' => 2, 'last_stage_at' => '2026-12-10T10:00:00+05:30',
            'stages' => [['name' => 'Reader', 'status' => 'completed'], ['name' => 'Drafter', 'status' => 'completed']]];
        $r = FleetMonitor::recoveryView($this->row(['execution' => $cut]), true, []);
        $this->assertSame('Collector', $r['failed_stage']);
        $this->assertSame('Drafter', $r['last_completed_stage']);
        $this->assertSame('2026-12-10T10:00:00+05:30', $r['last_progress_at']);
        $this->assertSame('resume', $r['proposed']['kind']);
        $this->assertStringContainsString('not repeated', $r['proposed']['impact']);
        $this->assertStringContainsString('Waiting for an Admin to approve', $r['checking']);

        $w = FleetMonitor::recoveryView($this->row(), false, []);
        $this->assertSame('start_worker', $w['proposed']['kind']);
        $this->assertSame('the server that runs this API', $w['proposed']['environment']['where']);
        $this->assertArrayNotHasKey('host', $w['proposed']['environment'], 'no host name is exposed');

        $m = FleetMonitor::recoveryView($this->row(['health' => 'failing', 'execution' => ['pending_input' => ['question' => 'Which year?']]]), true, []);
        $this->assertSame('provide_input', $m['proposed']['kind']);
        $this->assertSame('Waiting for an Admin; nothing is retried automatically.', $m['checking']);
    }

    public function test_a_stale_lease_is_released_only_when_nothing_can_be_running_and_a_live_or_fresh_cycle_is_never_touched(): void
    {
        $this->leaseWithNoRun(400);
        $r = $this->p->clearStaleLease(self::INST);
        $this->assertTrue($r['cleared']);
        $this->assertFalse($this->p->runtimeProgress(self::INST)['stale_lease'] ?? false);
        $this->assertFalse(($this->p->runtimeProgress(self::INST)['running']));

        $this->leaseWithNoRun(5);
        $fresh = $this->p->clearStaleLease(self::INST);
        $this->assertFalse($fresh['cleared'], 'a fresh lease may be a cycle that is starting');
        $this->assertTrue($this->p->runtimeProgress(self::INST)['starting']);

        $this->assertFalse($this->p->clearStaleLease(self::INST + 1)['cleared'], 'another institute has no lease');
    }

    public function test_the_recovery_choice_offers_the_lease_release_only_for_a_stale_step_wise_lease(): void
    {
        $this->assertSame('clear_lease', FleetMonitor::recoveryAction(['stale_lease' => true], true, 'module_pipeline'));
        $this->assertSame('clear_lease', FleetMonitor::recoveryAction(['stale_lease' => true], false, 'module_pipeline'), 'releasing a dead lease does not need a worker');
        $this->assertSame('none', FleetMonitor::recoveryAction(['stale_lease' => true, 'opaque' => true], true, 'state_pipeline'));
    }


    public function test_a_switched_on_state_automation_that_has_not_cycled_gets_a_specific_reason_not_a_generic_one(): void
    {
        $row = $this->row(['source' => 'state_pipeline', 'agent_key' => 'pipeline:course-catalogue', 'automation' => ['active' => true, 'interval_seconds' => 60, 'last_cycle_at' => '2026-12-05 16:44:22', 'last_cycle_status' => 'unchanged'], 'execution' => ['opaque' => true]]);
        $r = FleetMonitor::recoveryView($row, true, []);
        $this->assertSame('no_cycle', $r['cause']);
        $this->assertStringContainsString('2026-12-05 16:44:22', $r['reason']);
        $this->assertStringContainsString('was not inspected', $r['reason'], 'it says what it did not verify');
        $this->assertStringNotContainsString('reported no reason', $r['reason']);
        $this->assertStringContainsString('does not start schedulers', $r['action']);
        $this->assertFalse($r['safe'], 'nothing is started automatically');
        $this->assertNull($r['proposed'], 'no action button is offered for a scheduler');
    }


    public function test_the_supervisor_releases_a_stale_lease_once_with_a_budget_and_never_a_fresh_one(): void
    {
        $this->leaseWithNoRun(400);
        $row = ['agent_key' => 'pipeline:scripted', 'name' => 'Scripted', 'health' => 'stalled', 'source' => 'module_pipeline', 'run_mode' => null, 'detail' => null,
            'execution' => $this->p->runtimeProgress(self::INST), 'automation' => ['interval_seconds' => 60, 'next_run_at' => now()->subHour()->toIso8601String()]];
        $mode = new AutonomousMode();
        $mode->start($this->ctx);
        $make = static fn (string $c) => (new \ReflectionClass($c))->newInstanceWithoutConstructor();
        $sup = new AutonomousSupervisor(
            $make(OrchestrationQueue::class), $make(WorkflowOrchestrator::class), $make(FleetMonitor::class),
            Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing(),
            fn () => true, fn () => ['status' => 'completed'], $mode,
            static fn (int $i): array => [$row], static fn (int $i, string $k): ?array => ['active' => true, 'has_credentials' => true, 'indexed' => true],
            fn () => true, static fn (): bool => true, null, null,
            fn (int $inst, string $key): bool => $this->p->clearStaleLease($inst)['cleared']
        );
        $out = $this->cycle($sup);
        $this->assertSame('clear_lease', $out['actions'][0]['action']);
        $this->assertSame('done', $out['actions'][0]['status']);
        $this->assertFalse($this->p->runtimeProgress(self::INST)['stale_lease'] ?? false, 'the lease is really gone');

        $again = $this->cycle($sup);
        $this->assertSame([], $again['actions'], 'back-off: not tried again straight away');
    }


    public function test_ai_drive_runs_each_step_even_when_one_fails_and_touches_only_ai_automations(): void
    {
        $cmd = new class extends \App\Console\Commands\AiDriveCommand {
            public array $ran = [];
            protected function steps(): array
            {
                return [
                    'a' => function (): void { $this->ran[] = 'a'; },
                    'b' => function (): void { throw new \RuntimeException('boom'); },
                    'c' => function (): void { $this->ran[] = 'c'; },
                ];
            }
        };
        $out = $cmd->round();
        $this->assertSame(['a', 'c'], $cmd->ran, 'a failing step does not stop the others');
        $this->assertSame('ok', $out['a']);
        $this->assertSame('failed: boom', $out['b']);

        // The real step list: AI automations only, never platform, notification, alumni, Neo4j or tagging work.
        $real = new \App\Console\Commands\AiDriveCommand();
        $m = new \ReflectionMethod($real, 'steps');
        $names = array_keys($m->invoke($real));
        foreach (['module_pipelines', 'course_catalogue', 'fees_loops', 'worker_keepalive'] as $n) {
            $this->assertContains($n, $names);
        }
        $src = file_get_contents((new \ReflectionClass($real))->getFileName());
        foreach (['platform:', 'neo4j', 'alumni', 'pal:', 'brain:', 'notification'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, strtolower(preg_replace('~/\*.*?\*/~s', '', $src)), $forbidden);
        }
    }


    public function test_an_admin_recovery_record_belongs_to_one_institute_and_one_agent(): void
    {
        Cache::put('orch_recovery:' . self::INST . ':pipeline:scripted', ['action' => 'start_worker', 'at' => 1, 'done' => true], 600);
        $this->assertSame('start_worker', FleetMonitor::manualRecord(self::INST, 'pipeline:scripted')['action']);
        $this->assertNull(FleetMonitor::manualRecord(self::INST + 1, 'pipeline:scripted'), 'another institute sees nothing');
        $this->assertNull(FleetMonitor::manualRecord(self::INST, 'pipeline:other'), 'another agent sees nothing');
    }

    public function test_a_second_resume_while_a_cycle_holds_the_lease_does_not_run_anything_twice(): void
    {
        $this->runUntil(2);
        $this->ageProgress(ModuleAgentPipeline::STALE_STAGE_SECONDS + 60);
        $first = $this->p->resumeInterruptedCycle(self::INST);
        $this->assertTrue($first['resumed']);
        $calls = $this->p->calls;
        $second = $this->p->resumeInterruptedCycle(self::INST);
        $this->assertFalse($second['resumed'], 'nothing is left to resume');
        $this->assertSame($calls, $this->p->calls, 'no stage ran a second time');
    }


    public function test_a_healthy_running_agent_is_never_offered_a_worker_start_just_because_no_heartbeat_exists(): void
    {
        $running = $this->row(['health' => 'running', 'execution' => ['running' => true, 'active_cycle' => true, 'completed' => 6, 'total' => 7]]);
        $history = [['at' => '2026-12-10T10:00:00+05:30', 'actions' => [['agent_key' => 'pipeline:scripted', 'action' => 'restart_worker', 'status' => 'no_change']], 'escalations' => []]];
        $r = FleetMonitor::recoveryView($running, false, $history);
        $this->assertNull($r['proposed'], 'no button for a healthy agent');
        $this->assertNull($r['checking']);
        // The same agent with a real problem and no worker still gets the worker action.
        $this->assertSame('start_worker', FleetMonitor::recoveryView($this->row(['health' => 'stalled']), false, [])['proposed']['kind']);
    }

    public function test_a_governed_agent_whose_last_run_failed_without_a_message_is_described_from_that_run_not_as_no_reason(): void
    {
        $row = $this->row(['source' => 'manifest', 'agent_key' => 'pal_coherence_risk', 'health' => 'failing', 'detail' => null,
            'last_run' => ['run_reference' => 'RUN-2026-000471', 'status' => 'timed_out', 'trigger_type' => 'manual', 'finished_at' => '2026-11-25 16:32:51', 'duration_ms' => 187553]]);
        $r = FleetMonitor::recoveryView($row, true, []);
        $this->assertSame('last_run_failed', $r['cause']);
        $this->assertSame('Last run timed out', $r['cause_label']);
        $this->assertStringContainsString('RUN-2026-000471', $r['reason']);
        $this->assertStringContainsString('after 188 s', $r['reason']);
        $this->assertStringContainsString('2026-11-25 16:32:51', $r['reason']);
        $this->assertStringNotContainsString('reported no reason', $r['reason']);
        $this->assertNull($r['proposed'], 'the Orchestrator proposes no automatic action for a manual-only agent');
    }

}

/** Three scripted agents on the real ModuleAgentPipeline machinery. */
final class ScriptedPipeline extends ModuleAgentPipeline
{
    /** @var array<int, int> */
    public array $calls = [];
    public ?int $failAt = null;
    public bool $needYear = false;
    public ?\Closure $onExecute = null;

    public function module(): string
    {
        return 'scripted';
    }

    public function agents(): array
    {
        return [
            1 => ['name' => 'First agent', 'agent_id' => 'a1', 'gate_name' => 'G1'],
            2 => ['name' => 'Second agent', 'agent_id' => 'a2', 'gate_name' => 'G2'],
            3 => ['name' => 'Third agent', 'agent_id' => 'a3', 'gate_name' => 'G3'],
        ];
    }

    protected function persistAgentKey(): ?string
    {
        return null;
    }

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        if ($this->needYear && empty($options['academic_year'])) {
            return ['year' => null, 'source' => 'unresolved', 'error' => 'this institute has no records at all.'];
        }

        return ['year' => 2025, 'source' => 'test'];
    }

    protected function execute(int $n, array $state, McpRequestContext $ctx): array
    {
        $this->calls[$n] = ($this->calls[$n] ?? 0) + 1;
        if ($this->onExecute) {
            ($this->onExecute)($n);
        }
        $ok = $this->failAt !== $n;

        return [
            'tool' => 'scripted.' . $n,
            'gate_checks' => ['check' => [$ok, $ok ? 'fine' : 'scripted failure']],
            'summary' => [],
            'handoff' => ['ready' => [true, 'ok']],
            'handoff_message' => 'to next',
            'final' => ['headline' => 'Scripted cycle finished.', 'next_action' => null],
        ];
    }

    public function auditModule(): string
    {
        return 'scripted';
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        return [];
    }
}

/** A single-call automation: the cycle is one method, the trait only observes it. */
final class OpaqueStack
{
    use ReportsOpaqueCycle;

    public bool $boom = false;
    public bool $locked = false;
    public ?\Closure $onRun = null;

    /** A cycle that reports its own agents the way the real services do: at each agent's start, with its own `$steps`. */
    public function runStaged(int $inst, ?\Closure $probe = null, bool $failSecond = false, int $passes = 1): array
    {
        return $this->observeCycle($inst, function () use ($inst, $probe, $failSecond, $passes): array {
            $names = [1 => 'Reader', 2 => 'Drafter', 3 => 'Publisher'];
            for ($pass = 1; $pass <= $passes; $pass++) {
                $steps = [];
                $this->reportStage($inst, 1, $names, $steps);
                $probe && $probe($pass, 1);
                $steps['step_1'] = ['status' => 'success', 'duration_ms' => 5];
                $this->reportStage($inst, 2, $names, $steps);
                $probe && $probe($pass, 2);
                $steps['step_2'] = ['status' => $failSecond ? 'failure' : 'success', 'duration_ms' => 7];
                $this->reportStage($inst, 3, $names, $steps);
                $probe && $probe($pass, 3);
            }

            return ['status' => 'completed', 'steps' => [
                'step_1' => ['step' => 1, 'agent_name' => 'Reader', 'status' => 'success', 'duration_ms' => 5],
                'step_2' => ['step' => 2, 'agent_name' => 'Drafter', 'status' => 'success', 'duration_ms' => 7],
                'step_3' => ['step' => 3, 'agent_name' => 'Publisher', 'status' => 'success', 'duration_ms' => 9],
            ]];
        });
    }

    public function poke(int $inst, int $n): void
    {
        $this->reportStage($inst, $n, [1 => 'Reader', 2 => 'Drafter', 3 => 'Publisher'], []);
    }

    public function runPipeline(int $inst): array
    {
        return $this->observeCycle($inst, function (): array {
            if ($this->onRun) {
                ($this->onRun)();
            }
            if ($this->boom) {
                throw new \RuntimeException('model down');
            }
            if ($this->locked) {
                return ['status' => 'locked'];
            }

            return ['status' => 'completed', 'steps' => [
                'step_1' => ['step' => 1, 'agent_name' => 'Reader', 'status' => 'success', 'duration_ms' => 12],
                'step_2' => ['step' => 2, 'agent_name' => 'Drafter', 'status' => 'success', 'duration_ms' => 30],
            ]];
        });
    }
}

/** Exposes the trait's stale threshold to the test without a second copy of the number. */
final class ReportsOpaqueTrait
{
    public const STALE = OpaqueStack::OPAQUE_STALE_SECONDS;
}
