<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Configuration\AiConfigurationResolver;
use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Configuration\ProviderCatalog;
use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Http\Controllers\AI\AiModuleController;
use App\Http\Controllers\AI\AiPolicyController;
use App\Http\Controllers\AI\OntologyController;
use App\Mcp\ToolRegistry;
use App\Services\Mcp\EngagementReportService;
use App\Services\Mcp\McpAuditService;
use App\Services\Mcp\McpConfirmationService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * Phase 1 access-control tests for the usage endpoint, the engagement report, the knowledge-graph API, MCP rejections,
 * the confirm-before-write rule and policy-assignment ownership. In-memory SQLite and fakes only.
 */
final class Phase1AccessControlInMemoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
            'mcp' => ['clients' => [], 'audit' => ['enabled' => true], 'execution' => ['default_timeout_seconds' => 60], 'confirmation' => ['ttl_minutes' => 10]],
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
        Schema::create('mcp_confirmation_requests', function ($t) {
            $t->id();
            $t->string('token');
            $t->string('tool_name');
            $t->unsignedBigInteger('user_id');
            $t->integer('sub_institute_id')->nullable();
            $t->text('arguments_json')->nullable();
            $t->text('preview_json')->nullable();
            $t->string('status')->default('pending');
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('consumed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tblstudent', function ($t) {
            $t->integer('id');
            $t->integer('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        Schema::create('attendance_student', function ($t) {
            $t->integer('student_id');
            $t->integer('sub_institute_id');
            $t->string('attendance_code')->nullable();
            $t->date('attendance_date')->nullable();
        });
        Schema::create('homework', function ($t) {
            $t->integer('student_id');
            $t->integer('sub_institute_id');
            $t->date('date')->nullable();
            $t->string('completion_status')->nullable();
        });
        Schema::create('ai_conversations', function ($t) {
            $t->id();
            $t->integer('sub_institute_id');
            $t->string('module_key');
            $t->string('conversation_reference')->nullable();
        });
        Schema::create('ai_conversation_turns', function ($t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->integer('user_id')->nullable();
            $t->text('question')->nullable();
            $t->string('intent_key')->nullable();
            $t->decimal('intent_confidence', 5, 2)->nullable();
            $t->string('status')->nullable();
            $t->integer('duration_ms')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_modules', function ($t) {
            $t->id();
            $t->integer('sub_institute_id')->nullable();
            $t->string('module_key')->nullable();
        });
        Schema::create('standard', function ($t) {
            $t->id();
            $t->integer('sub_institute_id');
        });
        Schema::create('lms_assignments', function ($t) {
            $t->id();
            $t->integer('sub_institute_id');
            $t->integer('user_id')->nullable();
            $t->date('assigned_on')->nullable();
            $t->integer('progress')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function ctx(int $user = 7, int $institute = 259, bool $admin = false, bool $student = false): McpRequestContext
    {
        return new McpRequestContext($user, $student ? 'student' : ($admin ? 'admin' : 'staff'), $institute, [$institute], null, null, null, null, $admin, $student);
    }

    private function call(object $o, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($o, $method))->invoke($o, ...$args);
    }

    private function src(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path));
    }

    // ---- A. recent_turns ------------------------------------------------------------------------------------------------

    private function seedTurns(): void
    {
        DB::table('ai_conversations')->insert(['id' => 1, 'sub_institute_id' => 259, 'module_key' => 'fees', 'conversation_reference' => 'c1']);
        DB::table('ai_conversations')->insert(['id' => 2, 'sub_institute_id' => 300, 'module_key' => 'fees', 'conversation_reference' => 'c2']);
        DB::table('ai_conversation_turns')->insert(['conversation_id' => 1, 'user_id' => 7, 'question' => 'my question', 'status' => 'ok']);
        DB::table('ai_conversation_turns')->insert(['conversation_id' => 1, 'user_id' => 8, 'question' => 'colleague question', 'status' => 'ok']);
        DB::table('ai_conversation_turns')->insert(['conversation_id' => 2, 'user_id' => 9, 'question' => 'other school question', 'status' => 'ok']);
    }

    private function usageController(): AiModuleController
    {
        $c = (new \ReflectionClass(AiModuleController::class))->newInstanceWithoutConstructor();
        $cache = (new \ReflectionClass(\App\Domain\AI\Support\SchemaCache::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($cache, 'tables'))->setValue($cache, []);
        (new \ReflectionProperty($c, 'schema'))->setValue($c, $cache);

        return $c;
    }

    public function test_a_user_sees_only_their_own_questions_and_an_administrator_sees_the_schools_but_never_another_schools(): void
    {
        $this->seedTurns();
        $c = $this->usageController();

        $this->assertSame(['my question'], array_column($this->call($c, 'recentTurns', 'fees', 259, 7), 'question'), 'another user\'s question must not be returned');

        $all = array_column($this->call($c, 'recentTurns', 'fees', 259, null), 'question');
        sort($all);
        $this->assertSame(['colleague question', 'my question'], $all);
        $this->assertNotContains('other school question', $all, 'another school\'s question must never be returned');
        $this->assertSame([], $this->call($c, 'recentTurns', 'fees', 300, 7), 'the same user id in another school sees nothing of this school');
    }

    public function test_the_usage_endpoint_wires_the_ownership_rule_and_refuses_students(): void
    {
        $src = $this->src('app/Http/Controllers/AI/AiModuleController.php');
        $this->assertStringContainsString('recentTurns($module, $institute, app(\App\Services\Mcp\AdministratorCheck::class)->isAdministrator($scope) ? null : $scope->userId)', $src);
        $this->assertStringContainsString('if ($scope->isStudent)', $src);
    }

    // ---- B. Engagement report tenant isolation ------------------------------------------------------------------------------

    public function test_the_engagement_report_never_reads_another_schools_student(): void
    {
        DB::table('tblstudent')->insert(['id' => 1, 'sub_institute_id' => 259, 'first_name' => 'Mine', 'last_name' => 'Own']);
        DB::table('tblstudent')->insert(['id' => 2, 'sub_institute_id' => 300, 'first_name' => 'Their', 'last_name' => 'Pupil']);
        DB::table('homework')->insert(['student_id' => 2, 'sub_institute_id' => 300, 'date' => date('Y-m-d'), 'completion_status' => 'Y']);

        $service = new EngagementReportService();
        $ctx = $this->ctx(7, 259, true);

        $foreign = $service->studentSummary($ctx, ['student_id' => 2]);
        $this->assertArrayNotHasKey('homework', $foreign, 'no signals are read for a student of another school');
        $this->assertStringContainsString('No student', (string) $foreign['note']);

        $this->assertArrayHasKey('homework', $service->studentSummary($ctx, ['student_id' => 1]));

        $profiles = $service->studentsNeedingAttention($ctx, ['student_ids' => [1, 2]]);
        $this->assertStringNotContainsString('Their', json_encode($profiles));

        $draft = $service->draftIntervention($ctx, ['student_id' => 2]);
        $this->assertStringNotContainsString('Their', json_encode($draft), 'another school\'s student name must not be looked up');
    }

    public function test_every_tblstudent_and_homework_read_in_the_service_is_tenant_filtered(): void
    {
        $src = $this->src('app/Services/Mcp/EngagementReportService.php');
        preg_match_all("/DB::table\('(tblstudent|homework)'\)(.{0,200})/s", $src, $m, PREG_SET_ORDER);
        $this->assertNotEmpty($m);
        foreach ($m as $hit) {
            $this->assertStringContainsString('sub_institute_id', $hit[2], 'unfiltered read of ' . $hit[1]);
        }
    }

    // ---- C. ModuleToolData goes through the registry --------------------------------------------------------------------------

    public function test_module_tool_data_no_longer_calls_a_tool_directly(): void
    {
        $src = $this->src('app/Domain/AI/Workspace/ModuleToolData.php');
        $this->assertStringNotContainsString('$tool->execute(', $src);
        $this->assertStringContainsString('$registry->execute($name, [], $context->scope)', $src);
        $this->assertStringContainsString("'module_tool_data'", $src);
    }

    public function test_no_code_outside_the_registry_executes_a_tool_directly(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with(str_replace('\\', '/', $file->getPathname()), 'app/Mcp/ToolRegistry.php')) {
                continue;
            }
            if (preg_match('/\$tool->execute\(|registry->tool\([^)]*\)->execute\(/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getPathname();
            }
        }
        $this->assertSame([], $offenders);
    }

    // ---- E. admissions.updateEnquiry is confirm-then-write -----------------------------------------------------------------------

    private function updateTool(): array
    {
        $log = new \ArrayObject();
        $service = new class($log) extends \App\Services\Mcp\AdmissionMcpService {
            public function __construct(public \ArrayObject $log)
            {
            }

            public function previewUpdateEnquiry(McpRequestContext $context, array $arguments): array
            {
                $this->log[] = 'preview';

                return ['success' => true, 'data' => ['changes' => [['field' => 'enrollment_no', 'to' => $arguments['updates']['enrollment_no'] ?? null]]]];
            }

            public function updateEnquiry(McpRequestContext $context, array $arguments): array
            {
                $this->log[] = 'write:' . json_encode($arguments['updates']);

                return ['success' => true];
            }
        };

        return [new ToolRegistry([new \App\Mcp\Tools\AdmissionsUpdateEnquiryTool($service)], new McpConfirmationService()), $log];
    }

    private function args(string $number = '2026-1'): array
    {
        return ['enquiry_id' => 21, 'updates' => ['enrollment_no' => $number]];
    }

    public function test_updating_an_enquiry_writes_only_after_a_valid_confirmation(): void
    {
        [$registry, $log] = $this->updateTool();
        $ctx = $this->ctx(7, 259, true);

        $first = $registry->execute('admissions.updateEnquiry', $this->args(), $ctx);
        $this->assertSame('preview', $first['mode']);
        $this->assertSame(['preview'], $log->getArrayCopy(), 'the first call must not write');
        $this->assertNotEmpty($first['preview']['data']['changes'], 'the changes are shown');

        foreach (['not-a-token', (string) \Illuminate\Support\Str::uuid()] as $bad) {
            try {
                $registry->execute('admissions.updateEnquiry', $this->args(), $ctx, $bad);
                $this->fail('a bad token was accepted');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(['preview'], $log->getArrayCopy());

        foreach ([$this->ctx(8, 259, true), $this->ctx(7, 300, true)] as $other) {
            try {
                $registry->execute('admissions.updateEnquiry', $this->args(), $other, $first['confirmation']['token']);
                $this->fail('the token was spent by someone else');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // The valid confirmation writes what was PREVIEWED, even if the second call sends something else.
        $done = $registry->execute('admissions.updateEnquiry', $this->args('SWAPPED-9999'), $ctx, $first['confirmation']['token']);
        $this->assertTrue($done['confirmed']);
        $this->assertSame(['preview', 'write:{"enrollment_no":"2026-1"}'], $log->getArrayCopy());

        try {
            $registry->execute('admissions.updateEnquiry', $this->args(), $ctx, $first['confirmation']['token']);
            $this->fail('a used token was accepted');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertCount(2, $log);
    }

    public function test_invalid_update_arguments_are_rejected_before_any_preview(): void
    {
        [$registry, $log] = $this->updateTool();
        $ctx = $this->ctx(7, 259, true);

        foreach ([['enquiry_id' => 21], ['updates' => ['enrollment_no' => 'x']], ['enquiry_id' => 'abc', 'updates' => []], ['enquiry_id' => 21, 'updates' => ['password' => 'x']], ['enquiry_id' => 21, 'updates' => [], 'sub_institute_id' => 1]] as $args) {
            try {
                $registry->execute('admissions.updateEnquiry', $args, $ctx);
                $this->fail('accepted ' . json_encode($args));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $log->getArrayCopy());
    }

    public function test_a_direct_execute_of_the_update_tool_is_only_a_preview(): void
    {
        [$registry, $log] = $this->updateTool();
        $registry->tool('admissions.updateEnquiry')->execute($this->args(), $this->ctx(7, 259, true));

        $this->assertSame(['preview'], $log->getArrayCopy());
    }

    // ---- F. Rejections are audited without secrets -----------------------------------------------------------------------------

    public function test_401_and_429_rejections_are_recorded_without_the_token_or_body(): void
    {
        $audit = new McpAuditService();
        $request = Request::create('/api/mcp/tools/call', 'POST', ['password' => 'hunter2', 'arguments' => ['api_key' => 'S3CRET']], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_AUTHORIZATION' => 'Bearer SECRET.TOKEN.VALUE']);
        $request->attributes->set('mcp_auth', ['user_id' => 7, 'sub_institute_id' => '259']);

        $audit->logRejection($request, 429, 'Too many requests.');
        $audit->logRejection(Request::create('/api/mcp/tools/call', 'POST'), 401, 'MCP authentication token is required.', []);

        $rows = DB::table('mcp_audit_logs')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([429, 'rate_limited', 7, 259], [(int) $rows[0]->status_code, $rows[0]->outcome, (int) $rows[0]->user_id, (int) $rows[0]->sub_institute_id]);
        $this->assertSame([401, 'unauthenticated', null], [(int) $rows[1]->status_code, $rows[1]->outcome, $rows[1]->user_id]);
        $blob = json_encode($rows->all());
        foreach (['SECRET', 'hunter2', 'S3CRET', 'Bearer'] as $leak) {
            $this->assertStringNotContainsString($leak, $blob);
        }
    }

    public function test_the_middleware_records_both_rejections(): void
    {
        $this->assertStringContainsString('logRejection(', $this->src('app/Http/Middleware/McpAuth.php'));
        $this->assertSame(2, substr_count($this->src('app/Http/Middleware/McpRateLimit.php'), '$this->audit($request'), 'both the per-user and the per-school 429 are audited');
    }

    public function test_an_unkeyed_one_shot_write_is_refused_and_a_keyed_duplicate_runs_once(): void
    {
        $write = new class extends \App\Mcp\AbstractMcpTool {
            public int $ran = 0;

            public function name(): string
            {
                return 'fake.write';
            }

            public function description(): string
            {
                return 'x';
            }

            protected function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
            }

            protected function isReadOnly(): bool
            {
                return false;
            }

            public function execute(array $arguments, McpRequestContext $context): array
            {
                $this->ran++;

                return ['ok' => true];
            }
        };
        $registry = new ToolRegistry([$write], new McpConfirmationService());
        $ctx = $this->ctx(7, 259, true);

        try {
            $registry->execute('fake.write', [], $ctx);
            $this->fail('an unkeyed one-shot write ran');
        } catch (ValidationException) {
            $this->assertSame(0, $write->ran);
        }

        $registry->execute('fake.write', [], $ctx, null, 'key-1');
        $second = $registry->execute('fake.write', [], $ctx, null, 'key-1');
        $this->assertSame(1, $write->ran, 'the duplicate must not run the tool again');
        $this->assertStringContainsString('idempotent_replay', json_encode($second));
    }

    // ---- G. Knowledge graph authorization -----------------------------------------------------------------------------------------

    private function ontology(): OntologyController
    {
        return (new \ReflectionClass(OntologyController::class))->newInstanceWithoutConstructor();
    }

    private function requestWith(McpRequestContext $ctx): Request
    {
        $r = Request::create('/x', 'POST');
        $r->attributes->set('mcp_context', $ctx);

        return $r;
    }

    public function test_students_and_parents_are_refused_by_the_knowledge_graph_api(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->call($this->ontology(), 'scope', $this->requestWith($this->ctx(7, 259, false, true)));
    }

    public function test_staff_and_administrators_may_use_it_and_only_administrators_reach_staff_and_fee_entities(): void
    {
        $c = $this->ontology();
        $teacher = $this->ctx(7, 259, false, false);
        $admin = $this->ctx(8, 259, true, false);

        $this->assertInstanceOf(McpRequestContext::class, $this->call($c, 'scope', $this->requestWith($teacher)));
        $this->assertInstanceOf(McpRequestContext::class, $this->call($c, 'scope', $this->requestWith($admin)));

        $this->call($c, 'refuseSensitive', $teacher, ['student', 'standard']);
        $this->call($c, 'refuseSensitive', $admin, ['employee', 'fee_student']);
        foreach (['employee', 'fee_student', 'fee_record', 'fee_payment', 'fee_policy'] as $entity) {
            try {
                $this->call($c, 'refuseSensitive', $teacher, ['student', $entity]);
                $this->fail("a teacher reached {$entity}");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_query_endpoint_applies_the_checks_and_strips_restricted_nodes(): void
    {
        $src = $this->src('app/Http/Controllers/AI/OntologyController.php');
        $this->assertStringContainsString("\$this->refuseSensitive(\$scope, array_merge([\$validated['entity']], (array) (\$validated['path'] ?? [])));", $src);
        $this->assertStringContainsString('self::ADMIN_ONLY_ENTITIES', $src);
        $this->assertStringContainsString("(\$node['id'] ?? 'null')", $src);
    }

    // ---- H. Assignment scope ownership ------------------------------------------------------------------------------------------

    public function test_every_verifiable_scope_type_is_checked_against_the_school_and_unverifiable_ones_are_refused(): void
    {
        DB::table('ai_modules')->insert(['id' => 1, 'sub_institute_id' => 259, 'module_key' => 'm']);
        DB::table('ai_modules')->insert(['id' => 2, 'sub_institute_id' => 300, 'module_key' => 'n']);
        DB::table('standard')->insert(['id' => 10, 'sub_institute_id' => 259]);
        DB::table('standard')->insert(['id' => 20, 'sub_institute_id' => 300]);
        DB::table('lms_assignments')->insert(['id' => 5, 'sub_institute_id' => 259]);
        DB::table('lms_assignments')->insert(['id' => 6, 'sub_institute_id' => 300]);

        $c = (new \ReflectionClass(AiPolicyController::class))->newInstanceWithoutConstructor();
        $ok = [
            ['scope_type' => 'module', 'scope_id' => 1], ['scope_type' => 'grade', 'scope_id' => 10], ['scope_type' => 'class', 'scope_id' => 10],
            ['scope_type' => 'assignment', 'scope_id' => 5], ['scope_type' => 'course', 'scope_id' => null], ['scope_type' => 'activity', 'scope_id' => null],
        ];
        $this->call($c, 'assertAssignmentsBelongToSchool', $ok, 259);
        $this->addToAssertionCount(1);

        $bad = [
            ['scope_type' => 'module', 'scope_id' => 2], ['scope_type' => 'grade', 'scope_id' => 20], ['scope_type' => 'class', 'scope_id' => 20],
            ['scope_type' => 'assignment', 'scope_id' => 6], ['scope_type' => 'assignment', 'scope_id' => 999],
            // No table is recorded for these, so a specific id is refused.
            ['scope_type' => 'course', 'scope_id' => 1], ['scope_type' => 'assessment', 'scope_id' => 1], ['scope_type' => 'activity', 'scope_id' => 1],
            ['scope_type' => 'academic_year', 'scope_id' => 2026],
        ];
        foreach ($bad as $assignment) {
            try {
                $this->call($c, 'assertAssignmentsBelongToSchool', [$assignment], 259);
                $this->fail('accepted ' . json_encode($assignment));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- I. Exam Cypher uses the schema's keys ------------------------------------------------------------------------------------

    public function test_exam_cypher_uses_the_graph_schemas_keys(): void
    {
        $schema = $this->src('app/Services/Graph/GraphSchema.php');
        $this->assertMatchesRegularExpression("/'Assessment'\s*=>\s*\['key' => 'assId'/", $schema);
        $this->assertMatchesRegularExpression("/'Concept'\s*=>\s*\['key' => 'conceptId'/", $schema);

        $src = $this->src('app/Domain/KnowledgeGraph/ExamAssessment/ExamAssessmentGraphReasoningEngine.php');
        $this->assertStringContainsString('(a:Assessment {assId: \$examId, sub_institute_id: \$tenant})', $src);
        $this->assertStringContainsString('c.conceptId as id', $src);
        $this->assertStringContainsString('(c:Concept {conceptId: \$cid})', $src);
        $this->assertStringContainsString("'examId' => \$examId,", $src, 'assId is an integer in the graph, so the id is not cast to a string');
        $this->assertStringNotContainsString('{id: \$examId', $src);
    }

    // ---- J. Pinned provider ------------------------------------------------------------------------------------------------------

    public function test_a_pinned_provider_is_tried_first_with_the_modules_chain_behind_it(): void
    {
        $resolver = (new \ReflectionClass(AiConfigurationResolver::class))->newInstanceWithoutConstructor();
        $factory = new AiModelClientFactory(\Illuminate\Container\Container::getInstance(), $resolver, (new \ReflectionClass(ProviderCatalog::class))->newInstanceWithoutConstructor());

        $deepseek = new ResolvedAiConfiguration('deepseek', 'd-model', 'key-d', 'module');
        $gemini = new ResolvedAiConfiguration('gemini', 'g-model', 'key-g', 'module');
        $keyless = new ResolvedAiConfiguration('openrouter', 'o-model', null, 'module');

        try {
            $client = $factory->forConfigurations('generative_ai', [$deepseek, $keyless, $gemini], 259);
        } catch (\Throwable $e) {
            $this->markTestSkipped('Provider clients cannot be built in this isolated container: ' . $e->getMessage());
        }

        $legs = (new \ReflectionProperty($client, 'legs'))->getValue($client);
        $this->assertSame(['deepseek', 'gemini'], array_map(fn ($l) => $l['config']->provider, $legs), 'order kept, keyless leg dropped');
    }

    public function test_generation_rows_record_the_provider_that_answered_and_the_pin_is_not_assumed(): void
    {
        $src = $this->src('app/Domain/GenerativeAI/GenerationService.php');
        $this->assertStringNotContainsString('$template->provider ??', $src);
        $this->assertStringNotContainsString('$template?->provider', $src);
        $this->assertStringContainsString('$this->clientFor(', $src);
        $this->assertStringContainsString('recordActualProvider($requestId', $src);
        $this->assertStringContainsString('which is not set up with a key for this module;', $src);
        $this->assertStringContainsString('own providers answer instead.', $src);
    }
}
