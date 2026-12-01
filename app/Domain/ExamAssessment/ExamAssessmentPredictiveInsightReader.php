<?php

namespace App\Domain\ExamAssessment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only reshaping of Exam & Assessment's governed
 * exam_assessment_low_score signal into the Recommendation panel's
 * "Predictive Intelligence" section, modeled on PalPredictiveInsightReader's
 * own honesty-ladder card shape. Pure SQL — no Neo4j dependency anywhere in
 * this class, so it keeps working through a Knowledge Graph outage.
 */
class ExamAssessmentPredictiveInsightReader
{
    private const SIGNAL_KEY = 'exam_assessment_low_score';

    public function tenantCardsFor(int $tenant): array
    {
        return $this->signalCardsFor($tenant, null);
    }

    public function cardsFor(int $tenant, ?int $studentId): array
    {
        return $this->signalCardsFor($tenant, $studentId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function signalCardsFor(int $tenant, ?int $studentId): array
    {
        if (! Schema::hasTable('ai_signals')) {
            return [$this->unavailable('exam_assessment.predictive.signals', 'Low online-exam score signal', 'ai_signals table is not present on this installation.')];
        }

        $query = DB::table('ai_signals')
            ->where('signal_key', self::SIGNAL_KEY)
            ->where('subject_entity_key', 'student')
            ->where('sub_institute_id', $tenant)
            ->whereIn('status', ['open', 'cased'])
            ->orderByDesc('detected_at');

        if ($studentId !== null) {
            $query->where('subject_id', $studentId);
        }

        $signals = $query->limit(100)->get();

        if ($signals->isEmpty()) {
            return [$this->unavailable(
                'exam_assessment.predictive.signals',
                'Low online-exam score signal',
                $studentId !== null
                    ? sprintf('No open exam_assessment_low_score signal exists for student #%d.', $studentId)
                    : 'No open exam_assessment_low_score signal exists for this school right now.'
            )];
        }

        return $signals->map(fn ($signal) => $this->signalCard($signal, $tenant))->all();
    }

    private function signalCard(object $signal, int $tenant): array
    {
        $components = $signal->components ? json_decode((string) $signal->components, true) : [];

        $evidenceRecords = DB::table('ai_evidence')
            ->where('subject_entity_key', 'student')
            ->where('subject_id', $signal->subject_id)
            ->where('kind', 'online_exam_attempt')
            ->where('sub_institute_id', $tenant)
            ->orderByDesc('id')
            ->limit(9)
            ->get(['id', 'summary', 'source_service', 'source_table', 'verified', 'is_generated', 'observed_at'])
            ->map(fn ($row) => [
                'id' => $row->id,
                'summary' => $row->summary,
                'source' => $row->source_service ?? $row->source_table,
                'verified' => (bool) $row->verified,
                'is_generated' => (bool) $row->is_generated,
                'observed_at' => $row->observed_at,
            ])
            ->all();

        $recommendation = DB::table('ai_recommendations')
            ->where('subject_entity_key', 'student')
            ->where('subject_id', $signal->subject_id)
            ->where('domain', 'exam_assessment')
            ->where('sub_institute_id', $tenant)
            ->orderByDesc('id')
            ->first(['id', 'status', 'governance_passed', 'title', 'risk_level', 'confidence']);

        return [
            'id' => 'exam_assessment.predictive.student.'.$signal->subject_id,
            'title' => sprintf('Low online-exam score risk — %s', $signal->subject_label ?? ('Student #'.$signal->subject_id)),
            'category' => 'predictive',
            'severity' => $signal->severity,
            'available' => true,
            'reason' => null,
            ...$this->priorityForSeverity($signal->severity),
            'evidence' => [
                'subject_id' => (int) $signal->subject_id,
                'subject_label' => $signal->subject_label,
                'score' => $signal->score === null ? null : (float) $signal->score,
                'confidence' => $signal->confidence === null ? null : (float) $signal->confidence,
                'lowest_percent' => $components['lowest_percent'] ?? null,
                'at_risk_percent' => $components['at_risk_percent'] ?? null,
                'attempts_below_bar' => $components['attempts_below_bar'] ?? null,
                'standard_id' => $components['standard_id'] ?? null,
                'detected_at' => $signal->detected_at,
                'evidence_records' => $evidenceRecords,
                'recommendation' => $recommendation ? [
                    'id' => $recommendation->id,
                    'status' => $recommendation->status,
                    'governance_passed' => (bool) $recommendation->governance_passed,
                    'title' => $recommendation->title,
                    'risk_level' => $recommendation->risk_level,
                    'confidence' => $recommendation->confidence === null ? null : (float) $recommendation->confidence,
                ] : null,
            ],
        ];
    }

    private function priorityForSeverity(string $severity): array
    {
        $severity = strtolower($severity);

        if (in_array($severity, ['critical', 'high'], true)) {
            return ['priority' => 'Major', 'priority_reason' => sprintf('Severity band "%s" — at or above the high-risk threshold.', $severity)];
        }

        if (in_array($severity, ['moderate', 'medium'], true)) {
            return ['priority' => 'Medium', 'priority_reason' => sprintf('Severity band "%s".', $severity)];
        }

        return ['priority' => 'Minor', 'priority_reason' => sprintf('Severity band "%s" — below the Medium threshold.', $severity)];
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
