<?php

namespace App\Agents\CurriculumPlanning;

use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\Evidence\EvidenceItem;
use App\Domain\AI\Signals\DetectedSignal;
use App\Domain\AI\Signals\ThresholdRegistry;
use App\Services\Mcp\CurriculumPlanningReportService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;

/**
 * The Curriculum Planning Agent: continuously audits syllabus hierarchy, unit progress,
 * and scheduled lesson pacing against learning outcomes.
 *
 * max_verb = recommend and may_execute_actions = 0.
 * The agent may detect, analyze, diagnose, and draft. It may not alter course configurations
 * or change scheduled periods directly. All recommendations are stored in the pending
 * approval queue for academic coordinator / educator sign-off.
 *
 * Behind-schedule periods are read per-period (from `lms_lesson_plan_periods`, scoped by
 * standard/subject), but the registered `curriculum_pacing_gap` signal
 * (`ai_signal_definitions`) is declared against the `curriculum` entity. So periods are
 * grouped back to the curriculum they belong to (via their lesson plan's standard_id +
 * subject_id, matched against `lms_curriculum`) before a signal is raised — one signal
 * per curriculum, carrying every behind-schedule period as its evidence.
 */
class CurriculumPlanningAgent implements Agent
{
    private const CASE_TYPE = 'curriculum_planning_review';
    private const WORKFLOW_KEY = 'curriculum_planning_review';
    private const SIGNAL_KEY = 'curriculum_pacing_gap';

    public function __construct(
        private readonly CurriculumPlanningReportService $reportService,
        private readonly ThresholdRegistry $thresholds,
    ) {
    }

    public function run(AgentContext $context): array
    {
        $input = $context->input;
        $scope = $context->scope;
        $tenantId = (int) $scope->selectedInstituteId;

        $standardId = isset($input['standard_id']) && is_numeric($input['standard_id'])
            ? (int) $input['standard_id']
            : null;
        $subjectId = isset($input['subject_id']) && is_numeric($input['subject_id'])
            ? (int) $input['subject_id']
            : null;
        $syear = isset($input['syear']) && is_numeric($input['syear'])
            ? (int) $input['syear']
            : null;

        $mcpContext = new McpRequestContext(
            userId: (int) ($context->scope->actingUserId ?? 1),
            role: 'staff',
            selectedInstituteId: $tenantId,
            allowedInstituteIds: [$tenantId],
            userProfileId: null,
            clientId: 1,
            academicYear: $syear,
            termId: null,
            isAdmin: false,
            isStudent: false,
        );

        // Step 1: Read curriculum status and coverage
        $coverageData = $this->reportService->status($mcpContext, [
            'standard_id' => $standardId,
            'subject_id' => $subjectId,
            'syear' => $syear,
        ]);

        // Step 2: Audit lesson pacing
        $paceData = $this->reportService->lessonPace($mcpContext, [
            'standard_id' => $standardId,
            'subject_id' => $subjectId,
            'syear' => $syear,
        ]);

        $curricula = $coverageData['curricula'] ?? [];
        $behindPeriods = $paceData['behind_schedule_periods'] ?? [];

        $cases = [];
        foreach ($behindPeriods as $period) {
            $cases[] = [
                'case_type' => self::CASE_TYPE,
                'target_entity' => 'period',
                'target_id' => $period['period_id'],
                'chapter_name' => $period['chapter_name'],
                'scheduled_date' => $period['scheduled_date'],
                'teacher_name' => $period['teacher_name'],
                'severity' => 'moderate',
                'recommendation' => 'Review lesson schedule and assign revision period',
            ];
        }

        $governedCases = $this->raiseGovernedSignals($context, $tenantId, $curricula, $behindPeriods);

        return [
            'sub_institute_id' => $tenantId,
            'curricula_scanned' => count($curricula),
            'total_units' => $coverageData['total_units'] ?? 0,
            'total_chapters' => $coverageData['total_chapters'] ?? 0,
            'gaps_detected' => count($behindPeriods),
            'average_coverage_pct' => $coverageData['average_coverage_pct'] ?? 0.0,
            'completion_rate_pct' => $paceData['completion_rate_pct'] ?? 0.0,
            'cases' => $cases,
            'governed_cases' => $governedCases,
            'confidence' => 1.0,
            'message' => sprintf(
                'Scanned %d curricula across %d units. Detected %d behind-schedule lesson period(s).',
                count($curricula),
                $coverageData['total_units'] ?? 0,
                count($behindPeriods)
            ),
        ];
    }

