<?php

namespace Tests\Feature\AI\Pal;

use App\Domain\AI\Recommendations\PalNextBestActionResolver;
use App\Services\Mcp\McpRequestContext;
use App\Services\Neo4jService;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PalNextBestActionResolver is a ranking read over already-governed
 * ai_recommendations/ai_cases rows, domain-filtered to 'pal', PLUS (unlike
 * every other module's resolver) a real-time, ungoverned fallback via
 * CoherenceRecommender::nextBestAction() — itself backed by real Neo4j
 * (CoherenceMapRepository). These tests cover both halves: the governed
 * ranking (mirroring tests/Feature/AI/Fees/FeesNextBestActionResolverTest.php)
 * and, explicitly, the real-time fallback's Neo4j-unavailable and
 * missing-graph-data honesty — the two scenarios this resolver is uniquely
 * exposed to that the other modules' pure-SQL resolvers are not.
 */
class PalNextBestActionResolverTest extends TestCase
{
    use DatabaseTransactions;

    private int $studentId;

    private int $subInstituteId;

    private McpRequestContext $scope;

    private PalNextBestActionResolver $resolver;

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

        $this->resolver = app(PalNextBestActionResolver::class);
    }

    private function seedRecommendation(array $overrides = []): int
    {
        $this->sequence++;
        $now = now()->addSeconds($this->sequence);

        return DB::table('ai_recommendations')->insertGetId(array_merge([
            'recommendation_reference' => 'TEST-REC-'.uniqid('', true),
            'case_id' => null,
            'domain' => 'pal',
            'action_type' => 'flag_compounding_gap_review',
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
            'case_type' => 'pal_compounding_gaps',
            'domain' => 'pal',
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

    // ---------------------------------------------------------------
    // Governed ranking — mirrors the Fees/ExamAssessment/CurriculumPlanning
    // resolver test pattern.
    // ---------------------------------------------------------------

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
        $this->assertTrue($result['top_pick']['governed']);
        $this->assertSame($id, $result['top_pick']['id']);
    }

    public function test_a_recommendation_that_failed_governance_is_never_picked(): void
    {
        $this->seedRecommendation(['governance_passed' => 0, 'risk_level' => 'critical', 'confidence' => 1.0]);
        $passedId = $this->seedRecommendation(['governance_passed' => 1, 'risk_level' => 'low', 'confidence' => 0.4]);

        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertSame($passedId, $result['top_pick']['id'], 'A governance-failed draft must never outrank a passed one, regardless of claimed risk.');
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

    public function test_an_approved_recommendation_is_not_reconsidered(): void
    {
        $this->seedRecommendation(['status' => 'approved']);

        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertFalse($result['available'], 'Only pending_approval/draft recommendations are live candidates.');
    }

    private function syntheticTenantScope(): McpRequestContext
    {
        return new McpRequestContext(
            userId: 1, role: 'admin', selectedInstituteId: 999888773, allowedInstituteIds: [999888773],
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
    }

    public function test_tenant_wide_pick_never_invents_a_realtime_suggestion(): void
    {
        // topPickForTenant()'s own docblock: no real-time fallback at the
        // tenant level, because that engine only answers for one named
        // learner. Confirms this stays true rather than silently changing.
        $result = $this->resolver->topPickForTenant($this->syntheticTenantScope());

        $this->assertFalse($result['available']);
    }

    // ---------------------------------------------------------------
    // The real-time, ungoverned fallback — the Neo4j-touching half of this
    // resolver that every other module's resolver doesn't have.
    // ---------------------------------------------------------------

    public function test_realtime_fallback_is_not_attempted_without_a_standard_and_subject(): void
    {
        // topPickFor()'s own contract: the fallback only runs when both
        // standardId and subjectId are given. Without them, "nothing
        // governed" must stay honest, not silently try a scope-less guess.
        $result = $this->resolver->topPickFor($this->studentId, $this->scope);

        $this->assertFalse($result['available']);
    }

    public function test_missing_graph_data_is_reported_honestly_not_fabricated(): void
    {
        // A standard/subject pair guaranteed to have no projected coherence
        // map — CoherenceRecommender::nextBestAction() must report 'no_map',
        // which realtimeFallback() turns into null, which topPickFor() must
        // report as honestly unavailable, not as an invented suggestion.
        $result = $this->resolver->topPickFor($this->studentId, $this->scope, 999999997, 999999998);

        $this->assertFalse($result['available']);
        $this->assertNull($result['top_pick']);
    }

    public function test_neo4j_unavailable_does_not_crash_the_realtime_fallback(): void
    {
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        $resolver = app(PalNextBestActionResolver::class);

        // Must degrade to the honest "nothing to recommend" response, never
        // let the underlying graph exception propagate out of the resolver.
        $result = $resolver->topPickFor($this->studentId, $this->scope, 1, 1);

        $this->assertFalse($result['available']);
        $this->assertNull($result['top_pick']);
    }

    public function test_a_governed_recommendation_still_wins_even_when_neo4j_is_unavailable(): void
    {
        // The governed path never touches Neo4j at all (pure SQL ranking
        // read) — it must succeed regardless of the graph's health, and
        // never fall through to attempting the (broken) real-time path.
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        $resolver = app(PalNextBestActionResolver::class);
        $id = $this->seedRecommendation();

        $result = $resolver->topPickFor($this->studentId, $this->scope, 1, 1);

        $this->assertTrue($result['available']);
        $this->assertSame('recommendation', $result['top_pick']['source']);
        $this->assertSame($id, $result['top_pick']['id']);
    }
}
