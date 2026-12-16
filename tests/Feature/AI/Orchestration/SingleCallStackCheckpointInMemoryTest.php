<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Orchestration\PipelineStageLedger;
use App\Domain\AI\Orchestration\PipelineStageRunner;
use App\Domain\AI\Orchestration\StatePipelineCatalog;
use App\Services\AI\Fees\FeesAgentPipelineService;
use App\Services\lms\TeachLearnAgentPipelineService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Checkpoint and resume for the two single-call stacks that have a real boundary inside them (Fees Governed: its two governed
 * agents; Teach/Learn: one pass per standard), through the REAL StatePipelineCatalog, REAL PipelineStageRunner and the REAL
 * FeesAgentPipelineService. Only the governed-agent runner and the per-standard Teach/Learn pass are fakes. In-memory SQLite
 * and array cache; no shared database, provider or message.
 */
final class SingleCallStackCheckpointInMemoryTest extends TestCase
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
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'Must never touch the shared database.');

        Schema::create('fees_agent_state', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->unique();
            $t->string('agent_key', 64)->default('k12_fees');
            $t->boolean('is_active')->default(true);
            $t->integer('interval_seconds')->default(60);
            $t->dateTime('last_run_at')->nullable();
            $t->string('last_run_status', 32)->nullable();
            $t->dateTime('next_run_at')->nullable();
            $t->dateTime('last_heartbeat_at')->nullable();
            $t->integer('daemon_pid')->nullable();
            $t->text('summary_counts')->nullable();
            $t->timestamps();
        });
        Schema::create('standard', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });

        $this->app->instance(PipelineStageRunner::class, new PipelineStageRunner(new PipelineStageLedger(
            fn (int $inst, string $run, string $agent) => Cache::get("ledger:$inst:$run:$agent"),
            function (int $inst, string $run, string $agent, array $ledger) {
                Cache::put("ledger:$inst:$run:$agent", $ledger, 3600);
            }
        )));
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function scope(int $inst = self::INST): McpRequestContext
    {
        return new McpRequestContext(7, 'admin', $inst, [$inst], null, null, null, null, true, false);
    }

    /** @return array{0: FeesAgentPipelineService, 1: \stdClass} */
    private function fees(?string $failAgent = null): array
    {
        $log = new \stdClass();
        $log->calls = [];
        $log->failAgent = $failAgent;
        $runner = Mockery::mock(AgentRunner::class);
        $runner->shouldReceive('run')->andReturnUsing(function (string $key) use ($log) {
            $log->calls[] = $key;
            if ($log->failAgent === $key) {
                throw new \RuntimeException('The provider timed out (simulated).');
            }

            return ['status' => 'completed', 'result' => ['students_with_arrears' => 4, 'students_with_worsening_trend' => 2], 'counters' => ['recommendations_drafted' => 1]];
        });
        $svc = new FeesAgentPipelineService($runner);
        $this->app->instance(FeesAgentPipelineService::class, $svc);

        return [$svc, $log];
    }

    private function runFees(string $ref, int $inst = self::INST): array
    {
        return (new StatePipelineCatalog($this->app))->run('pipeline:fees-governed', $this->scope($inst), [], $ref);
    }

    public function test_fees_governed_runs_each_governed_agent_as_a_checkpointed_stage_then_closes_the_sweep(): void
    {
        [, $log] = $this->fees();
        $out = $this->runFees('run_F1');

        $this->assertSame('completed', $out['status']);
        $this->assertSame(['k12_fees', 'k12_fees_predictive'], $log->calls);
        $stages = $out['result']['_orchestration']['stages'];
        $this->assertSame(['k12_fees', 'k12_fees_predictive'], array_column($stages, 'agent_name'));
        $this->assertSame(['completed', 'completed'], array_column($stages, 'status'));

        $row = DB::table('fees_agent_state')->where('sub_institute_id', self::INST)->first();
        $this->assertSame('success', $row->last_run_status, 'the stack\'s own closing step ran and recorded its state');
        $this->assertSame(['students_with_arrears' => 4, 'students_with_worsening_trend' => 2, 'recommendations_drafted' => 2], json_decode($row->summary_counts, true), 'same summary the single call produced');
    }

    public function test_a_failure_in_the_second_agent_resumes_there_and_does_not_rerun_the_first(): void
    {
        [, $log] = $this->fees('k12_fees_predictive');
        $first = $this->runFees('run_F2');

        $this->assertSame('failed', $first['status']);
        $this->assertSame(['completed', 'failed'], array_column($first['result']['_orchestration']['stages'], 'status'));
        $this->assertSame('timeout', $first['result']['_orchestration']['diagnosis']['cause']);
        $this->assertNull(DB::table('fees_agent_state')->where('sub_institute_id', self::INST)->first(), 'the sweep was not closed on a failed stage');

        $log->failAgent = null;
        Cache::forget('sweep_stage:fees_governed:' . self::INST . ':' . $first['result']['_orchestration']['pipeline_run_id']); // cache loss
        $second = $this->runFees('run_F2');

        $this->assertSame('completed', $second['status']);
        $this->assertSame(['k12_fees', 'k12_fees_predictive', 'k12_fees_predictive'], $log->calls, 'k12_fees ran once; only the failed agent ran again');
        $this->assertSame('success', DB::table('fees_agent_state')->where('sub_institute_id', self::INST)->value('last_run_status'));
        $this->assertSame(1, DB::table('fees_agent_state')->where('sub_institute_id', self::INST)->count(), 'the closing step wrote once');
    }

    public function test_another_institute_runs_independently_with_its_own_checkpoints(): void
    {
        [, $log] = $this->fees('k12_fees_predictive');
        $a = $this->runFees('run_T', self::INST);
        $log->failAgent = null;
        $b = $this->runFees('run_T', 999);

        $this->assertSame('failed', $a['status']);
        $this->assertSame('completed', $b['status'], 'a different school never inherits or is blocked by another school\'s checkpoint or lock');
        $this->assertSame(['k12_fees', 'k12_fees_predictive', 'k12_fees', 'k12_fees_predictive'], $log->calls);
    }

    public function test_a_second_request_for_the_same_school_is_refused_while_one_runs(): void
    {
        [$svc, $log] = $this->fees();
        $lock = Cache::lock(\App\Services\AI\Pipeline\ModuleAgentPipeline::execLockName('fees_governed_sweep', self::INST), 900, 'someone-else');
        $this->assertTrue($lock->get());

        $out = $this->runFees('run_F3');

        $this->assertSame('failed', $out['status']);
        $this->assertSame([], $log->calls, 'nothing ran');
    }

    public function test_teach_learn_checkpoints_each_standard_and_resumes_without_repeating_finished_ones(): void
    {
        foreach (['Std 1', 'Std 2', 'Std 3'] as $name) {
            DB::table('standard')->insert(['sub_institute_id' => self::INST, 'name' => $name]);
        }
        DB::table('standard')->insert(['sub_institute_id' => 999, 'name' => 'Other school']);

        $tl = (new class() extends TeachLearnAgentPipelineService {
            public array $passes = [];
            public ?string $failOn = null;

            public function __construct()
            {
            }

            public function runSingleStandardPipeline(int $subInstituteId, array $options = []): array
            {
                $this->passes[] = $subInstituteId . ':' . $options['standard_name'];
                if ($this->failOn === $options['standard_name']) {
                    throw new \RuntimeException('Database connection lost (simulated) - timed out.');
                }

                return ['success' => true, 'pipeline_execution' => ['gates' => [['status' => 'passed'], ['status' => 'passed'], ['status' => 'passed']]], 'curriculum' => ['total_chapters' => 5], 'activity_timeline' => ['total_activities' => 9]];
            }
        });
        $tl->failOn = 'Std 2';
        $this->app->instance(TeachLearnAgentPipelineService::class, $tl);
        $catalog = new StatePipelineCatalog($this->app);

        $first = $catalog->run('pipeline:teach-learn', $this->scope(), [], 'run_TL');
        $this->assertSame('failed', $first['status']);
        $this->assertSame(['completed', 'failed', 'waiting'], array_column($first['result']['_orchestration']['stages'], 'status'));
        $this->assertSame(['Std 1', 'Std 2', 'Std 3'], array_map(fn ($s) => explode('|', $s)[1] ?? $s, array_column($first['result']['_orchestration']['stages'], 'agent_name')));

        $tl->failOn = null;
        $second = $catalog->run('pipeline:teach-learn', $this->scope(), [], 'run_TL');

        $this->assertSame('completed', $second['status']);
        $this->assertSame(['259:Std 1', '259:Std 2', '259:Std 2', '259:Std 3'], $tl->passes, 'Std 1 ran once, Std 2 was retried, Std 3 ran after; no other school was touched');
        $this->assertSame(3, $second['result']['_orchestration']['completed_stages']);
    }

    public function test_stacks_without_a_safe_boundary_are_not_split(): void
    {
        $catalog = new StatePipelineCatalog($this->app);
        $m = new \ReflectionMethod($catalog, 'sweepAdapter');
        foreach (['pipeline:pal', 'pipeline:engagement', 'pipeline:curriculum-planning', 'pipeline:lms-exam-assessment', 'pipeline:course-catalogue'] as $key) {
            $this->assertNull($m->invoke($catalog, $key, new \stdClass()), "$key stays a single call: no safe boundary inside its method");
        }
    }
}
