<?php

namespace Tests\Feature\AI;

use App\Mcp\AbstractMcpTool;
use App\Mcp\Tools\AbstractGithubTool;
use App\Mcp\Tools\AttendanceDailyTool;
use App\Mcp\ToolInputValidator;
use App\Mcp\ToolRegistry;
use App\Services\Mcp\McpAuditService;
use App\Services\Mcp\McpConfirmationService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * Phase 1 MCP security tests. In-memory SQLite, fake tools, no network, no shared database, no GitHub call.
 */
final class Phase1McpSecurityInMemoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
            'mcp' => ['clients' => [], 'audit' => ['enabled' => true], 'execution' => ['default_timeout_seconds' => 60], 'github' => ['token' => null, 'allowed_repositories' => [], 'sandbox_repositories' => []]],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class, \Illuminate\Translation\TranslationServiceProvider::class, \Illuminate\Validation\ValidationServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'This test must never touch the shared database.');

        Schema::create('mcp_audit_logs', function ($t) {
            $t->id();
            $t->string('request_id')->nullable();
            $t->string('endpoint')->nullable();
            $t->string('tool_name')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->integer('sub_institute_id')->nullable();
            $t->integer('status_code')->nullable();
            $t->string('outcome')->nullable();
            $t->text('input_payload')->nullable();
            $t->text('response_payload')->nullable();
            $t->string('error_code')->nullable();
            $t->text('error_message')->nullable();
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

    private function ctx(bool $platform = false, bool $admin = true): McpRequestContext
    {
        return new McpRequestContext(7, $admin ? 'admin' : 'staff', 259, [259], null, null, null, null, $admin, false, $platform);
    }

    private function registry(AbstractMcpTool ...$tools): ToolRegistry
    {
        $confirmations = (new \ReflectionClass(McpConfirmationService::class))->newInstanceWithoutConstructor();

        return new ToolRegistry($tools, $confirmations);
    }

    private function schemaOf(AbstractMcpTool $tool): array
    {
        return (array) $tool->toArray()['inputSchema'];
    }

    private function attendanceTool(): AttendanceDailyTool
    {
        return (new \ReflectionClass(AttendanceDailyTool::class))->newInstanceWithoutConstructor();
    }

    /** A fake institute-scoped read tool that records whether it ran. */
    private function fakeTool(): AbstractMcpTool
    {
        return new class extends AbstractMcpTool {
            public int $ran = 0;

            public function name(): string { return 'fake.read'; }
            public function description(): string { return 'fake'; }
            protected function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5]], 'required' => ['limit'], 'additionalProperties' => false];
            }
            public function execute(array $arguments, McpRequestContext $context): array { $this->ran++; return ['ok' => true]; }
        };
    }

    /** A fake tool that acts on the platform itself, like the GitHub tools, without touching GitHub. */
    private function fakePlatformTool(): AbstractMcpTool
    {
        return new class extends AbstractGithubTool {
            public int $ran = 0;

            public function __construct() {}
            public function name(): string { return 'fake.platform'; }
            public function description(): string { return 'fake'; }
            protected function inputSchema(): array { return ['type' => 'object', 'properties' => [], 'additionalProperties' => false]; }
            public function execute(array $arguments, McpRequestContext $context): array { $this->ran++; return ['ok' => true]; }
        };
    }

    // ---- Server-side input validation ---------------------------------------------------------------------------

    public function test_a_real_tools_published_schema_is_enforced(): void
    {
        $schema = $this->schemaOf($this->attendanceTool());

        ToolInputValidator::validate($schema, ['date' => 'today', 'status' => 'absent', 'limit' => 50, 'student_ids' => [1, 2]]);
        ToolInputValidator::validate($schema, []);
        ToolInputValidator::validate($schema, ['limit' => '50', 'standard_id' => '3', 'status' => null], );

        $bad = [
            'unknown argument (institute smuggling)' => ['sub_institute_id' => 1],
            'enum' => ['status' => 'banana'],
            'maximum' => ['limit' => 100000],
            'minimum' => ['standard_id' => 0],
            'type integer' => ['division_id' => 'abc'],
            'type array' => ['student_ids' => 'x'],
            'array item type' => ['student_ids' => [1, 'x']],
            'a list instead of an object' => ['a', 'b'],
        ];
        foreach ($bad as $why => $args) {
            try {
                ToolInputValidator::validate($schema, $args);
                $this->fail("Accepted: {$why}");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_required_and_string_length_rules(): void
    {
        $schema = ['properties' => ['q' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 5], 'ids' => ['type' => 'array', 'maxItems' => 2]], 'required' => ['q']];

        ToolInputValidator::validate($schema, ['q' => 'abc']);
        foreach ([[], ['q' => ''], ['q' => null], ['q' => 'a'], ['q' => 'abcdef'], ['q' => 'abc', 'ids' => [1, 2, 3]]] as $args) {
            try {
                ToolInputValidator::validate($schema, $args);
                $this->fail('Accepted ' . json_encode($args));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_registry_rejects_invalid_arguments_before_the_tool_runs(): void
    {
        $tool = $this->fakeTool();
        $registry = $this->registry($tool);

        $this->assertSame(['ok' => true], $registry->execute('fake.read', ['limit' => 3], $this->ctx())['result']);
        $this->assertSame(1, $tool->ran);

        foreach ([[], ['limit' => 99], ['limit' => 'x'], ['limit' => 2, 'sub_institute_id' => 5]] as $args) {
            try {
                $registry->execute('fake.read', $args, $this->ctx());
                $this->fail('Accepted ' . json_encode($args));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, $tool->ran, 'no invalid call may reach the tool');
    }

    public function test_the_unknown_tool_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->registry($this->fakeTool())->execute('nope', [], $this->ctx());
    }

    // ---- Platform tools (GitHub) --------------------------------------------------------------------------------

    public function test_a_platform_tool_is_refused_to_a_school_administrator_and_runs_for_a_platform_administrator(): void
    {
        $tool = $this->fakePlatformTool();
        $registry = $this->registry($tool);

        foreach ([$this->ctx(false, true), $this->ctx(false, false)] as $notPlatform) {
            try {
                $registry->execute('fake.platform', [], $notPlatform);
                $this->fail('A school-level caller reached a platform tool');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, $tool->ran);

        $this->assertSame(['ok' => true], $registry->execute('fake.platform', [], $this->ctx(true, true))['result']);
        $this->assertSame(1, $tool->ran);
    }

    public function test_every_real_github_tool_is_platform_scoped_admin_only_and_inert_without_configuration(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/app/Mcp/Tools/Github*.php') ?: [];
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $class = 'App\\Mcp\\Tools\\' . basename($file, '.php');
            $tool = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $this->assertInstanceOf(AbstractGithubTool::class, $tool, $class);
            $this->assertSame('platform', $tool->tenantScope(), $class);
            $this->assertSame(['admin'], $tool->permissions()['roles'], $class);
        }

        // Default-deny: with no repositories configured nothing is readable or writable, and there is no token.
        $policy = new \App\Services\Mcp\GitHub\GitHubPolicy();
        $this->assertSame([], $policy->readable());
        $this->assertSame([], $policy->writable());
        $this->expectException(AuthorizationException::class);
        $policy->assertReadable('acme/widgets');
    }

    public function test_only_a_platform_token_is_a_platform_context(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/app/Services/Mcp/McpContextResolver.php');
        $this->assertMatchesRegularExpression('/isPlatformAdmin:\s*[^\n]*is_admin[^\n]*===\s*2/', $src);
        $this->assertFalse($this->ctx()->isPlatformAdmin);
        $this->assertTrue($this->ctx(true)->isPlatformAdmin);
        $this->assertTrue($this->ctx(true)->toArray()['is_platform_admin']);
    }

    // ---- Timeout -------------------------------------------------------------------------------------------------

    public function test_the_tool_timeout_never_lowers_a_longer_allowance(): void
    {
        $before = ini_get('max_execution_time');
        try {
            ini_set('max_execution_time', '180');
            $this->registry($this->fakeTool())->execute('fake.read', ['limit' => 1], $this->ctx());
            $this->assertGreaterThanOrEqual(180, (int) ini_get('max_execution_time'), 'a 60 s tool must not cut a 180 s allowance');
        } finally {
            ini_set('max_execution_time', (string) $before);
        }
    }

    // ---- Audit of in-process calls -------------------------------------------------------------------------------

    public function test_an_in_process_pipeline_call_leaves_an_audit_row_and_redacts_secrets(): void
    {
        $audit = new McpAuditService();
        $audit->logInProcess('attendance.daily', ['date' => 'today', 'api_key' => 'SECRET'], $this->ctx(), 'module_pipeline');
        $audit->logInProcess('fees.position', [], $this->ctx(), 'fees_pipeline', new \RuntimeException('boom'));

        $rows = DB::table('mcp_audit_logs')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('in-process:module_pipeline', $rows[0]->endpoint);
        $this->assertSame('success', $rows[0]->outcome);
        $this->assertSame(259, (int) $rows[0]->sub_institute_id);
        $this->assertStringNotContainsString('SECRET', (string) $rows[0]->input_payload);
        $this->assertSame('error', $rows[1]->outcome);
        $this->assertSame('boom', $rows[1]->error_message);
    }

    public function test_the_pipelines_actually_call_the_in_process_audit(): void
    {
        foreach (['app/Services/AI/Pipeline/ModuleAgentPipeline.php' => 'module_pipeline', 'app/Services/Fees/FeesAgentPipelineService.php' => 'fees_pipeline'] as $rel => $caller) {
            $path = dirname(__DIR__, 3) . '/' . $rel;
            $this->assertFileExists($path);
            $this->assertStringContainsString("logInProcess", (string) file_get_contents($path), $rel);
            $this->assertStringContainsString("'{$caller}'", (string) file_get_contents($path), $rel);
        }
    }

    // ---- Authentication on the HTTP route --------------------------------------------------------------------------

    public function test_the_mcp_http_routes_sit_behind_the_jwt_middleware(): void
    {
        $routes = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/routes/mcp.php'));
        $this->assertStringContainsString("'/tools/call'", $routes);
        $this->assertMatchesRegularExpression('/\$middleware = \[[^\]]*McpAuth::class[^\]]*McpRateLimit::class/', $routes);
    }
}
