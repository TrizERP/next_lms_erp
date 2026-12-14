<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Agents\AgentRegistry;
use App\Domain\AI\ModuleAutomation\BlueprintPlanner;
use App\Domain\AI\ModuleAutomation\BlueprintSandboxTester;
use App\Domain\AI\ModuleAutomation\BlueprintValidator;
use App\Domain\AI\ModuleAutomation\GeneratedAutomationStore;
use App\Domain\AI\ModuleAutomation\ModuleAnalyzer;
use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\AgentHandoffBus;
use App\Domain\AI\Orchestration\AgentSelector;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\ParallelWaveRunner;
use App\Domain\AI\Orchestration\StatePipelineCatalog;
use App\Domain\AI\Orchestration\TaskAttemptRunner;
use App\Domain\AI\Orchestration\TaskDecomposer;
use App\Domain\AI\Orchestration\TaskExecutionService;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\Support\AiAuditLogger;
use App\Http\Controllers\AI\AutonomousDevModuleAutomationController;
use App\Services\Mcp\AdministratorCheck;
use App\Domain\Workflow\ConditionEvaluator;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * A generated automation, from analysis to a finished orchestrated run, against a throwaway in-memory SQLite database:
 * the REAL CentralAgentRegistry (discovery), StatePipelineCatalog, PipelineStageRunner/ledger and WorkflowOrchestrator.
 * Only the module's data and the executor's call into the catalog are test fixtures. No shared database is opened.
 */
final class GeneratedAutomationEndToEndInMemoryTest extends TestCase
{
    private const INST = 259;
    private const OTHER = 47;

