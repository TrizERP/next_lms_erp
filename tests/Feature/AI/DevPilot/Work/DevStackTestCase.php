<?php

namespace Tests\Feature\AI\DevPilot\Work;

use App\Domain\AI\Agents\AgentRegistry;
use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\DevPilot\Approval\DevApprovalService;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\DevPilotRegistrar;
use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\AgentDirectory;
use App\Domain\AI\DevPilot\Work\ProjectService;
use App\Domain\AI\DevPilot\Work\RegistryAgentDirectory;
use App\Domain\AI\DevPilot\Work\RepositoryService;
use App\Domain\AI\DevPilot\Work\RequirementService;
use App\Domain\AI\DevPilot\Work\RequirementToTaskWorkflow;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Orchestration\AgentHandoffBus;
use App\Domain\AI\Orchestration\AgentSelector;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\ParallelWaveRunner;
use App\Domain\AI\Orchestration\TaskAttemptRunner;
use App\Domain\AI\Orchestration\TaskDecomposer;
use App\Domain\AI\Orchestration\TaskExecutionService;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\Recommendations\RecommendationDrafter;
use App\Domain\AI\Signals\SignalStore;
use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Governance\GovernanceReport;
use App\Domain\Governance\GovernanceValidator;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\Ontology\EntityResolver;
use App\Domain\Workflow\ConditionEvaluator;
use App\Models\AutonomousDev\DevApproval;
use App\Models\AutonomousDev\DevExecutionRecord;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The shared boot for tests of the requirement-to-task work through the REAL stack: the registrar registers the agents, the real registry and orchestrator run
 * them, the real AgentRunner executes each one, and the sandbox is a real directory with real git and php child processes.
 * Only the language model is scripted. SQLite :memory: only, a temp sandbox, no network.
 */
abstract class DevStackTestCase extends TestCase
{
    protected const INSTITUTE = 259;
    protected const CALCULATOR = "<?php\n\nfinal class Calculator\n{\n    public function add(int|float \$a, int|float \$b): int|float\n    {\n        return \$a + \$b;\n    }\n\n    public function subtract(int|float \$a, int|float \$b): int|float\n    {\n        return \$a - \$b;\n    }\n\n    public function multiply(int|float \$a, int|float \$b): int|float\n    {\n        return \$a * \$b;\n    }\n\n    public function divide(int|float \$a, int|float \$b): int|float\n    {\n        if (\$b == 0) {\n            throw new InvalidArgumentException('Division by zero');\n        }\n\n        return \$a / \$b;\n    }\n}\n";

