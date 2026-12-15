<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\PipelineStageLedger;
use App\Domain\AI\Orchestration\PipelineStageRunner;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\TestCase;

/**
 * The nine ModuleAgentPipeline modules used to run as ONE opaque runPipeline() call. Inside an orchestration run they now
 * run stage by stage through the pipeline's own runStep(), with a durable checkpoint per stage. This file proves it with
 * the REAL ExistingAgentExecutor and REAL PipelineStageRunner against an array cache and an in-memory SQLite database.
 * Only the pipeline is a fake; no shared database, provider or message is involved.
 */
final class ModulePipelineStagingInMemoryTest extends TestCase
{
    private const INST = 259;

    private \Illuminate\Foundation\Application $app;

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
        $this->assertSame(':memory:', \Illuminate\Support\Facades\DB::connection()->getDatabaseName(), 'Must never touch the shared database.');
        \Illuminate\Support\Facades\Schema::create('workflow_steps', function ($t) {
            $t->id();
            $t->string('run_reference')->nullable();
            $t->string('step_key')->nullable();
            $t->string('agent_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->text('config')->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function scope(): McpRequestContext
    {
        return new McpRequestContext(7, 'admin', self::INST, [self::INST], null, null, null, null, true, false);
    }

    /** Executor with the real container binding, built without its heavy constructor. */
    private function executor(object $pipeline): ExistingAgentExecutor
    {
        $this->app->instance(\get_class($pipeline), $pipeline);
        $this->app->instance(PipelineStageRunner::class, new PipelineStageRunner(
            new PipelineStageLedger(
                function (int $inst, string $run, string $agent) {
                    return Cache::get("ledger:$inst:$run:$agent");
                },
                function (int $inst, string $run, string $agent, array $ledger) {
                    Cache::put("ledger:$inst:$run:$agent", $ledger, 3600);
                }
            )
        ));
        $ex = (new \ReflectionClass(ExistingAgentExecutor::class))->newInstanceWithoutConstructor();
        foreach (['container' => $this->app, 'adminCheck' => (new \ReflectionClass(AdministratorCheck::class))->newInstanceWithoutConstructor()] as $prop => $value) {
            $p = new \ReflectionProperty($ex, $prop);
            $p->setValue($ex, $value);
        }

        return $ex;
    }

    private function descriptor(object $pipeline): AgentDescriptor
    {
        return new AgentDescriptor('pipeline:fake', 'Fake Module Pipeline', 'k12', 'k12', 'fake', 'module_pipeline', 'pipeline', 'three stage', \get_class($pipeline), allowedRoles: ['admin']);
    }

    public function test_every_real_module_pipeline_can_be_staged_from_its_own_agent_list(): void
    {
        $classes = [
            \App\Services\AI\Attendance\AttendanceAgentPipelineService::class,
            \App\Services\AI\Exam\ExamSequencePipeline::class,
            \App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline::class,
            \App\Services\AI\Fees\FeesSequencePipeline::class,
            \App\Services\AI\Timetable\TimetableSequencePipeline::class,
            \App\Services\AI\Users\UsersAgentPipelineService::class,
        ];
        array_push($classes, \App\Services\AI\Admission\AdmissionSequencePipeline::class, \App\Services\AI\Transport\TransportSequencePipeline::class, \App\Services\AI\Inventory\InventorySequencePipeline::class);
        $this->assertCount(9, $classes, 'All nine module pipelines');

        foreach ($classes as $class) {
            $pipeline = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $def = PipelineStageRunner::definitionsFor($pipeline);
            $this->assertNotNull($def, "$class must be stageable");
            $this->assertGreaterThanOrEqual(2, $def['steps'], $class);
            $this->assertSame(range(1, $def['steps']), array_keys($def['defs']), "$class stage numbers follow its agents()");
            foreach ($def['defs'] as $n => $d) {
                $this->assertNotSame('', $d['name'], "$class stage $n has the pipeline's own agent name");
            }
            $this->assertStringStartsWith($pipeline->module() . '_pipeline:', PipelineStageRunner::stateKey($pipeline, self::INST, 'r1'));
        }
    }

    public function test_the_executor_runs_a_module_pipeline_stage_by_stage_and_records_each_stage(): void
    {
        $pipeline = new FakeModulePipeline();
        $out = $this->executor($pipeline)->execute($this->descriptor($pipeline), $this->scope(), [], 'run_A');

        $this->assertSame('completed', $out['status']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $pipeline->calls, 'each stage ran exactly once, one runStep() per stage');
        $stages = $out['result']['_orchestration']['stages'];
        $this->assertSame(['completed', 'completed', 'completed'], array_column($stages, 'status'));
        $this->assertSame(['Reader', 'Analyst', 'Summariser'], array_column($stages, 'agent_name'));
        $this->assertSame('Analyst', $stages[0]['handoff']['to_agent'] ?? null, 'the hand-off to the next stage is recorded');
    }

    public function test_a_failed_stage_resumes_from_the_checkpoint_without_repeating_finished_stages(): void
    {
        $pipeline = new FakeModulePipeline();
        $pipeline->failAt = 3;
        $exec = $this->executor($pipeline);

        $first = $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_B');
        $this->assertSame('failed', $first['status']);
        $this->assertSame(['completed', 'completed', 'failed'], array_column($first['result']['_orchestration']['stages'], 'status'));
        $this->assertStringContainsString('stage 3', $first['summary']);

        $pipeline->failAt = null;
        $second = $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_B');
        $this->assertSame('completed', $second['status']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 2], $pipeline->calls, 'stages 1 and 2 were NOT repeated; only the failed stage ran again');
        $this->assertSame(1, $second['result']['_orchestration']['resumes']);
    }

    public function test_a_lost_pipeline_state_is_restored_from_the_snapshot_not_restarted(): void
    {
        $pipeline = new FakeModulePipeline();
        $pipeline->failAt = 3;
        $exec = $this->executor($pipeline);
        $first = $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_C');
        $runId = $first['result']['_orchestration']['pipeline_run_id'];

        Cache::forget('fake_pipeline:' . self::INST . ':' . $runId); // cache flush / worker restart
        $pipeline->failAt = null;
        $second = $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_C');

        $this->assertSame('completed', $second['status']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 2], $pipeline->calls);
        $this->assertContains('The pipeline\'s saved state had expired; it was restored from the last checkpoint.', $second['result']['_orchestration']['notes']);
    }

    public function test_another_institute_never_sees_this_runs_checkpoint(): void
    {
        $pipeline = new FakeModulePipeline();
        $pipeline->failAt = 3;
        $exec = $this->executor($pipeline);
        $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_D');

        $other = new McpRequestContext(8, 'admin', 999, [999], null, null, null, null, true, false);
        $pipeline->failAt = null;
        $out = $exec->execute($this->descriptor($pipeline), $other, [], 'run_D');

        $this->assertSame('completed', $out['status']);
        $this->assertSame(2, $pipeline->calls[1], 'the other institute ran stage 1 itself instead of inheriting a checkpoint');
    }

    public function test_without_a_run_reference_the_pipeline_keeps_its_single_call(): void
    {
        $pipeline = new FakeModulePipeline();
        $out = $this->executor($pipeline)->execute($this->descriptor($pipeline), $this->scope(), [], '');

        $this->assertSame(1, $pipeline->singleCalls, 'runPipeline() was used as before');
        $this->assertSame([], $pipeline->calls);
        $this->assertSame('completed', $out['status']);
    }
    // ---- overlap between the module's own automation cycle and an orchestrated run ----------------------------------------

    private function autoLease(FakeModulePipeline $p, int $inst, string $runId): bool
    {
        $m = new \ReflectionMethod(ModuleAgentPipeline::class, 'autoLease');

        return $m->invoke($p, $inst, $runId);
    }

    private function autoUnlock(FakeModulePipeline $p, int $inst, string $runId): void
    {
        (new \ReflectionMethod(ModuleAgentPipeline::class, 'autoUnlock'))->invoke($p, $inst, $runId);
    }

    public function test_an_orchestrated_run_does_not_start_while_the_modules_own_cycle_is_active(): void
    {
        $pipeline = new FakeModulePipeline();
        $this->assertTrue($this->autoLease($pipeline, self::INST, 'cycle-1'));

        $out = $this->executor($pipeline)->execute($this->descriptor($pipeline), $this->scope(), [], 'run_L1');

        $this->assertSame('failed', $out['status']);
        $this->assertStringContainsString('cycle running', $out['summary']);
        $this->assertSame([], $pipeline->calls, 'no stage was executed');
        $this->assertFalse($out['non_retryable'] ?? false, 'it is retryable: the cycle will end');
    }

    public function test_the_modules_cycle_cannot_start_while_an_orchestrated_run_is_active(): void
    {
        $pipeline = new FakeModulePipeline();
        $seen = [];
        $pipeline->during = function (FakeModulePipeline $p) use (&$seen) {
            $seen['same_school'] = $this->autoLease($p, self::INST, 'cycle-2');
            $seen['other_school'] = $this->autoLease($p, 999, 'cycle-3');
        };

        $out = $this->executor($pipeline)->execute($this->descriptor($pipeline), $this->scope(), [], 'run_L2');

        $this->assertSame('completed', $out['status']);
        $this->assertFalse($seen['same_school'], 'the same school and module is refused while the run owns the lock');
        $this->assertTrue($seen['other_school'], 'a different school is never blocked');
        $this->autoUnlock($pipeline, 999, 'cycle-3');
        // After the run the lock is free again.
        $this->assertTrue($this->autoLease($pipeline, self::INST, 'cycle-4'));
    }

    public function test_two_orchestrated_requests_cannot_run_the_same_school_at_once(): void
    {
        $pipeline = new FakeModulePipeline();
        $inner = null;
        $exec = $this->executor($pipeline);
        $pipeline->during = function () use (&$inner, $exec, $pipeline) {
            if ($inner === null) {
                $inner = $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_second');
            }
        };

        $first = $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_first');

        $this->assertSame('completed', $first['status']);
        $this->assertSame('failed', $inner['status'], 'the second request was refused while the first held the lock');
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $pipeline->calls, 'no stage ran twice');
    }

