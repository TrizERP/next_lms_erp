<?php

namespace App\Domain\KnowledgeGraph\ExamAssessment;

/**
 * Turns Exam & Assessment's governed low-score cohort into the
 * Recommendation panel's "Cross-Module Intelligence" section — mirrors
 * PalCrossModuleInsightEngine's own shape:
 *   - exam_assessment.cross_module.attendance: Decentralized KG
 *     configuration check (GraphQueryService) + plain SQL aggregation
 *     (attendance_student)
 *   - exam_assessment.cross_module.homework: plain SQL only (homework), no
 *     ontology entity exists for homework yet
 *
 * `priority`/`priority_reason` are additive to `severity`, computed from
 * the same real counts each card already carries — never an invented score.
 */
class ExamAssessmentCrossModuleInsightEngine
{
    /** Below this many low-score students sampled, a correlation is too noisy to assert. */
    private const MIN_GAP_SAMPLE = 10;

    public function __construct(private readonly ExamAssessmentCrossModuleInsightRepository $repository)
    {
    }

    public function insightsFor(int $tenant, ?string $syear): array
    {
        $lowScoreIds = $this->repository->lowScoreStudentIds($tenant);

        return [
            $this->attendanceCard($lowScoreIds, $tenant),
            $this->homeworkCard($lowScoreIds, $tenant),
        ];
    }

    private function attendanceCard(array $lowScoreIds, int $tenant): array
    {
        $data = $this->repository->examGapAttendanceCorrelation($lowScoreIds, $tenant);

        if (! $data['available']) {
            return $this->unavailable('exam_assessment.cross_module.attendance', 'Low exam score + attendance correlation', $data['reason']);
        }

        if ($data['low_score_sampled'] < self::MIN_GAP_SAMPLE) {
            return $this->unavailable(
                'exam_assessment.cross_module.attendance',
                'Low exam score + attendance correlation',
                sprintf(
                    'Only %d student(s) have an open exam_assessment_low_score signal for this school — below the %d-student floor needed to correlate with attendance.',
                    $data['low_score_sampled'],
                    self::MIN_GAP_SAMPLE
                )
            );
        }

        if ($data['attendance_checked'] === 0) {
            return $this->unavailable(
                'exam_assessment.cross_module.attendance',
                'Low exam score + attendance correlation',
                sprintf('%d student(s) show a low online-exam score, but none have an attendance record on this installation to correlate against.', $data['low_score_sampled'])
            );
        }

        $ratio = $data['low_score_with_low_attendance'] / $data['attendance_checked'];

        return [
            'id' => 'exam_assessment.cross_module.attendance',
            'title' => 'Low exam score + attendance correlation',
            'category' => 'cross_module',
            'severity' => $ratio >= 0.3 ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            ...$this->priority($ratio, self::MIN_GAP_SAMPLE, $data['low_score_sampled']),
            'evidence' => [
                'source' => 'sql',
                'why' => sprintf(
                    'Of %d student(s) with a low online-exam score who have an attendance record, %d (%.0f%%) show at least 20%% absenteeism — correlation only, not a causal claim.',
                    $data['attendance_checked'],
                    $data['low_score_with_low_attendance'],
                    $ratio * 100
                ),
                'expected_impact' => 'Students showing both a low exam score and low attendance are a reasonable shortlist for a joint teacher/counselor review before a follow-up is drafted.',
                'low_score_sampled' => $data['low_score_sampled'],
                'attendance_checked' => $data['attendance_checked'],
                'low_score_with_low_attendance' => $data['low_score_with_low_attendance'],
            ],
        ];
    }

    private function homeworkCard(array $lowScoreIds, int $tenant): array
    {
        $data = $this->repository->examGapHomeworkCorrelation($lowScoreIds, $tenant);

        if (! $data['available']) {
            return $this->unavailable('exam_assessment.cross_module.homework', 'Low exam score + homework completion correlation', $data['reason']);
        }

        if ($data['low_score_sampled'] < self::MIN_GAP_SAMPLE) {
            return $this->unavailable(
                'exam_assessment.cross_module.homework',
                'Low exam score + homework completion correlation',
                sprintf(
                    'Only %d student(s) have an open exam_assessment_low_score signal for this school — below the %d-student floor needed to correlate with homework completion.',
                    $data['low_score_sampled'],
                    self::MIN_GAP_SAMPLE
                )
            );
        }

        if ($data['homework_checked'] === 0) {
            return $this->unavailable(
                'exam_assessment.cross_module.homework',
                'Low exam score + homework completion correlation',
                sprintf('%d student(s) show a low online-exam score, but none have a homework record on this installation to correlate against.', $data['low_score_sampled'])
            );
        }

        $ratio = $data['low_score_with_low_completion'] / $data['homework_checked'];

        return [
            'id' => 'exam_assessment.cross_module.homework',
            'title' => 'Low exam score + homework completion correlation',
            'category' => 'cross_module',
            'severity' => $ratio >= 0.3 ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            ...$this->priority($ratio, self::MIN_GAP_SAMPLE, $data['low_score_sampled']),
            'evidence' => [
                'source' => 'sql',
                'why' => sprintf(
                    'Of %d student(s) with a low online-exam score who have a homework record, %d (%.0f%%) left at least 30%% of assigned homework incomplete — correlation only, not a causal claim.',
                    $data['homework_checked'],
                    $data['low_score_with_low_completion'],
                    $ratio * 100
                ),
                'expected_impact' => 'Students showing both a low exam score and low homework completion are a reasonable shortlist for a combined coursework-and-assessment follow-up.',
                'low_score_sampled' => $data['low_score_sampled'],
                'homework_checked' => $data['homework_checked'],
                'low_score_with_low_completion' => $data['low_score_with_low_completion'],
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
