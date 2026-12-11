<?php

namespace Tests\Feature\AI\DevPilot\Work;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\Agents\AgentManifest;
use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\DevPilot\Agents\CodeDevelopmentAgent;
use App\Domain\AI\DevPilot\Agents\DevelopmentManagerAgent;
use App\Domain\AI\DevPilot\Agents\RequirementAnalystAgent;
use App\Domain\AI\DevPilot\DevPilotCatalog;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\AssignmentService;
use App\Domain\AI\DevPilot\Work\AwaitingPersonException;
use App\Domain\AI\DevPilot\Work\ProjectService;
use App\Domain\AI\DevPilot\Work\RepositoryService;
use App\Domain\AI\DevPilot\Work\RequirementService;
use App\Domain\AI\DevPilot\Work\SeedPathGuard;
use App\Domain\AI\DevPilot\Work\TaskGraphService;
use App\Domain\AI\DevPilot\Work\TaskInputBuilder;
use App\Domain\AI\DevPilot\Work\WorkApprovalService;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Recommendations\RecommendationDrafter;
use App\Domain\AI\Signals\SignalStore;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\Ontology\EntityResolver;
use App\Models\AutonomousDev\DevAgentAssignment;
use App\Models\AutonomousDev\DevApproval;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Models\AutonomousDev\DevUserStory;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The Development Manager and Requirement Analyst agents through the real work services, a real SQLite :memory:
 * database and a real sandbox workspace seeded from resources/dev-pilot/sample-repo (real git). Only the language model
 * (a queue of canned JSON answers) and the agent registry (a fixed directory) are replaced.
 */
final class DevAgentsTest extends TestCase
{
    private const INSTITUTE = 259;
    private const ANALYST_PROMPT = 'and plan the work';

