<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Recommendations\CurriculumPlanningNextBestActionResolver;
use App\Domain\CurriculumPlanning\CurriculumPlanningPredictiveInsightReader;
use App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningCrossModuleInsightEngine;
use App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningGraphReasoningEngine;
use App\Domain\KnowledgeGraph\KnowledgeGraphSettingsResolver;
use App\Services\Lms\CurriculumPlanningAgentPipelineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The Curriculum Planning "Recommendation" panel's single aggregator — all
 * five intelligence capabilities as tagged sections in one payload, the
 * same composition shape as PalRecommendationIntelligenceController /
 * ExamAssessmentRecommendationIntelligenceController.
 *
 * `cross_module`/`graph_reasoning` share the Knowledge Graph on/off gate
 * for this module. `agentState()` calls
 * CurriculumPlanningAgentPipelineService::getAgentState() directly rather
 * than AgentRegistry::forRole() — same reasoning as every other new
 * controller in this feature (that registry filters on ai_agents.domain,
 * which is 'k12', not the module key).
 */
class CurriculumPlanningRecommendationIntelligenceController extends AiController
{
    private const MODULE_KEY = 'curriculum_planning';

    public function __construct(
        private readonly CurriculumPlanningCrossModuleInsightEngine $crossModuleEngine,
        private readonly CurriculumPlanningGraphReasoningEngine $reasoningEngine,
        private readonly CurriculumPlanningPredictiveInsightReader $predictiveReader,
        private readonly CurriculumPlanningNextBestActionResolver $nextBestActionResolver,
        private readonly CurriculumPlanningAgentPipelineService $pipelineService,
        private readonly KnowledgeGraphSettingsResolver $knowledgeGraphSettings,
    ) {
    }

    public function index(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $tenant = $scope->selectedInstituteId;

            $validated = $request->validate([
                'curriculum_id' => 'nullable|integer|min:1',
                'standard_id' => 'nullable|integer|min:1',
            ]);

            $curriculumId = $validated['curriculum_id'] ?? null;
            $standardId = $validated['standard_id'] ?? null;

            $kgEnabled = $this->knowledgeGraphSettings->isEnabledFor(self::MODULE_KEY, $tenant);
            $kgOffReason = 'Knowledge Graph is switched off for Curriculum Planning in this school.';

            return $this->success('Curriculum Planning recommendation intelligence loaded.', [
                'generated_at' => now()->toIso8601String(),
                'sub_institute_id' => $tenant,
                'curriculum_id' => $curriculumId,
                'standard_id' => $standardId,
                'capabilities' => [
                    'cross_module' => $kgEnabled
                        ? ['available' => true, 'reason' => null, 'cards' => $this->crossModuleEngine->insightsFor($tenant, null)]
                        : ['available' => false, 'reason' => $kgOffReason, 'cards' => []],
                    'graph_reasoning' => $kgEnabled
                        ? ['available' => true, 'reason' => null, 'cards' => $this->reasoningEngine->reasoningFor($tenant, $standardId)]
                        : ['available' => false, 'reason' => $kgOffReason, 'cards' => []],
                    'predictive' => [
                        'available' => true,
                        'reason' => null,
                        'cards' => $this->predictiveReader->cardsFor($tenant, $curriculumId),
                    ],
                    'recommendation' => $this->recommendationSection($curriculumId, $scope),
                    'agentic' => [
                        'available' => true,
                        'reason' => null,
                        'agent_state' => $this->pipelineService->getAgentState($tenant),
                        'pending_recommendations' => $this->pendingRecommendations($tenant),
                        'execution_note' => 'Approving records a human decision. Nothing executes automatically for Curriculum Planning yet.',
                    ],
                ],
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    private function recommendationSection(?int $curriculumId, $scope): array
    {
        if ($curriculumId !== null) {
            return $this->nextBestActionResolver->topPickFor($curriculumId, $scope);
        }

        return $this->nextBestActionResolver->topPickForTenant($scope);
    }

    private function pendingRecommendations(int $tenant): array
    {
        if (! Schema::hasTable('ai_recommendations')) {
            return [];
        }

        return DB::table('ai_recommendations')
            ->where('sub_institute_id', $tenant)
            ->where('domain', 'curriculum_planning')
            ->where('governance_passed', true)
            ->whereIn('status', ['draft', 'pending_approval'])
            ->orderByDesc('confidence')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'title', 'body', 'rationale', 'risk_level', 'confidence', 'status', 'subject_entity_key', 'subject_id', 'evidence_ids', 'created_at'])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'title' => $row->title,
                'body' => $row->body,
                'rationale' => $row->rationale,
                'risk_level' => $row->risk_level,
                'confidence' => $row->confidence === null ? null : (float) $row->confidence,
                'status' => $row->status,
                'subject_entity_key' => $row->subject_entity_key,
                'subject_id' => $row->subject_id,
                'evidence_count' => $row->evidence_ids ? count(json_decode((string) $row->evidence_ids, true) ?: []) : 0,
                'created_at' => $row->created_at,
            ])
            ->all();
    }
}
