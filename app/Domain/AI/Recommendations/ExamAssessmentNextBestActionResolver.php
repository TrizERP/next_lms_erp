<?php

namespace App\Domain\AI\Recommendations;

use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "What's the single most relevant next action for this student?" — a
 * ranking READ over already-governed output, same shape as
 * PalNextBestActionResolver/FeesNextBestActionResolver, domain-filtered to
 * 'exam_assessment'. Unlike PAL's resolver, there is no real-time,
 * ungoverned fallback engine for exam results — when nothing governed
 * exists yet for a student, this reports that honestly rather than
 * inventing one.
 *
 * Cross-Module Intelligence and Graph Reasoning (Capabilities 1-2) are
 * deliberately NOT ranked here, same reasoning as Fees'/PAL's resolver:
 * both produce cohort-level cards with no clean per-student row to point at.
 */
class ExamAssessmentNextBestActionResolver
{
    private const RISK_RANK = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];

    public function topPickFor(int $studentId, McpRequestContext $scope): array
    {
        $recommendation = $this->bestRecommendation($scope, $studentId);

        if ($recommendation !== null) {
            return ['available' => true, 'reason' => null, 'top_pick' => $recommendation];
        }

        $case = $this->openCaseFallback($scope, $studentId);

        if ($case !== null) {
            return ['available' => true, 'reason' => null, 'top_pick' => $case];
        }

        return [
            'available' => false,
            'reason' => sprintf(
                'No governed recommendation and no open case exist for student #%d — there is nothing to recommend.',
                $studentId
            ),
            'top_pick' => null,
        ];
    }

    /**
     * Same ranking as topPickFor(), without a student filter — the single
     * highest-priority governed Exam & Assessment recommendation (or open
     * case) anywhere in the tenant.
     */
    public function topPickForTenant(McpRequestContext $scope): array
    {
        $recommendation = $this->bestRecommendation($scope);

        if ($recommendation !== null) {
            return ['available' => true, 'reason' => null, 'top_pick' => $recommendation];
        }

        $case = $this->openCaseFallback($scope);

        if ($case !== null) {
            return ['available' => true, 'reason' => null, 'top_pick' => $case];
        }

        return [
            'available' => false,
            'reason' => 'No governed Exam & Assessment recommendation and no open case exist anywhere in this school — there is nothing to recommend.',
            'top_pick' => null,
        ];
    }

    private function bestRecommendation(McpRequestContext $scope, ?int $studentId = null): ?array
    {
        if (! Schema::hasTable('ai_recommendations')) {
            return null;
        }

        $rows = DB::table('ai_recommendations')
            ->where('domain', 'exam_assessment')
            ->when($studentId !== null, fn ($q) => $q->where('subject_entity_key', 'student')->where('subject_id', $studentId))
            ->where('sub_institute_id', $scope->selectedInstituteId)
            ->whereIn('status', ['pending_approval', 'draft'])
            ->where('governance_passed', true)
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $ranked = $rows->map(function ($row) {
            $evidenceIds = $row->evidence_ids ? json_decode((string) $row->evidence_ids, true) : [];

            return (object) [
                'row' => $row,
                'sort_key' => [
                    self::RISK_RANK[$row->risk_level] ?? 0,
                    (float) ($row->confidence ?? 0),
                    (string) $row->created_at,
                    is_array($evidenceIds) ? count($evidenceIds) : 0,
                ],
            ];
        })->sort(fn ($a, $b) => $b->sort_key <=> $a->sort_key)->values();

        $best = $ranked->first()->row;
        $evidenceIds = $best->evidence_ids ? json_decode((string) $best->evidence_ids, true) : [];
        $evidenceIds = is_array($evidenceIds) ? $evidenceIds : [];

        return [
            'source' => 'recommendation',
            'governed' => true,
            'id' => (int) $best->id,
            'title' => $best->title,
            'risk_level' => $best->risk_level,
            'confidence' => $best->confidence === null ? null : (float) $best->confidence,
            'evidence_ids' => $evidenceIds,
            'evidence_records' => $this->evidenceRecordsFor($evidenceIds, $scope->selectedInstituteId),
            'recommendation_id' => (int) $best->id,
            'workflow_key' => $best->workflow_key,
            'requires_approval' => (bool) $best->requires_approval,
            'status' => $best->status,
            'subject_entity_key' => $best->subject_entity_key,
            'subject_id' => $best->subject_id,
        ];
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function evidenceRecordsFor(array $ids, int $tenant): array
    {
        if ($ids === [] || ! Schema::hasTable('ai_evidence')) {
            return [];
        }

        return DB::table('ai_evidence')
            ->whereIn('id', $ids)
            ->where('sub_institute_id', $tenant)
            ->get(['id', 'summary', 'source_service', 'source_table', 'verified', 'is_generated'])
            ->map(fn ($row) => [
                'id' => $row->id,
                'summary' => $row->summary,
                'source' => $row->source_service ?? $row->source_table,
                'verified' => (bool) $row->verified,
                'is_generated' => (bool) $row->is_generated,
            ])
            ->all();
    }

    private function openCaseFallback(McpRequestContext $scope, ?int $studentId = null): ?array
    {
        if (! Schema::hasTable('ai_cases')) {
            return null;
        }

        $case = DB::table('ai_cases')
            ->where('domain', 'exam_assessment')
            ->when($studentId !== null, fn ($q) => $q->where('subject_entity_key', 'student')->where('subject_id', $studentId))
            ->where('sub_institute_id', $scope->selectedInstituteId)
            ->whereIn('status', ['open', 'cased', 'in_progress'])
            ->orderByDesc('priority_score')
            ->orderByDesc('opened_at')
            ->first();

        if ($case === null) {
            return null;
        }

        return [
            'source' => 'case',
            'governed' => true,
            'id' => (int) $case->id,
            'title' => $case->title,
            'risk_level' => null,
            'confidence' => null,
            'evidence_ids' => [],
            'recommendation_id' => null,
            'workflow_key' => null,
            'requires_approval' => null,
            'status' => $case->status,
            'subject_entity_key' => $case->subject_entity_key,
            'subject_id' => $case->subject_id,
        ];
    }
}
