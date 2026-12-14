<?php

namespace Tests\Feature\AI;

use App\Exceptions\GraphUnavailableException;
use App\Http\Controllers\AI\AiTemplateController;
use App\Http\Controllers\AI\GraphBrowserController;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Phase 1 security regression tests. No database, no network, no provider: controllers are built without their constructors and
 * driven through reflection with hand-made requests; route and source guards are read from the files themselves.
 */
final class Phase1SecurityGuardsInMemoryTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function src(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents($this->root() . '/' . $path));
    }

    private function context(bool $student = false, bool $admin = true): McpRequestContext
    {
        return new McpRequestContext(7, $student ? 'student' : ($admin ? 'admin' : 'staff'), 259, [259], null, null, null, null, $admin, $student);
    }

    private function request(?McpRequestContext $ctx, array $auth = [], array $input = []): Request
    {
        $r = Request::create('/x', 'POST', $input);
        if ($ctx) {
            $r->attributes->set('mcp_context', $ctx);
        }
        $r->attributes->set('mcp_auth', $auth);

        return $r;
    }

    private function call(object $o, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($o, $method);

        return $m->invoke($o, ...$args);
    }

    // ---- 1. Shared templates: platform administrators only ------------------------------------------------------

    public function test_only_a_platform_administrator_may_publish_a_shared_template(): void
    {
        $c = (new \ReflectionClass(AiTemplateController::class))->newInstanceWithoutConstructor();

        $school = $this->request($this->context(), ['is_admin' => 1], ['shared' => true]);
        $platform = $this->request($this->context(), ['is_admin' => 2], ['shared' => true]);
        $ordinary = $this->request($this->context(), ['is_admin' => 1], ['name' => 'x']);

        $this->assertTrue($this->call($c, 'sharedRefused', $school), 'a school administrator must be refused');
        $this->assertFalse($this->call($c, 'sharedRefused', $platform));
        $this->assertFalse($this->call($c, 'sharedRefused', $ordinary), 'a school-scoped save is unaffected');
        $this->assertTrue($this->call($c, 'sharedRefused', $this->request($this->context(), [], ['shared' => true])), 'no verified identity: refused');
    }

    public function test_template_store_and_update_both_check_shared_and_the_screens_no_longer_send_it(): void
    {
        $s = $this->src('app/Http/Controllers/AI/AiTemplateController.php');
        $this->assertSame(2, substr_count($s, 'if ($this->sharedRefused($request))'));

        foreach (['app/fees/ai-stack/_screens/fees-templates-screen.tsx', 'app/_components/ai-stack/templates-screen.tsx'] as $screen) {
            $path = dirname($this->root()) . '/lms_k12/' . $screen;
            if (is_file($path)) {
                $this->assertStringNotContainsString('shared: true,', (string) file_get_contents($path), $screen);
            }
        }
    }

    // ---- 2. Role gates --------------------------------------------------------------------------------------------

    public function test_a_student_cannot_read_prompts_or_preview_them(): void
    {
        $c = (new \ReflectionClass(AiTemplateController::class))->newInstanceWithoutConstructor();

        $this->assertTrue($this->call($c, 'deniedForStudent', $this->request($this->context(student: true, admin: false))));
        $this->assertFalse($this->call($c, 'deniedForStudent', $this->request($this->context())));

        $s = $this->src('app/Http/Controllers/AI/AiTemplateController.php');
        foreach (['public function options(', 'public function index(', 'public function show(', 'public function preview('] as $sig) {
            $this->assertStringContainsString('deniedForStudent', substr($s, strpos($s, $sig), 260), $sig);
        }
    }

    public function test_students_can_only_render_the_stuck_user_template_and_never_override_server_data(): void
    {
        $g = $this->src('app/Http/Controllers/AI/GenerationController.php');
        $this->assertStringContainsString("STUDENT_TEMPLATES = ['k12.stuck_user_help']", $g);
        $this->assertStringContainsString('$scope->isStudent && ! in_array($validated[\'template_key\'], self::STUDENT_TEMPLATES, true)', $g);

        $w = $this->src('app/Http/Controllers/AI/WorkspaceController.php');
        $this->assertStringContainsString("if (\$scope->isStudent) {\n                return \$this->failure('Screen analysis is not available", $w);
        // server-built values are merged AFTER the client's so a client cannot overwrite `records`, `entity_label` or `module`
        $this->assertLessThan(strpos($w, '$this->pageVariables($context)'), strpos($w, "\$validated['variables'] ?? [],"));
    }

    public function test_the_knowledge_graph_explorer_refuses_student_sessions(): void
    {
        $c = (new \ReflectionClass(GraphBrowserController::class))->newInstanceWithoutConstructor();

        $this->expectException(AuthorizationException::class);
        $this->call($c, 'scope', $this->request($this->context(student: true, admin: false)));
    }

    public function test_the_explorer_hides_staff_payroll_and_fee_nodes_from_non_administrators(): void
    {
        $s = $this->src('app/Http/Controllers/AI/GraphBrowserController.php');
        foreach (['StuDetail', 'Staff', 'SalaryStructure', 'PayrollType', 'FeeRecord', 'FeePayment', 'FeeHead', 'Donation'] as $label) {
            $this->assertStringContainsString("'$label'", substr($s, strpos($s, 'ADMIN_ONLY_LABELS'), 900), $label);
        }
        $this->assertStringContainsString('if (! $this->administrators->isAdministrator($scope))', $s);
    }

    // ---- 3. Legacy Neo4j routes ---------------------------------------------------------------------------------------

    public function test_every_legacy_neo4j_route_needs_a_session_and_a_role(): void
    {
        $web = $this->src('routes/web.php');
        foreach (['/get-students', '/get-related-data/{nodeId}', '/get-chapters-for-subject/{subjectId}', '/get-questions-for-chapter/{chapterId}', '/get-personalized-learning-path/{studentId}', '/graph-data', '/graph-data-learning-path'] as $uri) {
            $this->assertMatchesRegularExpression('#Route::get\(\'' . preg_quote($uri, '#') . '\',[^;]*->middleware\(\[\'session\', \'staff\.only\'\]\);#', $web, $uri);
        }
        $this->assertMatchesRegularExpression("#Route::get\\('/neo4j-test'.*?\\}\\)->middleware\\(\\['session', 'admin\\.only'\\]\\);#s", $web);
    }

    public function test_legacy_graph_controllers_bind_the_callers_school_and_the_connection_test_leaks_nothing(): void
    {
        $new = $this->src('app/Http/Controllers/GraphControllerNew.php');
        $this->assertSame(0, substr_count($new, "->run(\$query)"), 'every Cypher call must carry parameters');
        $this->assertStringContainsString("'tenant' => \$this->tenant()", $new);
        $this->assertStringContainsString("->where('lqm.sub_institute_id', '=', \$this->tenant())", $new);

        $old = $this->src('app/Http/Controllers/GraphController.php');
        $this->assertSame(2, substr_count($old, "'tenant' => (int) session()->get('sub_institute_id')"));

        $n = $this->src('app/Services/Neo4jService.php');
        $test = substr($n, strpos($n, 'function testConnection'), 600);
        $this->assertStringNotContainsString('return $e->getMessage()', $test);
    }

    // ---- 7. Policies: GET is read-only --------------------------------------------------------------------------------

    public function test_listing_policies_never_writes(): void
    {
        $s = $this->src('app/Http/Controllers/AI/AiPolicyController.php');
        $this->assertStringNotContainsString('ensureDefaultExamplePolicy', $s);
        $list = substr($s, strpos($s, 'public function index('), strpos($s, 'public function store(') - strpos($s, 'public function index('));
        foreach (['->insert', '->update(', '->delete(', 'insertGetId', 'saveRules', 'saveAssignments'] as $write) {
            $this->assertStringNotContainsString($write, $list, "index() must not call {$write}");
        }
    }

    // ---- 8. Neo4j outage is a service error, never raw driver text -----------------------------------------------------

    public function test_an_outage_is_a_503_with_a_fixed_message_and_no_driver_text(): void
    {
        $app = new \Illuminate\Foundation\Application($this->root());
        $app->instance('config', new \Illuminate\Config\Repository(['app' => ['env' => 'testing'], 'view' => ['paths' => [], 'compiled' => sys_get_temp_dir()]]));
        $app->register(new \Illuminate\Filesystem\FilesystemServiceProvider($app));
        $app->register(new \Illuminate\Events\EventServiceProvider($app));
        $app->instance('request', Request::create('/'));
        $app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(\Throwable $e): void
            {
            }

            public function shouldReport(\Throwable $e): bool
            {
                return false;
            }

            public function render($request, \Throwable $e)
            {
                throw $e;
            }

            public function renderForConsole($output, \Throwable $e): void
            {
            }
        });
        $app->register(new \Illuminate\Routing\RoutingServiceProvider($app));
        $app->register(new \Illuminate\View\ViewServiceProvider($app));
        \Illuminate\Container\Container::setInstance($app);

        try {
            $c = (new \ReflectionClass(GraphBrowserController::class))->newInstanceWithoutConstructor();

            $response = $this->call($c, 'success', 'Graph loaded.', ['nodes' => [], 'edges' => [], 'error' => 'graph_unavailable', 'unavailable' => true]);
            $this->assertSame(503, $response->getStatusCode());
            $this->assertStringContainsString('temporarily unavailable', $response->getContent());

            $this->assertSame(200, $this->call($c, 'success', 'Graph loaded.', ['nodes' => [], 'edges' => []])->getStatusCode(), 'an honestly empty graph is still a 200');

            $thrown = $this->call($c, 'handle', new GraphUnavailableException('Neo4j query failed: bolt://neo4j:S3cretPw@10.0.0.9:7687 refused'));
            $this->assertSame(503, $thrown->getStatusCode());
            $this->assertStringNotContainsString('bolt', $thrown->getContent());
            $this->assertStringNotContainsString('S3cretPw', $thrown->getContent());
        } finally {
            \Illuminate\Container\Container::setInstance(null);
        }
    }

    public function test_the_browser_never_returns_the_drivers_message(): void
    {
        $s = $this->src('app/Domain/KnowledgeGraph/GraphModuleBrowser.php');
        $this->assertSame(0, substr_count($s, "'error' => \$exception->getMessage()"));
        $this->assertGreaterThanOrEqual(8, substr_count($s, "'unavailable' => true"));
    }
}