    public function summarize(array $result): string
    {
        $gaps = (int) ($result['gaps_detected'] ?? 0);

        if ($gaps === 0) {
            return (string) ($result['message'] ?? 'No curriculum unit in this scope is behind its scheduled pace.');
        }

        $governedCount = count($result['governed_cases'] ?? []);
        $caseNote = $governedCount > 0
            ? sprintf(' Opened %d governed case(s) for coordinator review.', $governedCount)
            : '';

        return sprintf(
            'Curriculum Planning Agent: Found %d behind-schedule lesson period(s) across %d curricula (%d unit(s), %d chapter(s)). Prepared pacing review draft(s) for coordinator sign-off.%s',
            $gaps,
            (int) ($result['curricula_scanned'] ?? 0),
            (int) ($result['total_units'] ?? 0),
            (int) ($result['total_chapters'] ?? 0),
            $caseNote
        );
    }

    // ---------------------------------------------------------------- internals

    /**
     * Groups behind-schedule periods back to their curriculum and raises one governed
     * signal per curriculum, the piece `run()` used to skip entirely.
     *
     * @param  array<int, array<string, mixed>>  $curricula
     * @param  array<int, array<string, mixed>>  $behindPeriods
     * @return array<int, array<string, mixed>>
     */
    private function raiseGovernedSignals(AgentContext $context, int $tenantId, array $curricula, array $behindPeriods): array
    {
        if ($behindPeriods === [] || $curricula === []) {
            return [];
        }

        $planIds = array_values(array_unique(array_column($behindPeriods, 'plan_id')));

        $planMeta = DB::table('lms_intelligence_lesson_plans')
            ->whereIn('id', $planIds)
            ->get(['id', 'standard_id', 'subject_id'])
            ->keyBy('id');

        $curriculumByKey = [];
        foreach ($curricula as $curriculum) {
            $curriculumByKey[$curriculum['standard_id'] . ':' . $curriculum['subject_id']] = $curriculum;
        }

        $periodsByCurriculum = [];
        foreach ($behindPeriods as $period) {
            $plan = $planMeta->get($period['plan_id']);

            if ($plan === null) {
                continue;
            }

            $curriculum = $curriculumByKey[$plan->standard_id . ':' . $plan->subject_id] ?? null;

            if ($curriculum === null) {
                continue;
            }

            $curriculumId = (int) $curriculum['curriculum_id'];
            $periodsByCurriculum[$curriculumId]['curriculum'] ??= $curriculum;
            $periodsByCurriculum[$curriculumId]['periods'][] = $period;
        }

        $governedCases = [];

        foreach ($periodsByCurriculum as $curriculumId => $group) {
            $case = $this->buildCaseForCurriculum($context, $tenantId, $group['curriculum'], $group['periods']);

            if ($case !== null) {
                $governedCases[] = $case;
            }
        }

        return $governedCases;
    }

