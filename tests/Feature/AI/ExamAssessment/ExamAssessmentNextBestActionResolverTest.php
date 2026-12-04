<?php

namespace Tests\Feature\AI\ExamAssessment;

use App\Domain\AI\Recommendations\ExamAssessmentNextBestActionResolver;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ExamAssessmentNextBestActionResolver is a ranking read over already-
 * governed ai_recommendations/ai_cases rows, domain-filtered to
 * 'exam_assessment'. Mirrors tests/Feature/AI/Fees/FeesNextBestActionResolverTest.php
 * — synthetic rows for a real student inside a transaction, rather than
 * depending on whatever recommendations a live installation already carries.
 */
class ExamAssessmentNextBestActionResolverTest extends TestCase
{
    use DatabaseTransactions;

    private int $studentId;

    private int $subInstituteId;

    private McpRequestContext $scope;

    private ExamAssessmentNextBestActionResolver $resolver;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $student = DB::table('tblstudent')->select('id', 'sub_institute_id')->whereNotNull('sub_institute_id')->first();

        if ($student === null) {
            $this->markTestSkipped('No students in this database to test against.');
        }

        $this->studentId = (int) $student->id;
        $this->subInstituteId = (int) $student->sub_institute_id;

        $this->scope = new McpRequestContext(
            userId: 1,
            role: 'admin',
            selectedInstituteId: $this->subInstituteId,
            allowedInstituteIds: [$this->subInstituteId],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false,
        );

        $this->resolver = app(ExamAssessmentNextBestActionResolver::class);
    }

    private function seedRecommendation(array $overrides = []): int
    {
        $this->sequence++;
        $now = now()->addSeconds($this->sequence);

        return DB::table('ai_recommendations')->insertGetId(array_merge([
            'recommendation_reference' => 'TEST-REC-'.uniqid('', true),
            'case_id' => null,
            'domain' => 'exam_assessment',
            'action_type' => 'flag_low_score_review',
            'title' => 'Test recommendation',
            'body' => 'Test body',
            'rationale' => 'Test rationale',
            'subject_entity_key' => 'student',
            'subject_id' => $this->studentId,
            'confidence' => 0.8,
            'risk_level' => 'medium',
            'is_consequential' => 1,
            'requires_approval' => 1,
            'verb' => 'recommend',
            'evidence_ids' => json_encode([]),
            'governance_passed' => 1,
            'workflow_key' => null,
            'status' => 'pending_approval',
            'sub_institute_id' => $this->subInstituteId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function seedCase(array $overrides = []): int
    {
        $now = now();

        return DB::table('ai_cases')->insertGetId(array_merge([
            'case_reference' => 'TEST-CASE-'.uniqid('', true),
            'case_type' => 'exam_assessment_review',
            'domain' => 'exam_assessment',
            'title' => 'Test case',
            'subject_entity_key' => 'student',
            'subject_id' => $this->studentId,
            'severity' => 'moderate',
            'priority_score' => 50,
            'status' => 'open',
            'opened_at' => $now,
            'sub_institute_id' => $this->subInstituteId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    public function test_nothing_found_is_reported_honestly(): void
    {
        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertFalse($result['available']);
        $this->assertNull($result['top_pick']);
        $this->assertStringContainsString((string) $this->studentId, $result['reason']);
    }

    public function test_a_single_qualifying_recommendation_is_picked(): void
    {
        $id = $this->seedRecommendation();

        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertTrue($result['available']);
        $this->assertSame('recommendation', $result['top_pick']['source']);
        $this->assertSame($id, $result['top_pick']['id']);
    }

    public function test_a_recommendation_that_failed_governance_is_never_picked(): void
    {
        $this->seedRecommendation(['governance_passed' => 0, 'risk_level' => 'critical', 'confidence' => 1.0]);
        $passedId = $this->seedRecommendation(['governance_passed' => 1, 'risk_level' => 'low', 'confidence' => 0.4]);

        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertSame($passedId, $result['top_pick']['id'], 'A governance-failed draft must never outrank a passed one, regardless of claimed risk.');
    }

    public function test_a_different_domains_recommendation_is_never_picked(): void
    {
        // Same student, same tenant, but domain='engagement' — must not leak
        // across modules, since each resolver is domain-filtered.
        $this->seedRecommendation(['domain' => 'engagement']);

        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertFalse($result['available'], 'A recommendation from a different domain must never be picked up.');
    }

    public function test_falls_back_to_an_open_case_when_no_recommendation_exists(): void
    {
        $caseId = $this->seedCase();

        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertTrue($result['available']);
        $this->assertSame('case', $result['top_pick']['source']);
        $this->assertSame($caseId, $result['top_pick']['id']);
    }

    public function test_a_recommendation_always_outranks_a_bare_case(): void
    {
        $this->seedCase();
        $recId = $this->seedRecommendation();

        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertSame('recommendation', $result['top_pick']['source']);
        $this->assertSame($recId, $result['top_pick']['id']);
    }

    /**
     * A tenant-wide query has no (student_id, action_type) narrowing, so a
     * synthetic tenant id is used here rather than the real one setUp()
     * picked — guaranteed to carry nothing but what each test seeds.
     */
    private function syntheticTenantScope(): McpRequestContext
    {
        return new McpRequestContext(
            userId: 1, role: 'admin', selectedInstituteId: 999888776, allowedInstituteIds: [999888776],
            userProfileId: null, clientId: null, academicYear: 2026, termId: null,
            isAdmin: true, isStudent: false
        );
    }

    public function test_tenant_wide_pick_finds_the_same_recommendation_without_naming_a_subject(): void
    {
        $scope = $this->syntheticTenantScope();
        $recId = $this->seedRecommendation(['sub_institute_id' => $scope->selectedInstituteId]);

        $result = $this->resolver->topPickForTenant($scope);

        $this->assertTrue($result['available']);
        $this->assertSame($recId, $result['top_pick']['id']);
        $this->assertSame('student', $result['top_pick']['subject_entity_key']);
    }

    public function test_tenant_wide_pick_is_honestly_unavailable_when_nothing_qualifies_anywhere(): void
    {
        $result = $this->resolver->topPickForTenant($this->syntheticTenantScope());

        $this->assertFalse($result['available']);
    }
}
