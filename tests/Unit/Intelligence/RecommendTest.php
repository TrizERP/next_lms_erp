<?php

namespace Tests\Unit\Intelligence;

use App\Domain\AI\Recommendations\CurriculumPlanningNextBestActionResolver;
use App\Domain\AI\Recommendations\EngagementNextBestActionResolver;
use App\Domain\AI\Recommendations\ExamAssessmentNextBestActionResolver;
use App\Domain\AI\Recommendations\FeesNextBestActionResolver;
use App\Domain\AI\Recommendations\PalNextBestActionResolver;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Recommend\Adapters\CurriculumPlanningRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\EngagementRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\ExamAssessmentRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\FeesRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\PalRecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendAdapterRegistry;
use App\Domain\Intelligence\Recommend\RecommendInputRules;
use App\Domain\Intelligence\Recommend\RecommendRequest;
use App\Http\Controllers\Intelligence\RecommendController;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * POST /v1/recommend against the REAL next-best-action resolvers and a throwaway in-memory SQLite database
 * (never the shared one). What is proved here is what the gateway promises: it returns only what the module's own
 * resolver returns (governed, same tenant, same domain), reshaped, and it refuses what it must refuse.
 */
class RecommendTest extends TestCase
{
    use GatewayHarness;

    private const TENANT = 41;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();

