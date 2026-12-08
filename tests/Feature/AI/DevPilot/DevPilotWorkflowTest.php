<?php

namespace Tests\Feature\AI\DevPilot;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\Agents\AgentManifest;
use App\Domain\AI\Agents\AgentRegistry;
use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\DevPilot\Agents\CodeDevelopmentAgent;
use App\Domain\AI\DevPilot\Agents\CodeReviewAgent;
use App\Domain\AI\DevPilot\Agents\ErrorFixingAgent;
use App\Domain\AI\DevPilot\Agents\GitHubIntegrationAgent;
use App\Domain\AI\DevPilot\Agents\PlanningAgent;
use App\Domain\AI\DevPilot\Agents\RequirementAnalysisAgent;
use App\Domain\AI\DevPilot\Agents\TestingAgent;
use App\Domain\AI\DevPilot\Approval\DevApprovalService;
use App\Domain\AI\DevPilot\Audit\DevAuditTrail;
use App\Domain\AI\DevPilot\DevPilotCatalog;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\DevPilotRegistrar;
use App\Domain\AI\DevPilot\DevPilotWorkflow;
use App\Domain\AI\DevPilot\GitHub\GitHubClientFactory;
use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Orchestration\AgentHandoffBus;
use App\Domain\AI\Orchestration\AgentSelector;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\GoalPlanner;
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
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The Autonomous Development pilot end to end, through the REAL stack: the seven agents are registered as `ai_agents` rows by
 * the registrar and discovered by the real registry; the real orchestrator runs them; the real AgentRunner and
 * ExistingAgentExecutor run each one; the sandbox is a real temp directory with real git and php child processes.
 *
 * What is scripted: the language model (a queue of canned JSON answers) and nothing else. GitHub is the recorded fake.
 * Safety: SQLite :memory: only (asserted first), a temp sandbox root, no network, no shared database.
 */