    public function test_a_crashed_holder_frees_the_lock_when_it_expires_and_the_run_proceeds(): void
    {
        $pipeline = new FakeModulePipeline();
        $this->assertTrue($this->autoLease($pipeline, self::INST, 'dead-worker'));
        $exec = $this->executor($pipeline);
        $this->assertSame('failed', $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_X')['status']);

        \Carbon\Carbon::setTestNow(now()->addSeconds(1000));
        try {
            $out = $exec->execute($this->descriptor($pipeline), $this->scope(), [], 'run_X');
        } finally {
            \Carbon\Carbon::setTestNow();
        }
        $this->assertSame('completed', $out['status']);
    }

    public function test_one_workflow_cannot_release_anothers_lock(): void
    {
        $pipeline = new FakeModulePipeline();
        $this->assertTrue($this->autoLease($pipeline, self::INST, 'owner'));
        $this->autoUnlock($pipeline, self::INST, 'someone-else');

        $name = ModuleAgentPipeline::execLockName('fake', self::INST);
        $this->assertFalse(Cache::lock($name, 10)->get(), 'a wrong owner could not release it');
        $this->autoUnlock($pipeline, self::INST, 'owner');
        $this->assertTrue(Cache::lock($name, 10)->get(), 'the real owner could');
    }
}

/** A three-agent ModuleAgentPipeline with its own cache run state, like the real ones. Nothing here touches a database. */
final class FakeModulePipeline extends ModuleAgentPipeline
{
    /** @var array<int, int> */
    public array $calls = [];
    public int $singleCalls = 0;
    public ?int $failAt = null;
    /** Called inside stage 2, i.e. while the orchestrated run holds the execution lock. */
    public ?\Closure $during = null;

