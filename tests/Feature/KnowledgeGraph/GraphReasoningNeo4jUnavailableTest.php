<?php

namespace Tests\Feature\KnowledgeGraph;

use App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningGraphReasoningEngine;
use App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine;
use App\Domain\KnowledgeGraph\Pal\PalGraphReasoningEngine;
use App\Services\Neo4jService;
use Exception;
use Tests\TestCase;

/**
 * Proves the "strict Neo4j-only, no SQL fallback" honesty contract for the
 * Recommendation Intelligence panel's graph_reasoning cards: when Neo4j is
 * reachable at boot (so the AiServiceProvider binding resolves a real
 * object, not null) but a query fails at call time, every card must come
 * back available:false with a real reason — never a silently-empty-but-
 * available:true card, and never a value invented from SQL instead.
 *
 * Mocking Neo4jService::run() to throw, rather than removing the binding
 * entirely, specifically exercises each card method's own try/catch around
 * $this->neo4j->run() — the actual code path a mid-query Neo4j outage takes
 * in production, not just the "$neo4j === null" constructor-time branch.
 */
class GraphReasoningNeo4jUnavailableTest extends TestCase
{
    public function test_exam_assessment_coverage_card_reports_unavailable_not_empty_success(): void
    {
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        $cards = app(ExamAssessmentGraphReasoningEngine::class)->reasoningFor(1, 1, 1);

        $this->assertNotEmpty($cards);

        foreach ($cards as $card) {
            $this->assertFalse($card['available'], "card '{$card['id']}' must be unavailable when the graph query throws");
            $this->assertNotNull($card['reason']);
            $this->assertStringContainsString('Neo4j connection refused', $card['reason']);
        }
    }

    public function test_curriculum_planning_coverage_card_reports_unavailable_not_empty_success(): void
    {
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        $cards = app(CurriculumPlanningGraphReasoningEngine::class)->reasoningFor(1, 1);

        $this->assertNotEmpty($cards);
        $this->assertFalse($cards[0]['available']);
        $this->assertStringContainsString('Neo4j connection refused', $cards[0]['reason']);
    }

    /**
     * PalGraphReasoningEngine's two cards go through CoherenceMapRepository
     * (health()) and CoherenceRecommender (nextBestAction()), neither of
     * which caught a traversal exception before this session's fix —
     * confirmed live that this previously propagated uncaught all the way
     * to the controller's generic 500 handler. Both cards must now report
     * honest unavailability instead.
     */
    public function test_pal_cards_report_unavailable_not_empty_success(): void
    {
        $this->mock(Neo4jService::class, function ($mock) {
            $mock->shouldReceive('run')->andThrow(new Exception('Neo4j connection refused'));
        });

        $cards = app(PalGraphReasoningEngine::class)->reasoningFor(1, 1, 1, 1);

        $this->assertNotEmpty($cards);

        foreach ($cards as $card) {
            $this->assertFalse($card['available'], "card '{$card['id']}' must be unavailable when the graph query throws");
            $this->assertStringContainsString('Neo4j connection refused', $card['reason']);
        }
    }
}