        (require dirname(__DIR__, 3) . '/database/migrations/2026_08_20_000003_create_ai_intelligence_tables.php')->up();
    }

    // ---- helpers -----------------------------------------------------------

    private function registry(): RecommendAdapterRegistry
    {
        // The PAL resolver's graph collaborator is only used for the real-time fallback, which these tests never reach.
        $pal = (new ReflectionClass(PalNextBestActionResolver::class))->newInstanceWithoutConstructor();

        return new RecommendAdapterRegistry([
            new FeesRecommendAdapter(new FeesNextBestActionResolver()),
            new PalRecommendAdapter($pal),
            new ExamAssessmentRecommendAdapter(new ExamAssessmentNextBestActionResolver()),
            new CurriculumPlanningRecommendAdapter(new CurriculumPlanningNextBestActionResolver()),
            new EngagementRecommendAdapter(new EngagementNextBestActionResolver()),
        ]);
    }

    private function controller(?RecommendAdapterRegistry $registry = null): RecommendController
    {
        return new RecommendController($registry ?? $this->registry(), new RecommendInputRules());
    }

    private function scope(int $tenant = self::TENANT, string $role = 'staff', bool $student = false): McpRequestContext
    {
        return new McpRequestContext(7, $role, $tenant, [$tenant], null, null, null, null, false, $student);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $envelopeOverrides
     */
    private function request(array $input, string $module = 'fees', array $envelopeOverrides = [], ?McpRequestContext $scope = null, array $options = []): Request
    {
        $request = Request::create('/api/intelligence/v1/recommend', 'POST');
        $request->attributes->set('intelligence.envelope', new Envelope(
            (string) self::TENANT,
            'k12',
            $module,
            $envelopeOverrides['user_context'] ?? ['user_id' => '1', 'role' => 'staff', 'locale' => null, 'academic_year' => null, 'term_id' => null],
            $envelopeOverrides['task_type'] ?? 'next_best_action',
            'trace-recommend-01',
            $options + ['async' => false, 'include_sources' => true, 'language' => null],
            $input,
        ));
        $request->attributes->set('intelligence.tenant', self::TENANT);
        $request->attributes->set('mcp_context', $scope ?? $this->scope());

        return $request;
    }

    /** @return array<string, mixed> */
    private function call(Request $request, ?RecommendAdapterRegistry $registry = null): array
    {
        $response = $this->controller($registry)->recommend($request);
        $this->assertSame(200, $response->getStatusCode());

        return json_decode($response->getContent(), true);
    }

    private function errorsOf(Request $request, ?RecommendAdapterRegistry $registry = null): GatewayException
    {
        try {
            $this->controller($registry)->recommend($request);
        } catch (GatewayException $e) {
            return $e;
        }

        $this->fail('The request should have been refused.');
    }

    private function recommendation(array $overrides = []): int
    {
        return (int) DB::table('ai_recommendations')->insertGetId($overrides + [
            'recommendation_reference' => 'REC-' . uniqid('', true),
            'domain' => 'fees',
            'action_type' => 'create_intervention',
            'title' => 'Call the guardian about the overdue instalment',
            'subject_entity_key' => 'student',
            'subject_id' => 88231,
            'confidence' => 0.8,
            'risk_level' => 'high',
            'requires_approval' => true,
            'governance_passed' => true,
            'workflow_key' => 'fees_collection',
            'status' => 'pending_approval',
            'sub_institute_id' => self::TENANT,
            'created_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function openCase(array $overrides = []): int
    {
        return (int) DB::table('ai_cases')->insertGetId($overrides + [
            'case_reference' => 'CASE-' . uniqid('', true),
            'case_type' => 'fee_risk',
            'domain' => 'fees',
            'title' => 'Fee gap is widening',
            'subject_entity_key' => 'student',
            'subject_id' => 88231,
            'status' => 'open',
            'priority_score' => 5,
            'sub_institute_id' => self::TENANT,
        ]);
    }

    private function subject(int $id = 88231, string $entity = 'student'): array
    {
        return ['subject' => ['entity' => $entity, 'id' => (string) $id]];
    }

    // ---- what is returned --------------------------------------------------

    public function test_it_returns_the_governed_recommendation_the_module_screen_would_show_reshaped_to_the_contract(): void
    {
        $id = $this->recommendation();
        $evidence = DB::table('ai_evidence')->insertGetId([
            'kind' => 'fee_overdue', 'subject_entity_key' => 'student', 'subject_id' => 88231, 'summary' => 'Instalment 3 is 41 days overdue',
            'source_service' => 'fees', 'verified' => true, 'sub_institute_id' => self::TENANT,
        ]);
        DB::table('ai_recommendations')->where('id', $id)->update(['evidence_ids' => json_encode([$evidence])]);

        $body = $this->call($this->request($this->subject() + ['syear' => '2026', 'limit' => 5]));

        $this->assertTrue($body['success']);
        $this->assertSame('trace-recommend-01', $body['trace_id']);
        $data = $body['data'];
        $this->assertTrue($data['result']['available']);
        $this->assertCount(1, $data['result']['recommendations']);

        $item = $data['result']['recommendations'][0];
        $this->assertSame("recommendation:{$id}", $item['id']);
        $this->assertSame('Call the guardian about the overdue instalment', $item['action']);
        $this->assertSame(1, $item['priority']);
        $this->assertSame(0.8, $item['confidence']);
        $this->assertTrue($item['requires_approval']);
        $this->assertSame('high', $item['risk_level']);
        $this->assertSame(['entity' => 'student', 'id' => '88231'], $item['subject']);

        $this->assertSame(0.8, $data['confidence']);
        $this->assertTrue($data['requires_approval']);
        $this->assertNull($data['model_used'], 'no model serves a governed read');
        $this->assertSame([['type' => 'record', 'ref' => "ai_evidence:{$evidence}", 'label' => 'Instalment 3 is 41 days overdue']], $data['sources']);
        $this->assertArrayHasKey('latency_ms', $data['usage']);
    }

    public function test_an_internal_workflow_key_never_reaches_the_product(): void
    {
        $this->recommendation();

        $json = json_encode($this->call($this->request($this->subject())));

        $this->assertStringNotContainsString('fees_collection', $json);
        $this->assertStringNotContainsString('workflow', $json);
    }

    public function test_sources_can_be_left_out(): void
    {
        $id = $this->recommendation();
        $evidence = DB::table('ai_evidence')->insertGetId([
            'kind' => 'k', 'subject_entity_key' => 'student', 'subject_id' => 88231, 'summary' => 's', 'sub_institute_id' => self::TENANT,
        ]);
        DB::table('ai_recommendations')->where('id', $id)->update(['evidence_ids' => json_encode([$evidence])]);

        $body = $this->call($this->request($this->subject(), 'fees', [], null, ['include_sources' => false]));

        $this->assertSame([], $body['data']['sources']);
    }

    public function test_the_best_of_several_is_chosen_by_the_resolvers_own_ranking_not_the_gateways(): void
    {
        $this->recommendation(['title' => 'Low risk', 'risk_level' => 'low', 'confidence' => 0.99]);
        $critical = $this->recommendation(['title' => 'Critical risk', 'risk_level' => 'critical', 'confidence' => 0.4]);

        $item = $this->call($this->request($this->subject()))['data']['result']['recommendations'][0];

        $this->assertSame("recommendation:{$critical}", $item['id'], 'risk outranks confidence in the resolver');
    }

    public function test_an_ungoverned_recommendation_is_never_returned_and_an_open_case_is_the_fallback(): void
    {
        $this->recommendation(['governance_passed' => false, 'title' => 'Failed governance']);
        $case = $this->openCase();

        $item = $this->call($this->request($this->subject()))['data']['result']['recommendations'][0];

        $this->assertSame("case:{$case}", $item['id']);
        $this->assertSame('case', $item['kind']);
        $this->assertNull($item['confidence']);
        $this->assertFalse($item['requires_approval'], 'a case is not a recommendation and never claims an approval state');
    }

    public function test_nothing_to_recommend_is_an_honest_empty_answer_not_an_error(): void
    {
        $data = $this->call($this->request($this->subject()))['data'];

        $this->assertFalse($data['result']['available']);
        $this->assertSame([], $data['result']['recommendations']);
        $this->assertStringContainsString('nothing to recommend', $data['result']['reason']);
        $this->assertNull($data['confidence']);
        $this->assertFalse($data['requires_approval']);
    }

    public function test_without_a_subject_it_ranks_across_the_school(): void
    {
        $id = $this->recommendation(['subject_id' => 5]);

        $item = $this->call($this->request([]))['data']['result']['recommendations'][0];

        $this->assertSame("recommendation:{$id}", $item['id']);
        $this->assertSame('5', $item['subject']['id']);
    }

    public function test_another_schools_recommendations_are_never_returned(): void
    {
        $this->recommendation(['sub_institute_id' => 42, 'title' => 'Belongs to school 42']);
        $this->openCase(['sub_institute_id' => 42]);

        $this->assertFalse($this->call($this->request($this->subject()))['data']['result']['available']);
        $this->assertFalse($this->call($this->request([]))['data']['result']['available']);
    }

    public function test_each_module_only_sees_its_own_domain(): void
    {
        $this->recommendation(['domain' => 'exam_assessment', 'workflow_key' => null, 'title' => 'Revise fractions']);

        $this->assertTrue($this->call($this->request($this->subject(), 'exam_assessment'))['data']['result']['available']);
        $this->assertFalse($this->call($this->request($this->subject(), 'pal'))['data']['result']['available']);
        $this->assertFalse($this->call($this->request($this->subject(), 'engagement'))['data']['result']['available']);
    }

    public function test_pal_and_the_curriculum_module_take_their_own_subjects_and_filters(): void
    {
        $this->recommendation(['domain' => 'pal', 'workflow_key' => null, 'title' => 'Revisit ratios']);

        $pal = $this->call($this->request($this->subject() + ['filters' => ['standard_id' => 7, 'subject_id' => 3]], 'pal'));
        $this->assertTrue($pal['data']['result']['available']);

        $curriculum = $this->call($this->request($this->subject(12, 'curriculum'), 'curriculum_planning'));
        $this->assertFalse($curriculum['data']['result']['available']);
    }

    // ---- what is refused ---------------------------------------------------

    public function test_student_accounts_are_refused_whichever_layer_says_they_are_one(): void
    {
        $this->recommendation();

        foreach ([
            $this->request($this->subject(), 'fees', [], $this->scope(self::TENANT, 'student', true)),
            $this->request($this->subject(), 'fees', [], $this->scope(self::TENANT, 'student')),
            $this->request($this->subject(), 'fees', [], $this->scope(self::TENANT, 'staff', true)),
            $this->request($this->subject(), 'fees', ['user_context' => ['user_id' => '1', 'role' => 'student', 'locale' => null, 'academic_year' => null, 'term_id' => null]]),
        ] as $request) {
            $e = $this->errorsOf($request);
            $this->assertSame('forbidden', $e->errorCode);
            $this->assertSame(403, $e->status);
        }
    }

    public function test_an_unknown_module_is_refused_and_the_available_ones_are_listed(): void
    {
        $e = $this->errorsOf($this->request([], 'competency'));

        $this->assertSame('validation_failed', $e->errorCode);
        $this->assertStringContainsString('curriculum_planning, engagement, exam_assessment, fees, pal', $e->errors['module'][0]);
    }

    public function test_only_next_best_action_is_answered_and_async_is_refused(): void
    {
        $this->assertArrayHasKey('task_type', $this->errorsOf($this->request([], 'fees', ['task_type' => 'rank_all']))->errors);
        $this->assertArrayHasKey('options.async', $this->errorsOf($this->request([], 'fees', [], null, ['async' => true]))->errors);
    }

    public function test_the_controller_fails_closed_if_the_gateway_context_is_missing_or_for_another_school(): void
    {
        foreach ([Request::create('/x', 'POST'), $this->request([], 'fees', [], $this->scope(42))] as $request) {
            $e = $this->errorsOf($request);
            $this->assertSame('internal_error', $e->errorCode);
        }
    }

    public function test_an_engine_failure_is_logged_and_never_shown_to_the_caller(): void
    {
        $failing = new class implements RecommendAdapter {
            public function module(): string
            {
                return 'fees';
            }

            public function subjectEntities(): ?array
            {
                return null;
            }

            public function filterRules(): array
            {
                return [];
            }

            public function topPick(RecommendRequest $request, McpRequestContext $scope): array
            {
                throw new \RuntimeException('SQLSTATE[HY000]: secret table name leaked');
            }
        };

        $e = $this->errorsOf($this->request([]), new RecommendAdapterRegistry([$failing]));

        $this->assertSame(502, $e->status);
        $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
        $this->assertCount(1, $this->reported, 'the real cause must reach the log');
    }

    public function test_an_authorization_refusal_from_a_module_is_a_403_with_its_own_message(): void
    {
        $refusing = new class implements RecommendAdapter {
            public function module(): string
            {
                return 'fees';
            }

            public function subjectEntities(): ?array
            {
                return null;
            }

            public function filterRules(): array
            {
                return [];
            }

            public function topPick(RecommendRequest $request, McpRequestContext $scope): array
            {
                throw new \Illuminate\Auth\Access\AuthorizationException('Not for you.');
            }
        };

        $e = $this->errorsOf($this->request([]), new RecommendAdapterRegistry([$refusing]));

        $this->assertSame('forbidden', $e->errorCode);
    }

    // ---- input rules -------------------------------------------------------

    /** @param array<string, mixed> $input */
    private function inputErrors(array $input, string $module = 'fees'): array
    {
        return $this->errorsOf($this->request($input, $module))->errors;
    }

    public function test_unknown_input_fields_are_refused(): void
    {
        $this->assertArrayHasKey('input', $this->inputErrors(['subject_id' => 5]));
    }

    public function test_subject_must_be_a_well_formed_entity_and_a_positive_whole_number_id(): void
    {
        foreach (['12abc', '0', '-3', '1.5', "12\n", '', '1234567890123456789'] as $bad) {
            $this->assertArrayHasKey('input.subject.id', $this->inputErrors(['subject' => ['entity' => 'student', 'id' => $bad]]), "id {$bad}");
        }

        foreach (['Student', 'stu dent', "student\n", 's', 5, null] as $bad) {
            $this->assertArrayHasKey('input.subject.entity', $this->inputErrors(['subject' => ['entity' => $bad, 'id' => '5']]));
        }

        $this->assertArrayHasKey('input.subject', $this->inputErrors(['subject' => ['entity' => 'student', 'id' => '5', 'name' => 'x']]));
        $this->assertArrayHasKey('input.subject', $this->inputErrors(['subject' => ['student', '5']]));
        $this->assertArrayHasKey('input.subject', $this->inputErrors(['subject' => 'student:5']));
    }

    public function test_numeric_ids_are_accepted_as_numbers_or_strings(): void
    {
        $this->recommendation();

        foreach ([88231, '88231'] as $id) {
            $this->assertTrue($this->call($this->request(['subject' => ['entity' => 'student', 'id' => $id]]))['data']['result']['available']);
        }
    }

    public function test_a_module_only_accepts_the_subject_entities_its_resolver_understands(): void
    {
        $this->assertArrayHasKey('input.subject.entity', $this->inputErrors($this->subject(5, 'guardian'), 'pal'));
        $this->assertArrayHasKey('input.subject.entity', $this->inputErrors($this->subject(5, 'student'), 'curriculum_planning'));
        // Fees takes any entity key.
        $this->assertArrayNotHasKey('input.subject.entity', $this->errorsOrNone($this->request($this->subject(5, 'guardian'))));
    }

    /** @return array<string, mixed> */
    private function errorsOrNone(Request $request): array
    {
        try {
            $this->controller()->recommend($request);

            return [];
        } catch (GatewayException $e) {
            return $e->errors ?? [];
        }
    }

    public function test_limit_and_syear_are_bounded(): void
    {
        foreach ([0, 51, '5', 2.5, true] as $bad) {
            $this->assertArrayHasKey('input.limit', $this->inputErrors(['limit' => $bad]), json_encode($bad));
        }

        $this->assertArrayHasKey('input.syear', $this->inputErrors(['syear' => str_repeat('9', 21)]));
        $this->assertArrayHasKey('input.syear', $this->inputErrors(['syear' => 2026]));
        $this->assertSame([], $this->errorsOrNone($this->request(['limit' => 50, 'syear' => '2026'])));
    }

    public function test_filters_are_checked_against_the_module_and_need_a_subject(): void
    {
        $this->assertArrayHasKey('input.filters', $this->inputErrors(['filters' => ['standard_id' => 1]], 'fees'));
        $this->assertArrayHasKey('input.filters', $this->inputErrors(['filters' => ['standard_id' => 1]], 'pal'), 'filters narrow a subject answer');
        $this->assertArrayHasKey('input.filters', $this->inputErrors(['filters' => ['nope' => 1]] + $this->subject(), 'pal'));
        $this->assertArrayHasKey('input.filters', $this->inputErrors(['filters' => [1, 2]] + $this->subject(), 'pal'));

        $errors = $this->inputErrors(['filters' => ['standard_id' => 0, 'subject_id' => 'x']] + $this->subject(), 'pal');
        $this->assertArrayHasKey('input.filters.standard_id', $errors);
        $this->assertArrayHasKey('input.filters.subject_id', $errors);

        $this->assertSame([], $this->errorsOrNone($this->request(['filters' => ['standard_id' => 7, 'subject_id' => 3]] + $this->subject(), 'pal')));
    }

    public function test_every_problem_is_reported_together(): void
    {
        $errors = $this->inputErrors(['limit' => 0, 'syear' => 5, 'subject' => ['entity' => 'X', 'id' => 'y']]);

        foreach (['input.limit', 'input.syear', 'input.subject.entity', 'input.subject.id'] as $field) {
            $this->assertArrayHasKey($field, $errors);
        }
    }

    // ---- wiring ------------------------------------------------------------

    public function test_the_recommend_quota_key_matches_the_route_name_the_quota_middleware_reads(): void
    {
        // IntelligenceQuota keys the limit by the route name's endpoint; a mismatch would silently use the default.
        $config = require dirname(__DIR__, 3) . '/config/intelligence.php';
        $routes = file_get_contents(dirname(__DIR__, 3) . '/routes/intelligence_v1.php');

        $this->assertArrayHasKey('recommend', $config['quota']['per_minute']);
        $this->assertStringContainsString("->name('intelligence.recommend')", $routes);
        $this->assertStringContainsString("[RecommendController::class, 'recommend']", $routes);
    }

    // ---- the registry ------------------------------------------------------

    public function test_the_registry_lists_modules_sorted_and_finds_none_for_an_unknown_one(): void
    {
        $registry = $this->registry();

        $this->assertSame(['curriculum_planning', 'engagement', 'exam_assessment', 'fees', 'pal'], $registry->modules());
        $this->assertNull($registry->find('competency'));
        $this->assertNull($registry->find('Fees'), 'module keys are exact');
    }
}
