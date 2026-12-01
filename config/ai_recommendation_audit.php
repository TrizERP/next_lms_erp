<?php

/*
|--------------------------------------------------------------------------
| Recommendation Intelligence audit registry — 2026-12-01
|--------------------------------------------------------------------------
|
| One array entry per module using the "Recommendation Intelligence" 5-
| capability pattern (cross_module, graph_reasoning, predictive,
| recommendation, agentic). Consumed by `php artisan neo4j:recommendation-
| audit` (App\Console\Commands\Neo4j\RecommendationAuditCommand).
|
| Adding a future module is a new array entry here — the command itself
| needs no code change, provided the new module's classes follow the same
| naming conventions this feature already established.
|
*/

return [

    'modules' => [

        'fees' => [
            'graph_reasoning_class' => \App\Domain\KnowledgeGraph\Fees\FeesGraphReasoningEngine::class,
            'cross_module_class' => \App\Domain\KnowledgeGraph\Fees\FeesCrossModuleInsightEngine::class,
            'resolver_class' => \App\Domain\AI\Recommendations\FeesNextBestActionResolver::class,
            'controller_class' => \App\Http\Controllers\AI\FeesRecommendationIntelligenceController::class,
            'expected_edges' => ['HAS_FEE_SCHEDULE', 'MADE_PAYMENT'],
            'graph_backed_detector_classes' => [],
            'agent_class' => null,
            'resolver_test' => 'tests/Feature/AI/Fees/FeesNextBestActionResolverTest.php',
            'controller_test' => 'tests/Feature/AI/Fees/FeesNextBestActionControllerTest.php',
        ],

        'exam_assessment' => [
            'graph_reasoning_class' => \App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine::class,
            'cross_module_class' => \App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentCrossModuleInsightEngine::class,
            'resolver_class' => \App\Domain\AI\Recommendations\ExamAssessmentNextBestActionResolver::class,
            'controller_class' => \App\Http\Controllers\AI\ExamAssessmentRecommendationIntelligenceController::class,
            'expected_edges' => ['HAS_QUESTION', 'ASSESSES'],
            'graph_backed_detector_classes' => [],
            'agent_class' => null,
            'resolver_test' => 'tests/Feature/AI/ExamAssessment/ExamAssessmentNextBestActionResolverTest.php',
            'controller_test' => 'tests/Feature/AI/ExamAssessment/ExamAssessmentRecommendationIntelligenceControllerTest.php',
        ],

        'curriculum_planning' => [
            'graph_reasoning_class' => \App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningGraphReasoningEngine::class,
            'cross_module_class' => \App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningCrossModuleInsightEngine::class,
            'resolver_class' => \App\Domain\AI\Recommendations\CurriculumPlanningNextBestActionResolver::class,
            'controller_class' => \App\Http\Controllers\AI\CurriculumPlanningRecommendationIntelligenceController::class,
            'expected_edges' => ['HAS_UNIT', 'HAS_CHAPTER'],
            'graph_backed_detector_classes' => [],
            'agent_class' => \App\Agents\CurriculumPlanning\CurriculumPlanningAgent::class,
            'resolver_test' => 'tests/Feature/AI/CurriculumPlanning/CurriculumPlanningNextBestActionResolverTest.php',
            'controller_test' => 'tests/Feature/AI/CurriculumPlanning/CurriculumPlanningRecommendationIntelligenceControllerTest.php',
        ],

        // graph_reasoning_class is deliberately null: EngagementGraphReasoningEngine
        // is a permanent, honest, hardcoded-unavailable stub (0 ENGAGED_WITH edges
        // platform-wide, single-tenant AttendanceRecord coverage) — a data problem,
        // not a code one. null here means "declared stub", not "missing".
        'engagement' => [
            'graph_reasoning_class' => null,
            'cross_module_class' => \App\Domain\KnowledgeGraph\Engagement\EngagementCrossModuleInsightEngine::class,
            'resolver_class' => \App\Domain\AI\Recommendations\EngagementNextBestActionResolver::class,
            'controller_class' => \App\Http\Controllers\AI\EngagementRecommendationIntelligenceController::class,
            'expected_edges' => ['HAS_ATTENDANCE'],
            'graph_backed_detector_classes' => [],
            'agent_class' => null,
            'resolver_test' => 'tests/Feature/AI/Engagement/EngagementNextBestActionResolverTest.php',
            'controller_test' => 'tests/Feature/AI/Engagement/EngagementRecommendationIntelligenceControllerTest.php',
        ],

        'pal' => [
            'graph_reasoning_class' => \App\Domain\KnowledgeGraph\Pal\PalGraphReasoningEngine::class,
            'cross_module_class' => \App\Domain\KnowledgeGraph\Pal\PalCrossModuleInsightEngine::class,
            'resolver_class' => \App\Domain\AI\Recommendations\PalNextBestActionResolver::class,
            'controller_class' => \App\Http\Controllers\AI\PalRecommendationIntelligenceController::class,
            // REQUIRES is deliberately excluded here even though PAL's graph
            // reasoning depends on it — it's a Pipeline-B edge
            // (CoherenceGraphProjection), repaired via `pal:coherence-sync`,
            // not `neo4j:reconcile --relationships --fix`. This check's
            // reconcile-repairability requirement doesn't apply to it; only
            // list edges here that pipeline A's reconcile actually owns.
            'expected_edges' => ['HAS_CONCEPT'],
            // CompoundingRootBlockerDetector calls CoherenceMapRepository::rootBlockers()
            // (real Neo4j) internally but stamps its own ai_evidence rows with its own
            // class name — registered in config/ai_graph_provenance.php's
            // graph_backed_detectors list for that reason.
            'graph_backed_detector_classes' => [
                \App\Domain\PAL\CoherenceRisk\CompoundingRootBlockerDetector::class,
            ],
            'agent_class' => \App\Domain\PAL\CoherenceRisk\CoherenceRiskAgent::class,
            'resolver_test' => 'tests/Feature/AI/Pal/PalNextBestActionResolverTest.php',
            'controller_test' => 'tests/Feature/AI/Pal/PalRecommendationIntelligenceControllerTest.php',
        ],

    ],

    // Allow-listed self-reported 'source' values a *CrossModuleInsightEngine
    // card may carry. Anything outside this list is a false Neo4j claim for
    // data that is, today, SQL-derived in every one of these engines.
    'allowed_cross_module_sources' => ['sql', 'sql_mobile_match'],

];
