<?php

namespace App\Domain\Engagement;

use App\Services\Lms\EngagementAgentPipelineService;

/**
 * Read-only reshaping of Engagement's own operational pipeline state into
 * the Recommendation panel's "Predictive Intelligence" section.
 *
 * Cannot read `ai_signals` the way Exam & Assessment/PAL/Fees do: no
 * `engagement_disengagement_risk` row exists in `ai_signal_definitions`
 * (confirmed live — `k12_engagement`'s own registration names a signal key
 * that was never actually defined, a dangling reference). Instead this
 * reshapes `EngagementAgentPipelineService::getAgentState()`'s own
 * `latest_report.findings.flagged_students` — real, live-computed
 * attendance/homework/assignment deficits from the most recent sweep, the
 * exact figures `EngagementReportService::studentsNeedingAttention()`
 * produces — tagged `source: 'engagement_pipeline_sql'` (not `'ai_signals'`)
 * so the frontend can show an honest provenance badge distinguishing this
 * from the governed-signal pattern the other modules use.
 */
class EngagementPredictiveInsightReader
{
    public function __construct(private readonly EngagementAgentPipelineService $pipelineService)
    {
    }

    public function tenantCardsFor(int $tenant): array
    {
        return $this->cardsFor($tenant, null);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function cardsFor(int $tenant, ?int $studentId): array
    {
        $state = $this->pipelineService->getAgentState($tenant);
        $latestReport = $state['latest_report'] ?? null;

        if (! is_array($latestReport)) {
            return [$this->unavailable(
                'engagement.predictive.pipeline',
                'Engagement pipeline findings',
                'The Engagement agent has not completed a sweep for this school yet — run it from AI Stack first.'
            )];
        }

        $flaggedStudents = $latestReport['findings']['flagged_students'] ?? [];

        if ($studentId !== null) {
            $flaggedStudents = array_values(array_filter(
                $flaggedStudents,
                fn ($student) => (int) ($student['student_id'] ?? 0) === $studentId
            ));
        }

        if ($flaggedStudents === []) {
            return [$this->unavailable(
                'engagement.predictive.pipeline',
                'Engagement pipeline findings',
                $studentId !== null
                    ? sprintf('Student #%d was not flagged in the most recent Engagement sweep (%s).', $studentId, $latestReport['timestamp'] ?? 'unknown time')
                    : sprintf('No student was flagged in the most recent Engagement sweep (%s).', $latestReport['timestamp'] ?? 'unknown time')
            )];
        }

        return array_map(fn ($student) => $this->studentCard($student, $latestReport), $flaggedStudents);
    }

    private function studentCard(array $student, array $report): array
    {
        $studentId = (int) ($student['student_id'] ?? 0);
        $name = $student['student_name'] ?? ('Student #'.$studentId);
        $belowThreshold = is_array($student['below_threshold'] ?? null) ? $student['below_threshold'] : [];
        $severity = count($belowThreshold) >= 2 ? 'high' : 'moderate';

        return [
            'id' => 'engagement.predictive.student.'.$studentId,
            'title' => sprintf('Engagement risk — %s', $name),
            'category' => 'predictive',
            'severity' => $severity,
            'available' => true,
            'reason' => null,
            ...$this->priorityForSeverity($severity),
            'evidence' => [
                'source' => 'engagement_pipeline_sql',
                'subject_id' => $studentId,
                'subject_label' => $name,
                'attendance_percent' => $student['attendance'] ?? null,
                'homework_percent' => $student['homework'] ?? null,
                'assignments_percent' => $student['assignments'] ?? null,
                'below_threshold' => $belowThreshold,
                'threshold_percent' => $report['summary_metrics']['threshold_percent'] ?? ($report['findings']['threshold_percent'] ?? null),
                'window_days' => $report['summary_metrics']['window_days'] ?? null,
                'sweep_timestamp' => $report['timestamp'] ?? null,
            ],
        ];
    }

    private function priorityForSeverity(string $severity): array
    {
        if ($severity === 'high') {
            return ['priority' => 'Major', 'priority_reason' => 'Below threshold on two or more of attendance/homework/assignments.'];
        }

        return ['priority' => 'Medium', 'priority_reason' => 'Below threshold on one of attendance/homework/assignments.'];
    }

    private function unavailable(string $id, string $title, string $reason): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'category' => 'predictive',
            'severity' => 'info',
            'available' => false,
            'reason' => $reason,
            'priority' => 'Minor',
            'priority_reason' => 'Not available — see reason.',
            'evidence' => [],
        ];
    }
}