    private \Illuminate\Foundation\Application $app;
    private WorkflowOrchestrator $orch;
    private CentralAgentRegistry $registry;
    private GeneratedAutomationStore $store;
    private array $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 4));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
            'view' => ['paths' => [], 'compiled' => sys_get_temp_dir()],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
            'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']], 'failed' => ['driver' => 'null']],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class, \Illuminate\Bus\BusServiceProvider::class, \Illuminate\Queue\QueueServiceProvider::class, \Illuminate\Events\EventServiceProvider::class, \Illuminate\Routing\RoutingServiceProvider::class, \Illuminate\Validation\ValidationServiceProvider::class, \Illuminate\Translation\TranslationServiceProvider::class, \Illuminate\View\ViewServiceProvider::class] as $p) {
            $app->register(new $p($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->app = $app;
        $app->instance('request', \Illuminate\Http\Request::create('/'));
        // A failure inside a controller must surface in the test, not be swallowed by a logger.
        $app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(\Throwable $e): void { throw $e; }
            public function shouldReport(\Throwable $e): bool { return true; }
            public function render($request, \Throwable $e) { throw $e; }
            public function renderForConsole($output, \Throwable $e): void { throw $e; }
        });
        \Illuminate\Http\Request::macro('validate', function (array $rules, ...$params) {
            return validator()->validate($this->all(), $rules, ...$params);
        });
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'This test must never touch the shared database.');
        (require dirname(__DIR__, 4) . '/database/migrations/2026_08_20_000005_create_workflow_tables.php')->up();
        (require dirname(__DIR__, 4) . '/database/migrations/2026_08_20_000004_create_ai_agent_tables.php')->up();
        DB::table('workflow_definitions')->insert(['workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY, 'name' => 'Master', 'domain' => 'k12', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        config(['ai.orchestration' => [
            'queue_store' => 'database', 'retry' => ['default_retries' => 0, 'max_retries_cap' => 3, 'base_delay' => 0, 'factor' => 2, 'max_delay' => 0, 'jitter_pct' => 0],
            'timeouts' => ['task_timeout' => 300, 'run_timeout' => 60], 'parallel' => ['enabled' => false, 'queue' => 'orchestration', 'claim_wait' => 0, 'poll_ms' => 50],
            'lease' => ['seconds' => 900, 'max_attempts' => 3], 'goal' => ['enabled' => false], 'chat_mode' => 'off', 'chat_timeout' => 30,
        ]]);

        // The "module": its own tables, with data for two institutes.
        DB::statement('CREATE TABLE hostel_rooms (id INTEGER PRIMARY KEY AUTOINCREMENT, sub_institute_id INTEGER, room_no TEXT, status TEXT)');
        DB::statement('CREATE TABLE hostel_allocations (id INTEGER PRIMARY KEY AUTOINCREMENT, sub_institute_id INTEGER, student_id TEXT, room_id TEXT, status TEXT, remarks TEXT)');
        DB::statement('CREATE TABLE hostel_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, sub_institute_id INTEGER, title TEXT, summary TEXT, created_at TEXT, updated_at TEXT)');
        foreach ([self::INST => 5, self::OTHER => 3] as $inst => $n) {
            for ($i = 1; $i <= $n; $i++) {
                DB::table('hostel_rooms')->insert(['sub_institute_id' => $inst, 'room_no' => "R{$i}", 'status' => $i % 2 ? 'free' : 'full']);
                DB::table('hostel_allocations')->insert(['sub_institute_id' => $inst, 'student_id' => "S{$i}", 'room_id' => "R{$i}", 'status' => $i % 2 ? 'active' : 'left', 'remarks' => null]);
            }
        }

        $this->store = new GeneratedAutomationStore();
        $this->registry = new CentralAgentRegistry(new AgentRegistry(), $app);
        $app->instance(GeneratedAutomationStore::class, $this->store);
        $app->instance(CentralAgentRegistry::class, $this->registry);

        $analysis = (new ModuleAnalyzer(
            static fn (string $m): array => [['method' => 'GET', 'uri' => 'hostel/rooms', 'action' => 'HostelController@rooms']],
            static fn (array $c): array => ['HostelController' => ['file' => 'x', 'source' => "<?php DB::table('hostel_rooms')->get(); DB::table('hostel_allocations')->first(); DB::table('hostel_reports')->insert([]);"]],
            static fn (string $t): ?array => ['hostel_rooms' => ['columns' => ['id', 'sub_institute_id', 'room_no', 'status']], 'hostel_allocations' => ['columns' => ['id', 'sub_institute_id', 'student_id', 'room_id', 'status', 'remarks']], 'hostel_reports' => ['columns' => ['id', 'sub_institute_id', 'title', 'summary', 'created_at', 'updated_at']]][$t] ?? null,
            static fn (string $m): array => [],
        ))->analyze('hostel');
        $bp = (new BlueprintPlanner())->plan($analysis, 'Summarise hostel allocation status');
        $v = (new BlueprintValidator())->validate($bp, array_map(static fn ($d) => $d->key, $this->registry->all(self::INST)));
        $p = $this->store->propose(self::INST, 7, $bp, $v, []);
        $this->proposal = $this->store->recordTest(self::INST, $p['id'], (new BlueprintSandboxTester())->test($bp, 7));

        $executor = Mockery::mock(ExistingAgentExecutor::class);
        $executor->shouldReceive('execute')->andReturnUsing(fn (AgentDescriptor $d, McpRequestContext $s, array $in, string $ref) => $app->make(StatePipelineCatalog::class)->run($d->key, $s, $in, $ref));
        $policy = OrchestrationPolicy::fromConfig();
        $tasks = new TaskExecutionService($this->registry, $executor, new TaskAttemptRunner($policy, fn () => null, fn () => 0.0));
        $selector = (new \ReflectionClass(AgentSelector::class))->newInstanceWithoutConstructor();
        $graph = Mockery::mock(OrchestrationGraphService::class);
        $graph->shouldReceive('recordRunGraph')->andReturn(false);
        $store = new OrchestrationRunStore($this->registry, Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing());
        $this->orch = new WorkflowOrchestrator($this->registry, new TaskDecomposer($this->registry, $selector), new AgentHandoffBus(), $tasks, new ConditionEvaluator(), $store, $graph, new ParallelWaveRunner($store, $policy, $tasks), $policy);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function scope(int $inst): McpRequestContext
    {
        return new McpRequestContext(7, 'admin', $inst, [$inst], null, null, null, null, true, false);
    }

    private function activate(): void
    {
        $this->store->approve(self::INST, $this->proposal['id'], 7);
        $this->store->activate(self::INST, $this->proposal['id'], 7);
    }

    public function test_a_proposal_is_not_registered_or_runnable_until_approved_and_activated(): void
    {
        $this->assertSame('tested', $this->proposal['status']);
        $keys = array_map(static fn ($d) => $d->key, $this->registry->all(self::INST));
        $this->assertNotContains('generated:hostel', $keys);
        $this->assertSame(0, DB::table('ai_agents')->count());

        try {
            $this->orch->orchestrate('x', $this->scope(self::INST), ['tasks' => [['task_id' => 'a', 'agent_key' => 'generated:hostel']]]);
            $this->fail('An unregistered automation must not be runnable.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("Unknown agent 'generated:hostel'", $e->getMessage());
        }

        $this->expectExceptionMessage('Only an approved, tested proposal can be activated.');
        $this->store->activate(self::INST, $this->proposal['id'], 7);   // not approved yet
    }

    public function test_approval_needs_a_passing_test(): void
    {
        $p = $this->store->propose(self::INST, 7, $this->proposal['blueprint'], ['valid' => true, 'errors' => [], 'checks' => []], []);
        $this->expectExceptionMessage('has not passed its isolated test run');
        $this->store->approve(self::INST, $p['id'], 7);
    }

    public function test_activation_registers_every_agent_for_this_institute_only_and_the_registry_shows_one_automation(): void
    {
        $this->activate();
        $this->assertSame(5, DB::table('ai_agents')->where('sub_institute_id', self::INST)->count());
        $this->assertSame(0, DB::table('ai_agents')->where('sub_institute_id', self::OTHER)->count());

        $mine = $this->registry->all(self::INST);
        $keys = array_map(static fn ($d) => $d->key, $mine);
        $this->assertContains('generated:hostel', $keys);
        $this->assertNotContains('gen_hostel_reader', $keys);   // stages are shown through their automation, not twice
        $this->assertContains('pipeline:fees-stack', $keys);    // existing automation is untouched and still discovered
        $d = $this->registry->find('generated:hostel', self::INST);
        $this->assertTrue($d->available);
        $this->assertTrue($d->metadata['generated']);
        $this->assertCount(5, $d->metadata['internal_agents']);

        $other = array_map(static fn ($d) => $d->key, $this->registry->all(self::OTHER));
        $this->assertNotContains('generated:hostel', $other);   // tenant isolation of the registration

        $this->expectExceptionMessage('Only an approved, tested proposal can be activated.');
        $this->store->activate(self::INST, $this->proposal['id'], 7);   // never registered twice
    }

    public function test_the_activated_automation_runs_under_the_orchestrator_waits_for_approval_then_finishes_from_its_checkpoint(): void
    {
        $this->activate();
        $run = $this->orch->orchestrate('Run hostel', $this->scope(self::INST), ['tasks' => [['task_id' => 'auto', 'agent_key' => 'generated:hostel']]]);

        $this->assertSame('awaiting_approval', $run['status']);
        $o = $run['tasks']['auto']['result']['_orchestration'];
        $this->assertSame(['completed', 'completed', 'completed', 'awaiting_approval', 'completed'], array_column($o['stages'], 'status'));
        $this->assertSame('Hostel Draft Approval', $o['approval']['agent']);
        $this->assertSame('module_automation', $o['approval']['approve_via']);
        $this->assertStringContainsString('hostel_rooms: 5 record(s)', $o['approval']['preview']['summary'], 'the approver sees exactly what will be stored');
        $this->assertSame(0, DB::table('hostel_reports')->count(), 'nothing is stored before the administrator approves');

        // The fleet shows the real stage states of this automation.
        $seen = $this->app->make(StatePipelineCatalog::class)->observe('generated:hostel', self::INST);
        $this->assertSame('active', $seen['health']);
        $this->assertCount(5, $seen['execution']['stages']);

        $fp = $o['approval']['payload_fingerprint'];
        $this->store->approveDraft(self::INST, 'hostel', $fp, 7);
        $before = array_column($o['stages'], 'started_at');
        $final = $this->orch->resume($run['run_reference'], $this->scope(self::INST));

        $this->assertSame('completed', $final['status']);
        $this->assertSame(1, DB::table('hostel_reports')->where('sub_institute_id', self::INST)->count());
        $this->assertSame(0, DB::table('hostel_reports')->where('sub_institute_id', '!=', self::INST)->count());
        $st = $final['tasks']['auto']['result']['_orchestration']['stages'];
        $this->assertSame($before[0], $st[0]['started_at'], 'the first stages were kept, not run again');
        $this->assertSame($before[1], $st[1]['started_at']);
    }

    public function test_another_institute_cannot_run_this_automation(): void
    {
        $this->activate();
        $r = $this->app->make(StatePipelineCatalog::class)->run('generated:hostel', $this->scope(self::OTHER), [], 'RUN-X');
        $this->assertSame('failed', $r['status']);
        $this->assertSame(0, DB::table('hostel_reports')->count());
    }

    private function controller(bool $enabled = true, bool $admin = true): AutonomousDevModuleAutomationController
    {
        $policy = Mockery::mock(DevPilotPolicy::class);
        $policy->shouldReceive('enabled')->andReturn($enabled);
        $policy->shouldReceive('runTimeout')->andReturn(60);
        $check = Mockery::mock(AdministratorCheck::class);
        $check->shouldReceive('isAdministrator')->andReturn($admin);

        return new AutonomousDevModuleAutomationController($policy, $check, $this->registry, $this->store, $this->orch);
    }

    private function req(string $method, array $body, int $inst = self::INST, bool $student = false): \Illuminate\Http\Request
    {
        $r = \Illuminate\Http\Request::create('/x', $method, $body);
        $r->attributes->set('mcp_context', new McpRequestContext(7, $student ? 'student' : 'admin', $inst, [$inst], null, null, null, null, ! $student, $student));

        return $r;
    }

    private function json($response): array
    {
        return json_decode($response->getContent(), true);
    }

    public function test_the_api_refuses_non_administrators_students_and_an_installation_with_the_pilot_off(): void
    {
        $this->assertSame(403, $this->controller(true, false)->proposals($this->req('GET', []))->getStatusCode());
        $this->assertSame(403, $this->controller(true, true)->proposals($this->req('GET', [], self::INST, true))->getStatusCode());
        $this->assertSame(409, $this->controller(false, true)->proposals($this->req('GET', []))->getStatusCode());
        $this->assertSame(404, $this->controller()->show($this->req('GET', [], self::OTHER), $this->proposal['id'])->getStatusCode(), 'another institute cannot even see this proposal');
        $this->assertSame([], $this->json($this->controller()->proposals($this->req('GET', [], self::OTHER)))['data']);
    }

    public function test_the_api_enforces_test_then_approve_then_activate_then_start_in_that_order(): void
    {
        $c = $this->controller();
        $fresh = $this->store->propose(self::INST, 7, $this->proposal['blueprint'], ['valid' => true, 'errors' => [], 'checks' => []], []);
        $this->assertSame(422, $c->approve($this->req('POST', []), $fresh['id'])->getStatusCode(), 'cannot approve before the isolated test passed');
        $this->assertSame(422, $c->activate($this->req('POST', []), $this->proposal['id'])->getStatusCode(), 'cannot activate before approval');
        $this->assertSame(409, $c->start($this->req('POST', []), $this->proposal['id'])->getStatusCode(), 'cannot start before activation');

        $this->assertSame('approved', $this->json($c->approve($this->req('POST', []), $this->proposal['id']))['data']['status']);
        $this->assertSame(0, DB::table('ai_agents')->count(), 'approval alone registers nothing');
        $this->assertSame('active', $this->json($c->activate($this->req('POST', []), $this->proposal['id']))['data']['status']);
        $this->assertSame(5, DB::table('ai_agents')->count());

        $start = $this->json($c->start($this->req('POST', []), $this->proposal['id']));
        $run = $start['data']['run'];
        $this->assertSame('awaiting_approval', $run['status']);
        $fp = $run['tasks']['automation']['result']['_orchestration']['approval']['payload_fingerprint'];
        $this->assertSame(0, DB::table('hostel_reports')->count());

        try {
            $c->approveDraft($this->req('POST', ['module' => 'hostel', 'fingerprint' => 'zz', 'run_reference' => $run['run_reference']]));
            $this->fail('A malformed draft reference must be refused.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('fingerprint', $e->errors());
        }
        // Approving some OTHER draft (a well-formed but wrong reference) does not release this one.
        $wrong = $this->json($c->approveDraft($this->req('POST', ['module' => 'hostel', 'fingerprint' => str_repeat('a', 40), 'run_reference' => $run['run_reference']])));
        $this->assertSame('awaiting_approval', $wrong['data']['run']['status']);
        $this->assertSame(0, DB::table('hostel_reports')->count(), 'nothing is stored for a draft nobody approved');
        $done = $this->json($c->approveDraft($this->req('POST', ['module' => 'hostel', 'fingerprint' => $fp, 'run_reference' => $run['run_reference']])));
        $this->assertSame('completed', $done['data']['run']['status']);
        $this->assertSame(1, DB::table('hostel_reports')->where('sub_institute_id', self::INST)->count());
    }

    public function test_analysing_a_module_validates_the_request_and_never_registers_anything(): void
    {
        $c = $this->controller();
        foreach ([['module' => 'bad module!', 'instruction' => 'Summarise hostel allocation status'], ['module' => 'hostel', 'instruction' => 'short']] as $body) {
            try {
                $c->analyze($this->req('POST', $body));
                $this->fail('An invalid request must be refused.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->assertSame(0, DB::table('ai_agents')->count());
    }
}
