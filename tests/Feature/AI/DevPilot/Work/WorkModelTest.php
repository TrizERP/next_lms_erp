<?php

namespace Tests\Feature\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\AssignmentService;
use App\Domain\AI\DevPilot\Work\ExecutionRecorder;
use App\Domain\AI\DevPilot\Work\ProjectService;
use App\Domain\AI\DevPilot\Work\RepositoryService;
use App\Domain\AI\DevPilot\Work\RequirementService;
use App\Domain\AI\DevPilot\Work\RequirementStatus;
use App\Domain\AI\DevPilot\Work\SeedPathGuard;
use App\Domain\AI\DevPilot\Work\TaskGraphService;
use App\Domain\AI\DevPilot\Work\TaskStatus;
use App\Domain\AI\DevPilot\Work\WorkApprovalService;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Models\AutonomousDev\DevTaskDependency;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/**
 * The Autonomous Development work model through its real services and a real (SQLite :memory:) database: projects,
 * repositories, requirements, the task graph, assignments, execution records and approvals. Only the agent registry
 * is replaced, by a fixed directory of development agents.
 */
final class WorkModelTest extends TestCase
{
    private const INSTITUTE = 259;
    private const OTHER_INSTITUTE = 300;

    private string $seedRoot;
    private DevPilotPolicy $policy;
    private FakeAgentDirectory $agents;
    private ProjectService $projects;
    private RepositoryService $repositories;
    private RequirementService $requirements;
    private TaskGraphService $graph;
    private AssignmentService $assignments;
    private ExecutionRecorder $executions;
    private WorkApprovalService $approvals;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 5));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
        ]));
        foreach ([\Illuminate\Events\EventServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        $app->boot();
        Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);

        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'This test must never touch the shared database.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require dirname(__DIR__, 5) . '/database/migrations/2026_12_07_100000_create_autonomous_dev_tables.php')->up();

        $this->seedRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'devwork-' . bin2hex(random_bytes(4));
        mkdir($this->seedRoot . DIRECTORY_SEPARATOR . 'sample', 0775, true);

        $this->policy = new DevPilotPolicy(['seed_roots' => [$this->seedRoot], 'max_tasks_per_requirement' => 6, 'max_subtasks_per_task' => 3]);
        $this->agents = new FakeAgentDirectory();
        $this->projects = new ProjectService();
        $this->repositories = new RepositoryService($this->projects, new SeedPathGuard($this->policy));
        $this->requirements = new RequirementService($this->projects);
        $this->graph = new TaskGraphService($this->requirements, $this->policy);
        $this->assignments = new AssignmentService($this->graph, $this->agents);
        $this->executions = new ExecutionRecorder($this->graph, $this->assignments);
        $this->approvals = new WorkApprovalService($this->requirements, $this->graph);
    }

    protected function tearDown(): void
    {
        @rmdir($this->seedRoot . DIRECTORY_SEPARATOR . 'sample');
        @rmdir($this->seedRoot);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function scope(int $institute = self::INSTITUTE, string $role = 'admin'): McpRequestContext
    {
        return new McpRequestContext(7, $role, $institute, [$institute], null, null, null, null, $role === 'admin', false);
    }

    /** @param callable(): mixed $fn */
    private function refused(int $status, callable $fn, ?string $contains = null): WorkException
    {
        try {
            $fn();
        } catch (WorkException $e) {
            $this->assertSame($status, $e->status, $e->getMessage());
            if ($contains !== null) {
                $this->assertStringContainsString($contains, $e->getMessage());
            }

            return $e;
        }
        $this->fail("Expected a {$status} refusal.");
    }

    private function project(): int
    {
        $project = $this->projects->create($this->scope(), ['project_key' => 'erp-web', 'name' => 'ERP web']);
        $this->repositories->create($this->scope(), $project->id, ['name' => 'Sample', 'seed_path' => $this->seedRoot . DIRECTORY_SEPARATOR . 'sample']);

        return $project->id;
    }

    private function requirement(?int $projectId = null): DevRequirement
    {
        return $this->requirements->create($this->scope(), $projectId ?? $this->project(), [
            'title' => 'Fee receipt export', 'body' => 'Let accountants export fee receipts as CSV.', 'priority' => 2,
        ]);
    }

    /** analyse -> analysed -> plan approved, the path the workflow will take. */
    private function approve(DevRequirement $r): void
    {
        $this->requirements->move($r, RequirementStatus::Analysing);
        $this->requirements->move($r, RequirementStatus::Analysed);
        $approval = $this->approvals->request(self::INSTITUTE, 'task_plan', $r->id, 'task_plan', 'Approve the plan');
        $this->approvals->decide($this->scope(), $approval->id, true, true);
    }

    /** A plan with a dependency chain and a container: build(sub1, sub2) -> test -> review. */
    private function plan(): array
    {
        return [
            ['ref' => 'build', 'title' => 'Build the export', 'task_type' => 'coding', 'affected_files' => ['src/Export.php'], 'subtasks' => [
                ['ref' => 'build_query', 'title' => 'Query receipts', 'task_type' => 'coding', 'affected_files' => ['src/Query.php']],
                ['ref' => 'build_csv', 'title' => 'Write CSV', 'task_type' => 'coding', 'depends_on' => ['build_query']],
            ]],
            ['ref' => 'test', 'title' => 'Test the export', 'task_type' => 'testing', 'depends_on' => ['build']],
            ['ref' => 'review', 'title' => 'Review the change', 'task_type' => 'review', 'depends_on' => ['test']],
        ];
    }

    private function runToCompletion(DevTask $task, array $output = ['summary' => 'done']): void
    {
        $this->assignments->assign($this->scope(), $task->id);
        $record = $this->executions->start($this->scope(), $task->id, ['task' => $task->id], 'run-abc');
        $this->executions->complete($this->scope(), $record->id, $output);
    }

    public function test_projects_are_unique_per_institute_and_invisible_to_others(): void
    {
        $id = $this->project();
        $this->refused(409, fn () => $this->projects->create($this->scope(), ['project_key' => 'erp-web', 'name' => 'Again']));
        $this->refused(422, fn () => $this->projects->create($this->scope(), ['project_key' => 'Bad Key!', 'name' => 'x']));

        // Another institute may reuse the key, and cannot see this institute's project.
        $this->projects->create($this->scope(self::OTHER_INSTITUTE), ['project_key' => 'erp-web', 'name' => 'Theirs']);
        $this->refused(404, fn () => $this->projects->find($this->scope(self::OTHER_INSTITUTE), $id));
        $this->assertSame(1, $this->projects->list($this->scope())->total());

        // The first repository became the default.
        $this->assertNotNull($this->projects->find($this->scope(), $id)->default_repository_id);
    }

    public function test_repositories_only_accept_seed_folders_inside_the_allowed_roots(): void
    {
        $project = $this->projects->create($this->scope(), ['project_key' => 'p1', 'name' => 'P1']);
        $this->refused(422, fn () => $this->repositories->create($this->scope(), $project->id, ['name' => 'Escape', 'seed_path' => dirname(__DIR__, 5)]), 'outside');
        $this->refused(422, fn () => $this->repositories->create($this->scope(), $project->id, ['name' => 'None']), 'seed path');
        $this->refused(422, fn () => $this->repositories->create($this->scope(), $project->id, ['name' => 'G', 'provider' => 'github', 'remote_url' => 'http://169.254.169.254/latest']), 'github.com');
        $this->refused(422, fn () => $this->repositories->create($this->scope(), $project->id, ['name' => 'S', 'seed_path' => $this->seedRoot . '/sample', 'test_command' => ['php', 'x; rm -rf /']]), 'shell');

        $repo = $this->repositories->create($this->scope(), $project->id, [
            'name' => 'GitHub mirror', 'provider' => 'github', 'remote_url' => 'https://github.com/acme/erp', 'test_command' => ['php', 'tests/run.php'],
        ]);
        $this->assertNull($repo->seed_path);
        $this->assertSame(['php', 'tests/run.php'], $repo->test_command);
        $this->refused(404, fn () => $this->repositories->find($this->scope(self::OTHER_INSTITUTE), $repo->id));
    }

    public function test_requirements_get_sequential_references_and_a_clarification_loop(): void
    {
        $projectId = $this->project();
        $year = now()->format('Y');
        $a = $this->requirement($projectId);
        $b = $this->requirement($projectId);
        $this->assertSame("REQ-{$year}-0001", $a->reference);
        $this->assertSame("REQ-{$year}-0002", $b->reference);
        $this->assertSame('draft', $a->status);
        $this->assertNotNull($a->repository_id, 'the project default repository is used');

        $other = $this->projects->create($this->scope(), ['project_key' => 'other', 'name' => 'Other']);
        $otherRepo = $this->repositories->create($this->scope(), $other->id, ['name' => 'R', 'seed_path' => $this->seedRoot . '/sample']);
        $this->refused(422, fn () => $this->requirements->create($this->scope(), $projectId, ['title' => 't', 'body' => 'a body here', 'repository_id' => $otherRepo->id]));

        $this->refused(409, fn () => $this->requirements->transition($this->scope(), $a->id, RequirementStatus::Approved), 'draft to approved');

        $this->requirements->move($a, RequirementStatus::Analysing);
        $this->requirements->askForClarification($a, ['Which columns?', 'Which date range?']);
        $this->assertSame('needs_clarification', $a->refresh()->status);
        $this->refused(422, fn () => $this->requirements->answerClarifications($this->scope(), $a->id, ['Only one answer']));
        $answered = $this->requirements->answerClarifications($this->scope(), $a->id, ['Receipt no, amount', 'Current term']);
        $this->assertSame(['Receipt no, amount', 'Current term'], $answered->clarification_answers);
        $this->assertTrue(RequirementStatus::from($answered->status)->canStartAnalysis());
    }

    public function test_a_plan_is_created_whole_or_not_at_all(): void
    {
        $r = $this->requirement();

        $cyclic = [
            ['ref' => 'a', 'title' => 'A', 'task_type' => 'coding', 'depends_on' => ['b']],
            ['ref' => 'b', 'title' => 'B', 'task_type' => 'testing', 'depends_on' => ['a']],
        ];
        $this->refused(422, fn () => $this->graph->createFromPlan($this->scope(), $r->id, $cyclic), 'cycle');
        $this->refused(422, fn () => $this->graph->createFromPlan($this->scope(), $r->id, [['ref' => 'a', 'title' => 'A', 'task_type' => 'coding', 'depends_on' => ['ghost']]]), 'unknown');
        $this->refused(422, fn () => $this->graph->createFromPlan($this->scope(), $r->id, [['ref' => 'a', 'title' => 'A', 'task_type' => 'painting']]), 'task type');
        $this->refused(422, fn () => $this->graph->createFromPlan($this->scope(), $r->id, [['ref' => 'a', 'title' => 'A', 'task_type' => 'coding', 'affected_files' => ['../../etc/passwd']]]));
        $this->refused(422, fn () => $this->graph->createFromPlan($this->scope(), $r->id, [['ref' => 'a', 'title' => 'A', 'task_type' => 'coding', 'affected_files' => ['.env']]]));
        $tooMany = array_map(static fn ($i) => ['ref' => "t{$i}", 'title' => "T{$i}", 'task_type' => 'coding'], range(1, 7));
        $this->refused(422, fn () => $this->graph->createFromPlan($this->scope(), $r->id, $tooMany), 'at most 6');
        $this->assertSame(0, DevTask::count(), 'a refused plan writes nothing');

        $created = $this->graph->createFromPlan($this->scope(), $r->id, $this->plan());
        $this->assertCount(5, $created);
        $this->assertSame($created['build']->id, $created['build_csv']->parent_task_id);
        $this->assertSame(3, DevTaskDependency::count());   // build_csv->build_query, test->build, review->test
        $this->assertSame([1, 2, 3, 4, 5], DevTask::orderBy('id')->pluck('sort_order')->all());
        $this->assertTrue(collect($created)->every(fn (DevTask $t) => $t->status === 'pending'), 'nothing is ready before the plan is approved');

        $this->refused(409, fn () => $this->graph->createFromPlan($this->scope(), $r->id, $this->plan()), 'already has tasks');
        $replaced = $this->graph->createFromPlan($this->scope(), $r->id, [['ref' => 'only', 'title' => 'Only', 'task_type' => 'coding']], [], true);
        $this->assertCount(1, $replaced);
        $this->assertSame(1, DevTask::count());
        $this->assertSame(0, DevTaskDependency::count());
    }

    public function test_sensitive_files_always_require_approval(): void
    {
        $r = $this->requirement();
        $t = $this->graph->createTask($this->scope(), $r->id, ['title' => 'Add route', 'task_type' => 'coding', 'affected_files' => ['routes/web.php']]);
        $this->assertTrue($t->requires_approval);

        $plain = $this->graph->createTask($this->scope(), $r->id, ['title' => 'Plain', 'task_type' => 'coding', 'affected_files' => ['src/A.php']]);
        $this->assertFalse($plain->requires_approval);
        $this->assertTrue($this->graph->update($this->scope(), $plain->id, ['affected_files' => ['config/app.php']])->requires_approval);
    }

    public function test_readiness_follows_approval_and_dependencies(): void
    {
        $r = $this->requirement();
        $t = $this->graph->createFromPlan($this->scope(), $r->id, $this->plan());
        $this->approve($r);

        $ready = $this->graph->readyTasks($this->scope(), $r->id)->pluck('id')->all();
        $this->assertSame([$t['build_query']->id], $ready, 'only the first leaf with nothing to wait for is ready; containers never are');
        $this->assertSame('pending', $t['build']->refresh()->status);

        $this->refused(409, fn () => $this->graph->transition($this->scope(), $t['test']->id, TaskStatus::Ready));
        $this->refused(422, fn () => $this->graph->transition($this->scope(), $t['test']->id, TaskStatus::Completed), 'by hand');

        // Adding a dependency on unfinished work sends a ready task back to pending; a cycle is refused.
        $this->graph->addDependency($this->scope(), $t['build_query']->id, $t['review']->id);
        $this->assertSame('pending', $t['build_query']->refresh()->status);
        $this->refused(422, fn () => $this->graph->addDependency($this->scope(), $t['review']->id, $t['build_query']->id));
        $this->graph->removeDependency($this->scope(), $t['build_query']->id, $t['review']->id);
        $this->assertSame('ready', $t['build_query']->refresh()->status);
        $this->refused(404, fn () => $this->graph->removeDependency($this->scope(), $t['build_query']->id, $t['review']->id));

        $tree = $this->graph->tree($this->scope(), $r->id);
        $this->assertCount(3, $tree);
        $this->assertCount(2, $tree[0]['subtasks']);
        $this->assertSame([$t['build_query']->id], $tree[0]['subtasks'][1]['depends_on']);
    }

    public function test_assignment_respects_roles_registration_and_containers(): void
    {
        $r = $this->requirement();
        $t = $this->graph->createFromPlan($this->scope(), $r->id, $this->plan());
        $this->approve($r);

        $this->refused(422, fn () => $this->assignments->assign($this->scope(), $t['build']->id), 'subtasks');
        $this->refused(422, fn () => $this->assignments->assign($this->scope(), $t['build_query']->id, 'dev_testing'), 'cannot take a coding task');
        $this->refused(422, fn () => $this->assignments->assign($this->scope(), $t['build_query']->id, 'fees_agent'), 'not a development agent');

        $this->agents->unregister('dev_code_development');
        $this->refused(409, fn () => $this->assignments->assign($this->scope(), $t['build_query']->id), 'not registered');
        $this->agents->register('dev_code_development');
        $this->refused(403, fn () => $this->assignments->assign($this->scope(self::INSTITUTE, 'staff'), $t['build_query']->id));

        $a = $this->assignments->assign($this->scope(), $t['build_query']->id, null, 'dev_manager', 'Coding task');
        $this->assertSame('dev_code_development', $a->agent_key);
        $this->assertSame('coding', $a->role);
        $this->assertSame('assigned', $t['build_query']->refresh()->status);
        $this->assertSame($a->id, $this->assignments->assign($this->scope(), $t['build_query']->id)->id, 'assigning the same agent again changes nothing');

        // A pending task may have an agent lined up without becoming assigned.
        $pre = $this->assignments->assign($this->scope(), $t['test']->id);
        $this->assertSame('pending', $t['test']->refresh()->status);
        $this->assertSame('active', $pre->status);

        $this->assignments->release($this->scope(), $t['build_query']->id);
        $this->assertSame('ready', $t['build_query']->refresh()->status);
        $this->refused(404, fn () => $this->assignments->release($this->scope(), $t['build_query']->id));
    }

    public function test_execution_drives_the_graph_to_done(): void
    {
        $r = $this->requirement();
        $t = $this->graph->createFromPlan($this->scope(), $r->id, $this->plan());
        $this->approve($r);

        $this->refused(409, fn () => $this->executions->start($this->scope(), $t['build_query']->id), 'Assign an agent');

        $this->assignments->assign($this->scope(), $t['build_query']->id);
        $record = $this->executions->start($this->scope(), $t['build_query']->id, ['x' => 1], 'run-1', 'dp-workspace01');
        $this->assertSame('in_progress', $r->refresh()->status, 'the first running task starts the requirement');
        $this->assertSame('running', $t['build_query']->refresh()->status);
        $this->assertSame(1, $record->attempt);

        // A failed attempt is recorded with a scrubbed message; the task can be retried.
        $failed = $this->executions->fail($this->scope(), $record->id, 'tests failed', 'Token: ghp_abcdefghijklmnopqrstuvwxyz0123 leaked');
        $this->assertSame('tests_failed', $failed->error_code);
        $this->assertStringNotContainsString('ghp_', $failed->safe_error);
        $this->assertSame('failed', $t['build_query']->refresh()->status);
        $this->assertSame(1, $t['build_query']->assignments()->where('status', 'active')->count(), 'a failed task keeps its agent for the retry');
        $this->refused(409, fn () => $this->executions->complete($this->scope(), $record->id));

        $this->graph->transition($this->scope(), $t['build_query']->id, TaskStatus::Ready);
        $this->runToCompletion($t['build_query']->refresh(), ['summary' => 'ok', 'log' => 'AKIAABCDEFGHIJKLMNOP']);
        $this->assertSame(2, $t['build_query']->refresh()->attempts);
        $latest = $this->executions->forTask($this->scope(), $t['build_query']->id)->first();
        $this->assertSame('completed', $latest->status);
        $this->assertSame('[redacted]', $latest->output['log']);

        // Its dependant subtask is now ready; finishing it completes the container, which releases `test`.
        $this->assertSame('ready', $t['build_csv']->refresh()->status);
        $this->runToCompletion($t['build_csv']->refresh());
        $this->assertSame('completed', $t['build']->refresh()->status);
        $this->assertSame('ready', $t['test']->refresh()->status);

        $this->runToCompletion($t['test']->refresh());
        $this->assertSame('in_progress', $r->refresh()->status);
        $this->runToCompletion($t['review']->refresh());
        $this->assertSame('done', $r->refresh()->status);

        $this->refused(409, fn () => $this->graph->createTask($this->scope(), $r->id, ['title' => 'Late', 'task_type' => 'coding']), 'closed');
    }

    public function test_tasks_needing_approval_wait_for_an_administrator(): void
    {
        $r = $this->requirement();
        $task = $this->graph->createTask($this->scope(), $r->id, ['title' => 'Change config', 'task_type' => 'coding', 'affected_files' => ['config/fees.php']]);
        $this->approve($r);
        $this->assignments->assign($this->scope(), $task->id);
        $this->refused(409, fn () => $this->executions->start($this->scope(), $task->id), 'approval');

        $approval = $this->approvals->request(self::INSTITUTE, 'task', $task->id, 'task', 'Change a config file', ['token' => 'sk-abcdefghijklmnopqrstuvwxyz']);
        $this->assertSame('[redacted]', $approval->details['token']);
        $again = $this->approvals->request(self::INSTITUTE, 'task', $task->id, 'task', 'Change a config file');
        $this->assertSame($approval->id, $again->id, 'asking twice does not create a second request');
        $this->assertSame('pending', $task->refresh()->approval_status);

        $this->refused(403, fn () => $this->approvals->decide($this->scope(), $approval->id, true, false));
        $this->refused(404, fn () => $this->approvals->decide($this->scope(self::OTHER_INSTITUTE), $approval->id, true, true));
        $this->approvals->decide($this->scope(), $approval->id, true, true, 'ok');
        $this->refused(409, fn () => $this->approvals->decide($this->scope(), $approval->id, false, true));
        $this->assertSame('approved', $task->refresh()->approval_status);

        $record = $this->executions->start($this->scope(), $task->id);
        $this->executions->awaitApproval($this->scope(), $record->id);
        $this->assertSame('awaiting_approval', $task->refresh()->status);
        $this->executions->resume($this->scope(), $record->id);
        $this->assertSame('running', $task->refresh()->status);

        $this->assertSame(1, $this->approvals->list($this->scope(), ['status' => 'approved', 'subject_type' => 'task'])->total());
        $this->assertSame(2, $this->approvals->list($this->scope(), ['status' => 'approved'])->total(), 'the plan approval plus this one');
        $this->assertSame(0, $this->approvals->list($this->scope(self::OTHER_INSTITUTE))->total());
        $this->refused(404, fn () => $this->approvals->request(self::OTHER_INSTITUTE, 'task', $task->id, 'task', 'cross-tenant'));
    }

    public function test_a_rejected_plan_does_not_release_any_task(): void
    {
        $r = $this->requirement();
        $this->graph->createFromPlan($this->scope(), $r->id, $this->plan());
        $this->requirements->move($r, RequirementStatus::Analysing);
        $this->requirements->move($r, RequirementStatus::Analysed);
        $approval = $this->approvals->request(self::INSTITUTE, 'task_plan', $r->id, 'task_plan', 'Approve the plan');
        $this->assertSame('awaiting_approval', $r->refresh()->status);

        $this->approvals->decide($this->scope(), $approval->id, false, true, 'Too broad');
        $this->assertSame('rejected', $r->refresh()->status);
        $this->assertSame(0, $this->graph->readyTasks($this->scope(), $r->id)->count());
    }

    public function test_cancelling_a_container_cancels_its_subtasks_and_work_cannot_be_replaced_once_started(): void
    {
        $r = $this->requirement();
        $t = $this->graph->createFromPlan($this->scope(), $r->id, $this->plan());
        $this->approve($r);

        $this->assignments->assign($this->scope(), $t['build_query']->id);
        $this->executions->start($this->scope(), $t['build_query']->id);
        $this->refused(409, fn () => $this->graph->createFromPlan($this->scope(), $r->id, $this->plan(), [], true), 'started');
        $this->refused(409, fn () => $this->graph->update($this->scope(), $t['build_query']->id, ['title' => 'x']));
        $this->refused(409, fn () => $this->assignments->release($this->scope(), $t['build_query']->id));

        $this->graph->transition($this->scope(), $t['build']->id, TaskStatus::Cancelled);
        $this->assertSame('cancelled', $t['build_csv']->refresh()->status);
        $this->assertSame('cancelled', $t['build_query']->refresh()->status);
        $this->assertSame('ready', $t['test']->refresh()->status, 'a cancelled dependency counts as settled');
    }
}
