<?php

namespace App\Domain\KnowledgeGraph\Engagement;

/**
 * Turns Engagement's low-attendance cohort into the Recommendation panel's
 * "Cross-Module Intelligence" section:
 *   - engagement.cross_module.homework: low attendance + low homework
 *     completion (plain SQL, within Engagement's own participation domain)
 *   - engagement.cross_module.exam_score: low attendance + Exam &
 *     Assessment's governed low-score signal (genuinely cross-module)
 *
 * Gated on the Decentralized KG's 'has_attendance' edge being traversable
 * for 'student' — the graph confirms the edge is wired, SQL supplies the
 * numbers, same pattern Fees/PAL already established.
 */
class EngagementCrossModuleInsightEngine
{
    /** Below this many low-attendance students sampled, a correlation is too noisy to assert. */
    private const MIN_SAMPLE = 10;

    public function __construct(private readonly EngagementCrossModuleInsightRepository $repository)
    {
    }

    public function insightsFor(int $tenant, ?string $syear): array
    {
        if (! $this->repository->attendanceEdgeAvailable($tenant)) {
            $reason = "No traversable 'has_attendance' edge is configured for student in this ontology.";

            return [
                $this->unavailable('engagement.cross_module.homework', 'Low attendance + homework completion correlation', $reason),
                $this->unavailable('engagement.cross_module.exam_score', 'Low attendance + low exam score correlation', $reason),
            ];
        }

        $lowAttendanceIds = $this->repository->lowAttendanceStudentIds($tenant, $syear);

        return [
            $this->homeworkCard($lowAttendanceIds, $tenant),
            $this->examScoreCard($lowAttendanceIds, $tenant),
        ];
    }

    private function homeworkCard(array $lowAttendanceIds, int $tenant): array
    {
        $data = $this->repository->lowAttendanceHomeworkCorrelation($lowAttendanceIds, $tenant);

        if (! $data['available']) {
            return $this->unavailable('engagement.cross_module.homework', 'Low attendance + homework completion correlation', $data['reason']);
        }

        if ($data['low_attendance_sampled'] < self::MIN_SAMPLE) {
            return $this->unavailable(
                'engagement.cross_module.homework',
                'Low attendance + homework completion correlation',
                sprintf('Only %d student(s) have attendance below 60%% for this school — below the %d-student floor needed to correlate with homework completion.', $data['low_attendance_sampled'], self::MIN_SAMPLE)
            );
        }

        if ($data['homework_checked'] === 0) {
            return $this->unavailable(
                'engagement.cross_module.homework',
                'Low attendance + homework completion correlation',
                sprintf('%d student(s) have low attendance, but none have a homework record on this installation to correlate against.', $data['low_attendance_sampled'])
            );
        }

        $ratio = $data['low_attendance_with_low_completion'] / $data['homework_checked'];

        return [
            'id' => 'engagement.cross_module.homework',
            'title' => 'Low attendance + homework completion correlation',
            'category' => 'cross_module',
            'severity' => $ratio >= 0.3 ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            ...$this->priority($ratio, self::MIN_SAMPLE, $data['low_attendance_sampled']),
            'evidence' => [
                'source' => 'sql',
                'why' => sprintf(
                    'Of %d student(s) with attendance below 60%% who have a homework record, %d (%.0f%%) left at least 30%% of assigned homework incomplete — correlation only, not a causal claim.',
                    $data['homework_checked'],
                    $data['low_attendance_with_low_completion'],
                    $ratio * 100
                ),
                'expected_impact' => 'Students showing both low attendance and low homework completion are a reasonable shortlist for a combined engagement follow-up.',
                'low_attendance_sampled' => $data['low_attendance_sampled'],
                'homework_checked' => $data['homework_checked'],
                'low_attendance_with_low_completion' => $data['low_attendance_with_low_completion'],
            ],
        ];
    }

    private function examScoreCard(array $lowAttendanceIds, int $tenant): array
    {
        $data = $this->repository->lowAttendanceExamScoreCorrelation($lowAttendanceIds, $tenant);

        if (! $data['available']) {
            return $this->unavailable('engagement.cross_module.exam_score', 'Low attendance + low exam score correlation', $data['reason']);
        }

        if ($data['low_attendance_sampled'] < self::MIN_SAMPLE) {
            return $this->unavailable(
                'engagement.cross_module.exam_score',
                'Low attendance + low exam score correlation',
                sprintf('Only %d student(s) have attendance below 60%% for this school — below the %d-student floor needed to correlate with exam scores.', $data['low_attendance_sampled'], self::MIN_SAMPLE)
            );
        }

        $ratio = $data['with_low_score_signal'] / $data['low_attendance_sampled'];

        return [
            'id' => 'engagement.cross_module.exam_score',
            'title' => 'Low attendance + low exam score correlation',
            'category' => 'cross_module',
            'severity' => $ratio >= 0.1 ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            ...$this->priority($ratio, self::MIN_SAMPLE, $data['low_attendance_sampled']),
            'evidence' => [
                'source' => 'sql',
                'why' => sprintf(
                    'Of %d student(s) with attendance below 60%%, %d (%.0f%%) also have an open exam_assessment_low_score signal — correlation only, not a causal claim.',
                    $data['low_attendance_sampled'],
                    $data['with_low_score_signal'],
                    $ratio * 100
                ),
                'expected_impact' => 'A student falling behind on both attendance and exam performance is a stronger case for a joint teacher/counselor review than either signal alone.',
                'low_attendance_sampled' => $data['low_attendance_sampled'],
                'with_low_score_signal' => $data['with_low_score_signal'],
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
