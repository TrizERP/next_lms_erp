<?php

namespace App\Domain\KnowledgeGraph\ExamAssessment;

use App\Domain\KnowledgeGraph\GraphQueryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-module correlations for Exam & Assessment's low-score cohort —
 * mirrors PalCrossModuleInsightRepository's own shape, reading the
 * governed exam_assessment_low_score signal instead of PAL's
 * learner_node_state.
 *
 * Attendance is checked through the Decentralized KG the same way PAL/Fees
 * check it (GraphQueryService::availableRelations(), entity 'student',
 * relation 'has_attendance') — the aggregation itself is one bulk SQL
 * query, not a per-student loop. Homework completion has no ontology
 * entity of its own, so it is gated on the table existing, same as every
 * other plain-SQL pair in this feature.
 */
class ExamAssessmentCrossModuleInsightRepository
{
    private const ATTENDANCE_RELATION = 'has_attendance';

    private const ATTENDANCE_TABLE = 'attendance_student';

    private const HOMEWORK_TABLE = 'homework';

    public function __construct(private readonly GraphQueryService $graphQueryService)
    {
    }

    /**
     * Students in this tenant with an open (or cased) exam_assessment_low_score signal.
     *
     * @return array<int, int>
     */
    public function lowScoreStudentIds(int $tenant, int $maxSample = 10000): array
    {
        if (! Schema::hasTable('ai_signals')) {
            return [];
        }

        return DB::table('ai_signals')
            ->where('signal_key', 'exam_assessment_low_score')
            ->where('sub_institute_id', $tenant)
            ->whereIn('status', ['open', 'cased'])
            ->distinct()
            ->limit($maxSample)
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, int>  $lowScoreIds
     */
    public function examGapAttendanceCorrelation(array $lowScoreIds, int $tenant): array
    {
        if (! $this->attendanceEdgeAvailable($tenant)) {
            return [
                'available' => false,
                'reason' => "No traversable 'has_attendance' edge is configured for student in this ontology.",
            ];
        }

        if (! Schema::hasTable(self::ATTENDANCE_TABLE)) {
            return [
                'available' => false,
                'reason' => sprintf('The %s table is not present on this installation.', self::ATTENDANCE_TABLE),
            ];
        }

        if ($lowScoreIds === []) {
            return [
                'available' => true,
                'reason' => null,
                'low_score_sampled' => 0,
                'attendance_checked' => 0,
                'low_score_with_low_attendance' => 0,
            ];
        }

        $rows = DB::table(self::ATTENDANCE_TABLE)
            ->whereIn('student_id', $lowScoreIds)
            ->where('sub_institute_id', $tenant)
            ->selectRaw("student_id, COUNT(*) AS total_days, SUM(CASE WHEN attendance_code = 'A' THEN 1 ELSE 0 END) AS absent_days")
            ->groupBy('student_id')
            ->get();

        $lowAttendance = $rows->filter(
            fn ($row) => $row->total_days > 0 && ($row->absent_days / $row->total_days) >= 0.2
        )->count();

        return [
            'available' => true,
            'reason' => null,
            'low_score_sampled' => count($lowScoreIds),
            'attendance_checked' => $rows->count(),
            'low_score_with_low_attendance' => $lowAttendance,
        ];
    }

    private function attendanceEdgeAvailable(int $tenant): bool
    {
        foreach ($this->graphQueryService->availableRelations('student', $tenant) as $relation) {
            if ($relation['relation'] === self::ATTENDANCE_RELATION) {
                return $relation['traversable'];
            }
        }

        return false;
    }

    /**
     * @param  array<int, int>  $lowScoreIds
     */
    public function examGapHomeworkCorrelation(array $lowScoreIds, int $tenant): array
    {
        if (! Schema::hasTable(self::HOMEWORK_TABLE)) {
            return [
                'available' => false,
                'reason' => sprintf('The %s table is not present on this installation.', self::HOMEWORK_TABLE),
            ];
        }

        if ($lowScoreIds === []) {
            return [
                'available' => true,
                'reason' => null,
                'low_score_sampled' => 0,
                'homework_checked' => 0,
                'low_score_with_low_completion' => 0,
            ];
        }

        $rows = DB::table(self::HOMEWORK_TABLE)
            ->whereIn('student_id', $lowScoreIds)
            ->where('sub_institute_id', $tenant)
            ->selectRaw("student_id, COUNT(*) AS total_assigned, SUM(CASE WHEN completion_status = 'N' THEN 1 ELSE 0 END) AS not_completed")
            ->groupBy('student_id')
            ->get();

        $lowCompletion = $rows->filter(
            fn ($row) => $row->total_assigned > 0 && ($row->not_completed / $row->total_assigned) >= 0.3
        )->count();

        return [
            'available' => true,
            'reason' => null,
            'low_score_sampled' => count($lowScoreIds),
            'homework_checked' => $rows->count(),
            'low_score_with_low_completion' => $lowCompletion,
        ];
    }
}
