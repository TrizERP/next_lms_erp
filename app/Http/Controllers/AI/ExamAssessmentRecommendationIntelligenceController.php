<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Recommendations\ExamAssessmentNextBestActionResolver;
use App\Domain\ExamAssessment\ExamAssessmentPredictiveInsightReader;
use App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentCrossModuleInsightEngine;
use App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine;
use App\Domain\KnowledgeGraph\KnowledgeGraphSettingsResolver;
use App\Services\Lms\ExamAssessmentAgentPipelineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The Exam & Assessment "Recommendation" panel's single aggregator — all
 * five intelligence capabilities as tagged sections in one payload, the
 * same composition shape as PalRecommendationIntelligenceController /
 * FeesRecommendationIntelligenceController.
 *
 * `cross_module`/`graph_reasoning` share the Knowledge Graph on/off gate
 * for this module — `predictive`/`recommendation`/`agentic` never do,
 * since none of the three depends on Neo4j. `agentState()` calls
 * ExamAssessmentAgentPipelineService::getAgentState() directly rather than
 * AgentRegistry::forRole() — that registry filters on ai_agents.domain,
 * which is 'k12' for this agent (not 'exam_assessment'), so forRole()
 * would silently return nothing (confirmed live).
 */
class ExamAssessmentRecommendationIntelligenceController extends AiController
{
    private const MODULE_KEY = 'exam_assessment';

    public function __construct(
        private readonly ExamAssessmentCrossModuleInsightEngine $crossModuleEngine,
        private readonly ExamAssessmentGraphReasoningEngine $reasoningEngine,
        private readonly ExamAssessmentPredictiveInsightReader $predictiveReader,
        private readonly ExamAssessmentNextBestActionResolver $nextBestActionResolver,
        private readonly ExamAssessmentAgentPipelineService $pipelineService,
        private readonly KnowledgeGraphSettingsResolver $knowledgeGraphSettings,
    ) {
    }

    public function index(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $tenant = $scope->selectedInstituteId;

            $validated = $request->validate([
                'student_id' => 'nullable|integer|min:1',
                'standard_id' => 'nullable|integer|min:1',
                'subject_id' => 'nullable|integer|min:1',
            ]);

            $studentId = $validated['student_id'] ?? null;
            $standardId = $validated['standard_id'] ?? null;
            $subjectId = $validated['subject_id'] ?? null;

            $kgEnabled = $this->knowledgeGraphSettings->isEnabledFor(self::MODULE_KEY, $tenant);
            $kgOffReason = 'Knowledge Graph is switched off for Exam & Assessment in this school.';

            return $this->success('Exam & Assessment recommendation intelligence loaded.', [
                'generated_at' => now()->toIso8601String(),
                'sub_institute_id' => $tenant,
                'student_id' => $studentId,
                'standard_id' => $standardId,
                'subject_id' => $subjectId,
                'capabilities' => [
                    'cross_module' => $kgEnabled
                        ? ['available' => true, 'reason' => null, 'cards' => $this->crossModuleEngine->insightsFor($tenant, null)]
                        : ['available' => false, 'reason' => $kgOffReason, 'cards' => []],
                    'graph_reasoning' => $kgEnabled
                        ? ['available' => true, 'reason' => null, 'cards' => $this->reasoningEngine->reasoningFor($tenant, $standardId, $subjectId)]
                        : ['available' => false, 'reason' => $kgOffReason, 'cards' => []],
                    'predictive' => [
                        'available' => true,
                        'reason' => null,
                        'cards' => $this->predictiveReader->cardsFor($tenant, $studentId),
                    ],
                    'recommendation' => $this->recommendationSection($studentId, $scope),
                    'agentic' => [
                        'available' => true,
                        'reason' => null,
                        'agent_state' => $this->agentState($tenant),
                        'pending_recommendations' => $this->pendingRecommendations($tenant),
                        'execution_note' => 'Approving records a human decision. Nothing executes automatically for Exam & Assessment yet.',
                    ],
                ],
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    private function recommendationSection(?int $studentId, $scope): array
    {
        if ($studentId !== null) {
            return $this->nextBestActionResolver->topPickFor($studentId, $scope);
        }

        return $this->nextBestActionResolver->topPickForTenant($scope);
    }

    private function agentState(int $tenant): array
    {
        return (array) $this->pipelineService->getAgentState($tenant);
    }

    /**
     * The actual rows waiting on a person, same pattern as
     * PalRecommendationIntelligenceController::pendingRecommendations() —
     * these drafts stay in 'draft'/'pending_approval' and are approvable
     * through the existing generic decision endpoints as-is.
     */
    private function pendingRecommendations(int $tenant): array
    {
        if (! Schema::hasTable('ai_recommendations')) {
            return [];
        }

        return DB::table('ai_recommendations')
            ->where('sub_institute_id', $tenant)
            ->where('domain', 'exam_assessment')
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