    public function __construct()
    {
    }

    public function module(): string
    {
        return 'fake';
    }

    public function agents(): array
    {
        return [1 => ['name' => 'Reader', 'agent_id' => 'agt_r'], 2 => ['name' => 'Analyst', 'agent_id' => 'agt_a'], 3 => ['name' => 'Summariser', 'agent_id' => 'agt_s']];
    }

    protected function persistAgentKey(): ?string
    {
        return null;
    }

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        return ['year' => 2026, 'source' => 'test'];
    }

    protected function execute(int $n, array $state, McpRequestContext $ctx): array
    {
        return [];
    }

    public function auditModule(): string
    {
        return 'fake';
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        return [];
    }

    public function runPipeline(int $inst, McpRequestContext $base, array $options = []): array
    {
        $this->singleCalls++;

        return ['success' => true, 'final' => ['headline' => 'single call']];
    }

    public function runStep(int $inst, McpRequestContext $base, int $n, array $options = []): array
    {
        if ($n === 1) {
            $state = ['run_id' => 'r' . bin2hex(random_bytes(3)), 'inst' => $inst, 'user' => $base->userId, 'next_step' => 1];
        } else {
            $state = Cache::get('fake_pipeline:' . $inst . ':' . ($options['run_id'] ?? ''));
            if (! is_array($state) || $state['next_step'] !== $n) {
                return ['success' => false, 'error' => 'This run was not found or has expired. Start again from Agent 1.'];
            }
        }
        $this->calls[$n] = ($this->calls[$n] ?? 0) + 1;
        if ($n === 2 && $this->during !== null) {
            ($this->during)($this);
        }
        if ($this->failAt === $n) {
            return ['success' => false, 'error' => 'The provider timed out (simulated).', 'run_id' => $state['run_id']];
        }
        $state['next_step'] = $n + 1;
        Cache::put('fake_pipeline:' . $inst . ':' . $state['run_id'], $state, 3600);
        $names = [1 => 'Reader', 2 => 'Analyst', 3 => 'Summariser'];

        return [
            'success' => true,
            'run_id' => $state['run_id'],
            'step_result' => ['step' => $n, 'agent_name' => $names[$n], 'agent_id' => 'agt_' . $n, 'gate' => 'passed', 'gate_score' => 1.0, 'summary' => $names[$n] . ' done', 'output' => []],
            'next' => $n < 3 ? ['agent' => $n + 1, 'name' => $names[$n + 1], 'message' => 'handed on'] : null,
            'handoff' => ['valid' => true],
            'report_complete' => $n === 3,
            'final' => $n === 3 ? ['headline' => 'Fake pipeline finished'] : null,
        ];
    }
}
