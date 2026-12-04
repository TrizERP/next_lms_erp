<?php

namespace App\Domain\KnowledgeGraph\Engagement;

use App\Domain\KnowledgeGraph\GraphQueryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-module correlations for Engagement's low-attendance cohort.
 *
 * Engagement has no governed signal to read a cohort from (confirmed live:
 * `engagement_disengagement_risk` has no row in `ai_signal_definitions`,
 * and `k12_engagement`'s own registration points at it anyway — a dangling
 * reference) and its own telemetry table (`lms_student_engagement`) has a
 * single row platform-wide. The cohort used here is therefore computed
 * directly from real, substantial attendance data (confirmed live:
 * hundreds of thousands of rows per tenant), the same real signal
 * `EngagementReportService::studentsNeedingAttention()` itself leans on —
 * not a fabricated proxy.
 *
 * The attendance edge is checked through the Decentralized KG the same way
 * every other module checks it (GraphQueryService::availableRelations(),
 * entity 'student', relation 'has_attendance') — the aggregation itself is
 * one bulk SQL query.
 */
class EngagementCrossModuleInsightRepository
{
    private const ATTENDANCE_RELATION = 'has_attendance';

    private const ATTENDANCE_TABLE = 'attendance_student';

    private const HOMEWORK_TABLE = 'homework';

    /** Below this attendance rate, a student counts as low-attendance. */
    private const LOW_ATTENDANCE_FLOOR = 0.6;

    public function __construct(private readonly GraphQueryService $graphQueryService)
    {
    }

    public function attendanceEdgeAvailable(int $tenant): bool
    {
        foreach ($this->graphQueryService->availableRelations('student', $tenant) as $relation) {
            if ($relation['relation'] === self::ATTENDANCE_RELATION) {
                return $relation['traversable'];
            }
        }

        return false;
    }

    /**
     * @return array<int, int>
     */
    public function lowAttendanceStudentIds(int $tenant, ?string $syear, int $maxSample = 10000): array
    {
        if (! Schema::hasTable(self::ATTENDANCE_TABLE)) {
            return [];
        }

        $query = DB::table(self::ATTENDANCE_TABLE)
            ->where('sub_institute_id', $tenant);

        if ($syear !== null) {
            $query->where('syear', $syear);
        }

        $rows = $query
            ->selectRaw("student_id, COUNT(*) AS total_days, SUM(CASE WHEN attendance_code = 'P' THEN 1 ELSE 0 END) AS present_days")
            ->groupBy('student_id')
            ->havingRaw('COUNT(*) > 0')
            ->get();

        return $rows
            ->filter(fn ($row) => ($row->present_days / $row->total_days) < self::LOW_ATTENDANCE_FLOOR)
            ->pluck('student_id')
            ->take($maxSample)
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, int>  $lowAttendanceIds
     */
    public function lowAttendanceHomeworkCorrelation(array $lowAttendanceIds, int $tenant): array
    {
        if (! Schema::hasTable(self::HOMEWORK_TABLE)) {
            return [
                'available' => false,
                'reason' => sprintf('The %s table is not present on this installation.', self::HOMEWORK_TABLE),
            ];
        }

        if ($lowAttendanceIds === []) {
            return [
                'available' => true,
                'reason' => null,
                'low_attendance_sampled' => 0,
                'homework_checked' => 0,
                'low_attendance_with_low_completion' => 0,
            ];
        }

        $rows = DB::table(self::HOMEWORK_TABLE)
            ->whereIn('student_id', $lowAttendanceIds)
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
            'low_attendance_sampled' => count($lowAttendanceIds),
            'homework_checked' => $rows->count(),
            'low_attendance_with_low_completion' => $lowCompletion,
        ];
    }

    /**
     * @param  array<int, int>  $lowAttendanceIds
     */
    public function lowAttendanceExamScoreCorrelation(array $lowAttendanceIds, int $tenant): array
    {
        if (! Schema::hasTable('ai_signals')) {
            return [
                'available' => false,
                'reason' => 'ai_signals table is not present on this installation.',
            ];
        }

        if ($lowAttendanceIds === []) {
            return [
                'available' => true,
                'reason' => null,
                'low_attendance_sampled' => 0,
                'with_low_score_signal' => 0,
            ];
        }

        $withLowScoreSignal = DB::table('ai_signals')
            ->where('signal_key', 'exam_assessment_low_score')
            ->where('sub_institute_id', $tenant)
            ->whereIn('status', ['open', 'cased'])
            ->whereIn('subject_id', $lowAttendanceIds)
            ->distinct()
            ->count('subject_id');

        return [
            'available' => true,
            'reason' => null,
            'low_attendance_sampled' => count($lowAttendanceIds),
            'with_low_score_signal' => $withLowScoreSignal,
        ];
    }
}
