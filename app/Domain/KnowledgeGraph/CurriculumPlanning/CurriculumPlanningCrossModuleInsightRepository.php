<?php

namespace App\Domain\KnowledgeGraph\CurriculumPlanning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-module correlations for Curriculum Planning's behind-schedule
 * standards — the correlated cohort is standards, not students, since
 * `lms_lesson_plan_periods` carries no student_id (it tracks a teacher's
 * delivery of a chapter to a whole class, not an individual).
 *
 * The behind-schedule condition itself is the exact one
 * `CurriculumPlanningReportService::lessonPace()` already uses
 * (`scheduled_date < today AND status != 'completed'`), re-run here by
 * standard rather than reading `ai_signals.curriculum_pacing_gap` — that
 * signal is keyed to `curriculum` (standard+subject), one level coarser than
 * the per-standard correlation this class reports, so re-running the same
 * condition at standard grain stays simpler than re-deriving it from the
 * curriculum-level signal. `CurriculumPlanningAgent::run()` does persist
 * `curriculum_pacing_gap` now (see `CurriculumPlanningPredictiveInsightReader`
 * for that reader), independent of this class's own SQL pass.
 */
class CurriculumPlanningCrossModuleInsightRepository
{
    private const LESSON_PLANS_TABLE = 'lms_intelligence_lesson_plans';

    private const LESSON_PERIODS_TABLE = 'lms_lesson_plan_periods';

    private const ATTENDANCE_TABLE = 'attendance_student';

    /**
     * @return array<int, int>
     */
    public function behindScheduleStandardIds(int $tenant, int $maxSample = 500): array
    {
        if (! Schema::hasTable(self::LESSON_PLANS_TABLE) || ! Schema::hasTable(self::LESSON_PERIODS_TABLE)) {
            return [];
        }

        $today = now()->toDateString();

        return DB::table(self::LESSON_PERIODS_TABLE.' as pp')
            ->join(self::LESSON_PLANS_TABLE.' as lp', 'lp.id', '=', 'pp.lms_intelligence_lesson_plans_id')
            ->where('pp.sub_institute_id', $tenant)
            ->where('pp.scheduled_date', '<', $today)
            ->where('pp.status', '!=', 'completed')
            ->whereNotNull('lp.standard_id')
            ->distinct()
            ->limit($maxSample)
            ->pluck('lp.standard_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, int>  $standardIds
     */
    public function pacingExamScoreCorrelation(array $standardIds, int $tenant): array
    {
        if (! Schema::hasTable('ai_signals')) {
            return [
                'available' => false,
                'reason' => 'ai_signals table is not present on this installation.',
            ];
        }

        if ($standardIds === []) {
            return [
                'available' => true,
                'reason' => null,
                'standards_checked' => 0,
                'standards_with_low_score_signal' => 0,
            ];
        }

        $standardsWithSignal = DB::table('ai_signals')
            ->where('signal_key', 'exam_assessment_low_score')
            ->where('sub_institute_id', $tenant)
            ->whereIn('status', ['open', 'cased'])
            ->get(['components'])
            ->map(fn ($row) => json_decode((string) $row->components, true)['standard_id'] ?? null)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique();

        $matched = collect($standardIds)->intersect($standardsWithSignal);

        return [
            'available' => true,
            'reason' => null,
            'standards_checked' => count($standardIds),
            'standards_with_low_score_signal' => $matched->count(),
        ];
    }

    /**
     * @param  array<int, int>  $standardIds
     */
    public function pacingAttendanceCorrelation(array $standardIds, int $tenant, ?string $syear): array
    {
        if (! Schema::hasTable(self::ATTENDANCE_TABLE)) {
            return [
                'available' => false,
                'reason' => sprintf('The %s table is not present on this installation.', self::ATTENDANCE_TABLE),
            ];
        }

        if ($standardIds === []) {
            return [
                'available' => true,
                'reason' => null,
                'standards_checked' => 0,
                'standards_with_low_attendance' => 0,
            ];
        }

        $query = DB::table(self::ATTENDANCE_TABLE)
            ->whereIn('standard_id', $standardIds)
            ->where('sub_institute_id', $tenant);

        if ($syear !== null) {
            $query->where('syear', $syear);
        }

        $rows = $query
            ->selectRaw("standard_id, COUNT(*) AS total_days, SUM(CASE WHEN attendance_code = 'A' THEN 1 ELSE 0 END) AS absent_days")
            ->groupBy('standard_id')
            ->get();

        $lowAttendance = $rows->filter(
            fn ($row) => $row->total_days > 0 && ($row->absent_days / $row->total_days) >= 0.2
        )->count();

        return [
            'available' => true,
            'reason' => null,
            'standards_checked' => $rows->count(),
            'standards_with_low_attendance' => $lowAttendance,
        ];
    }
}