    protected string $root;
    protected Container $app;
    protected DevPilotPolicy $policy;
    protected QueuedDevModel $model;
    protected McpRequestContext $scope;
    protected RequirementToTaskWorkflow $workflow;
    protected RequirementService $requirements;
    protected DevApprovalService $sandboxApprovals;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 5));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
            'view' => ['paths' => [], 'compiled' => sys_get_temp_dir()],
            'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']], 'failed' => ['driver' => 'null']],
        ]));
        foreach ([
            \Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class,
            \Illuminate\Cache\CacheServiceProvider::class, \Illuminate\Bus\BusServiceProvider::class, \Illuminate\Queue\QueueServiceProvider::class,
            \Illuminate\Translation\TranslationServiceProvider::class, \Illuminate\Validation\ValidationServiceProvider::class,
            \Illuminate\Events\EventServiceProvider::class, \Illuminate\View\ViewServiceProvider::class, \Illuminate\Routing\RoutingServiceProvider::class,
        ] as $provider) {
            $app->register(new $provider($app));
        }
        $app->boot();   // sets the Eloquent connection resolver
        Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->app = $app;
        $app->instance('request', \Illuminate\Http\Request::create('/'));
        // Normally installed by the framework's foundation provider; controllers call $request->validate().
        \Illuminate\Http\Request::macro('validate', function (array $rules, ...$params) {
            return validator()->validate($this->all(), $rules, ...$params);
        });
        $app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(\Throwable $e) { throw $e; }
            public function shouldReport(\Throwable $e) { return true; }
            public function render($request, \Throwable $e) { throw $e; }
            public function renderForConsole($output, \Throwable $e) { throw $e; }
        });

        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'This test must never touch the shared database.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        foreach (['2026_08_20_000004_create_ai_agent_tables', '2026_08_20_000005_create_workflow_tables', '2026_12_07_100000_create_autonomous_dev_tables'] as $migration) {
            (require dirname(__DIR__, 5) . "/database/migrations/{$migration}.php")->up();
        }
        DB::table('workflow_definitions')->insert([
            'workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY, 'name' => 'Master', 'domain' => 'k12', 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        config(['ai.orchestration' => [
            'queue_store' => 'database',
            'retry' => ['default_retries' => 1, 'max_retries_cap' => 3, 'base_delay' => 0, 'factor' => 2, 'max_delay' => 0, 'jitter_pct' => 0],
            'timeouts' => ['task_timeout' => 300, 'run_timeout' => 120],
            'parallel' => ['enabled' => false, 'queue' => 'orchestration', 'claim_wait' => 0, 'poll_ms' => 50],
            'lease' => ['seconds' => 900, 'max_attempts' => 3],
            'goal' => ['enabled' => true, 'max_iterations' => 3, 'max_tasks' => 12, 'max_delegations' => 4, 'ai_module' => 'agent_reasoning'],
            'chat_mode' => 'off', 'chat_timeout' => 30,
        ]]);

        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'devpilot-r2t-' . bin2hex(random_bytes(4));
        $this->scope = new McpRequestContext(7, 'admin', self::INSTITUTE, [self::INSTITUTE], null, null, null, null, true, false);
        $this->boot(['enabled' => true]);
        (new DevPilotRegistrar())->apply(self::INSTITUTE);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        Container::setInstance(null);
        if (is_dir($this->root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                @chmod($f->getPathname(), 0777);
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->root);
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    protected function boot(array $overrides): void
    {
        $this->policy = new DevPilotPolicy($overrides + [
            'enabled' => true,
            'sandbox_root' => $this->root,
            'seed_roots' => [dirname(__DIR__, 5) . '/resources/dev-pilot'],
            'command_timeout' => 30,
            'require_plan_approval' => true,
        ]);
        $this->model = new QueuedDevModel();
        $this->sandboxApprovals = new DevApprovalService();
        $audit = Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing();
        $this->app->instance(DevPilotPolicy::class, $this->policy);
        $this->app->instance(DevModel::class, $this->model);
        $this->app->instance(AiAuditLogger::class, $audit);
        $this->app->instance(DevApprovalService::class, $this->sandboxApprovals);

        $governance = Mockery::mock(GovernanceValidator::class);
        $governance->shouldReceive('authorizeRole')->andReturnUsing(
            fn (McpRequestContext $s, array $roles) => in_array($s->role, $roles, true) ? GovernanceReport::pass(['governance.role_permitted']) : GovernanceReport::fail([['rule' => 'governance.role_permitted', 'message' => 'no', 'context' => []]])
        );
        $agentRegistry = new AgentRegistry();
        $runner = new AgentRunner(
            $agentRegistry, $this->app, $governance, $audit,
            Mockery::mock(EntityResolver::class), Mockery::mock(GraphQueryService::class), Mockery::mock(SignalStore::class), Mockery::mock(EvidenceStore::class),
            Mockery::mock(CaseBuilder::class), Mockery::mock(ExplanationBuilder::class), Mockery::mock(RecommendationDrafter::class), Mockery::mock(ContextGraphResolver::class)
        );
        $executor = new ExistingAgentExecutor(
            $runner, $this->app, Mockery::mock(AdministratorCheck::class), Mockery::mock(EntityResolver::class), Mockery::mock(GraphQueryService::class),
            Mockery::mock(SignalStore::class), Mockery::mock(EvidenceStore::class), Mockery::mock(CaseBuilder::class), Mockery::mock(ExplanationBuilder::class), Mockery::mock(RecommendationDrafter::class)
        );
        $registry = new CentralAgentRegistry($agentRegistry, $this->app);
        $store = new OrchestrationRunStore($registry, Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing());
        $orchPolicy = OrchestrationPolicy::fromConfig();
        $tasks = new TaskExecutionService($registry, $executor, new TaskAttemptRunner($orchPolicy, fn () => null, fn () => 0.0));
        $graph = Mockery::mock(OrchestrationGraphService::class);
        $graph->shouldReceive('recordRunGraph')->andReturn(false);
        $selector = (new \ReflectionClass(AgentSelector::class))->newInstanceWithoutConstructor();
        $orchestrator = new WorkflowOrchestrator(
            $registry, new TaskDecomposer($registry, $selector), new AgentHandoffBus(), $tasks, new ConditionEvaluator(), $store,
            $graph, new ParallelWaveRunner($store, $orchPolicy, $tasks), $orchPolicy
        );
        $this->app->instance(OrchestrationRunStore::class, $store);
        $this->app->instance(CentralAgentRegistry::class, $registry);
        $this->app->instance(WorkflowOrchestrator::class, $orchestrator);
        $this->app->bind(AgentDirectory::class, RegistryAgentDirectory::class);

        $this->workflow = $this->app->make(RequirementToTaskWorkflow::class);
        $this->requirements = $this->app->make(RequirementService::class);
    }

    // --- scripting ---------------------------------------------------------------------------------------------------

    protected function requirement(): DevRequirement
    {
        $projects = $this->app->make(ProjectService::class);
        $project = $projects->create($this->scope, ['project_key' => 'calc', 'name' => 'Calculator']);
        $this->app->make(RepositoryService::class)->create($this->scope, $project->id, [
            'name' => 'Sample', 'seed_path' => dirname(__DIR__, 5) . '/resources/dev-pilot/sample-repo', 'stack' => ['php'], 'test_command' => ['php', 'tests/run.php'],
        ]);

        return $this->requirements->create($this->scope, $project->id, ['title' => 'Arithmetic', 'body' => 'Add multiply and divide to the calculator. Divide by zero must throw.', 'priority' => 2]);
    }

    /** @param array<int, string> $codeFiles */
    protected function scriptAnalysis(array $codeFiles = ['src/Calculator.php']): void
    {
        $this->model->queue('and plan the work', [
            'summary' => 'Add multiply and divide.',
            'functional_requirements' => ['Multiply', 'Divide'],
            'technical_requirements' => ['Pure PHP'],
            'user_stories' => [['ref' => 'US-1', 'as_a' => 'user', 'i_want' => 'arithmetic', 'so_that' => 'I can compute',
                'acceptance_criteria' => [['given' => 'a calculator', 'when' => 'I multiply 4 by 3', 'then' => 'I get 12']]]],
            'implementation_steps' => ['Add the methods', 'Run the tests'],
            'tasks' => [
                ['ref' => 'code', 'title' => 'Add multiply and divide', 'task_type' => 'coding', 'story_ref' => 'US-1', 'priority' => 1, 'affected_files' => $codeFiles],
                ['ref' => 'test', 'title' => 'Run the tests', 'task_type' => 'testing', 'depends_on' => ['code']],
                ['ref' => 'review', 'title' => 'Review the change', 'task_type' => 'review', 'depends_on' => ['test']],
            ],
            'risks' => [],
            'needs_clarification' => false,
        ]);
    }

    protected function scriptCodingAndReview(string $verdict = 'approve'): void
    {
        $this->model->queue('write code for one step', ['files' => [['path' => 'src/Calculator.php', 'content' => self::CALCULATOR]]]);
        $this->model->queue('review a code change', ['verdict' => $verdict, 'findings' => []]);
    }

    protected function approval(string $subjectType): DevApproval
    {
        $approval = DevApproval::where('subject_type', $subjectType)->where('status', 'pending')->latest('id')->first();
        $this->assertNotNull($approval, "A pending {$subjectType} approval is expected.");

        return $approval;
    }

    /** @return array<string, string> reference => status */
    protected function statuses(DevRequirement $r): array
    {
        return DevTask::where('requirement_id', $r->id)->orderBy('id')->pluck('status', 'reference')->all();
    }
}
