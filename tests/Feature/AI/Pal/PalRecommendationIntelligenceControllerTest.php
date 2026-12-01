<?php

namespace Tests\Feature\AI\Pal;

use App\Http\Controllers\AI\PalRecommendationIntelligenceController;
use App\Services\Mcp\McpRequestContext;
use App\Services\Neo4jService;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PalRecommendationIntelligenceControllerTest extends TestCase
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
            'domain' => 'pal',
            'action_type' => 'flag_compounding_gap_review',
            'title' => 'Review the compounding gap',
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
        $request = Request::create('/api/ai/pal/recommendation-intelligence', 'GET', $query);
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

        $response = app(PalRecommendationIntelligenceController::class)->index($request);

        return json_decode($response->getContent(), true);
    }

    public function test_the_full_panel_loads_with_all_five_capability_sections(): void
    {
        $payload = $this->callController(['learner_id' => $this->studentId]);

        $this->assertTrue($payload['success']);

        foreach (['cross_module', 'graph_reasoning', 'predictive', 'recommendation', 'agentic'] as $capability) {
            $this->assertArrayHasKey($capability, $payload['data']['capabilities'], "missing capability section: {$capability}");
        }
    }

    public function test_recommendation_section_honestly_reports_nothing_when_none_exists(): void
    {
        $payload = $this->callController(['learner_id' => $this->studentId]);

        $this->assertFalse($payload['data']['capabilities']['recommendation']['available']);
    }

    public function test_recommendation_section_picks_up_a_seeded_recommendation(): void
    {
        $id = $this->seedRecommendation();

        $payload = $this->callController(['learner_id' => $this->studentId]);

        $this->assertTrue($payload['data']['capabilities']['recommendation']['available']);
        $this->assertSame($id, $payload['data']['capabilities']['recommendation']['top_pick']['id']);
    }

    public function test_cross_module_cards_never_self_report_a_graph_sounding_source(): void
    {
        $payload = $this->callController(['learner_id' => $this->studentId]);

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

    /**
     * graph_reasoning with no standard/subject given must honestly report
     * unavailable on both its cards — PalGraphReasoningEngine::reasoningFor()'s
     * own contract, confirmed here at the HTTP layer.
     */
    public function test_graph_reasoning_without_a_standard_and_subject_is_honestly_unavailable(): void
    {
        $payload = $this->callController(['learner_id' => $this->studentId]);

        $cards = $payload['data']['capabilities']['graph_reasoning']['cards'] ?? [];
        $this->assertNotEmpty($cards);

        foreach ($cards as $card) {
            $this->assertFalse($card['available']);
        }
    }

    /**
     * The regression test for this session's fix: before it, a Neo4j
     * outage propagated an uncaught exception out of
     * CoherenceMapRepository::readNodes()/readEdges() through
     * PalGraphReasoningEngine, and the controller's own top-level
     * try/catch turned the ENTIRE panel into a generic 500 — not just the
     * graph_reasoning section reporting unavailable, unlike every other
     * module. This proves the panel now degrades gracefully instead.
     */
    public function test_the_whole_panel_survives_a_neo4j_outage_degrading_only_the_graph_sections(): void
    {
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        $payload = $this->callController([
            'learner_id' => $this->studentId,
            'standard_id' => 1,
            'subject_id' => 1,
        ]);

        $this->assertTrue($payload['success'], 'A Neo4j outage must not 500 the whole panel.');

        foreach ($payload['data']['capabilities']['graph_reasoning']['cards'] as $card) {
            $this->assertFalse($card['available']);
            $this->assertStringContainsString('Neo4j connection refused', $card['reason']);
        }

        // The recommendation section's governed half is pure SQL and must
        // still resolve normally; its real-time half must degrade to
        // "nothing to recommend" rather than crashing the request.
        $this->assertFalse($payload['data']['capabilities']['recommendation']['available']);
    }
}