    /**
     * @param  array<string, mixed>  $curriculum
     * @param  array<int, array<string, mixed>>  $behindPeriods
     * @return array<string, mixed>|null
     */
    private function buildCaseForCurriculum(AgentContext $context, int $tenantId, array $curriculum, array $behindPeriods): ?array
    {
        $curriculumId = (int) $curriculum['curriculum_id'];
        $label = sprintf(
            '%s — %s',
            $curriculum['standard_name'] ?: ('Standard #' . $curriculum['standard_id']),
            $curriculum['subject_name'] ?: ('Subject #' . $curriculum['subject_id'])
        );

        $totalPeriods = (int) DB::table('lms_lesson_plan_periods as pp')
            ->join('lms_intelligence_lesson_plans as lp', 'lp.id', '=', 'pp.lms_intelligence_lesson_plans_id')
            ->where('pp.sub_institute_id', $tenantId)
            ->where('lp.standard_id', $curriculum['standard_id'])
            ->where('lp.subject_id', $curriculum['subject_id'])
            ->count();

        $behindCount = count($behindPeriods);
        $score = round(min(1.0, $behindCount / max($totalPeriods, 1)), 4);
        $severity = $this->thresholds->classify($score, $tenantId, self::SIGNAL_KEY);

        $evidence = [];
        foreach (array_slice($behindPeriods, 0, 10) as $period) {
            $evidence[] = EvidenceItem::fromRecord(
                kind: 'lesson_plan_period_behind_schedule',
                subjectEntityKey: 'curriculum',
                subjectId: $curriculumId,
                summary: sprintf(
                    '"%s" (scheduled %s, assigned to %s) is behind schedule, status "%s".',
                    $period['chapter_name'],
                    $period['scheduled_date'],
                    $period['teacher_name'],
                    $period['status']
                ),
                sourceTable: 'lms_lesson_plan_periods',
                sourceId: $period['period_id'],
                value: $period,
                observedAt: $period['scheduled_date'],
            );
        }

        if ($evidence === []) {
            return null;
        }

        $signal = new DetectedSignal(
            signalKey: self::SIGNAL_KEY,
            subjectEntityKey: 'curriculum',
            subjectId: $curriculumId,
            score: $score,
            severity: $severity,
            evidence: $evidence,
            components: [
                'behind_schedule_count' => $behindCount,
                'total_periods' => $totalPeriods,
                'standard_id' => (int) $curriculum['standard_id'],
                'subject_id' => (int) $curriculum['subject_id'],
            ],
            confidence: round(min(1.0, $behindCount / 3), 2),
            subjectLabel: $label,
            domain: 'k12',
            context: ['sub_institute_id' => $tenantId],
            detectedAt: now()->toDateTimeString(),
        );

        $stored = $context->recordSignals([$signal]);

        $caseId = $context->openCase(self::CASE_TYPE, [$signal], $stored['signal_ids'], $stored['evidence_ids']);

        if ($caseId === null) {
            return [
                'curriculum_id' => $curriculumId,
                'case_id' => null,
                'severity' => $severity,
                'behind_schedule_count' => $behindCount,
                'total_periods' => $totalPeriods,
                'recommendation' => null,
            ];
        }

        $context->addHypothesis(
            $caseId,
            sprintf(
                '%s has %d lesson period(s) behind the planned schedule out of %d recorded.',
                $label,
                $behindCount,
                $totalPeriods
            ),
            'Raised from scheduled lesson periods whose date has passed without completion.',
            $stored['evidence_ids'],
            [],
            1.0
        );

        $this->addContextNote($context, $caseId, $curriculumId);

        $explanation = $context->explain(
            $caseId,
            $this->buildClaims($context, $signal, $stored['evidence_ids'], $curriculumId, $label),
            'teacher',
            'curriculum',
            $curriculumId,
            $label
        );

        $recommendation = null;

        if ($explanation['governance']->passed) {
            $recommendation = $this->draftRecommendation(
                $context,
                $caseId,
                $explanation,
                $curriculumId,
                $label,
                $signal,
                $stored['evidence_ids'],
                $behindCount,
                $totalPeriods
            );
        }

        return [
            'curriculum_id' => $curriculumId,
            'case_id' => $caseId,
            'severity' => $severity,
            'behind_schedule_count' => $behindCount,
            'total_periods' => $totalPeriods,
            'recommendation' => $recommendation,
        ];
    }

    /**
     * Attaches the curriculum's wider Context Graph (enrolled cohort,
     * content, attendance, exam performance) to the case as a
     * situational-awareness note — not as a claim. `ExplanationBuilder`
     * requires every claim to cite verified `ai_evidence`; the context
     * graph's facts are read live and aren't themselves evidence rows, so
     * they go on the case via `addHypothesis()` (which accepts an
     * unsupported hypothesis) rather than being smuggled into
     * `buildClaims()` as something they are not.
     */
    private function addContextNote(AgentContext $context, int $caseId, int $curriculumId): void
    {
        try {
            $note = $this->describeCurriculumContext($context->contextFor('curriculum', $curriculumId));
        } catch (\Throwable) {
            return;
        }

        if ($note === null) {
            return;
        }

        $context->addHypothesis(
            $caseId,
            $note,
            'Assembled from the Context Graph for the reviewer\'s situational awareness, not cited as grounds for the case above.',
            [],
            [],
            null
        );
    }

    private function describeCurriculumContext(array $courseContext): ?string
    {
        if (($courseContext['available'] ?? false) !== true) {
            return null;
        }

        $parts = [];

        $attendance = $courseContext['attendance_summary'] ?? [];
        if (($attendance['available'] ?? false) === true) {
            $parts[] = sprintf('%s%% attendance across the cohort', $attendance['attendance_rate']);
        }

        $exam = $courseContext['exam_performance'] ?? [];
        if (($exam['available'] ?? false) === true) {
            $parts[] = sprintf(
                'an average online-exam score of %s across %d attempt(s)',
                $exam['average_marks'],
                $exam['attempts']
            );
        }

        $resourceCount = (int) ($courseContext['content']['resource_count'] ?? 0);
        if ($resourceCount > 0) {
            $parts[] = sprintf('%d teaching resource(s) on record', $resourceCount);
        }

        if ($parts === []) {
            return null;
        }

        $label = sprintf(
            '%s — %s',
            $courseContext['standard']['name'] ?? 'This standard',
            $courseContext['subject']['name'] ?? 'this subject'
        );

        return sprintf('%s also has %s, per the Context Graph.', $label, implode(' and ', $parts));
    }

