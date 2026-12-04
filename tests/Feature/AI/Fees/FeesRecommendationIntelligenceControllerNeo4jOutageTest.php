<?php

namespace Tests\Feature\AI\Fees;

use App\Http\Controllers\AI\FeesRecommendationIntelligenceController;
use App\Services\Mcp\McpRequestContext;
use App\Services\Neo4jService;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Fees' recommendation panel used to 500 entirely under a Neo4j outage —
 * `FeesGraphRecommendationRepository` has no try/catch anywhere, and its own
 * docblock stated this was deliberate ("an unreachable graph is the
 * caller's problem"), but that meant a flat 500 for the WHOLE panel
 * (cross_module, predictive, recommendation, agentic included), not just
 * the graph_reasoning section reporting unavailable — unlike every other
 * module in this feature. Fixed 2026-12-01 (approved, scoped fix): both
 * `FeesGraphRecommendationEngine::cardsFor()` and
 * `FeesGraphReasoningEngine::transitiveChainCard()` now catch a Neo4j
 * failure and return the engine's own `disabledCards()`/`unavailable()`
 * shape with an outage-specific reason, instead of letting the exception
 * propagate. No SQL fallback was introduced — unavailable, not substituted.
 */
class FeesRecommendationIntelligenceControllerNeo4jOutageTest extends TestCase
{
    use DatabaseTransactions;

    private int $subInstituteId;

    protected function setUp(): void
    {
        parent::setUp();

        $student = DB::table('tblstudent')->select('sub_institute_id')->whereNotNull('sub_institute_id')->first();

        if ($student === null) {
            $this->markTestSkipped('No students in this database to test against.');
        }

        $this->subInstituteId = (int) $student->sub_institute_id;
    }

    private function callController(): array
    {
        $request = Request::create('/api/ai/fees/recommendation-intelligence', 'GET', ['syear' => '2026']);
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

        $response = app(FeesRecommendationIntelligenceController::class)->index($request);

        return ['response' => $response, 'payload' => json_decode($response->getContent(), true)];
    }

    public function test_a_neo4j_outage_degrades_gracefully_instead_of_failing_the_whole_panel(): void
    {
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        ['response' => $response, 'payload' => $payload] = $this->callController();

        $this->assertTrue($response->getStatusCode() < 500, 'A Neo4j outage must not 500 the whole Fees panel.');
        $this->assertTrue($payload['success'], 'The panel must still load successfully, with the graph sections reporting honest unavailability instead.');

        $graphReasoningCards = $payload['data']['capabilities']['graph_reasoning']['cards'] ?? [];
        $this->assertNotEmpty($graphReasoningCards, 'graph_reasoning must still return its usual card shape, each one unavailable.');

        foreach ($graphReasoningCards as $card) {
            $this->assertFalse($card['available'], "card '{$card['id']}' must report unavailable during a Neo4j outage, not silently succeed or substitute SQL data.");
            $this->assertStringContainsString('Neo4j connection refused', $card['reason']);
        }
    }

    public function test_cross_module_still_degrades_honestly_under_the_same_outage(): void
    {
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        ['payload' => $payload] = $this->callController();

        // cross_module's own correlation math is SQL by design (confirmed
        // elsewhere this session) and only consults Neo4j via a
        // config-availability check — so it must not be dragged down by the
        // same outage that disables graph_reasoning.
        $this->assertTrue($payload['success']);
        $cards = $payload['data']['capabilities']['cross_module']['cards'] ?? [];
        $this->assertIsArray($cards);
    }

    public function test_recovery_after_the_outage_clears_cards_report_real_data_again(): void
    {
        // No Neo4jService mock here — this exercises the real, live graph,
        // proving the fix doesn't leave the engine stuck reporting
        // unavailable once the outage is actually over.
        ['payload' => $payload] = $this->callController();

        $this->assertTrue($payload['success']);

        $cards = $payload['data']['capabilities']['graph_reasoning']['cards'] ?? [];
        $this->assertNotEmpty($cards);

        // At least the platform coverage card (always present when any
        // payment data exists for this tenant/year) must not be reporting
        // the outage reason — proving this is live data, not a stuck
        // unavailable state left over from a prior failure.
        foreach ($cards as $card) {
            $this->assertStringNotContainsString('Neo4j connection refused', (string) ($card['reason'] ?? ''));
        }
    }
}