final class DevPilotWorkflowTest extends TestCase
{
    private string $root;
    private Container $app;
    private DevPilotPolicy $policy;
    private OrchestrationRunStore $store;
    private WorkflowOrchestrator $orch;
    private McpRequestContext $scope;
    private ScriptedDevModel $model;
    private DevApprovalService $approvals;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 4));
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
        Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->app = $app;
        $app->instance('request', \Illuminate\Http\Request::create('/'));
        // Normally installed by the framework's foundation provider.
        \Illuminate\Http\Request::macro('validate', function (array $rules, ...$params) {
            return validator()->validate($this->all(), $rules, ...$params);
        });
        // Unexpected exceptions must fail the test loudly instead of becoming a quiet 500.
        $app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(\Throwable $e) { throw $e; }
            public function shouldReport(\Throwable $e) { return true; }
            public function render($request, \Throwable $e) { throw $e; }
            public function renderForConsole($output, \Throwable $e) { throw $e; }
        });

        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'This test must never touch the shared database.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        (require dirname(__DIR__, 4) . '/database/migrations/2026_08_20_000004_create_ai_agent_tables.php')->up();
        (require dirname(__DIR__, 4) . '/database/migrations/2026_08_20_000005_create_workflow_tables.php')->up();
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

        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'devpilot-wf-' . bin2hex(random_bytes(4));
        $this->boot(true);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        Container::setInstance(null);
        $this->rrmdir($this->root);
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            @chmod($f->getPathname(), 0777);
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** Build the whole stack. `$enabled` is the pilot's master switch. */
    private function boot(bool $enabled): void
    {
        $this->policy = new DevPilotPolicy([
            'enabled' => $enabled,
            'sandbox_root' => $this->root,
            'seed_path' => dirname(__DIR__, 4) . '/resources/dev-pilot/sample-repo',
            'command_timeout' => 30,
            'fix_attempts' => 2,
        ]);
        $this->model = new ScriptedDevModel();
        $this->approvals = new DevApprovalService();
        $this->scope = new McpRequestContext(7, 'admin', 259, [259], null, null, null, null, true, false);

        $audit = Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing();
        $this->app->instance(DevPilotPolicy::class, $this->policy);
        $this->app->instance(DevModel::class, $this->model);
        $this->app->instance(GitHubClientFactory::class, new GitHubClientFactory());
        $this->app->instance(AiAuditLogger::class, $audit);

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
        $this->store = new OrchestrationRunStore($registry, Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing());
        $orchPolicy = OrchestrationPolicy::fromConfig();
        $tasks = new TaskExecutionService($registry, $executor, new TaskAttemptRunner($orchPolicy, fn () => null, fn () => 0.0));
        $graph = Mockery::mock(OrchestrationGraphService::class);
        $graph->shouldReceive('recordRunGraph')->andReturn(false);
        $selector = (new \ReflectionClass(AgentSelector::class))->newInstanceWithoutConstructor();

        $this->orch = new WorkflowOrchestrator(
            $registry, new TaskDecomposer($registry, $selector), new AgentHandoffBus(), $tasks, new ConditionEvaluator(), $this->store,
            $graph, new ParallelWaveRunner($this->store, $orchPolicy, $tasks), $orchPolicy
        );
        $this->app->instance(OrchestrationRunStore::class, $this->store);
        $this->registry = $registry;
    }

    private CentralAgentRegistry $registry;

    private function register(?int $institute = 259): void
    {
        (new DevPilotRegistrar())->apply($institute);
    }

    private function workflow(): DevPilotWorkflow
    {
        return new DevPilotWorkflow($this->policy, $this->orch);
    }

    private function gitOut(string $workspace, array $argv): string
    {
        return trim(SandboxWorkspace::open($this->policy, 259, $workspace)->runner()->run($argv)['stdout']);
    }

    private function admin(): McpRequestContext
    {
        return $this->scope;
    }

    private function approveAll(string $workspace): array
    {
        $ws = SandboxWorkspace::open($this->policy, 259, $workspace);
        $done = [];
        foreach ($this->approvals->list($ws) as $a) {
            if ($a['status'] === 'pending') {
                $this->approvals->decide($ws, $a['id'], true, $this->admin(), true, 'ok in test');
                $done[] = $a['kind'];
            }
        }

        return $done;
    }

    /** @return array<string, array<string, mixed>> */
    private function tasksOf(array $run): array
    {
        return array_column($run['tasks'], null, 'task_id');
    }

    // ------------------------------------------------------------------------------------ registration

    public function test_the_agents_register_idempotently_and_are_discovered_from_the_database(): void
    {
        // The seven pilot agents plus the Development Manager and Requirement Analyst.
        $count = count(DevPilotCatalog::definitions());
        $this->assertSame(9, $count);
        $registrar = new DevPilotRegistrar();
        $this->assertSame(array_fill(0, $count, 'create'), array_column($registrar->plan(259), 'action'), 'dry run reports; writes nothing');
        $this->assertSame(0, DB::table('ai_agents')->count());

        $registrar->apply(259);
        $this->assertSame($count, DB::table('ai_agents')->count());
        $this->assertSame(array_fill(0, $count, 'unchanged'), array_column($registrar->plan(259), 'action'));
        $registrar->apply(259);
        $this->assertSame($count, DB::table('ai_agents')->count(), 'running it again adds nothing');

        $found = [];
        foreach ($this->registry->all(259) as $d) {
            if ($d->product === 'autonomous_dev') {
                $found[$d->key] = $d;
            }
        }
        $this->assertSame(DevPilotCatalog::ORDER, array_keys(array_intersect_key(array_flip(DevPilotCatalog::ORDER), $found)));
        $this->assertCount($count, $found);
        $this->assertArrayHasKey('dev_manager', $found);
        $this->assertArrayHasKey('dev_requirement_analyst', $found);
        foreach ($found as $d) {
            $this->assertTrue($d->available, $d->key . ': ' . $d->unavailableReason);
            $this->assertSame(['admin'], $d->allowedRoles);
            $this->assertTrue($d->mayExecuteActions);
            $this->assertSame([], $d->tools, 'no data tools at all');
        }
        $this->assertCount(0, array_filter($this->registry->all(999), fn ($d) => $d->product === 'autonomous_dev'), 'another institute does not see them');
    }

    public function test_agents_that_change_files_are_never_offered_to_the_goal_planner_or_delegation(): void
    {
        $this->register();
        $planner = new GoalPlanner($this->registry, (new \ReflectionClass(\App\Domain\AI\Configuration\AiModelClientFactory::class))->newInstanceWithoutConstructor(), OrchestrationPolicy::fromConfig());
        $offered = array_keys($planner->catalog($this->scope));
        $this->assertSame([], array_values(array_filter($offered, fn ($k) => str_starts_with($k, 'dev_'))));

        $state = ['run_reference' => 'X', 'tasks' => [], 'delegations' => 0];
        $logs = [];
        $added = $this->orch->delegate($state, '', [['agent_key' => 'dev_code_development']], $this->scope, function () {});
        $this->assertSame([], $added, 'one agent cannot start a file-changing agent');
    }

    // ------------------------------------------------------------------------------------- the pipeline

    public function test_the_whole_workflow_with_a_fix_and_three_human_approvals(): void
    {
        $this->register();
        $this->model->useHappyPathWithBuggyFirstDraft();

        $first = $this->workflow()->start('Add multiply and divide to the Calculator class. Divide by zero must throw.', $this->scope);
        $ws = $first['workspace'];
        $run = $first['run'];
        $t = $this->tasksOf($run);

        // The agents ran in order, handing results on, and the broken first draft was repaired.
        foreach (['analyse', 'plan', 'code', 'test', 'fix', 'review'] as $id) {
            $this->assertSame('completed', $t[$id]['status'], "{$id}: " . ($t[$id]['error'] ?? ''));
        }
        $this->assertFalse($t['test']['result']['passed'], 'the first draft fails its tests');
        $this->assertTrue($t['fix']['result']['passed'], 'the error-fixing agent repaired it');
        $this->assertSame(1, $t['fix']['result']['attempts']);
        $this->assertSame('approve', $t['review']['result']['verdict']);
        $this->assertSame(['src/Calculator.php'], $t['code']['result']['files_written']);
        $this->assertSame('Requirement analysed.' !== '' ? 'completed' : '', $t['analyse']['status']);
        $this->assertNotEmpty($run['handoffs']);

        // It stopped at the commit approval, without retrying, and nothing was committed.
        $this->assertSame('awaiting_approval', $t['github']['status']);
        $this->assertSame(1, $t['github']['attempts'], 'waiting for a person is not retried');
        $this->assertStringContainsString('Awaiting human approval', $t['github']['error']);
        $this->assertStringContainsString('commit-', $t['github']['error']);
        $this->assertSame('awaiting_approval', $run['status'], 'a run paused for a person is not failed or partial');
        $this->assertSame(0, DB::table('ai_agent_runs')->where('agent_key', 'dev_github_integration')->where('status', 'failed')->count(), 'nothing is recorded as failed');
        $this->assertSame(1, DB::table('ai_agent_runs')->where('agent_key', 'dev_github_integration')->where('status', 'awaiting_approval')->count());
        $this->assertSame('awaiting_approval', DB::table('workflow_runs')->where('run_reference', $run['run_reference'])->value('status'));
        $this->assertStringStartsWith('dev-pilot/', $this->gitOut($ws, ['git', 'rev-parse', '--abbrev-ref', 'HEAD']));
        $this->assertSame(1, substr_count($this->gitOut($ws, ['git', 'log', '--oneline', '-n', '5']), "\n") + 1, 'only the baseline commit exists');

        // Commit approval -> resume -> stops at the pull-request approval.
        $this->assertSame(['commit'], $this->approveAll($ws));
        $second = $this->orch->resume($run['run_reference'], $this->scope);
        $t = $this->tasksOf($second);
        $this->assertSame('awaiting_approval', $t['github']['status']);
        $this->assertStringContainsString('pull_request-', $t['github']['error']);
        $this->assertSame('completed', $t['code']['status']);
        $this->assertSame(1, $t['code']['attempts'], 'finished tasks are not run again on resume');
        $this->assertStringContainsString('dev-pilot: Add multiply and divide', $this->gitOut($ws, ['git', 'log', '--oneline', '-n', '1']));

        // Pull-request approval -> resume -> done. Recorded, not real, not merged.
        $this->assertSame(['pull_request'], $this->approveAll($ws));
        $third = $this->orch->resume($run['run_reference'], $this->scope);
        $t = $this->tasksOf($third);
        $this->assertSame('completed', $third['status']);
        $this->assertSame('completed', $t['github']['status'], $t['github']['error'] ?? '');
        $result = $t['github']['result'];
        $this->assertFalse($result['merged']);
        $this->assertTrue($result['recorded_only']);
        $this->assertTrue($result['pull_request']['fake']);
        $this->assertStringStartsWith('dev-pilot/', $result['branch']);
        $this->assertNotSame('main', $result['branch']);

        $recording = file_get_contents(SandboxWorkspace::open($this->policy, 259, $ws)->controlPath() . '/github-recording.jsonl');
        $this->assertSame(2, substr_count($recording, "\n"), 'one recorded push and one recorded pull request');
        $this->assertStringNotContainsString('"merge', $recording);

        // The audit trail has every gate and every action.
        $events = array_column(DevAuditTrail::read(SandboxWorkspace::open($this->policy, 259, $ws)->controlPath(), 500), 'event');
        foreach (['dev_pilot.workspace.created', 'dev_pilot.agent.started', 'dev_pilot.approval.requested', 'dev_pilot.approval.approved', 'dev_pilot.approval.used',
            'dev_pilot.commit.created', 'dev_pilot.github.create_pull_request', 'dev_pilot.fix.attempt', 'dev_pilot.files.written'] as $event) {
            $this->assertContains($event, $events);
        }

        // Persistent state and the platform's own run history.
        $this->assertSame(3, DB::table('workflow_runs')->where('run_reference', $run['run_reference'])->value('state') ? 3 : 0);
        $this->assertGreaterThanOrEqual(7, DB::table('ai_agent_runs')->where('sub_institute_id', 259)->count(), 'each agent run is in ai_agent_runs');
    }

    public function test_a_sensitive_file_blocks_the_whole_change_until_a_person_approves_that_content(): void
    {
        $this->register();
        $this->model->usePlanTouching('composer.json');

        $first = $this->workflow()->start('Add a composer manifest and a multiply method.', $this->scope);
        $ws = $first['workspace'];
        $t = $this->tasksOf($first['run']);
        $this->assertSame('awaiting_approval', $t['code']['status']);
        $this->assertStringContainsString('file_change-', $t['code']['error']);
        $this->assertSame(1, $t['code']['attempts']);
        $this->assertSame('blocked_by_dependency', $t['test']['status'] ?? 'blocked_by_dependency');

        $repo = SandboxWorkspace::open($this->policy, 259, $ws)->repoPath();
        $this->assertFileDoesNotExist($repo . '/composer.json');
        $this->assertStringNotContainsString('multiply', file_get_contents($repo . '/src/Calculator.php'), 'not even the non-sensitive file was written');

        $this->approveAll($ws);
        $second = $this->orch->resume($first['run']['run_reference'], $this->scope);
        $t = $this->tasksOf($second);
        $this->assertSame('completed', $t['code']['status'], $t['code']['error'] ?? '');
        $this->assertFileExists($repo . '/composer.json');
        $this->assertSame(['composer.json'], $t['code']['result']['sensitive_files']);
    }

    public function test_a_rejected_change_is_never_applied_and_the_run_does_not_pass_it(): void
    {
        $this->register();
        $this->model->usePlanTouching('config/app.php');

        $first = $this->workflow()->start('Add a config file.', $this->scope);
        $ws = SandboxWorkspace::open($this->policy, 259, $first['workspace']);
        $pending = $this->approvals->list($ws)[0];
        $this->approvals->decide($ws, $pending['id'], false, $this->scope, true, 'not allowed');

        $second = $this->orch->resume($first['run']['run_reference'], $this->scope);
        $t = $this->tasksOf($second);
        $this->assertSame('failed', $t['code']['status']);
        $this->assertStringContainsString('rejected', $t['code']['error']);
        $this->assertFileDoesNotExist($ws->repoPath() . '/config/app.php');
        $this->assertNotContains($t['github']['status'] ?? 'x', ['completed']);
        $this->assertSame([], (new \App\Domain\AI\DevPilot\GitHub\RecordedGitHubClient($ws->controlPath() . '/github-recording.jsonl', $ws->audit()))->recorded());
    }

    public function test_a_review_that_blocks_stops_the_branch_commit_and_pull_request(): void
    {
        $this->register();
        $this->model->useDangerousCode();

        $first = $this->workflow()->start('Add a run method to the calculator.', $this->scope);
        $t = $this->tasksOf($first['run']);
        $this->assertSame('completed', $t['review']['status'], json_encode(array_map(fn ($x) => [$x['status'], $x['error'] ?? null], $t)));
        $this->assertSame('changes_requested', $t['review']['result']['verdict']);
        $this->assertNotEmpty($t['review']['result']['blocking_findings']);
        $this->assertSame('failed', $t['github']['status']);
        $this->assertStringContainsString('review did not approve', $t['github']['error']);
        $this->assertSame(1, $t['github']['attempts']);

        $ws = SandboxWorkspace::open($this->policy, 259, $first['workspace']);
        $this->assertSame('main', $ws->runner()->currentBranch(), 'no feature branch was even created');
        $this->assertSame([], $this->approvals->list($ws), 'nothing was put in front of a person');
    }

    public function test_hostile_model_output_is_refused_and_nothing_is_written(): void
    {
        $this->register();
        foreach ([
            ['../../escape.php', '<?php // x'],
            ['.env', 'APP_KEY=abc'],
            ['.git/hooks/pre-commit', '#!/bin/sh'],
            ['src/Calculator.php', '<?php $password = "hunter2hunter2";'],
        ] as $n => [$path, $content]) {
            $this->model->useFiles($path, $content);
            $run = $this->workflow()->start('Add multiply.' . str_repeat('!', $n), $this->scope);
            $t = $this->tasksOf($run['run']);
            $this->assertSame('failed', $t['code']['status'], "{$path} must be refused");
            $this->assertSame(1, $t['code']['attempts'], 'a refusal is not retried');
            $repo = SandboxWorkspace::open($this->policy, 259, $run['workspace'])->repoPath();
            $this->assertStringNotContainsString('hunter2', file_get_contents($repo . '/src/Calculator.php'));
            $this->assertFileDoesNotExist($repo . '/.env');
        }
        $this->assertFileDoesNotExist($this->root . '/escape.php');
    }

    public function test_a_model_outage_is_retried_but_a_refusal_is_not(): void
    {
        $this->register();
        $this->model->useOutage();
        $run = $this->workflow()->start('Add multiply to the calculator.', $this->scope);
        $t = $this->tasksOf($run['run']);
        $this->assertSame('failed', $t['analyse']['status']);
        $this->assertSame(2, $t['analyse']['attempts'], 'a provider failure is retried once');
        $this->assertSame('blocked_by_dependency', $t['plan']['status']);
    }

    public function test_the_master_switch_keeps_every_agent_from_running(): void
    {
        $this->register();
        $this->boot(false);
        try {
            $this->workflow()->start('Add multiply.', $this->scope);
            $this->fail('Started while switched off.');
        } catch (SandboxViolation $e) {
            $this->assertStringContainsString('switched off', $e->getMessage());
        }

        // Even with a workspace in hand, each agent refuses on its own.
        $on = new DevPilotPolicy(['enabled' => true, 'sandbox_root' => $this->root, 'seed_path' => $this->policy->seedPath()]);
        SandboxWorkspace::create($on, 259, 'switch-test-01');
        $tasks = [['task_id' => 'a', 'agent_key' => 'dev_requirement_analysis']];
        $run = $this->orch->orchestrate('x', $this->scope, ['tasks' => $tasks, 'input' => ['workspace' => 'switch-test-01', 'requirement' => 'Add multiply']]);
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('switched off', $this->tasksOf($run)['a']['error']);
        $this->assertSame([], $this->model->calls, 'the model was never called');
    }

    public function test_only_the_owning_institute_can_run_or_approve_in_a_workspace(): void
    {
        $this->register(259);
        $this->register(999);
        $this->model->usePlanTouching('composer.json');
        $first = $this->workflow()->start('Add composer manifest.', $this->scope);

        // Another institute's admin runs the same agents against that workspace name: it does not exist for them.
        $other = new McpRequestContext(5, 'admin', 999, [999], null, null, null, null, true, false);
        $run = $this->orch->orchestrate('x', $other, ['tasks' => [['task_id' => 'a', 'agent_key' => 'dev_testing']], 'input' => ['workspace' => $first['workspace']]]);
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('No such workspace', $this->tasksOf($run)['a']['error']);

        $ws = SandboxWorkspace::open($this->policy, 259, $first['workspace']);
        $id = $this->approvals->list($ws)[0]['id'];
        $this->expectException(SandboxViolation::class);
        $this->approvals->decide($ws, $id, true, $other, true);
    }

    public function test_staff_and_students_cannot_use_the_pilot_agents(): void
    {
        $this->register();
        $staff = new McpRequestContext(8, 'staff', 259, [259], null, null, null, null, false, false);
        $student = new McpRequestContext(9, 'student', 259, [259], null, null, null, null, false, true);
        foreach ([$staff, $student] as $who) {
            try {
                $run = $this->orch->orchestrate('x', $who, ['tasks' => [['task_id' => 'a', 'agent_key' => 'dev_testing']]]);
                $this->assertNotSame('completed', $run['status']);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('not permitted', $e->getMessage());
            }
        }
        $this->assertCount(0, $this->model->calls);
    }

    // ------------------------------------------------------------------------- each agent, on its own

    private function context(string $agentKey, array $input, ?McpRequestContext $scope = null): AgentContext
    {
        $manifest = new AgentManifest(1, $agentKey, $agentKey, DevPilotCatalog::DOMAIN, 'X', mayExecuteActions: true, allowedRoles: ['admin']);

        return new AgentContext(
            $manifest, $scope ?? $this->scope, 0, $input, Mockery::mock(EntityResolver::class), Mockery::mock(GraphQueryService::class), Mockery::mock(SignalStore::class),
            Mockery::mock(EvidenceStore::class), Mockery::mock(CaseBuilder::class), Mockery::mock(ExplanationBuilder::class), Mockery::mock(RecommendationDrafter::class), Mockery::mock(ContextGraphResolver::class)
        );
    }

    private function newWorkspace(): SandboxWorkspace
    {
        return SandboxWorkspace::create($this->policy, 259, 'dp-' . bin2hex(random_bytes(5)));
    }

    public function test_requirement_agent_returns_valid_paths_and_stops_to_ask_when_it_must(): void
    {
        $ws = $this->newWorkspace();
        $this->model->queue('analyse a software requirement', ['summary' => 'Needs multiply', 'goals' => ['multiply'], 'affected_files' => ['src/Calculator.php', '../etc/passwd', '.env', 'composer.json'], 'risks' => [], 'needs_clarification' => false, 'questions' => []]);
        $agent = new RequirementAnalysisAgent($this->policy, $this->model);
        $r = $agent->run($this->context('dev_requirement_analysis', ['workspace' => $ws->runKey, 'requirement' => 'Add multiply']));
        $this->assertSame(['src/Calculator.php', 'composer.json'], $r['affected_files']);
        $this->assertSame(['composer.json'], $r['sensitive_files']);

        $this->model->queue('analyse a software requirement', ['needs_clarification' => true, 'questions' => ['Which rounding?']]);
        $this->expectException(SandboxViolation::class);
        $this->expectExceptionMessage('Which rounding?');
        $agent->run($this->context('dev_requirement_analysis', ['workspace' => $ws->runKey, 'requirement' => 'Add rounding']));
    }

    public function test_planning_agent_makes_the_plan_safe(): void
    {
        $ws = $this->newWorkspace();
        $steps = PlanningAgent::validateSteps([
            ['id' => 'a', 'title' => 'one', 'files' => ['src/A.php', '../bad.php', '.env'], 'depends_on' => ['b', 'ghost', 'a']],
            ['id' => 'b', 'title' => 'two', 'files' => ['src/B.php', 'src/A.php'], 'depends_on' => ['a']],
            ['id' => 'c', 'title' => 'no files', 'files' => ['../x']],
        ], $ws, 10);

        $this->assertSame(['a', 'b'], array_column($steps, 'id'));
        $this->assertSame(['src/A.php'], $steps[0]['files']);
        $this->assertSame(['src/B.php'], $steps[1]['files'], 'a file belongs to one step only');
        $this->assertSame([], $steps[0]['depends_on'], 'the a<->b cycle was broken and bad edges dropped');
        $this->assertCount(1, PlanningAgent::validateSteps([['id' => 'a', 'files' => ['x.php']], ['id' => 'b', 'files' => ['y.php']]], $ws, 1), 'plan length is capped');
    }

    public function test_testing_agent_reports_a_failure_as_a_result_not_an_error(): void
    {
        $ws = $this->newWorkspace();
        $r = (new TestingAgent($this->policy, $this->model))->run($this->context('dev_testing', ['workspace' => $ws->runKey]));
        $this->assertFalse($r['passed']);
        $this->assertSame(1, $r['exit_code']);
        $this->assertStringContainsString('FAIL multiply exists', $r['output']);
        $this->assertSame('php tests/run.php', $r['command']);

        $this->expectException(SandboxViolation::class);
        (new TestingAgent($this->policy, $this->model))->run($this->context('dev_testing', ['workspace' => $ws->runKey, 'test_command' => ['bash', '-c', 'echo hi']]));
    }

    public function test_error_fixing_agent_skips_when_green_and_is_bounded_when_it_cannot_fix(): void
    {
        $ws = $this->newWorkspace();
        $agent = new ErrorFixingAgent($this->policy, $this->model);

        $skip = $agent->run($this->context('dev_error_fixing', ['workspace' => $ws->runKey, 'requirement' => 'x', 'test_result' => ['passed' => true]]));
        $this->assertTrue($skip['skipped']);
        $this->assertSame(0, $skip['attempts']);

        // A model that never fixes anything: exactly fix_attempts tries, then an honest "still failing".
        $this->model->always('fix failing tests', ['files' => [['path' => 'src/Noop.php', 'content' => '<?php // no fix']]]);
        $r = $agent->run($this->context('dev_error_fixing', ['workspace' => $ws->runKey, 'requirement' => 'x', 'test_result' => ['passed' => false, 'command' => 'php tests/run.php', 'output' => 'FAIL']]));
        $this->assertFalse($r['passed']);
        $this->assertSame(2, $r['attempts']);
        $this->assertCount(2, $this->model->callsMatching('fix failing tests'));
    }

    public function test_review_agent_blocks_on_rules_even_if_the_model_approves(): void
    {
        $ws = $this->newWorkspace();
        $ws->applyFiles([
            'src/Calculator.php' => "<?php\nfinal class Calculator {\n public function add(\$a,\$b){return \$a+\$b;}\n public function subtract(\$a,\$b){return \$a-\$b;}\n public function multiply(\$a,\$b){return \$a*\$b;}\n public function divide(\$a,\$b){ if(\$b==0){throw new InvalidArgumentException('zero');} return \$a/\$b;}\n public function run(\$c){ return eval(\$c); }\n}\n",
        ]);
        $this->model->queue('review a code change', ['verdict' => 'approve', 'findings' => []]);
        $r = (new CodeReviewAgent($this->policy, $this->model))->run($this->context('dev_code_review', ['workspace' => $ws->runKey, 'requirement' => 'Add multiply']));

        $this->assertTrue($r['tests_passed']);
        $this->assertSame('changes_requested', $r['verdict'], 'the rule engine overrides a permissive model');
        $this->assertStringContainsString('code-execution', $r['blocking_findings'][0]['message']);
    }

    public function test_github_agent_refuses_anything_the_review_did_not_approve(): void
    {
        $ws = $this->newWorkspace();
        $agent = new GitHubIntegrationAgent($this->policy, $this->model, new GitHubClientFactory());
        foreach ([[], ['verdict' => 'changes_requested', 'tests_passed' => true], ['verdict' => 'approve', 'tests_passed' => false]] as $review) {
            try {
                $agent->run($this->context('dev_github_integration', ['workspace' => $ws->runKey, 'requirement' => 'x', 'review' => $review]));
                $this->fail('Proceeded without an approved, passing review.');
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('main', $ws->runner()->currentBranch());
    }

    public function test_code_agent_refuses_files_outside_the_plan(): void
    {
        $ws = $this->newWorkspace();
        $this->model->queue('write code for one step', ['files' => [['path' => 'src/Other.php', 'content' => '<?php // not in plan']]]);
        $this->expectException(SandboxViolation::class);
        $this->expectExceptionMessage('outside the plan');
        (new CodeDevelopmentAgent($this->policy, $this->model))->run($this->context('dev_code_development', [
            'workspace' => $ws->runKey, 'requirement' => 'x', 'plan' => ['steps' => [['id' => 's1', 'title' => 't', 'files' => ['src/Calculator.php']]]],
        ]));
    }

    // ------------------------------------------------------------------------------- HTTP controller

    private function controller(bool $isAdmin = true): \App\Http\Controllers\AI\DevPilotController
    {
        $check = Mockery::mock(AdministratorCheck::class);
        $check->shouldReceive('isAdministrator')->andReturn($isAdmin);

        return new \App\Http\Controllers\AI\DevPilotController($this->policy, $this->workflow(), $this->approvals, $check);
    }

    private function req(McpRequestContext $scope, array $body = []): \Illuminate\Http\Request
    {
        $r = \Illuminate\Http\Request::create('/x', 'POST', $body);
        $r->attributes->set('mcp_context', $scope);

        return $r;
    }

    public function test_controller_start_approve_resume_and_isolation(): void
    {
        $this->register();
        $this->model->usePlanTouching('composer.json');
        $c = $this->controller();

        $res = $c->start($this->req($this->scope, ['requirement' => 'Add composer manifest and multiply.']));
        $this->assertSame(200, $res->status());
        $d = $res->getData(true)['data'];
        $this->assertSame('pending', $d['approvals'][0]['status']);
        $this->assertSame('file_change', $d['approvals'][0]['kind']);

        // Validation and cross-institute access.
        $this->assertSame(422, $c->start($this->req($this->scope, ['requirement' => 'x']))->status());
        $other = new McpRequestContext(5, 'admin', 999, [999], null, null, null, null, true, false);
        $this->assertSame(404, $c->show($this->req($other), $d['workspace'])->status());
        $this->assertSame(403, $c->decide($this->req($other, ['decision' => 'approve']), $d['workspace'], $d['approvals'][0]['id'])->status());
        $this->assertSame(422, $c->decide($this->req($this->scope, ['decision' => 'maybe']), $d['workspace'], $d['approvals'][0]['id'])->status());

        // Non-administrators are refused everywhere.
        $nonAdmin = $this->controller(false);
        $this->assertSame(403, $nonAdmin->start($this->req($this->scope, ['requirement' => 'Add multiply please']))->status());
        $this->assertSame(403, $nonAdmin->decide($this->req($this->scope, ['decision' => 'approve']), $d['workspace'], $d['approvals'][0]['id'])->status());

        $shown = $c->show($this->req($this->scope), $d['workspace'])->getData(true)['data'];
        $this->assertContains('src/Calculator.php', array_column($shown['files'], 'path') ?: $shown['files']);

        $ok = $c->decide($this->req($this->scope, ['decision' => 'approve', 'note' => 'fine']), $d['workspace'], $d['approvals'][0]['id']);
        $this->assertSame(200, $ok->status());
        $this->assertSame('approved', $ok->getData(true)['data']['approval']['status']);

        $resumed = $this->orch->resume($d['run']['run_reference'], $this->scope);
        $this->assertSame('completed', $this->tasksOf($resumed)['code']['status']);
    }

    public function test_controller_is_closed_when_switched_off(): void
    {
        $this->boot(false);
        $this->assertSame(409, $this->controller()->start($this->req($this->scope, ['requirement' => 'Add multiply please']))->status());
        $this->assertSame(409, $this->controller()->show($this->req($this->scope), 'abcdefgh1')->status());
    }

    public function test_the_workflow_is_the_existing_orchestrators_graph_with_the_seven_agents_in_order(): void
    {
        $tasks = DevPilotWorkflow::tasks();
        $this->assertSame(DevPilotCatalog::ORDER, array_column($tasks, 'agent_key'));
        $this->assertSame(['analyse', 'plan', 'code', 'test', 'fix', 'review', 'github'], array_column($tasks, 'task_id'));
        foreach ($tasks as $i => $task) {
            $this->assertSame($i === 0 ? [] : [$tasks[$i - 1]['task_id']], $task['depends_on']);
        }
        $this->assertSame(0, $tasks[6]['max_retries'], 'the approval-gated step is never retried');
    }
}

/** A language model that returns canned JSON by matching the system prompt, and records every call. */
final class ScriptedDevModel implements DevModel
{
    /** @var array<int, array{match: string, answer: array<string, mixed>|null}> */
    private array $queue = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $always = [];

    /** @var array<int, array{system: string, user: string}> */
    public array $calls = [];

    public function json(McpRequestContext $scope, string $system, string $user, int $maxTokens = 3000): ?array
    {
        $this->calls[] = ['system' => $system, 'user' => $user];
        foreach ($this->queue as $i => $item) {
            if (str_contains($system, $item['match'])) {
                unset($this->queue[$i]);
                $this->queue = array_values($this->queue);

                return $item['answer'];
            }
        }
        foreach ($this->always as $match => $answer) {
            if (str_contains($system, $match)) {
                return $answer;
            }
        }
        throw new \LogicException('Unscripted model call: ' . substr($system, 0, 80));
    }

    public function queue(string $match, ?array $answer): void
    {
        $this->queue[] = ['match' => $match, 'answer' => $answer];
    }

    public function always(string $match, ?array $answer): void
    {
        $this->always[$match] = $answer;
    }

    /** @return array<int, array{system: string, user: string}> */
    public function callsMatching(string $match): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_contains($c['system'], $match)));
    }

    private const GOOD = "<?php\n\nfinal class Calculator\n{\n    public function add(int|float \$a, int|float \$b): int|float\n    {\n        return \$a + \$b;\n    }\n\n    public function subtract(int|float \$a, int|float \$b): int|float\n    {\n        return \$a - \$b;\n    }\n\n    public function multiply(int|float \$a, int|float \$b): int|float\n    {\n        return \$a * \$b;\n    }\n\n    public function divide(int|float \$a, int|float \$b): int|float\n    {\n        if (\$b == 0) {\n            throw new InvalidArgumentException('Division by zero');\n        }\n\n        return \$a / \$b;\n    }\n}\n";

    private function analysis(array $affected = ['src/Calculator.php']): void
    {
        $this->always['analyse a software requirement'] = ['summary' => 'Add multiply and divide.', 'goals' => ['multiply', 'divide'], 'affected_files' => $affected, 'risks' => [], 'needs_clarification' => false, 'questions' => []];
    }

    private function plan(array $files): void
    {
        $this->always['plan the implementation'] = ['steps' => [['id' => 's1', 'title' => 'Implement', 'files' => $files, 'depends_on' => []]]];
    }

    private function review(string $verdict = 'approve'): void
    {
        $this->always['review a code change'] = ['verdict' => $verdict, 'findings' => [['severity' => 'low', 'file' => 'src/Calculator.php', 'message' => 'Consider a docblock.']]];
    }

    /** The first draft forgets to throw on divide-by-zero; the fix agent repairs it. */
    public function useHappyPathWithBuggyFirstDraft(): void
    {
        $this->analysis();
        $this->plan(['src/Calculator.php']);
        $buggy = str_replace("        if (\$b == 0) {\n            throw new InvalidArgumentException('Division by zero');\n        }\n\n", '', self::GOOD);
        $this->queue('write code for one step', ['files' => [['path' => 'src/Calculator.php', 'content' => $buggy]]]);
        $this->queue('fix failing tests', ['files' => [['path' => 'src/Calculator.php', 'content' => self::GOOD]]]);
        $this->review();
    }

    public function usePlanTouching(string $sensitive): void
    {
        $this->analysis(['src/Calculator.php', $sensitive]);
        $this->plan(['src/Calculator.php', $sensitive]);
        $this->always['write code for one step'] = ['files' => [
            ['path' => 'src/Calculator.php', 'content' => self::GOOD],
            ['path' => $sensitive, 'content' => $sensitive === 'composer.json' ? "{\n    \"name\": \"sandbox/calculator\"\n}\n" : "<?php\nreturn ['name' => 'sandbox'];\n"],
        ]];
        $this->review();
    }

    public function useDangerousCode(): void
    {
        $this->analysis();
        $this->plan(['src/Calculator.php']);
        $evil = "    public function run(string \$code)\n    {\n        return eval(\$code);\n    }\n\n    public function subtract";
        $this->always['write code for one step'] = ['files' => [['path' => 'src/Calculator.php', 'content' => str_replace('    public function subtract', $evil, self::GOOD)]]];
        $this->review('approve');
    }

    public function useFiles(string $path, string $content): void
    {
        $this->queue = [];
        $this->analysis([$path]);
        $this->plan(['src/Calculator.php', $path]);
        $this->always['write code for one step'] = ['files' => [['path' => $path, 'content' => $content]]];
        $this->review();
    }

    public function useOutage(): void
    {
        $this->always['analyse a software requirement'] = null;
    }
}