    /**
     * @param  array<int, int>  $evidenceIds
     * @return array<int, array<string, mixed>>
     */
    private function buildClaims(AgentContext $context, DetectedSignal $signal, array $evidenceIds, int $curriculumId, string $label): array
    {
        $citable = collect($context->evidenceFor('curriculum', $curriculumId, null, 100))
            ->whereIn('id', $evidenceIds)
            ->where('verified', true)
            ->pluck('id')
            ->all();

        if ($citable === []) {
            return [];
        }

        $components = $signal->components;

        return [[
            'claim' => sprintf(
                '%s has %d of %d recorded lesson period(s) behind schedule, which the result classes as %s.',
                $label,
                (int) ($components['behind_schedule_count'] ?? 0),
                (int) ($components['total_periods'] ?? 0),
                $signal->severity
            ),
            'evidence_ids' => $citable,
            'confidence' => $signal->confidence,
        ]];
    }

    /**
     * @param  array<int, int>  $evidenceIds
     * @return array<string, mixed>
     */
    private function draftRecommendation(
        AgentContext $context,
        int $caseId,
        array $explanation,
        int $curriculumId,
        string $label,
        DetectedSignal $signal,
        array $evidenceIds,
        int $behindCount,
        int $totalPeriods
    ): array {
        $draft = [
            'case_id' => $caseId,
            'explanation_id' => $explanation['id'],
            'domain' => 'curriculum_planning',
            'action_type' => 'start_curriculum_planning_review',
            'title' => sprintf(
                'Review %s pacing (%d of %d period(s) behind schedule)',
                $label,
                $behindCount,
                $totalPeriods
            ),
            'body' => $explanation['narrative'],
            'rationale' => 'Drafted from scheduled lesson periods that have passed their date without completion.',
            'subject_entity_key' => 'curriculum',
            'subject_id' => $curriculumId,
            'confidence' => $signal->confidence ?? 1.0,
            'risk_level' => $this->riskLevel($signal->severity, count($evidenceIds)),
            'is_consequential' => true,
            'evidence_ids' => $evidenceIds,
            'eso_binding' => [
                'objective' => sprintf('Bring %s lesson delivery back on schedule.', $label),
                'strategy' => 'Review the overdue periods with the assigned teacher(s) and agree a pacing catch-up '
                    . 'through the curriculum planning review workflow.',
                'outcome' => [
                    'metric_key' => 'lesson_pace_completion_rate',
                    'metric_label' => 'Lesson period completion rate (percent)',
                    'direction' => 'increase',
                    'baseline' => $totalPeriods > 0 ? round((1 - ($behindCount / $totalPeriods)) * 100, 2) : 0.0,
                    'target' => 100.0,
                    'horizon_days' => $signal->severity === 'critical' ? 14 : 30,
                ],
            ],
            'workflow_key' => self::WORKFLOW_KEY,
            'workflow_payload' => [
                'curriculum_id' => $curriculumId,
                'label' => $label,
                'case_id' => $caseId,
                'behind_schedule_count' => $behindCount,
                'total_periods' => $totalPeriods,
                'severity' => $signal->severity,
            ],
        ];

        $result = $context->recommend($draft);

        return [
            'id' => $result['id'],
            'status' => $result['status'],
            'governance_passed' => $result['governance']->passed,
            'reason_refused' => $result['governance']->passed ? null : $result['governance']->reason(),
            'title' => $draft['title'],
            'requires_approval' => true,
            'workflow_key' => self::WORKFLOW_KEY,
        ];
    }

    private function riskLevel(string $severity, int $evidenceCount): string
    {
        $claimed = match ($severity) {
            'critical' => 'high',
            'high' => 'medium',
            default => 'low',
        };

        $supported = match (true) {
            $evidenceCount >= 3 => 'high',
            $evidenceCount === 2 => 'medium',
            default => 'low',
        };

        $rank = ['low' => 1, 'medium' => 2, 'high' => 3];

        return $rank[$claimed] <= $rank[$supported] ? $claimed : $supported;
    }
}
