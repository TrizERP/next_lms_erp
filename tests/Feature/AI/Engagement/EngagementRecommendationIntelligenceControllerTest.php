<?php

namespace Tests\Feature\AI\Engagement;

use App\Http\Controllers\AI\EngagementRecommendationIntelligenceController;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EngagementRecommendationIntelligenceControllerTest extends TestCase
{
    use DatabaseTransactions;

    private int $studentId;

    private int $subInstituteId;

    protected function setUp(): void
    {
        parent::setUp();

        $student = DB::table('tblstudent')->select('id', 'sub_institute_id')->whereNotNull('sub_institute_id')->first();

        if ($student === null) {
            $this->markTestSkipped('No students in this database to test against.');
        }

        $this->studentId = (int) $student->id;
        $this->subInstituteId = (int) $student->sub_institute_id;
    }

    private function seedRecommendation(): int
    {
        $now = now();

        return DB::table('ai_recommendations')->insertGetId([
            'recommendation_reference' => 'TEST-REC-'.uniqid('', true),
            'domain' => 'engagement',
            'action_type' => 'flag_disengagement_review',
            'title' => 'Review the disengagement flag',
            'subject_entity_key' => 'student',
            'subject_id' => $this->studentId,
            'confidence' => 0.8,
            'risk_level' => 'medium',
            'is_consequential' => 1,
            'requires_approval' => 1,
            'verb' => 'recommend',
            'evidence_ids' => json_encode([]),
            'governance_passed' => 1,
            'status' => 'pending_approval',
            'sub_institute_id' => $this->subInstituteId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function callController(array $query): array
    {
        $request = Request::create('/api/ai/engagement/recommendation-intelligence', 'GET', $query);
        $request->attributes->set('mcp_context', new McpRequestContext(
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
        ));

        $response = app(EngagementRecommendationIntelligenceController::class)->index($request);

        return json_decode($response->getContent(), true);
    }

    public function test_the_full_panel_loads_with_all_five_capability_sections(): void
    {
        $payload = $this->callController(['student_id' => $this->studentId]);

        $this->assertTrue($payload['success']);

        foreach (['cross_module', 'graph_reasoning', 'predictive', 'recommendation', 'agentic'] as $capability) {
            $this->assertArrayHasKey($capability, $payload['data']['capabilities'], "missing capability section: {$capability}");
        }
    }

    public function test_recommendation_section_honestly_reports_nothing_when_none_exists(): void
    {
        $payload = $this->callController(['student_id' => $this->studentId]);

        $this->assertFalse($payload['data']['capabilities']['recommendation']['available']);
    }

    public function test_recommendation_section_picks_up_a_seeded_recommendation(): void
    {
        $id = $this->seedRecommendation();

        $payload = $this->callController(['student_id' => $this->studentId]);

        $this->assertTrue($payload['data']['capabilities']['recommendation']['available']);
        $this->assertSame($id, $payload['data']['capabilities']['recommendation']['top_pick']['id']);
    }

    /**
     * Pins the documented, deliberate behaviour: the graph_reasoning
     * capability WRAPPER is always available:true (there's no Knowledge
     * Graph on/off toggle to gate it), but every CARD inside it honestly
     * reports available:false, because the underlying Engagement graph
     * substrate (0 ENGAGED_WITH edges platform-wide, single-tenant
     * AttendanceRecord coverage) is too thin to reason over. If this ever
     * flips to true, it means the data finally caught up — update
     * EngagementGraphReasoningEngine and this test together, don't let one
     * drift from the other.
     */
    public function test_graph_reasoning_cards_honestly_report_unavailable(): void
    {
        $payload = $this->callController(['student_id' => $this->studentId]);

        $this->assertTrue($payload['data']['capabilities']['graph_reasoning']['available']);

        $cards = $payload['data']['capabilities']['graph_reasoning']['cards'] ?? [];
        $this->assertNotEmpty($cards);

        foreach ($cards as $card) {
            $this->assertFalse($card['available'], "Engagement graph_reasoning card '{$card['id']}' reports available — if the underlying data genuinely improved, this test needs updating, not silencing.");
        }
    }

    /**
     * The same regression guard neo4j:recommendation-audit's own check (b)
     * runs by static scan — here proven against the live, running card
     * output rather than the source text. cross_module is SQL-derived in
     * this engine; nothing it returns may claim otherwise.
     */
    public function test_cross_module_cards_never_self_report_a_graph_sounding_source(): void
    {
        $payload = $this->callController(['student_id' => $this->studentId]);

        $cards = $payload['data']['capabilities']['cross_module']['cards'] ?? [];
        $this->assertIsArray($cards);

        foreach ($cards as $card) {
            if (! array_key_exists('source', $card)) {
                continue;
            }

            $this->assertContains(
                $card['source'],
                ['sql', 'sql_mobile_match'],
                "cross_module card '{$card['id']}' self-reports source '{$card['source']}', which is not SQL — this is a false Neo4j claim unless that engine genuinely now runs Cypher."
            );
        }
    }
}
