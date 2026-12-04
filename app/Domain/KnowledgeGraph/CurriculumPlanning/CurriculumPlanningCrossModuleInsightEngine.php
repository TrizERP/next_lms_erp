<?php

namespace App\Domain\KnowledgeGraph\CurriculumPlanning;

/**
 * Turns Curriculum Planning's behind-schedule standards into the
 * Recommendation panel's "Cross-Module Intelligence" section — mirrors
 * ExamAssessmentCrossModuleInsightEngine's shape:
 *   - curriculum_planning.cross_module.exam_score: behind-schedule
 *     standards correlated against Exam & Assessment's governed
 *     low-score signal (plain SQL on both sides)
 *   - curriculum_planning.cross_module.attendance: behind-schedule
 *     standards correlated against real attendance records
 *
 * `priority`/`priority_reason` are additive to `severity`, computed from
 * the same real counts each card already carries — never an invented score.
 */
class CurriculumPlanningCrossModuleInsightEngine
{
    /** Below this many behind-schedule standards, a correlation is too noisy to assert. */
    private const MIN_STANDARD_SAMPLE = 2;

    public function __construct(private readonly CurriculumPlanningCrossModuleInsightRepository $repository)
    {
    }

    public function insightsFor(int $tenant, ?string $syear): array
    {
        $standardIds = $this->repository->behindScheduleStandardIds($tenant);

        return [
            $this->examScoreCard($standardIds, $tenant),
            $this->attendanceCard($standardIds, $tenant, $syear),
        ];
    }

    private function examScoreCard(array $standardIds, int $tenant): array
    {
        $data = $this->repository->pacingExamScoreCorrelation($standardIds, $tenant);

        if (! $data['available']) {
            return $this->unavailable('curriculum_planning.cross_module.exam_score', 'Behind-schedule standards + low exam score correlation', $data['reason']);
        }

        if ($data['standards_checked'] < self::MIN_STANDARD_SAMPLE) {
            return $this->unavailable(
                'curriculum_planning.cross_module.exam_score',
                'Behind-schedule standards + low exam score correlation',
                sprintf(
                    'Only %d standard(s) have a behind-schedule lesson period for this school — below the %d-standard floor needed to correlate with exam scores.',
                    $data['standards_checked'],
                    self::MIN_STANDARD_SAMPLE
                )
            );
        }

        $ratio = $data['standards_with_low_score_signal'] / $data['standards_checked'];

        return [
            'id' => 'curriculum_planning.cross_module.exam_score',
            'title' => 'Behind-schedule standards + low exam score correlation',
            'category' => 'cross_module',
            'severity' => $ratio >= 0.3 ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            ...$this->priority($ratio, self::MIN_STANDARD_SAMPLE, $data['standards_checked']),
            'evidence' => [
                'source' => 'sql',
                'why' => sprintf(
                    'Of %d standard(s) with at least one behind-schedule curriculum delivery period, %d (%.0f%%) also have an open exam_assessment_low_score signal — correlation only, not a causal claim.',
                    $data['standards_checked'],
                    $data['standards_with_low_score_signal'],
                    $ratio * 100
                ),
                'expected_impact' => 'A standard falling behind on syllabus pacing while also showing exam-score risk is a reasonable shortlist for a joint academic-coordinator review.',
                'standards_checked' => $data['standards_checked'],
                'standards_with_low_score_signal' => $data['standards_with_low_score_signal'],
            ],
        ];
    }

    private function attendanceCard(array $standardIds, int $tenant, ?string $syear): array
    {
        $data = $this->repository->pacingAttendanceCorrelation($standardIds, $tenant, $syear);

        if (! $data['available']) {
            return $this->unavailable('curriculum_planning.cross_module.attendance', 'Behind-schedule standards + attendance correlation', $data['reason']);
        }

        if ($data['standards_checked'] < self::MIN_STANDARD_SAMPLE) {
            return $this->unavailable(
                'curriculum_planning.cross_module.attendance',
                'Behind-schedule standards + attendance correlation',
                sprintf(
                    'Only %d standard(s) with a behind-schedule period have an attendance record to correlate against for this school.',
                    $data['standards_checked']
                )
            );
        }

        $ratio = $data['standards_with_low_attendance'] / $data['standards_checked'];

        return [
            'id' => 'curriculum_planning.cross_module.attendance',
            'title' => 'Behind-schedule standards + attendance correlation',
            'category' => 'cross_module',
            'severity' => $ratio >= 0.3 ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            ...$this->priority($ratio, self::MIN_STANDARD_SAMPLE, $data['standards_checked']),
            'evidence' => [
                'source' => 'sql',
                'why' => sprintf(
                    'Of %d standard(s) with a behind-schedule curriculum delivery period, %d (%.0f%%) also average at least 20%% absenteeism — correlation only, not a causal claim.',
                    $data['standards_checked'],
                    $data['standards_with_low_attendance'],
                    $ratio * 100
                ),
                'expected_impact' => 'A standard falling behind on pacing while also showing high absenteeism is worth checking whether low attendance is slowing delivery.',
                'standards_checked' => $data['standards_checked'],
                'standards_with_low_attendance' => $data['standards_with_low_attendance'],
            ],
        ];
    }

    private function priority(float $ratio, int $floor, int $sample): array
    {
        if ($sample < $floor) {
            return ['priority' => 'Minor', 'priority_reason' => 'Sample below the honesty floor — informational only.'];
        }

        if ($ratio >= 0.3) {
            return ['priority' => 'Major', 'priority_reason' => sprintf('%.0f%% of the correlated cohort is affected — at or above the 30%% Major threshold.', $ratio * 100)];
        }

        if ($ratio >= 0.1) {
            return ['priority' => 'Medium', 'priority_reason' => sprintf('%.0f%% of the correlated cohort is affected — in the 10-30%% Medium band.', $ratio * 100)];
        }

        return ['priority' => 'Minor', 'priority_reason' => sprintf('%.0f%% of the correlated cohort is affected — below the 10%% Medium threshold.', $ratio * 100)];
    }

    private function unavailable(string $id, string $title, string $reason): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'category' => 'cross_module',
            'severity' => 'info',
            'available' => false,
            'reason' => $reason,
            'priority' => 'Minor',
            'priority_reason' => 'Not available — see reason.',
            'evidence' => [],
        ];
    }
}
