<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Templates\TemplateCatalog;
use App\Domain\GenerativeAI\GenerationService;
use App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine;
use App\Domain\Templates\TemplateRegistry;
use App\Http\Controllers\AI\AiPolicyController;
use App\Services\AI\AiPolicyResolver;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * Phase 1 tenant-isolation and template tests. In-memory SQLite and a fake graph client: no shared database, no Neo4j, no provider.
 */
final class Phase1TenantAndTemplateGuardsInMemoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class, \Illuminate\Translation\TranslationServiceProvider::class, \Illuminate\Validation\ValidationServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'This test must never touch the shared database.');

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
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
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
        Schema::create('ai_modules', function ($t) {
            $t->id();
            $t->integer('sub_institute_id')->nullable();
            $t->string('module_key')->nullable();
            $t->string('label')->nullable();
        });
        Schema::create('academic_section', function ($t) {
            $t->id();
            $t->integer('sub_institute_id')->nullable();
            $t->string('title')->nullable();
        });
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function controller(): AiPolicyController
    {
        return (new \ReflectionClass(AiPolicyController::class))->newInstanceWithoutConstructor();
    }

    private function call(object $o, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($o, $method))->invoke($o, ...$args);
    }

    private function seedSharedPolicy(): int
    {
        $policy = DB::table('ai_policies')->insertGetId(['sub_institute_id' => null, 'name' => 'Shared', 'policy_type' => 'academic', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_policy_assignments')->insert(['policy_id' => $policy, 'scope_type' => 'grade', 'scope_id' => 11, 'sub_institute_id' => 1]);
        DB::table('ai_policy_assignments')->insert(['policy_id' => $policy, 'scope_type' => 'grade', 'scope_id' => 22, 'sub_institute_id' => 2]);
        DB::table('ai_policy_assignments')->insert(['policy_id' => $policy, 'scope_type' => 'global', 'scope_id' => null, 'sub_institute_id' => null]);

        return $policy;
    }

    // ---- 1. A school sees only its own assignment rows of a shared policy --------------------------------------------

    public function test_a_school_sees_only_its_own_assignment_rows_of_a_shared_platform_policy(): void
    {
        $policy = $this->seedSharedPolicy();

        $detail = $this->call($this->controller(), 'policyDetail', $policy, 1);

        $owners = array_column($detail['assignments'], 'sub_institute_id');
        sort($owners);
        $this->assertSame([null, 1], $owners, 'school 1 must not see school 2\'s row');
        $this->assertNotContains(22, array_column($detail['assignments'], 'scope_id'));

        $other = $this->call($this->controller(), 'policyDetail', $policy, 2);
        $this->assertNotContains(11, array_column($other['assignments'], 'scope_id'));
        $this->assertContains(22, array_column($other['assignments'], 'scope_id'));
    }

    public function test_the_resolver_never_applies_another_schools_assignment(): void
    {
        $this->seedSharedPolicy();
        $resolver = (new \ReflectionClass(AiPolicyResolver::class))->newInstanceWithoutConstructor();

        $rows = $resolver->activePoliciesForInstitute(1);
        $scopes = array_map(fn ($r) => $r->scope_id ?? null, $rows);

        $this->assertNotContains(22, $scopes, 'another school\'s grade scope leaked into this school\'s policy set');
        $this->assertContains(11, $scopes);
    }

    // ---- 2. scope_id ownership -----------------------------------------------------------------------------------

    public function test_an_assignment_may_only_name_items_the_school_owns(): void
    {
        DB::table('ai_modules')->insert(['id' => 1, 'sub_institute_id' => null, 'module_key' => 'fees']);
        DB::table('ai_modules')->insert(['id' => 2, 'sub_institute_id' => 1, 'module_key' => 'mine']);
        DB::table('ai_modules')->insert(['id' => 3, 'sub_institute_id' => 2, 'module_key' => 'theirs']);
        DB::table('academic_section')->insert(['id' => 11, 'sub_institute_id' => 1]);
        DB::table('academic_section')->insert(['id' => 22, 'sub_institute_id' => 2]);

        $c = $this->controller();
        $ok = [
            ['scope_type' => 'global', 'scope_id' => null],
            ['scope_type' => 'module', 'scope_id' => 1],
            ['scope_type' => 'module', 'scope_id' => 2],
            ['scope_type' => 'grade', 'scope_id' => 11],
        ];
        $this->call($c, 'assertAssignmentsBelongToSchool', $ok, 1);
        $this->addToAssertionCount(1);

        $bad = [
            'another school\'s module' => [['scope_type' => 'module', 'scope_id' => 3]],
            'another school\'s grade' => [['scope_type' => 'grade', 'scope_id' => 22]],
            'a module that does not exist' => [['scope_type' => 'module', 'scope_id' => 999]],
            'a global assignment naming an item' => [['scope_type' => 'global', 'scope_id' => 5]],
        ];
        foreach ($bad as $why => $assignments) {
            try {
                $this->call($c, 'assertAssignmentsBelongToSchool', $assignments, 1);
                $this->fail("Accepted: {$why}");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_policy_endpoints_check_ownership_and_the_policy_row_before_acting(): void
    {
        $src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/app/Http/Controllers/AI/AiPolicyController.php'));
        $this->assertStringContainsString('$this->assertAssignmentsBelongToSchool(', $src);
        $this->assertSame(2, substr_count($src, '! $this->readableBy($row, $institute)'), 'update and destroy both hide another school\'s policy');
    }

    // ---- 3. Exam reasoning Cypher is tenant-filtered ----------------------------------------------------------------

    public function test_both_exam_cypher_queries_carry_the_tenant(): void
    {
        $captured = [];
        $fake = new class($captured) extends Neo4jService {
            public function __construct(private array &$log) {}
            public function run($query, $params = [])
            {
                $this->log[] = [$query, $params];

                return [];
            }
        };

        $engine = (new \ReflectionClass(ExamAssessmentGraphReasoningEngine::class))->newInstanceWithoutConstructor();
        $prop = new \ReflectionProperty($engine, 'neo4j');
        $prop->setValue($engine, $fake);

        try {
            $this->call($engine, 'discoverExamConcepts', 259, 77);
        } catch (\Throwable) {
            // The SQL fallback needs tables this test does not build; only the graph queries matter here.
        }
        try {
            $this->call($engine, 'discoverPrerequisiteBlockers', 259, [['id' => 5, 'name' => 'x']]);
        } catch (\Throwable) {
        }

        $this->assertCount(2, $captured, 'both graph queries must have been issued');
        foreach ($captured as [$query, $params]) {
            $this->assertSame(259, $params['tenant'], 'the tenant must be a bound parameter');
            $this->assertStringContainsString('$tenant', $query);
        }
        $this->assertMatchesRegularExpression('/Assessment \{assId: \$examId, sub_institute_id: \$tenant\}/', $captured[0][0]);
        $this->assertStringContainsString('p.sub_institute_id', $captured[1][0], 'the prerequisite side is filtered too');
    }

    // ---- 6. Template preview with nested values --------------------------------------------------------------------

    public function test_preview_renders_a_nested_array_value_instead_of_failing(): void
    {
        $catalog = (new \ReflectionClass(TemplateCatalog::class))->newInstanceWithoutConstructor();
        $variables = (new \ReflectionClass(\App\Domain\AI\Templates\TemplateVariableCatalog::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($catalog, 'variables'))->setValue($catalog, $variables);

        $out = $catalog->preview('System {{who}}', 'Data {{rows}} / {{n}} / {{missing}}', ['who' => 'A', 'rows' => ['a' => [1, 2], 'b' => ['c' => 'd']], 'n' => 5]);

        $this->assertStringContainsString('{"a":[1,2],"b":{"c":"d"}}', $out['user']);
        $this->assertStringContainsString('/ 5 /', $out['user']);
        $this->assertStringContainsString('{{missing}}', $out['user'], 'an absent placeholder stays visible');
    }

    // ---- 6. A pinned version still has to be published ---------------------------------------------------------------

    public function test_a_pinned_template_version_must_still_be_published(): void
    {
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
        DB::table('ai_templates')->insert(['template_key' => 'k', 'version' => 1, 'status' => 'archived', 'user_prompt' => 'old']);
        DB::table('ai_templates')->insert(['template_key' => 'k', 'version' => 2, 'status' => 'published', 'user_prompt' => 'live']);

        $registry = new TemplateRegistry();
        $this->assertNull($registry->find('k', null, 1), 'an archived version must not be served just because it was pinned');
        $this->assertSame('live', (new TemplateRegistry())->find('k', null, 2)?->userPrompt);
        $this->assertSame('live', (new TemplateRegistry())->find('k')?->userPrompt);
    }

    // ---- 6. The provider recorded is the one that answered ------------------------------------------------------------

    public function test_generation_rows_no_longer_claim_a_pinned_provider_that_was_never_called(): void
    {
        $src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/app/Domain/GenerativeAI/GenerationService.php'));
        $this->assertStringNotContainsString('$template->provider ??', $src);
        $this->assertStringNotContainsString('$template?->provider', $src);
        $this->assertTrue(class_exists(GenerationService::class));
    }
}
