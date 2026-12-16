<?php

namespace Tests\Feature\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotCatalog;
use App\Domain\AI\DevPilot\Work\RequirementStatus;
use App\Domain\AI\DevPilot\Work\TaskStatus;
use App\Domain\AI\DevPilot\Work\WorkflowContract;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Mockery;

/**
 * The Autonomous Development HTTP API, controller by controller, over the real work services, orchestrator and sandbox
 * (only the language model is scripted). Requests carry the scope the way McpContextHydrator would put it there.
 */
final class AutonomousDevApiTest extends DevStackTestCase
{
    private bool $admin = true;

    protected function setUp(): void
    {
        parent::setUp();
        $check = Mockery::mock(AdministratorCheck::class);
        $check->shouldReceive('isAdministrator')->andReturnUsing(fn () => $this->admin);
        $this->app->instance(AdministratorCheck::class, $check);
    }

    /**
     * @param  class-string  $controller
     * @param  array<string, mixed>  $body
     * @param  array<int, string>  $args  route parameters, in order
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(string $controller, string $method, array $args = [], array $body = [], ?McpRequestContext $scope = null, string $verb = 'POST'): array
    {
        $request = Request::create('/x', $verb, $body);
        $request->attributes->set('mcp_context', $scope ?? $this->scope);
        /** @var JsonResponse $response */
        $response = $this->app->make($controller)->{$method}($request, ...$args);

