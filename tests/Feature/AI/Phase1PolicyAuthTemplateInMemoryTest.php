<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Templates\TemplateCatalog;
use App\Domain\AI\Templates\TemplateVariableCatalog;
use App\Domain\Templates\TemplateRegistry;
use App\Http\Middleware\McpAuth;
use App\Services\AI\AiPolicyObligations;
use App\Services\AI\AiPolicyResolver;
use GenTux\Jwt\Drivers\FirebaseDriver;
use GenTux\Jwt\Drivers\JwtDriverInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Policy obligations (disclosure, acknowledgement, detection), template preview and version status, and MCP token verification.
 * In-memory SQLite, a locally minted test secret, no network.
 */
final class Phase1PolicyAuthTemplateInMemoryTest extends TestCase
{
    private const SECRET = 'unit-test-secret-that-is-at-least-32-characters-long';

    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
            'mcp' => ['audit' => ['enabled' => true]],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        $app->bind(JwtDriverInterface::class, FirebaseDriver::class);
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        $app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, new \Illuminate\Routing\ResponseFactory($this->createStub(\Illuminate\Contracts\View\Factory::class), $this->createStub(\Illuminate\Routing\Redirector::class)));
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
        Schema::create('ai_policies', function ($t) {
            $t->id();
            $t->integer('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->text('description')->nullable();
            $t->string('policy_type')->nullable();
            $t->integer('is_example')->default(0);
            $t->integer('status')->default(1);
            $t->integer('require_disclosure')->default(0);
            $t->integer('require_acknowledgement')->default(0);
            $t->integer('ai_detection_required')->default(0);
            $t->integer('plagiarism_check_required')->default(0);
            $t->string('detection_provider')->nullable();
            $t->decimal('detection_threshold', 5, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('ai_policy_rules', function ($t) {
            $t->id();
            $t->unsignedBigInteger('policy_id');
            $t->string('rule_key');
            $t->integer('rule_value')->default(0);
        });
        Schema::create('ai_policy_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('policy_id');
            $t->string('scope_type');
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->integer('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('ai_templates', function ($t) {
            $t->id();
            $t->string('template_key');
            $t->integer('sub_institute_id')->nullable();
            $t->string('name')->default('n');
            $t->integer('version')->default(1);
            $t->string('status')->default('published');
            $t->text('user_prompt')->nullable();
            $t->text('system_prompt')->nullable();
            $t->string('domain')->nullable();
            $t->string('category')->nullable();
            $t->text('variables')->nullable();
            $t->text('output_schema')->nullable();
            $t->string('output_format')->nullable();
            $t->string('provider')->nullable();
            $t->string('model')->nullable();
            $t->decimal('temperature', 4, 2)->nullable();
            $t->integer('max_tokens')->nullable();
            $t->text('safety_rules')->nullable();
            $t->integer('allow_as_evidence')->default(0);
            $t->integer('requires_review')->default(0);
            $t->string('module_key')->nullable();
        });
    }

    protected function tearDown(): void
    {
        putenv('JWT_SECRET');
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    // ---- K. Policy obligations -------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $flags */
    private function policy(int $institute, array $flags, ?int $scopeInstitute = null): int
    {
        $id = DB::table('ai_policies')->insertGetId(['sub_institute_id' => $institute, 'name' => 'p', 'policy_type' => 'ai_assisted', 'status' => 1] + $flags);
        DB::table('ai_policy_assignments')->insert(['policy_id' => $id, 'scope_type' => 'global', 'scope_id' => null, 'sub_institute_id' => $scopeInstitute ?? $institute]);

        return $id;
    }

    private function resolve(int $institute): array
    {
        return (new AiPolicyResolver())->resolve($institute, ['operation' => 'generate_answers']);
    }

    public function test_every_flag_off_means_nothing_is_required(): void
    {
        $this->policy(259, []);
        $o = AiPolicyObligations::from($this->resolve(259));

        $this->assertFalse($o['active']);
        $this->assertFalse($o['disclosure']['required']);
        $this->assertFalse(AiPolicyObligations::acknowledgementMissing($o, false));
        $this->assertSame('not_required', $o['detection']['ai_detection']['status']);
        $this->assertSame('x', AiPolicyObligations::disclose('x', $o), 'no policy flag, no change to the content');
    }

    public function test_no_policy_at_all_changes_nothing(): void
    {
        $o = AiPolicyObligations::from($this->resolve(259));
        $this->assertFalse($o['active']);
        $this->assertFalse(AiPolicyObligations::acknowledgementMissing($o, false));
    }

    public function test_disclosure_is_appended_once_and_acknowledgement_is_required_until_given(): void
    {
        $this->policy(259, ['require_disclosure' => 1, 'require_acknowledgement' => 1]);
        $o = AiPolicyObligations::from($this->resolve(259));

        $this->assertTrue($o['active']);
        $this->assertTrue(AiPolicyObligations::acknowledgementMissing($o, false), 'refused until acknowledged');
        $this->assertFalse(AiPolicyObligations::acknowledgementMissing($o, true));
        $body = AiPolicyObligations::acknowledgementRequired($o);
        $this->assertSame('acknowledgement_required', $body['code']);
        $this->assertSame(AiPolicyObligations::DISCLOSURE_TEXT, $body['disclosure']);

        $once = AiPolicyObligations::disclose('Answer.', $o);
        $this->assertStringEndsWith(AiPolicyObligations::DISCLOSURE_TEXT, $once);
        $this->assertSame($once, AiPolicyObligations::disclose($once, $o), 'never appended twice');
    }

    public function test_required_detection_is_reported_as_not_run_never_as_passed(): void
    {
        $this->policy(259, ['ai_detection_required' => 1, 'plagiarism_check_required' => 1, 'detection_provider' => 'turnitin', 'detection_threshold' => 0.8]);
        $o = AiPolicyObligations::from($this->resolve(259));

        foreach (['ai_detection', 'plagiarism'] as $kind) {
            $d = $o['detection'][$kind];
            $this->assertTrue($d['required']);
            $this->assertSame('not_run', $d['status']);
            $this->assertNull($d['passed'], 'no detector ran, so there is no pass');
            $this->assertArrayNotHasKey('score', $d, 'no result is invented');
            $this->assertStringContainsString('no detector is integrated', $d['reason']);
        }
        $this->assertSame('turnitin', $o['detection']['ai_detection']['provider']);

        $this->assertNull(AiPolicyObligations::from($this->resolve(259))['detection']['plagiarism']['score'] ?? null);
    }

    public function test_detection_without_a_named_provider_says_so(): void
    {
        $this->policy(259, ['ai_detection_required' => 1]);
        $d = AiPolicyObligations::from($this->resolve(259))['detection']['ai_detection'];

        $this->assertSame('not_run', $d['status']);
        $this->assertNull($d['provider']);
        $this->assertStringContainsString('names no detection provider', $d['reason']);
    }

    public function test_obligations_are_per_school(): void
    {
        $this->policy(259, ['require_acknowledgement' => 1]);

        $this->assertTrue(AiPolicyObligations::from($this->resolve(259))['acknowledgement']['required']);
        $this->assertFalse(AiPolicyObligations::from($this->resolve(300))['acknowledgement']['required'], 'another school\'s policy does not bind this one');
    }

    public function test_the_controllers_enforce_obligations_on_the_server(): void
    {
        $root = dirname(__DIR__, 3);
        $gen = str_replace("\r\n", "\n", (string) file_get_contents($root . '/app/Http/Controllers/AI/GenerationController.php'));
        $ask = str_replace("\r\n", "\n", (string) file_get_contents($root . '/app/Http/Controllers/AI/AskController.php'));

        $this->assertStringContainsString('acknowledgementMissing($obligations', $gen);
        $this->assertStringContainsString("'policy_obligations'", $gen);
        $this->assertStringContainsString('AiPolicyObligations::disclose(', $gen);
        $this->assertSame(2, substr_count($ask, 'acknowledgementMissing($obligations'), 'the JSON and the streamed route both enforce it');
        $this->assertSame(2, substr_count($ask, "'policy_obligations'"));
        // The check sits after the policy gate and before any generation or answer is produced.
        $this->assertLessThan(strpos($gen, '$this->generation->generate('), strpos($gen, 'acknowledgementMissing($obligations'));
    }

    // ---- M. Preview ---------------------------------------------------------------------------------------------------------------

    private function catalog(): TemplateCatalog
    {
        $catalog = (new \ReflectionClass(TemplateCatalog::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($catalog, 'variables'))->setValue($catalog, (new \ReflectionClass(TemplateVariableCatalog::class))->newInstanceWithoutConstructor());

        return $catalog;
    }

    public function test_preview_renders_null_empty_scalar_nested_and_odd_values_without_failing(): void
    {
        $c = $this->catalog();
        $out = $c->preview('', '[{{a}}][{{b}}][{{c}}][{{d}}][{{e}}][{{f}}][{{g}}]', [
            'a' => null,
            'b' => [],
            'c' => true,
            'd' => 1.5,
            'e' => ['x' => ['y' => [1, null, ['z' => 'w']]]],
            'f' => "<script>alert(1)</script>",
            'g' => "bad \xB1 utf8",
        ]);

        $this->assertStringContainsString('[][[]][1][1.5][{"x":{"y":[1,null,{"z":"w"}]}}]', $out['user']);
        $this->assertStringContainsString('<script>alert(1)</script>', $out['user'], 'text is returned as text, never interpreted');
        $this->assertIsString($out['user']);
        $this->assertNull($out['system']);
    }

    public function test_a_value_that_looks_like_a_placeholder_is_not_expanded_and_long_values_are_cut(): void
    {
        $c = $this->catalog();
        $out = $c->preview('S', '{{a}}|{{b}}', ['a' => '{{b}} and {{secret}}', 'b' => str_repeat('x', 9000)]);

        $this->assertStringStartsWith('{{b}} and {{secret}}|', $out['user'], 'one pass only: values are not rendered again');
        $this->assertSame(8000, strlen(explode('|', $out['user'])[1]));
    }

    public function test_the_preview_endpoint_only_accepts_an_array_of_values(): void
    {
        $src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/app/Http/Controllers/AI/AiTemplateController.php'));
        $this->assertStringContainsString("'values' => 'nullable|array',", $src, 'a string or number for values is a 422, not a 500');
    }

    // ---- N. Template version status ----------------------------------------------------------------------------------------------

    public function test_only_a_published_version_can_run_even_when_pinned(): void
    {
        foreach ([1 => 'draft', 2 => 'archived', 3 => 'retired', 4 => 'DRAFT', 5 => '', 6 => 'published'] as $version => $status) {
            DB::table('ai_templates')->insert(['template_key' => 'k', 'version' => $version, 'status' => $status, 'user_prompt' => "v{$version}"]);
        }

        foreach ([1, 2, 3, 4, 5] as $version) {
            $this->assertNull((new TemplateRegistry())->find('k', null, $version), "version {$version} must not run");
        }
        $this->assertSame('v6', (new TemplateRegistry())->find('k', null, 6)?->userPrompt);
        $this->assertSame('v6', (new TemplateRegistry())->find('k')?->userPrompt, 'unpinned resolves to the published one');
        $this->assertNull((new TemplateRegistry())->find('k', null, 99));
    }

    public function test_a_published_row_of_another_school_is_not_reachable(): void
    {
        DB::table('ai_templates')->insert(['template_key' => 'm', 'sub_institute_id' => 300, 'version' => 1, 'status' => 'published', 'user_prompt' => 'theirs']);

        $this->assertNull((new TemplateRegistry())->find('m', 259, 1));
        $this->assertNull((new TemplateRegistry())->find('m', 259));
        $this->assertSame('theirs', (new TemplateRegistry())->find('m', 300)?->userPrompt);
    }

    // ---- P. Token verification ----------------------------------------------------------------------------------------------------

    private function token(array $payload, string $secret = self::SECRET, string $alg = 'HS256'): string
    {
        return \Firebase\JWT\JWT::encode($payload, $secret, $alg);
    }

    private function pass(?string $bearer, array $query = []): array
    {
        $request = Request::create('/api/mcp/tools/call', 'POST', $query);
        if ($bearer !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $bearer);
        }
        $reached = false;
        $response = (new McpAuth())->handle($request, function ($r) use (&$reached) {
            $reached = true;

            return new \Illuminate\Http\JsonResponse(['ok' => true]);
        });

        return [$response->getStatusCode(), $reached, $request->attributes->get('mcp_auth')];
    }

    public function test_missing_garbage_forged_expired_and_unconfigured_tokens_are_all_401_and_audited(): void
    {
        putenv('JWT_SECRET=' . self::SECRET);
        $good = ['id' => 7, 'sub_institute_id' => 259, 'is_admin' => 1, 'exp' => time() + 600];

        $cases = [
            'no token' => null,
            'garbage' => 'not.a.jwt',
            'forged (other secret)' => $this->token($good, 'another-secret-that-is-also-32-characters-long!!'),
            'expired' => $this->token(['exp' => time() - 600] + $good),
            'alg none' => rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=') . '.' . rtrim(strtr(base64_encode(json_encode($good)), '+/', '-_'), '=') . '.',
            'no user id' => $this->token(['id' => 0] + $good),
        ];

        foreach ($cases as $label => $bearer) {
            [$status, $reached] = $this->pass($bearer);
            $this->assertSame(401, $status, $label);
            $this->assertFalse($reached, "{$label} must not reach the route");
        }

        $this->assertSame(count($cases), DB::table('mcp_audit_logs')->where('status_code', 401)->count(), 'every rejection is audited');
        $this->assertStringNotContainsString('Bearer', json_encode(DB::table('mcp_audit_logs')->get()->all()));

        // No secret configured: still a clean 401, not a 500 and not an accepted token.
        putenv('JWT_SECRET');
        [$status, $reached] = $this->pass($this->token($good));
        $this->assertSame(401, $status);
        $this->assertFalse($reached);
    }

    public function test_a_valid_token_passes_and_carries_the_verified_identity(): void
    {
        putenv('JWT_SECRET=' . self::SECRET);
        [$status, $reached, $auth] = $this->pass($this->token(['id' => 7, 'sub_institute_id' => 259, 'is_admin' => 2, 'exp' => time() + 600]));

        $this->assertSame(200, $status);
        $this->assertTrue($reached);
        $this->assertSame([7, '259', 2, 'admin'], [$auth['user_id'], $auth['sub_institute_id'], $auth['is_admin'], $auth['role']]);
    }

    public function test_a_token_in_the_query_string_is_accepted_unless_header_only_mode_is_on(): void
    {
        putenv('JWT_SECRET=' . self::SECRET);
        $token = $this->token(['id' => 7, 'sub_institute_id' => 259, 'exp' => time() + 600]);

        putenv('JWT_HEADER_ONLY=true');
        [$status] = $this->pass(null, ['token' => $token]);
        putenv('JWT_HEADER_ONLY');
        $this->assertSame(401, $status, 'with JWT_HEADER_ONLY a query-string token is refused (it would land in access logs)');

        [$statusDefault] = $this->pass(null, ['token' => $token]);
        $this->assertSame(200, $statusDefault, 'documented default: the input fallback is on unless JWT_HEADER_ONLY=true');
    }
}
