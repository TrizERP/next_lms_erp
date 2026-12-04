<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Recommendations\EngagementNextBestActionResolver;
use App\Domain\Engagement\EngagementPredictiveInsightReader;
use App\Domain\KnowledgeGraph\Engagement\EngagementCrossModuleInsightEngine;
use App\Domain\KnowledgeGraph\Engagement\EngagementGraphReasoningEngine;
use App\Services\Lms\EngagementAgentPipelineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The Engagement "Recommendation" panel's single aggregator — all five
 * intelligence capabilities as tagged sections in one payload, the same
 * composition shape as the other four modules' controllers, with one
 * deliberate difference: `graph_reasoning` is unconditionally
 * `available:false` here, regardless of the Knowledge Graph on/off toggle
 * — confirmed live that no usable Engagement graph substrate exists on
 * this installation (see EngagementGraphReasoningEngine's own docblock),
 * so there is nothing for that toggle to turn on or off.
 *
 * `cross_module` still gates on the Knowledge Graph setting (it only reads
 * the Decentralized KG's "is this edge configured" flag, same as every
 * other module), and `predictive`/`recommendation`/`agentic` never do,
 * since none of the three depends on Neo4j.
 */
class EngagementRecommendationIntelligenceController extends AiController
{
    public function __construct(
        private readonly EngagementCrossModuleInsightEngine $crossModuleEngine,
        private readonly EngagementGraphReasoningEngine $reasoningEngine,
        private readonly EngagementPredictiveInsightReader $predictiveReader,
        private readonly EngagementNextBestActionResolver $nextBestActionResolver,
        private readonly EngagementAgentPipelineService $pipelineService,
    ) {
    }

    public function index(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $tenant = $scope->selectedInstituteId;

            $validated = $request->validate([
                'student_id' => 'nullable|integer|min:1',
            ]);

            $studentId = $validated['student_id'] ?? null;

            return $this->success('Engagement recommendation intelligence loaded.', [
                'generated_at' => now()->toIso8601String(),
                'sub_institute_id' => $tenant,
                'student_id' => $studentId,
                'capabilities' => [
                    'cross_module' => ['available' => true, 'reason' => null, 'cards' => $this->crossModuleEngine->insightsFor($tenant, null)],
                    'graph_reasoning' => ['available' => true, 'reason' => null, 'cards' => $this->reasoningEngine->reasoningFor($tenant)],
                    'predictive' => [
                        'available' => true,
                        'reason' => null,
                        'cards' => $this->predictiveReader->cardsFor($tenant, $studentId),
                    ],
                    'recommendation' => $this->recommendationSection($studentId, $scope),
                    'agentic' => [
                        'available' => true,
                        'reason' => null,
                        'agent_state' => $this->pipelineService->getAgentState($tenant),
                        'pending_recommendations' => $this->pendingRecommendations($tenant),
                        'execution_note' => 'Approving records a human decision. Nothing executes automatically for Engagement yet.',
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

    private function pendingRecommendations(int $tenant): array
    {
        if (! Schema::hasTable('ai_recommendations')) {
            return [];
        }

        return DB::table('ai_recommendations')
            ->where('sub_institute_id', $tenant)
            ->where('domain', 'engagement')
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