        return [$response->status(), $response->getData(true)];
    }

    private const PROJECTS = \App\Http\Controllers\AI\AutonomousDevProjectController::class;
    private const REQUIREMENTS = \App\Http\Controllers\AI\AutonomousDevRequirementController::class;
    private const TASKS = \App\Http\Controllers\AI\AutonomousDevTaskController::class;
    private const APPROVALS = \App\Http\Controllers\AI\AutonomousDevApprovalController::class;
    private const CONTRACT = \App\Http\Controllers\AI\AutonomousDevContractController::class;

    public function test_every_route_points_at_a_real_controller_method_and_takes_numeric_ids(): void
    {
        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('router');
        require dirname(__DIR__, 5) . '/routes/ai.php';

        $routes = array_values(array_filter($router->getRoutes()->getRoutes(), fn ($r) => str_contains($r->uri(), 'autonomous-dev') && ! str_contains($r->uri(), 'module-automation')));
        $this->assertCount(32, $routes);
        foreach ($routes as $route) {
            [$class, $method] = explode('@', $route->getActionName());
            $this->assertTrue(method_exists($class, $method), "{$route->uri()} -> {$route->getActionName()}");
            $this->assertStringStartsWith('api/ai/autonomous-dev/', $route->uri());
            foreach ($route->parameterNames() as $name) {
                $this->assertSame('[0-9]+', $route->wheres[$name] ?? null, "{$route->uri()}: {$name} must be numeric");
            }
        }
        $uris = array_map(fn ($r) => implode('|', $r->methods()) . ' ' . $r->uri(), $routes);
        foreach (['POST api/ai/autonomous-dev/requirements/{requirement}/start', 'POST api/ai/autonomous-dev/requirements/{requirement}/advance',
            'POST api/ai/autonomous-dev/approvals/{approval}/decision', 'GET|HEAD api/ai/autonomous-dev/workflow'] as $needed) {
            $this->assertContains($needed, $uris);
        }
    }

    public function test_the_whole_flow_through_the_api(): void
    {
        // Project and repository.
        [$status, $body] = $this->call(self::PROJECTS, 'store', [], ['project_key' => 'calc', 'name' => 'Calculator']);
        $this->assertSame(201, $status, json_encode($body));
        $projectId = (string) $body['data']['id'];
        [$status, $body] = $this->call(self::PROJECTS, 'storeRepository', [$projectId], [
            'name' => 'Sample', 'seed_path' => dirname(__DIR__, 5) . '/resources/dev-pilot/sample-repo', 'stack' => ['php'], 'test_command' => ['php', 'tests/run.php'],
        ]);
        $this->assertSame(201, $status, json_encode($body));
        $this->assertSame(200, $this->call(self::PROJECTS, 'show', [$projectId], [], null, 'GET')[0]);

        // Requirement; the analysis waits for a person.
        [$status, $body] = $this->call(self::REQUIREMENTS, 'store', [$projectId], ['title' => 'Arithmetic', 'body' => 'Add multiply and divide to the calculator.', 'priority' => 2]);
        $this->assertSame(201, $status, json_encode($body));
        $reqId = (string) $body['data']['id'];
        $this->scriptAnalysis();
        $this->scriptCodingAndReview();
        [$status, $body] = $this->call(self::REQUIREMENTS, 'start', [$reqId]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('awaiting_plan_approval', $body['data']['progress']['phase']);

        [, $list] = $this->call(self::APPROVALS, 'index', [], ['status' => 'pending'], null, 'GET');
        $this->assertSame(1, $list['data']['meta']['total']);
        $approvalId = (string) $list['data']['items'][0]['id'];
        $this->assertSame('task_plan', $list['data']['items'][0]['subject_type']);

        // Approve, advance: the tasks run to the end.
        [$status] = $this->call(self::APPROVALS, 'decide', [$approvalId], ['decision' => 'approve', 'note' => 'ok']);
        $this->assertSame(200, $status);
        [$status, $body] = $this->call(self::REQUIREMENTS, 'advance', [$reqId]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('done', $body['data']['progress']['phase']);

        // Read it back: tasks tree, one task with its history, the requirement with its stories.
        [, $tree] = $this->call(self::REQUIREMENTS, 'tasks', [$reqId], [], null, 'GET');
        $this->assertSame(['coding', 'testing', 'review'], array_column($tree['data'], 'task_type'));
        $this->assertSame([[], [(int) $tree['data'][0]['id']], [(int) $tree['data'][1]['id']]], array_column($tree['data'], 'depends_on'));
        $codingId = (string) $tree['data'][0]['id'];
        [, $task] = $this->call(self::TASKS, 'show', [$codingId], [], null, 'GET');
        $this->assertSame('completed', $task['data']['status']);
        [, $history] = $this->call(self::TASKS, 'executions', [$codingId], [], null, 'GET');
        $this->assertSame(['dev_code_development'], array_column($history['data'], 'agent_key'));
        [, $req] = $this->call(self::REQUIREMENTS, 'show', [$reqId], [], null, 'GET');
        $this->assertSame('done', $req['data']['status']);
        $this->assertCount(1, $req['data']['user_stories']);
    }

    public function test_task_editing_dependencies_and_assignment(): void
    {
        $r = $this->requirement();
        // composer.json is sensitive, so the coding task waits for its own approval: the tasks exist and nothing has run.
        $this->scriptAnalysis(['src/Calculator.php', 'composer.json']);
        $this->call(self::REQUIREMENTS, 'start', [(string) $r->id]);
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true);
        $this->call(self::REQUIREMENTS, 'advance', [(string) $r->id]);
        $this->assertSame(0, \App\Models\AutonomousDev\DevExecutionRecord::count());
        [, $tree] = $this->call(self::REQUIREMENTS, 'tasks', [(string) $r->id], [], null, 'GET');
        // The manager has already assigned each task its default agent.
        $this->assertSame('dev_code_development', $tree['data'][0]['assignment']['agent_key']);

        [$s, $b] = $this->call(self::TASKS, 'store', [(string) $r->id], ['title' => 'Document it', 'task_type' => 'review', 'priority' => 3]);
        $this->assertSame(201, $s, json_encode($b));
        $newId = (string) $b['data']['id'];
        $codingId = (string) $tree['data'][0]['id'];

        [$s] = $this->call(self::TASKS, 'addDependency', [$newId], ['depends_on_task_id' => (int) $codingId]);
        $this->assertSame(201, $s);
        // An assigned task keeps the plan it was assigned under.
        [$s] = $this->call(self::TASKS, 'addDependency', [$codingId], ['depends_on_task_id' => (int) $newId]);
        $this->assertSame(409, $s);
        // Two unassigned tasks cannot wait on each other.
        [, $other] = $this->call(self::TASKS, 'store', [(string) $r->id], ['title' => 'Check docs', 'task_type' => 'review']);
        $otherId = (string) $other['data']['id'];
        $this->assertSame(201, $this->call(self::TASKS, 'addDependency', [$newId], ['depends_on_task_id' => (int) $otherId])[0]);
        [$s, $b] = $this->call(self::TASKS, 'addDependency', [$otherId], ['depends_on_task_id' => (int) $newId]);
        $this->assertSame(422, $s, 'a cycle is refused: ' . json_encode($b));
        [$s] = $this->call(self::TASKS, 'removeDependency', [$newId, $codingId], [], null, 'DELETE');
        $this->assertSame(200, $s);

        [$s, $b] = $this->call(self::TASKS, 'update', [$newId], ['title' => 'Document the change', 'estimate' => '1h'], null, 'PATCH');
        $this->assertSame(200, $s);
        $this->assertSame('Document the change', $b['data']['title']);
        [$s] = $this->call(self::TASKS, 'update', [$newId], ['task_type' => 'coding'], null, 'PATCH');
        $this->assertSame(422, $s, 'a task keeps its type');

        // Only a coding agent can take a review task's place if it does the review role.
        [$s, $b] = $this->call(self::TASKS, 'assign', [$newId], ['agent_key' => 'dev_code_development']);
        $this->assertSame(422, $s, json_encode($b));
        [$s] = $this->call(self::TASKS, 'assign', [$newId], ['agent_key' => 'dev_code_review']);
        $this->assertSame(201, $s);
        [$s] = $this->call(self::TASKS, 'release', [$newId], [], null, 'DELETE');
        $this->assertSame(200, $s);
        [$s] = $this->call(self::TASKS, 'status', [$newId], ['status' => 'running']);
        $this->assertSame(422, $s, 'an agent\'s own transitions cannot be set by hand');
        [$s, $b] = $this->call(self::TASKS, 'status', [$newId], ['status' => 'cancelled']);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(TaskStatus::Cancelled->value, $b['data']['status']);
    }

    public function test_cancelling_a_requirement_rejects_what_was_waiting_on_it(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis();
        $this->call(self::REQUIREMENTS, 'start', [(string) $r->id]);

        [$s, $b] = $this->call(self::REQUIREMENTS, 'cancel', [(string) $r->id]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(RequirementStatus::Cancelled->value, $b['data']['status']);
        [, $list] = $this->call(self::APPROVALS, 'index', [], ['status' => 'pending'], null, 'GET');
        $this->assertSame(0, $list['data']['meta']['total']);
        $this->assertSame('rejected', \App\Models\AutonomousDev\DevApproval::where('subject_type', 'task_plan')->value('status'));
        $this->assertSame(409, $this->call(self::REQUIREMENTS, 'cancel', [(string) $r->id])[0], 'cancelling twice is a conflict');
        $this->assertSame(409, $this->call(self::REQUIREMENTS, 'advance', [(string) $r->id])[0]);
    }

    public function test_cancelling_after_work_started_cancels_the_open_tasks_and_does_not_mark_it_done(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis();
        $this->model->queue('write code for one step', ['files' => [['path' => 'src/Calculator.php', 'content' => str_replace('divide', 'halve', self::CALCULATOR)]]]);
        $this->call(self::REQUIREMENTS, 'start', [(string) $r->id]);
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true);
        $this->call(self::REQUIREMENTS, 'advance', [(string) $r->id]);   // code done, tests fail, review pending

        [$s] = $this->call(self::REQUIREMENTS, 'cancel', [(string) $r->id]);
        $this->assertSame(200, $s);
        $this->assertSame('cancelled', $r->refresh()->status);
        $this->assertSame(['completed', 'cancelled', 'cancelled'], array_values($this->statuses($r)));
    }

    public function test_access_is_administrators_only_and_tenant_scoped(): void
    {
        $r = $this->requirement();

        $this->admin = false;
        $this->assertSame(403, $this->call(self::PROJECTS, 'index', [], [], null, 'GET')[0]);
        $this->assertSame(403, $this->call(self::REQUIREMENTS, 'start', [(string) $r->id])[0]);
        $this->assertSame(403, $this->call(self::APPROVALS, 'index', [], [], null, 'GET')[0]);
        $this->admin = true;

        $student = new McpRequestContext(8, 'student', self::INSTITUTE, [self::INSTITUTE], null, null, null, null, false, true);
        $this->assertSame(403, $this->call(self::PROJECTS, 'index', [], [], $student, 'GET')[0]);

        // Another institute's administrator sees nothing of this one's records.
        $other = new McpRequestContext(5, 'admin', 999, [999], null, null, null, null, true, false);
        $this->assertSame(404, $this->call(self::REQUIREMENTS, 'show', [(string) $r->id], [], $other, 'GET')[0]);
        $this->assertSame(404, $this->call(self::REQUIREMENTS, 'start', [(string) $r->id], [], $other)[0]);
        $this->assertSame(404, $this->call(self::PROJECTS, 'show', [(string) $r->project_id], [], $other, 'GET')[0]);
        $this->assertSame(0, $this->call(self::PROJECTS, 'index', [], [], $other, 'GET')[1]['data']['meta']['total']);

        // The pilot's own switch.
        $this->boot(['enabled' => false]);
        $this->assertSame(409, $this->call(self::PROJECTS, 'index', [], [], null, 'GET')[0]);
    }

    public function test_input_is_validated_and_errors_do_not_leak_internals(): void
    {
        $r = $this->requirement();
        [$s, $b] = $this->call(self::PROJECTS, 'store', [], ['project_key' => 'x']);
        $this->assertSame(422, $s);
        $this->assertArrayHasKey('name', $b['errors']);
        $this->assertSame(422, $this->call(self::REQUIREMENTS, 'store', [(string) $r->project_id], ['title' => 'T', 'body' => 'abc'])[0]);
        $this->assertSame(422, $this->call(self::REQUIREMENTS, 'store', [(string) $r->project_id], ['title' => 'T', 'body' => 'long enough body', 'priority' => 9])[0]);
        $this->assertSame(422, $this->call(self::APPROVALS, 'decide', ['1'], ['decision' => 'maybe'])[0]);
        $this->assertSame(404, $this->call(self::APPROVALS, 'decide', ['999'], ['decision' => 'approve'])[0]);
        $this->assertSame(422, $this->call(self::REQUIREMENTS, 'index', [], ['per_page' => 5000], null, 'GET')[0]);

        // A repository must name a folder inside the allowed seed roots, whatever the caller sends.
        [$s, $b] = $this->call(self::PROJECTS, 'storeRepository', [(string) $r->project_id], ['name' => 'Evil', 'seed_path' => dirname(__DIR__, 5) . '/app']);
        $this->assertSame(422, $s, json_encode($b));
        $this->assertStringNotContainsString(dirname(__DIR__, 5), json_encode($b));
    }

    public function test_the_contract_is_derived_from_the_code_that_enforces_it(): void
    {
        [$s, $b] = $this->call(self::CONTRACT, 'workflow', [], [], null, 'GET');
        $this->assertSame(200, $s);
        $c = $b['data'];

        $this->assertSame(WorkflowContract::VERSION, $c['version']);
        $this->assertSame(['intake', 'analyse', 'delegate'], array_column($c['graph']['planning']['nodes'], 'id'));
        $this->assertSame([['from' => 'intake', 'to' => 'analyse', 'type' => 'finish_to_start'], ['from' => 'analyse', 'to' => 'delegate', 'type' => 'finish_to_start']], $c['graph']['planning']['edges']);
        $this->assertSame(['analysis' => 'dev_requirement_analyst', 'coding' => 'dev_code_development', 'testing' => 'dev_testing', 'review' => 'dev_code_review', 'integration' => 'dev_github_integration'],
            $c['graph']['execution']['agent_by_task_type']);
        $this->assertEqualsCanonicalizing(array_keys(DevPilotCatalog::ROLES), array_keys($c['agents']));
        foreach ($c['agents'] as $agent) {
            $this->assertSame('object', $agent['input_schema']['type']);
            $this->assertArrayHasKey('summary', $agent['output_schema']['properties']);
        }
        $this->assertContains('changes_requested', $c['agents']['dev_code_review']['output_schema']['properties']['verdict']['enum']);
        foreach (RequirementStatus::cases() as $case) {
            $this->assertSame(array_map(fn ($n) => $n->value, $case->next()), $c['statuses']['requirement']['transitions'][$case->value]);
        }
        $this->assertSame(['done', 'cancelled'], $c['statuses']['requirement']['terminal']);
        $this->assertSame(['completed', 'cancelled'], $c['statuses']['task']['terminal']);
        $this->assertSame('/api/ai/autonomous-dev/requirements/{id}/advance', explode(' ', $c['calls']['advance']['path'])[0]);
    }

    public function test_agents_report_registration_for_the_callers_institute(): void
    {
        [, $b] = $this->call(self::CONTRACT, 'agents', [], [], null, 'GET');
        $this->assertSame(['manager', 'analyst', 'coding', 'testing', 'review', 'integration'], array_column($b['data'], 'role'));
        $this->assertSame([true], array_values(array_unique(array_column($b['data'], 'registered'))));

        $other = new McpRequestContext(5, 'admin', 999, [999], null, null, null, null, true, false);
        [, $b] = $this->call(self::CONTRACT, 'agents', [], [], $other, 'GET');
        $this->assertSame([false], array_values(array_unique(array_column($b['data'], 'registered'))), 'another institute has not registered them');
        $this->assertStringContainsString('ai:dev-pilot:register', $b['data'][0]['reason']);
    }
}