    private string $root;
    private QueuedDevModel $model;
    private ProjectService $projects;
    private RequirementService $requirements;
    private TaskGraphService $graph;
    private AssignmentService $assignments;
    private WorkApprovalService $approvals;
    private RepositoryService $repositories;
    private McpRequestContext $scope;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 5));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Events\EventServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        $app->boot();
        Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);

        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'This test must never touch the shared database.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require dirname(__DIR__, 5) . '/database/migrations/2026_12_07_100000_create_autonomous_dev_tables.php')->up();

        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'devagents-' . bin2hex(random_bytes(4));
        $this->boot(true);
        $this->scope = new McpRequestContext(7, 'admin', self::INSTITUTE, [self::INSTITUTE], null, null, null, null, true, false);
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

    private DevPilotPolicy $policy;

    private function boot(bool $requirePlanApproval): void
    {
        $this->policy = new DevPilotPolicy([
            'enabled' => true,
            'sandbox_root' => $this->root,
            'seed_roots' => [dirname(__DIR__, 5) . '/resources/dev-pilot'],
            'require_plan_approval' => $requirePlanApproval,
            'command_timeout' => 30,
        ]);
        $this->model = new QueuedDevModel();
        $this->projects = new ProjectService();
        $this->repositories = new RepositoryService($this->projects, new SeedPathGuard($this->policy));
        $this->requirements = new RequirementService($this->projects);
        $this->graph = new TaskGraphService($this->requirements, $this->policy);
        $this->assignments = new AssignmentService($this->graph, new FakeAgentDirectory());
        $this->approvals = new WorkApprovalService($this->requirements, $this->graph);
    }

    private function context(string $agentKey, array $input, ?McpRequestContext $scope = null): AgentContext
    {
        $manifest = new AgentManifest(1, $agentKey, $agentKey, DevPilotCatalog::DOMAIN, 'X', mayExecuteActions: true, allowedRoles: ['admin']);

        return new AgentContext(
            $manifest, $scope ?? $this->scope, 0, $input, Mockery::mock(EntityResolver::class), Mockery::mock(GraphQueryService::class), Mockery::mock(SignalStore::class),
            Mockery::mock(EvidenceStore::class), Mockery::mock(CaseBuilder::class), Mockery::mock(ExplanationBuilder::class), Mockery::mock(RecommendationDrafter::class), Mockery::mock(ContextGraphResolver::class)
        );
    }

    private function manager(): DevelopmentManagerAgent
    {
        return new DevelopmentManagerAgent($this->policy, $this->model, $this->requirements, $this->graph, $this->assignments, $this->approvals);
    }

    private function analyst(): RequirementAnalystAgent
    {
        return new RequirementAnalystAgent($this->policy, $this->model, $this->requirements);
    }

    private function requirement(): DevRequirement
    {
        $project = $this->projects->create($this->scope, ['project_key' => 'calc', 'name' => 'Calculator']);
        $this->repositories->create($this->scope, $project->id, [
            'name' => 'Sample', 'seed_path' => dirname(__DIR__, 5) . '/resources/dev-pilot/sample-repo', 'stack' => ['php'], 'test_command' => ['php', 'tests/run.php'],
        ]);

        return $this->requirements->create($this->scope, $project->id, ['title' => 'Multiply', 'body' => 'Add a multiply method to the calculator.', 'priority' => 2]);
    }

    /** Run intake and return the workspace key. */
    private function intake(DevRequirement $r): string
    {
        $key = 'dp-' . bin2hex(random_bytes(5));
        $this->manager()->run($this->context('dev_manager', ['mode' => 'intake', 'workspace' => $key, 'requirement_id' => $r->id]));

        return $key;
    }

    private function analysis(): array
    {
        return [
            'summary' => 'Add multiplication',
            'functional_requirements' => ['Multiply two numbers'],
            'technical_requirements' => ['Pure PHP method'],
            'user_stories' => [['ref' => 'US-1', 'as_a' => 'user', 'i_want' => 'to multiply', 'so_that' => 'I get products',
                'acceptance_criteria' => [['given' => 'a calculator', 'when' => 'I multiply 3 by 4', 'then' => 'I get 12']]]],
            'implementation_steps' => ['Add multiply()', 'Run the tests'],
            'tasks' => [
                ['ref' => 'code', 'title' => 'Add multiply()', 'task_type' => 'coding', 'story_ref' => 'US-1', 'affected_files' => ['src/Calculator.php', '../../escape.php']],
                ['ref' => 'config', 'title' => 'Register it', 'task_type' => 'coding', 'affected_files' => ['config/calc.php']],
                ['ref' => 'test', 'title' => 'Run tests', 'task_type' => 'testing', 'depends_on' => ['code', 'config']],
                ['ref' => 'review', 'title' => 'Review', 'task_type' => 'review', 'depends_on' => ['test']],
            ],
            'risks' => [],
            'needs_clarification' => false,
        ];
    }

    /** @param callable(): mixed $fn */
    private function paused(callable $fn, string $kind): AwaitingPersonException
    {
        try {
            $fn();
        } catch (AwaitingPersonException $e) {
            $this->assertSame($kind, $e->kind);

            return $e;
        }
        $this->fail("Expected a pause for {$kind}.");
    }

    public function test_intake_prepares_the_workspace_from_the_repository_seed(): void
    {
        $r = $this->requirement();
        $key = 'dp-' . bin2hex(random_bytes(5));
        $result = $this->manager()->run($this->context('dev_manager', ['mode' => 'intake', 'workspace' => $key, 'requirement_id' => $r->id]));

        $this->assertSame($key, $result['workspace']);
        $this->assertSame('calc', $result['project']['key']);
        $this->assertSame('Sample', $result['repository']['name']);
        $this->assertGreaterThan(0, $result['files']);
        $this->assertTrue(SandboxWorkspace::open($this->policy, self::INSTITUTE, $key)->exists('src/Calculator.php'));

        // Running it again opens the same workspace.
        $again = $this->manager()->run($this->context('dev_manager', ['mode' => 'intake', 'workspace' => $key, 'requirement_id' => $r->id]));
        $this->assertSame($result['files'], $again['files']);

        // Another institute cannot reach this requirement, and an inactive repository cannot be worked in.
        $other = new McpRequestContext(7, 'admin', 300, [300], null, null, null, null, true, false);
        try {
            $this->manager()->run($this->context('dev_manager', ['mode' => 'intake', 'workspace' => 'dp-' . bin2hex(random_bytes(5)), 'requirement_id' => $r->id], $other));
            $this->fail('cross-tenant intake was allowed');
        } catch (SandboxViolation $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }
        $this->repositories->update($this->scope, (int) $r->repository_id, ['status' => 'inactive']);
        $this->expectException(SandboxViolation::class);
        $this->expectExceptionMessage('inactive');
        $this->manager()->run($this->context('dev_manager', ['mode' => 'intake', 'workspace' => 'dp-' . bin2hex(random_bytes(5)), 'requirement_id' => $r->id]));
    }

    public function test_the_analyst_stores_stories_and_a_validated_plan(): void
    {
        $r = $this->requirement();
        $ws = $this->intake($r);
        $this->model->queue(self::ANALYST_PROMPT, $this->analysis());

        $result = $this->analyst()->run($this->context('dev_requirement_analyst', ['workspace' => $ws, 'requirement_id' => $r->id]));

        $r->refresh();
        $this->assertSame('analysed', $r->status);
        $this->assertSame(1, $result['user_stories']);
        $this->assertSame(4, $result['tasks']);
        $this->assertSame(['src/Calculator.php'], $r->analysis['tasks'][0]['affected_files'], 'the escaping path was dropped');
        $this->assertNotEmpty($result['warnings']);
        $this->assertSame($r->analysis['plan_hash'], $result['plan_hash']);
        $story = DevUserStory::where('requirement_id', $r->id)->sole();
        $this->assertSame('US-1', $story->reference);
        $this->assertSame('I get 12', $story->acceptance_criteria[0]['then']);
        $this->assertStringContainsString('src/Calculator.php', $this->model->calls[0]['user'], 'the analyst read the real repository');
        $this->assertSame(0, DevTask::count(), 'the analyst plans; it does not create tasks');
    }

    public function test_the_analyst_pauses_for_clarification_and_resumes_with_the_answers(): void
    {
        $r = $this->requirement();
        $ws = $this->intake($r);
        $this->model->queue(self::ANALYST_PROMPT, ['needs_clarification' => true, 'questions' => ['Integers or decimals?']]);
        $input = ['workspace' => $ws, 'requirement_id' => $r->id];

        $this->paused(fn () => $this->analyst()->run($this->context('dev_requirement_analyst', $input)), 'clarification');
        $this->assertSame('needs_clarification', $r->refresh()->status);
        $this->assertSame(['Integers or decimals?'], $r->clarification_questions);

        // Resuming before anyone answers pauses again without asking the model.
        $this->paused(fn () => $this->analyst()->run($this->context('dev_requirement_analyst', $input)), 'clarification');
        $this->assertCount(1, $this->model->calls);

        $this->requirements->answerClarifications($this->scope, $r->id, ['Decimals']);
        $this->model->queue(self::ANALYST_PROMPT, $this->analysis());
        $this->analyst()->run($this->context('dev_requirement_analyst', $input));
        $this->assertSame('analysed', $r->refresh()->status);
        $this->assertStringContainsString("Q: Integers or decimals?\nA: Decimals", $this->model->calls[1]['user']);
    }

    public function test_an_analysis_without_tasks_returns_the_requirement_to_draft(): void
    {
        $r = $this->requirement();
        $ws = $this->intake($r);
        $this->model->queue(self::ANALYST_PROMPT, ['summary' => 'Nothing', 'tasks' => [['title' => 'x', 'task_type' => 'painting']]]);

        try {
            $this->analyst()->run($this->context('dev_requirement_analyst', ['workspace' => $ws, 'requirement_id' => $r->id]));
            $this->fail('an empty plan was accepted');
        } catch (SandboxViolation $e) {
            $this->assertStringContainsString('no usable tasks', $e->getMessage());
        }
        $this->assertSame('draft', $r->refresh()->status);
    }

    public function test_the_manager_waits_for_plan_approval_then_prioritises_and_delegates(): void
    {
        $r = $this->requirement();
        $ws = $this->intake($r);
        $this->model->queue(self::ANALYST_PROMPT, $this->analysis());
        $this->analyst()->run($this->context('dev_requirement_analyst', ['workspace' => $ws, 'requirement_id' => $r->id]));
        $delegate = fn () => $this->manager()->run($this->context('dev_manager', ['mode' => 'delegate', 'workspace' => $ws, 'requirement_id' => $r->id]));

        $pause = $this->paused($delegate, 'task_plan');
        $this->assertSame('awaiting_approval', $r->refresh()->status);
        $approval = DevApproval::where('subject_type', 'task_plan')->sole();
        $this->assertSame($approval->id, $pause->recordId);
        $this->assertSame('dev_manager', $approval->requested_by_agent);
        $this->paused($delegate, 'task_plan');
        $this->assertSame(1, DevApproval::where('subject_type', 'task_plan')->count(), 'resuming early does not ask twice');
        $this->assertSame(0, DevTask::count(), 'nothing is delegated before approval');

        $this->approvals->decide($this->scope, $approval->id, true, true);
        $result = $delegate();

        $this->assertSame(4, $result['tasks_created']);
        $tasks = DevTask::orderBy('id')->get()->keyBy('title');
        $this->assertSame(['src/Calculator.php'], $tasks['Add multiply()']->affected_files);
        $this->assertNotNull($tasks['Add multiply()']->story_id, 'the task is linked to its stored user story');

        // Priority: both coding tasks unblock two others; the config one also needs approval, so it is asked first.
        $this->assertSame(['Register it', 'Add multiply()', 'Run tests', 'Review'], DevTask::orderByDesc('priority_score')->pluck('title')->all());
        $this->assertSame(['dev_code_development', 'dev_code_development', 'dev_testing', 'dev_code_review'],
            DevAgentAssignment::orderBy('task_id')->pluck('agent_key')->all(), 'every task went to the agent for its type');
        $this->assertSame(['dev_manager'], DevAgentAssignment::distinct()->pluck('assigned_by')->all());
        $this->assertSame(1, $result['approvals_requested']);
        $this->assertSame('pending', $tasks['Register it']->refresh()->approval_status);
        $this->assertSame('assigned', $tasks['Add multiply()']->refresh()->status);
        $this->assertSame('assigned', $tasks['Register it']->status);
        $this->assertSame([$tasks['Add multiply()']->reference], $result['startable'], 'the config task is assigned but waits for its approval');

        // Delegating again changes nothing.
        $again = $delegate();
        $this->assertSame(0, $again['tasks_created']);
        $this->assertSame(0, $again['approvals_requested']);
        $this->assertSame(4, DevTask::count());
        $this->assertSame(4, DevAgentAssignment::count());

        $status = $this->manager()->run($this->context('dev_manager', ['mode' => 'status', 'workspace' => $ws, 'requirement_id' => $r->id]));
        $this->assertSame('approved', $status['status']);
        $this->assertSame(['assigned' => 2, 'pending' => 2], $status['tasks']);
        $this->assertSame(1, $status['pending_approvals']);
    }

    public function test_a_rejected_plan_stops_delegation(): void
    {
        $r = $this->requirement();
        $ws = $this->intake($r);
        $this->model->queue(self::ANALYST_PROMPT, $this->analysis());
        $this->analyst()->run($this->context('dev_requirement_analyst', ['workspace' => $ws, 'requirement_id' => $r->id]));
        $delegate = fn () => $this->manager()->run($this->context('dev_manager', ['mode' => 'delegate', 'workspace' => $ws, 'requirement_id' => $r->id]));

        $pause = $this->paused($delegate, 'task_plan');
        $this->approvals->decide($this->scope, $pause->recordId, false, true, 'Too big');
        $this->expectException(SandboxViolation::class);
        $this->expectExceptionMessage('rejected');
        $delegate();
    }

    public function test_without_required_approval_the_manager_delegates_directly(): void
    {
        $this->boot(false);
        $r = $this->requirement();
        $ws = $this->intake($r);
        $this->model->queue(self::ANALYST_PROMPT, $this->analysis());
        $this->analyst()->run($this->context('dev_requirement_analyst', ['workspace' => $ws, 'requirement_id' => $r->id]));

        $result = $this->manager()->run($this->context('dev_manager', ['mode' => 'delegate', 'workspace' => $ws, 'requirement_id' => $r->id]));
        $this->assertSame(4, $result['tasks_created']);
        $this->assertSame('approved', $r->refresh()->status);
        $this->assertSame(0, DevApproval::where('subject_type', 'task_plan')->count());
    }

    public function test_a_coding_task_runs_the_existing_agent_scoped_to_its_own_files(): void
    {
        $this->boot(false);
        $r = $this->requirement();
        $ws = $this->intake($r);
        $this->model->queue(self::ANALYST_PROMPT, $this->analysis());
        $this->analyst()->run($this->context('dev_requirement_analyst', ['workspace' => $ws, 'requirement_id' => $r->id]));
        $this->manager()->run($this->context('dev_manager', ['mode' => 'delegate', 'workspace' => $ws, 'requirement_id' => $r->id]));

        $builder = new TaskInputBuilder();
        $code = DevTask::where('title', 'Add multiply()')->sole();
        $input = $builder->build($code, $ws);
        $this->assertSame(['src/Calculator.php'], $input['plan']['steps'][0]['files']);
        $this->assertSame($r->id, $input['requirement_id']);
        $this->assertStringContainsString('Add a multiply method', $input['requirement']);

        $agent = new CodeDevelopmentAgent($this->policy, $this->model);
        $this->model->queue('You write code for one step', ['files' => [['path' => 'src/Other.php', 'content' => '<?php']]]);
        try {
            $agent->run($this->context('dev_code_development', $input));
            $this->fail('the agent wrote outside the task');
        } catch (SandboxViolation $e) {
            $this->assertStringContainsString('outside the plan', $e->getMessage());
        }

        $content = "<?php\nclass Calculator { public function multiply(\$a, \$b) { return \$a * \$b; } }\n";
        $this->model->queue('You write code for one step', ['files' => [['path' => 'src/Calculator.php', 'content' => $content]]]);
        // A fresh workspace key per proposal: the agent remembers its first proposal in a workspace.
        $ws2 = 'dp-' . bin2hex(random_bytes(5));
        $this->manager()->run($this->context('dev_manager', ['mode' => 'intake', 'workspace' => $ws2, 'requirement_id' => $r->id]));
        $written = $agent->run($this->context('dev_code_development', $builder->build($code, $ws2)));
        $this->assertSame(['src/Calculator.php'], $written['files_written']);
        $this->assertSame($content, SandboxWorkspace::open($this->policy, self::INSTITUTE, $ws2)->read('src/Calculator.php'));

        $test = DevTask::where('title', 'Run tests')->sole();
        $this->assertSame(['php', 'tests/run.php'], $builder->build($test, $ws)['test_command'], 'the repository\'s own test command');

        $integration = $this->graph->createTask($this->scope, $r->id, ['title' => 'Open PR', 'task_type' => 'integration']);
        try {
            $builder->build($integration, $ws);
            $this->fail('integration input built without a review');
        } catch (WorkException $e) {
            $this->assertSame(409, $e->status);
        }
        $noFiles = $this->graph->createTask($this->scope, $r->id, ['title' => 'Vague', 'task_type' => 'coding']);
        $this->expectException(WorkException::class);
        $builder->build($noFiles, $ws);
    }
}
