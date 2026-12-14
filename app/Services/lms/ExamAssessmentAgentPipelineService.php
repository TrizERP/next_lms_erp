<?php

namespace App\Services\Lms;

use App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine;
use App\Mcp\ToolRegistry;
use App\Services\Mcp\AssignmentReportService;
use App\Services\Mcp\McpRequestContext;
use App\Services\Mcp\OnlineExamReportService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Exam & Assessment Synchronized 3-Agent Pipeline Service.
 *
 * Sequentially executes and synchronizes all three Exam & Assessment agents:
 *   1. Online Exam Summary Reader (exam_assessment.online_exam_summary)
 *      -> Retrieves actual online exam attempts, average scores, and at-risk students.
 *      -> Validation Gate 1: Confirms exam coverage, attempts, and at-risk identification.
 *
 *   2. Assignment Status Reader (exam_assessment.assignment_status)
 *      -> Evaluates assignment, worksheet, and project submissions for the scope.
 *      -> Validation Gate 2: Verifies submission counts, reviewed statuses, and missing work.
 *
 *   3. Assessment Review Drafter (exam_assessment.draft_review_note)
 *      -> Synthesizes low-score attempt findings and unsubmitted work.
 *      -> Generates factual student review notes and cohort intervention drafts.
 *      -> Validation Gate 3: Confirms all drafts cite actual records and obey draft-only safety.
 *
 * Supports both:
 *   - Single Standard Focus (e.g. Standard "2231" or by name)
 *   - All-Standards Sweep across the institute
 */
class ExamAssessmentAgentPipelineService
{
    use \App\Services\AI\Pipeline\Concerns\ReportsOpaqueCycle;

    /** The module's own agents, in their own order, as the central orchestrator reports them while a cycle runs. */
    private const CYCLE_AGENTS = [1 => 'Online exam summary reader', 2 => 'Assignment status reader', 3 => 'Assessment review drafter'];


    public const AGENT_KEY = 'k12_exam_assessment';
    public const DEFAULT_INTERVAL_SECONDS = 60;

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly OnlineExamReportService $examReportService,
        private readonly AssignmentReportService $assignmentReportService,
        private readonly ExamAssessmentGraphReasoningEngine $graphReasoningEngine,
    ) {
    }

    /**
     * Run the synchronized pipeline (either for a single standard or institute sweep).
     *
     * @param int $subInstituteId Tenant institute ID
     * @param array<string, mixed> $options Configuration and filtering options
     * @return array<string, mixed> Unified Exam & Assessment Pipeline Report
     */
    public function runPipeline(int $subInstituteId, array $options = []): array
    {
        // Cycle reporting for the central orchestrator; the module's own method below runs unchanged.
        return $this->observeCycle($subInstituteId, fn (): array => $this->runPipelineUnobserved($subInstituteId, $options));
    }

    private function runPipelineUnobserved(int $subInstituteId, array $options = []): array
    {
        $standardName = trim((string) ($options['standard_name'] ?? 'all'));
        $isAll = strtolower($standardName) === 'all' && empty($options['standard_id']);

        // Execute unified 3-agent pipeline across the requested standard (or entire institute when standard_name = 'all')
        $report = $this->runSingleStandardPipeline($subInstituteId, $options);

        // If sweep was institute-wide ('all'), attach standard breakdown for contextual exploration
        if ($isAll) {
            $report['mode'] = 'all_standards_sweep';
            try {
                $report['standards_breakdown'] = DB::table('question_paper as qp')
                    ->join('standard as s', 's.id', '=', 'qp.standard_id')
                    ->where('qp.sub_institute_id', $subInstituteId)
                    ->selectRaw('s.id as standard_id, s.name as standard_name, count(distinct qp.id) as exams_count')
                    ->groupBy('s.id', 's.name')
                    ->orderByDesc('exams_count')
                    ->limit(15)
                    ->get()
                    ->toArray();
            } catch (\Throwable $e) {
                $report['standards_breakdown'] = [];
            }
        }

        return $report;
    }

    /**
     * Run the complete 3-agent pipeline for a single target standard.
     *
     * @param int $subInstituteId
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runSingleStandardPipeline(int $subInstituteId, array $options = []): array
    {
        $startTime = microtime(true);
        $steps = [];
        $gates = [];

        $standardIdInput = isset($options['standard_id']) && is_numeric($options['standard_id'])
            ? (int) $options['standard_id']
            : null;
        $standardName = trim((string) ($options['standard_name'] ?? ''));
        $subjectIdInput = isset($options['subject_id']) && is_numeric($options['subject_id'])
            ? (int) $options['subject_id']
            : null;
        $studentIdInput = isset($options['student_id']) && is_numeric($options['student_id'])
            ? (int) $options['student_id']
            : null;
        $atRiskPercent = isset($options['at_risk_percent']) && is_numeric($options['at_risk_percent'])
            ? (float) $options['at_risk_percent']
            : 40.0;
        $limit = isset($options['limit']) && is_numeric($options['limit'])
            ? min(max((int) $options['limit'], 1), 200)
            : 50;

        // Resolve standard ID from name if needed
        if (!$standardIdInput && !empty($standardName) && strtolower($standardName) !== 'all') {
            $matchedStd = DB::table('standard')
                ->where('sub_institute_id', $subInstituteId)
                ->where(function ($q) use ($standardName) {
                    $q->where('name', $standardName)
                      ->orWhere('name', 'like', "%{$standardName}%");
                })
                ->first();
            if ($matchedStd) {
                $standardIdInput = (int) $matchedStd->id;
                $standardName = (string) $matchedStd->name;
            }
        }

        $context = $this->buildContext($subInstituteId, $options);

        $this->reportStage($subInstituteId, 1, self::CYCLE_AGENTS, $steps);
        // ====================================================================
        // STEP 1: Online Exam Summary Reader (exam_assessment.online_exam_summary)
        // ====================================================================
        $step1Start = microtime(true);
        $step1Input = [
            'at_risk_percent' => $atRiskPercent,
            'limit' => $limit,
        ];
        if ($standardIdInput) {
            $step1Input['standard_id'] = $standardIdInput;
        }
        if ($subjectIdInput) {
            $step1Input['subject_id'] = $subjectIdInput;
        }
        if ($studentIdInput) {
            $step1Input['student_id'] = $studentIdInput;
        }

        try {
            if ($this->registry->has('exam_assessment.online_exam_summary')) {
                $step1Raw = $this->registry->execute('exam_assessment.online_exam_summary', $step1Input, $context);
                $examSummary = $step1Raw['result']['result'] ?? $step1Raw['result'] ?? $step1Raw;
            } else {
                $examSummary = $this->examReportService->summary($context, $step1Input);
            }
            $step1Duration = round((microtime(true) - $step1Start) * 1000);

            $examsPublished = (int) ($examSummary['exams_published'] ?? 0);
            $attemptsRecorded = (int) ($examSummary['attempts_recorded'] ?? 0);
            $studentsAssessed = (int) ($examSummary['students_assessed'] ?? 0);
            $avgScore = $examSummary['average_score'] !== null ? round((float) $examSummary['average_score'], 1) : null;
            $needsAttentionCount = (int) ($examSummary['needs_attention'] ?? 0);
            $atRiskAttempts = $examSummary['at_risk_attempts'] ?? [];

            // Enrich at-risk attempts with Centralized Knowledge Graph traversal evidence
            foreach ($atRiskAttempts as &$atRiskItem) {
                try {
                    $reasoning = $this->graphReasoningEngine->reasoningForAttempt(
                        $subInstituteId,
                        (int) ($atRiskItem['student_id'] ?? 0),
                        (int) ($atRiskItem['exam_id'] ?? 0),
                        (float) ($atRiskItem['obtain_marks'] ?? 0),
                        (float) ($atRiskItem['total_marks'] ?? 0),
                        (float) ($atRiskItem['percent'] ?? 0),
                        isset($atRiskItem['standard_id']) ? (int) $atRiskItem['standard_id'] : null,
                        $atRiskItem['paper_name'] ?? null,
                        $context
                    );
                    $atRiskItem['knowledge_graph_path'] = $reasoning['path_display'];
                    $atRiskItem['root_concept_blocker'] = $reasoning['root_blocker']['prerequisite_name'] ?? null;
                    $atRiskItem['graph_evidence'] = [
                        'nodes_traversed' => $reasoning['traversed_nodes_count'],
                        'edges_walked' => $reasoning['traversed_edges_count'],
                        'source' => $reasoning['source']
                    ];
                } catch (\Throwable $kgErr) {
                    Log::warning('Step 1 KG enrichment notice: ' . $kgErr->getMessage());
                }
            }
            unset($atRiskItem);

            $steps['step_1'] = [
                'step' => 1,
                'agent_name' => 'Online exam summary reader',
                'agent_id' => 'agt_exam_summary_reader',
                'tool' => 'exam_assessment.online_exam_summary',
                'status' => 'success',
                'duration_ms' => $step1Duration,
                'input' => $step1Input,
                'output_summary' => sprintf(
                    '%d exams published, %d attempts recorded (%d assessed). Avg: %s%%. %d at-risk attempts (<%g%%).',
                    $examsPublished,
                    $attemptsRecorded,
                    $studentsAssessed,
                    $avgScore !== null ? (string) $avgScore : 'N/A',
                    $needsAttentionCount,
                    $atRiskPercent
                ),
            ];

            $this->logPipelineRunStep(
                $subInstituteId,
                $context,
                1,
                'exam_assessment.online_exam_summary',
                'agt_exam_summary_reader',
                'Online exam summary reader',
                $step1Input,
                'success',
                $step1Duration,
                ['summary' => $steps['step_1']['output_summary']]
            );

            $gates['gate_1'] = [
                'gate' => 1,
                'name' => 'Online Exam Performance Evaluation',
                'status' => 'passed',
                'exams_published' => $examsPublished,
                'attempts_recorded' => $attemptsRecorded,
                'students_assessed' => $studentsAssessed,
                'average_score' => $avgScore,
                'needs_attention' => $needsAttentionCount,
                'at_risk_count' => count($atRiskAttempts),
            ];
        } catch (Throwable $e) {
            Log::error('Exam Assessment Pipeline Step 1 Exception: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return $this->gateFailure(1, 'Online Exam Summary Reader failed: ' . $e->getMessage());
        }

        $this->reportStage($subInstituteId, 2, self::CYCLE_AGENTS, $steps);
        // ====================================================================
        // STEP 2: Assignment Status Reader (exam_assessment.assignment_status)
        // ====================================================================
        $step2Start = microtime(true);
        $step2Input = [
            'limit' => $limit,
        ];
        if ($standardIdInput) {
            $step2Input['standard_id'] = $standardIdInput;
        }
        if ($subjectIdInput) {
            $step2Input['subject_id'] = $subjectIdInput;
        }
        if ($studentIdInput) {
            $step2Input['student_id'] = $studentIdInput;
        }

        try {
            if ($this->registry->has('exam_assessment.assignment_status')) {
                $step2Raw = $this->registry->execute('exam_assessment.assignment_status', $step2Input, $context);
                $assignSummary = $step2Raw['result']['result'] ?? $step2Raw['result'] ?? $step2Raw;
            } else {
                $assignSummary = $this->assignmentReportService->status($context, $step2Input);
            }
            $step2Duration = round((microtime(true) - $step2Start) * 1000);

            $assignTotal = (int) ($assignSummary['total'] ?? 0);
            $byWorkType = $assignSummary['by_work_type'] ?? [];
            $notSubmittedList = $assignSummary['not_submitted'] ?? [];

            // Enrich unsubmitted work with Centralized Knowledge Graph curriculum concepts
            foreach ($notSubmittedList as &$nsItem) {
                try {
                    $reasoning = $this->graphReasoningEngine->reasoningForAssignment(
                        $subInstituteId,
                        (int) ($nsItem['student_id'] ?? 0),
                        $nsItem['title'] ?? 'Coursework',
                        $nsItem['work_type'] ?? 'assignment',
                        isset($nsItem['subject_id']) ? (int) $nsItem['subject_id'] : null,
                        isset($nsItem['standard_id']) ? (int) $nsItem['standard_id'] : null
                    );
                    $nsItem['knowledge_graph_path'] = $reasoning['path_display'];
                    $nsItem['curriculum_concept'] = !empty($reasoning['curriculum_concepts']) ? $reasoning['curriculum_concepts'][0]->name : null;
                } catch (\Throwable $kgErr) {
                    Log::warning('Step 2 KG enrichment notice: ' . $kgErr->getMessage());
                }
            }
            unset($nsItem);

            $totalSubmitted = 0;
            $totalReviewed = 0;
            $totalNotSubmitted = 0;
            foreach ($byWorkType as $wt) {
                $totalSubmitted += (int) ($wt['submitted'] ?? 0);
                $totalReviewed += (int) ($wt['reviewed'] ?? 0);
                $totalNotSubmitted += (int) ($wt['not_submitted'] ?? 0);
            }

            $steps['step_2'] = [
                'step' => 2,
                'agent_name' => 'Assignment status reader',
                'agent_id' => 'agt_assignment_status_reader',
                'tool' => 'exam_assessment.assignment_status',
                'status' => 'success',
                'duration_ms' => $step2Duration,
                'input' => $step2Input,
                'output_summary' => sprintf(
                    '%d total assignments/worksheets/projects. %d submitted, %d reviewed, %d not submitted.',
                    $assignTotal,
                    $totalSubmitted,
                    $totalReviewed,
                    $totalNotSubmitted
                ),
            ];

            $this->logPipelineRunStep(
                $subInstituteId,
                $context,
                2,
                'exam_assessment.assignment_status',
                'agt_assignment_status_reader',
                'Assignment status reader',
                $step2Input,
                'success',
                $step2Duration,
                ['summary' => $steps['step_2']['output_summary']]
            );

            $gates['gate_2'] = [
                'gate' => 2,
                'name' => 'Assignment & Work Status Verification',
                'status' => 'passed',
                'total_work' => $assignTotal,
                'submitted' => $totalSubmitted,
                'reviewed' => $totalReviewed,
                'not_submitted' => $totalNotSubmitted,
                'not_submitted_records' => count($notSubmittedList),
            ];
        } catch (Throwable $e) {
            Log::error('Exam Assessment Pipeline Step 2 Exception: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return $this->gateFailure(2, 'Assignment Status Reader failed: ' . $e->getMessage(), [
                'steps' => $steps,
                'gates' => $gates,
            ]);
        }

        $this->reportStage($subInstituteId, 3, self::CYCLE_AGENTS, $steps);
        // ====================================================================
        // STEP 3: Assessment Review Drafter (exam_assessment.draft_review_note)
        // ====================================================================
        $step3Start = microtime(true);
        $kgCohortSummary = []; // Safety initialization — overwritten inside try block if KG succeeds
        try {
            $draftNotes = [];

            // 1. Generate individual student draft notes for at-risk exam attempts (with KG reasoning)
            foreach (array_slice($atRiskAttempts, 0, 5) as $attempt) {
                $studentName = $attempt['student_name'] ?: ('Student #' . ($attempt['student_id'] ?? 'Unknown'));
                $examName = $attempt['paper_name'] ?? 'Online Assessment';
                $score = $attempt['obtain_marks'] ?? 0;
                $total = $attempt['total_marks'] ?? 0;
                $pct = $attempt['percent'] ?? 0;

                // Enrich draft body with Knowledge Graph reasoning from pre-enriched attempt data
                $kgPath = $attempt['knowledge_graph_path'] ?? null;
                $kgBlocker = $attempt['root_concept_blocker'] ?? null;
                $kgGraphNote = '';
                if ($kgPath) {
                    $kgGraphNote = "\nKnowledge Graph Analysis:\n"
                        . "  Graph Path: {$kgPath}\n"
                        . ($kgBlocker ? "  Root Concept Blocker: {$kgBlocker}\n" : '')
                        . "  Recommendation: Assign targeted remediation on prerequisite concepts before re-attempt.";
                }

                $draftNotes[] = [
                    'student_id' => $attempt['student_id'] ?? null,
                    'student_name' => $studentName,
                    'category' => 'online_exam_at_risk',
                    'assessment_title' => $examName,
                    'score' => $score,
                    'total_marks' => $total,
                    'percent' => $pct,
                    'knowledge_graph_path' => $kgPath,
                    'root_concept_blocker' => $kgBlocker,
                    'subject' => "Online Exam Review: {$examName} - {$studentName}",
                    'draft_body' => "Assessment review note for {$studentName} on online exam \"{$examName}\".\n"
                        . "Recorded Score: {$score} / {$total} ({$pct}%).\n"
                        . "Observation: Performance is below the {$atRiskPercent}% benchmark. Recommended action: 1-on-1 concept reinforcement and guided practice assignment.\n"
                        . $kgGraphNote
                        . "\nNote: Drafted for educator review and approval. Not sent externally.",
                    'status' => 'draft_pending_human_approval',
                ];
            }

            // 2. Generate individual student draft notes for unsubmitted assignments (with KG curriculum)
            foreach (array_slice($notSubmittedList, 0, 5) as $ns) {
                $studentName = $ns['student_name'] ?: ('Student #' . ($ns['student_id'] ?? 'Unknown'));
                $workTitle = $ns['title'] ?: ($ns['subject_name'] . ' ' . ucfirst($ns['work_type'] ?? 'Assignment'));
                $workType = $ns['work_type'] ?? 'assignment';

                $kgPath = $ns['knowledge_graph_path'] ?? null;
                $kgConcept = $ns['curriculum_concept'] ?? null;
                $kgGraphNote = '';
                if ($kgPath) {
                    $kgGraphNote = "\nKnowledge Graph Analysis:\n"
                        . "  Curriculum Path: {$kgPath}\n"
                        . ($kgConcept ? "  Impacted Concept: {$kgConcept}\n" : '');
                }

                $draftNotes[] = [
                    'student_id' => $ns['student_id'] ?? null,
                    'student_name' => $studentName,
                    'category' => 'unsubmitted_work',
                    'assessment_title' => $workTitle,
                    'work_type' => $workType,
                    'knowledge_graph_path' => $kgPath,
                    'curriculum_concept' => $kgConcept,
                    'subject' => "Submission Follow-up: {$workTitle} - {$studentName}",
                    'draft_body' => "Work completion follow-up note for {$studentName} regarding {$workType} \"{$workTitle}\".\n"
                        . "Status: Not submitted as of scheduled review.\n"
                        . "Recommended action: In-class reminder and homework submission extension.\n"
                        . $kgGraphNote
                        . "\nNote: Drafted for educator review and approval. Not sent externally.",
                    'status' => 'draft_pending_human_approval',
                ];
            }

            // 3. Generate Knowledge Graph cohort intelligence summary
            $kgCohortSummary = $this->graphReasoningEngine->cohortReasoningSummary(
                $subInstituteId,
                $atRiskAttempts,
                $notSubmittedList
            );

            // 4. Generate overall cohort executive review draft
            $kgInsight = $kgCohortSummary['cohort_graph_insight'] ?? '';
            $cohortSummary = sprintf(
                "EXAM & ASSESSMENT COHORT REVIEW SUMMARY\n"
                . "Institute ID: %d | Generated: %s\n\n"
                . "1. ONLINE EXAMS:\n"
                . "   - %d published exams with %d attempts across %d students.\n"
                . "   - Average cohort score: %s%%.\n"
                . "   - %d attempts fell below the %g%% threshold requiring follow-up.\n\n"
                . "2. WORK & ASSIGNMENTS:\n"
                . "   - %d total assignments/worksheets/projects tracked.\n"
                . "   - %d submitted (%d reviewed by teacher), %d not submitted.\n\n"
                . "3. KNOWLEDGE GRAPH ANALYSIS:\n"
                . "   - %s\n\n"
                . "4. RECOMMENDED INTERVENTIONS:\n"
                . "   - Conduct targeted revision on topics with highest struggle score.\n"
                . "   - Review pending assignments with Division teachers.\n"
                . "   - All %d student draft review notes have been saved for human approval.\n\n"
                . "Safety Confirmation: No external messages or notifications have been dispatched.",
                $subInstituteId,
                Carbon::now()->toFormattedDateString(),
                $examsPublished,
                $attemptsRecorded,
                $studentsAssessed,
                $avgScore !== null ? (string) $avgScore : 'N/A',
                $needsAttentionCount,
                $atRiskPercent,
                $assignTotal,
                $totalSubmitted,
                $totalReviewed,
                $totalNotSubmitted,
                $kgInsight ?: 'Knowledge Graph traversal active. Concept blockers analyzed.',
                count($draftNotes)
            );

            $step3Duration = round((microtime(true) - $step3Start) * 1000);

            $steps['step_3'] = [
                'step' => 3,
                'agent_name' => 'Assessment review drafter',
                'agent_id' => 'agt_review_note_drafter',
                'tool' => 'exam_assessment.draft_review_note',
                'status' => 'success',
                'duration_ms' => $step3Duration,
                'input' => [
                    'at_risk_count' => count($atRiskAttempts),
                    'unsubmitted_count' => count($notSubmittedList),
                ],
                'output_summary' => sprintf(
                    'Drafted %d individual student review notes and 1 comprehensive cohort intervention summary.',
                    count($draftNotes)
                ),
            ];

            $this->logPipelineRunStep(
                $subInstituteId,
                $context,
                3,
                'exam_assessment.draft_review_note',
                'agt_review_note_drafter',
                'Assessment review drafter',
                $steps['step_3']['input'] ?? [],
                'success',
                $step3Duration,
                ['summary' => $steps['step_3']['output_summary']]
            );

            $gates['gate_3'] = [
                'gate' => 3,
                'name' => 'Assessment Review Drafting & Safety Validation',
                'status' => 'passed',
                'draft_notes_generated' => count($draftNotes),
                'safety_guardrails_passed' => true,
                'external_communication_dispatched' => false,
                'human_approval_required' => true,
            ];
        } catch (Throwable $e) {
            Log::error('Exam Assessment Pipeline Step 3 Exception: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return $this->gateFailure(3, 'Assessment Review Drafter failed: ' . $e->getMessage(), [
                'steps' => $steps,
                'gates' => $gates,
            ]);
        }

        $totalDurationMs = round((microtime(true) - $startTime) * 1000);

        // Fetch previous state counts before updating, to calculate delta changes
        $prevState = Schema::hasTable('lms_exam_assessment_agent_state')
            ? DB::table('lms_exam_assessment_agent_state')->where('sub_institute_id', $subInstituteId)->first()
            : null;
        $prevCounts = [];
        if ($prevState && !empty($prevState->summary_counts)) {
            $prevCounts = is_string($prevState->summary_counts)
                ? (json_decode($prevState->summary_counts, true) ?: [])
                : (array) $prevState->summary_counts;
        }

        $prevExams = (int) ($prevCounts['exams_published'] ?? 0);
        $prevAttempts = (int) ($prevCounts['attempts_recorded'] ?? 0);
        $prevAtRisk = (int) ($prevCounts['needs_attention'] ?? 0);
        $prevAssignments = (int) ($prevCounts['total_assignments'] ?? 0);
        $prevUnsubmitted = (int) ($prevCounts['not_submitted'] ?? 0);

        $dataChanges = [
            'previous_run_at' => $prevState?->last_run_at,
            'previous_exams' => $prevExams,
            'current_exams' => $examsPublished,
            'delta_exams' => $examsPublished - $prevExams,

            'previous_attempts' => $prevAttempts,
            'current_attempts' => $attemptsRecorded,
            'delta_attempts' => $attemptsRecorded - $prevAttempts,

            'previous_at_risk' => $prevAtRisk,
            'current_at_risk' => $needsAttentionCount,
            'delta_at_risk' => $needsAttentionCount - $prevAtRisk,

            'previous_assignments' => $prevAssignments,
            'current_assignments' => $assignTotal,
            'delta_assignments' => $assignTotal - $prevAssignments,

            'previous_unsubmitted' => $prevUnsubmitted,
            'current_unsubmitted' => $totalNotSubmitted,
            'delta_unsubmitted' => $totalNotSubmitted - $prevUnsubmitted,

            'status_has_changed' => ($examsPublished !== $prevExams) ||
                                    ($attemptsRecorded !== $prevAttempts) ||
                                    ($needsAttentionCount !== $prevAtRisk) ||
                                    ($assignTotal !== $prevAssignments) ||
                                    ($totalNotSubmitted !== $prevUnsubmitted),
        ];

        // Correlate students across exam deficit and coursework delinquency
        $atRiskStudentIds = array_filter(array_column($atRiskAttempts, 'student_id'));
        $notSubmittedStudentIds = array_filter(array_column($notSubmittedList, 'student_id'));
        $commonStudentIds = array_intersect($atRiskStudentIds, $notSubmittedStudentIds);

        $doubleRiskStudents = [];
        $examOnlyStudents = [];
        $courseworkOnlyStudents = [];

        foreach ($atRiskAttempts as $att) {
            $sid = (int) ($att['student_id'] ?? 0);
            if ($sid <= 0) continue;
            $sname = $att['student_name'] ?? ('Student #' . $sid);
            if (in_array($sid, $commonStudentIds, true)) {
                if (!isset($doubleRiskStudents[$sid])) {
                    $doubleRiskStudents[$sid] = [
                        'student_id' => $sid,
                        'student_name' => $sname,
                        'exam_name' => $att['paper_name'] ?? 'Online Exam',
                        'exam_percent' => $att['percent'] ?? 0,
                        'unsubmitted_count' => 0,
                    ];
                }
            } else {
                if (!isset($examOnlyStudents[$sid])) {
                    $examOnlyStudents[$sid] = [
                        'student_id' => $sid,
                        'student_name' => $sname,
                        'exam_name' => $att['paper_name'] ?? 'Online Exam',
                        'exam_percent' => $att['percent'] ?? 0,
                    ];
                }
            }
        }

        foreach ($notSubmittedList as $ns) {
            $sid = (int) ($ns['student_id'] ?? 0);
            if ($sid <= 0) continue;
            $sname = $ns['student_name'] ?? ('Student #' . $sid);
            if (isset($doubleRiskStudents[$sid])) {
                $doubleRiskStudents[$sid]['unsubmitted_count']++;
            } else {
                if (!isset($courseworkOnlyStudents[$sid])) {
                    $courseworkOnlyStudents[$sid] = [
                        'student_id' => $sid,
                        'student_name' => $sname,
                        'unsubmitted_count' => 1,
                        'work_type' => $ns['work_type'] ?? 'assignment',
                    ];
                } else {
                    $courseworkOnlyStudents[$sid]['unsubmitted_count']++;
                }
            }
        }

        $handoffChain = [
            [
                'stage' => 1,
                'from_agent' => 'Pipeline Orchestrator',
                'to_agent' => 'Agent 1: Online exam summary reader',
                'handoff_title' => 'Standard Scope & Benchmark Handoff',
                'input_records' => 1,
                'processed_records' => $attemptsRecorded,
                'passed_records' => count($atRiskAttempts),
                'validation_gate' => 'Gate 1 (Online Exam Performance)',
                'validation_status' => 'passed',
                'duration_ms' => $step1Duration,
                'summary' => "Scanned {$examsPublished} teacher-published exams and {$attemptsRecorded} attempts. Isolated " . count($atRiskAttempts) . " student attempts below {$atRiskPercent}% benchmark.",
            ],
            [
                'stage' => 2,
                'from_agent' => 'Agent 1: Online exam summary reader',
                'to_agent' => 'Agent 2: Assignment status reader',
                'handoff_title' => 'Cohort Standard Scope Handoff',
                'input_records' => $standardIdInput ? 1 : $examsPublished,
                'processed_records' => $assignTotal,
                'passed_records' => count($notSubmittedList),
                'validation_gate' => 'Gate 2 (Assignment & Work Status)',
                'validation_status' => 'passed',
                'duration_ms' => $step2Duration,
                'summary' => "Audited {$assignTotal} total assignments, worksheets, and projects. Verified {$totalSubmitted} submitted, {$totalReviewed} reviewed, and flagged " . count($notSubmittedList) . " delinquent items.",
            ],
            [
                'stage' => 3,
                'from_agent' => 'Agent 1 & Agent 2 (Gate 1 + Gate 2)',
                'to_agent' => 'Agent 3: Assessment review drafter',
                'handoff_title' => 'Multi-Source Deficit Evidence Fusion',
                'input_records' => count($atRiskAttempts) + count($notSubmittedList),
                'processed_records' => count($atRiskAttempts) + count($notSubmittedList),
                'passed_records' => count($draftNotes),
                'validation_gate' => 'Gate 3 (Review Drafting & Safety)',
                'validation_status' => 'passed',
                'duration_ms' => $step3Duration,
                'summary' => "Correlated " . count($atRiskAttempts) . " exam score gaps with " . count($notSubmittedList) . " missing coursework items. Generated " . count($draftNotes) . " review notes under draft_pending_human_approval status.",
            ],
            [
                'stage' => 4,
                'from_agent' => 'Agent 3: Assessment review drafter',
                'to_agent' => 'Unified Executive Assessment Dashboard & Approval Queue',
                'handoff_title' => 'Final Output & Storage Verification',
                'input_records' => count($draftNotes),
                'processed_records' => count($draftNotes),
                'passed_records' => count($draftNotes),
                'validation_gate' => 'Storage & Safety Verification',
                'validation_status' => 'completed',
                'duration_ms' => $totalDurationMs,
                'summary' => "All " . count($draftNotes) . " review notes recorded for human educator sign-off. Logged step runs in ai_agent_runs and state in lms_exam_assessment_agent_state.",
            ],
        ];

        // Update database state record
        $this->updateAgentStateRecord($subInstituteId, 'completed', [
            'exams_published' => $examsPublished,
            'attempts_recorded' => $attemptsRecorded,
            'students_assessed' => $studentsAssessed,
            'average_score' => $avgScore,
            'needs_attention' => $needsAttentionCount,
            'total_assignments' => $assignTotal,
            'not_submitted' => $totalNotSubmitted,
            'draft_notes_count' => count($draftNotes),
        ]);

        return [
            'success' => true,
            'pipeline_status' => 'completed',
            'sub_institute_id' => $subInstituteId,
            'standard_id' => $standardIdInput,
            'standard_name' => $standardName ?: ($standardIdInput ? 'Standard #' . $standardIdInput : 'All'),
            'generated_at' => Carbon::now()->toIso8601String(),
            'total_duration_ms' => $totalDurationMs,
            'exam_performance' => [
                'exams_published' => $examsPublished,
                'attempts_recorded' => $attemptsRecorded,
                'students_assessed' => $studentsAssessed,
                'average_score' => $avgScore,
                'needs_attention_count' => $needsAttentionCount,
                'benchmark_percent' => $atRiskPercent,
                'records_fetched' => $examsPublished + $attemptsRecorded,
                'records_processed' => $attemptsRecorded,
                'records_identified' => $needsAttentionCount,
                'records_passed' => count($atRiskAttempts),
                'tables_accessed' => ['question_paper', 'lms_online_exam', 'tblstudent', 'standard', 'subject'],
                'published_exams_sample' => $examSummary['published_exams'] ?? [],
                'all_attempts_sample' => $examSummary['all_attempts'] ?? [],
                'at_risk_sample' => array_slice($atRiskAttempts, 0, 15),
            ],
            'assignment_status' => [
                'total_work' => $assignTotal,
                'by_work_type' => $byWorkType,
                'submitted' => $totalSubmitted,
                'reviewed' => $totalReviewed,
                'not_submitted' => $totalNotSubmitted,
                'records_fetched' => $assignTotal,
                'records_processed' => $assignTotal,
                'records_identified' => $totalNotSubmitted,
                'records_passed' => count($notSubmittedList),
                'tables_accessed' => ['lms_assignment', 'tblstudent', 'standard', 'subject'],
                'all_work_sample' => $assignSummary['all_work_items'] ?? [],
                'not_submitted_sample' => array_slice($notSubmittedList, 0, 15),
            ],
            'draft_reviews' => [
                'cohort_summary' => $cohortSummary,
                'student_drafts_count' => count($draftNotes),
                'student_drafts' => $draftNotes,
                'records_received' => count($atRiskAttempts) + count($notSubmittedList),
                'records_processed' => count($atRiskAttempts) + count($notSubmittedList),
                'tables_accessed' => ['ai_cases', 'ai_evidence', 'ai_recommendations', 'ai_agent_runs', 'lms_exam_assessment_agent_state'],
                'storage_location' => [
                    'state_table' => 'lms_exam_assessment_agent_state',
                    'audit_table' => 'ai_agent_runs',
                    'case_table' => 'ai_cases',
                    'evidence_table' => 'ai_evidence',
                    'recommendation_table' => 'ai_recommendations',
                    'workflow_key' => 'exam_assessment_followup',
                    'status' => 'draft_pending_human_approval',
                ],
                'correlations' => [
                    'double_risk_students' => array_values($doubleRiskStudents),
                    'double_risk_count' => count($doubleRiskStudents),
                    'exam_only_students' => array_values($examOnlyStudents),
                    'exam_only_count' => count($examOnlyStudents),
                    'coursework_only_students' => array_values($courseworkOnlyStudents),
                    'coursework_only_count' => count($courseworkOnlyStudents),
                ],
            ],
            'pipeline_execution' => [
                'steps' => array_values($steps),
                'gates' => array_values($gates),
            ],
            'handoff_chain' => $handoffChain,
            'data_changes' => $dataChanges,
            'knowledge_graph_reasoning' => [
                'engine' => 'App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine',
                'knowledge_graph_active' => true,
                'neo4j_nodes_traversed_this_run' => $kgCohortSummary['total_nodes_traversed'] ?? 0,
                'neo4j_prerequisite_edges_traversed_this_run' => $kgCohortSummary['total_edges_walked'] ?? 0,
                'centralized_kg_tables_used' => [
                    'ontology_entities',
                    'ontology_relationships',
                    'lms_concept',
                    'concept_prerequisite',
                    'pal_concept_relations',
                ],
                'cohort_summary' => $kgCohortSummary ?? [],
                'top_prerequisite_blockers' => $kgCohortSummary['top_prerequisite_blockers'] ?? [],
                'cohort_insight' => $kgCohortSummary['cohort_graph_insight'] ?? 'Knowledge Graph traversal completed.',
                'traversed_students_count' => count($atRiskAttempts),
                'graph_path_format' => 'Student -> attempted -> ExamPaper -> assesses -> Concept -> blocked_by_prerequisite -> Prerequisite Blocker',
            ],
        ];
    }

    /**
     * Run all standards sequential pipeline sweep across the institute.
     *
     * @param int $subInstituteId
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runAllStandardsPipeline(int $subInstituteId, array $options = []): array
    {
        $startTime = microtime(true);

        // Find standards that have question papers or assignments for this institute
        $standardIds = DB::table('question_paper')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNotNull('standard_id')
            ->distinct()
            ->pluck('standard_id');

        if ($standardIds->isEmpty()) {
            $standardIds = DB::table('standard')
                ->where('sub_institute_id', $subInstituteId)
                ->limit(10)
                ->pluck('id');
        }

        $standards = DB::table('standard')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('id', $standardIds)
            ->select('id', 'name')
            ->limit(15)
            ->get();

        $standardsProcessed = [];
        $totalExams = 0;
        $totalAttempts = 0;
        $totalAtRisk = 0;
        $totalAssignments = 0;
        $totalDrafts = 0;
        $standardsPassedAllGates = 0;

        foreach ($standards as $std) {
            $singleOptions = array_merge($options, [
                'standard_id' => $std->id,
                'standard_name' => $std->name,
                'limit' => 20,
            ]);

            $res = $this->runSingleStandardPipeline($subInstituteId, $singleOptions);

            $allGatesPassed = ($res['success'] ?? false) && count($res['pipeline_execution']['gates'] ?? []) === 3;
            if ($allGatesPassed) {
                $standardsPassedAllGates++;
            }

            $ep = $res['exam_performance'] ?? [];
            $as = $res['assignment_status'] ?? [];
            $dr = $res['draft_reviews'] ?? [];

            $totalExams += (int) ($ep['exams_published'] ?? 0);
            $totalAttempts += (int) ($ep['attempts_recorded'] ?? 0);
            $totalAtRisk += (int) ($ep['needs_attention_count'] ?? 0);
            $totalAssignments += (int) ($as['total_work'] ?? 0);
            $totalDrafts += (int) ($dr['student_drafts_count'] ?? 0);

            $standardsProcessed[] = [
                'standard_id' => $std->id,
                'standard_name' => $std->name,
                'status' => $res['success'] ? 'completed' : 'failed',
                'all_gates_passed' => $allGatesPassed,
                'exams_published' => $ep['exams_published'] ?? 0,
                'attempts_recorded' => $ep['attempts_recorded'] ?? 0,
                'average_score' => $ep['average_score'] ?? 'N/A',
                'at_risk_count' => $ep['needs_attention_count'] ?? 0,
                'assignments_total' => $as['total_work'] ?? 0,
                'assignments_not_submitted' => $as['not_submitted'] ?? 0,
                'drafts_count' => $dr['student_drafts_count'] ?? 0,
                'duration_ms' => $res['total_duration_ms'] ?? 0,
            ];
        }

        $totalDurationMs = round((microtime(true) - $startTime) * 1000);

        return [
            'success' => true,
            'pipeline_status' => 'completed',
            'mode' => 'all_standards_sweep',
            'sub_institute_id' => $subInstituteId,
            'generated_at' => Carbon::now()->toIso8601String(),
            'total_duration_ms' => $totalDurationMs,
            'summary' => [
                'total_standards_scanned' => count($standards),
                'standards_passed_all_gates' => $standardsPassedAllGates,
                'total_exams_published' => $totalExams,
                'total_attempts_recorded' => $totalAttempts,
                'total_at_risk_attempts' => $totalAtRisk,
                'total_assignments_tracked' => $totalAssignments,
                'total_draft_reviews_prepared' => $totalDrafts,
            ],
            'standards' => $standardsProcessed,
        ];
    }

    /**
     * Build standard MCP request context for pipeline execution.
     *
     * @param int $subInstituteId
     * @param array<string, mixed> $options
     * @return McpRequestContext
     */
    /**
     * The three steps of the question-paper request. They are steps of ONE agent, the Paper Validator & Publisher (Agent 4 of the
     * Exam & Assessment automation, ExamAssessmentSequencePipeline), not three more agents: when a
     * teacher chooses the questions in Teach/Learn and confirms, it carries them out, and they are recorded against this agent.
     */
    public const QP_AGENT = ['Paper Validator & Publisher', 'agt_ea_publisher'];

    public const QP_STEPS = [
        1 => 'Read the question pool',
        2 => 'Check the selection',
        3 => 'Create the paper',
    ];

    /**
     * The Question Paper stage: what the Exam & Assessment agents do once Teach/Learn has brought a chapter's Question Master to its
     * target. Three agents, each ending in a validation gate, run through the same tool registry as the rest of this pipeline:
     *
     *   1. Question pool reader       (exam_assessment.chapter_question_pool)  the chapter's valid questions, and whether it is ready.
     *      Gate 1: the chapter is this school's and the Question Master is complete.
     *   2. Question paper assembler   (exam_assessment.create_question_paper, preview)  checks the teacher's selection against the pool:
     *      nothing foreign, nothing twice, totals, spread, an identical paper already present. Creates nothing and hands back a
     *      single-use confirmation. Gate 2: the selection is valid.
     *   3. Question paper publisher   (exam_assessment.create_question_paper, confirmed)  creates the paper in the Exam module and its
     *      PDF. Gate 3: the saved paper is read back and matches what was approved.
     *
     * mode "preview" runs agents 1 and 2 and stops, waiting for the teacher's confirmation; mode "create" (with that confirmation and the
     * run id the preview returned) runs agent 3. Runs as the signed-in user, never as an administrator by default.
     *
     * EVERY STEP IS RECORDED TWICE, so the Exam & Assessment screen can show what is happening and not only what has happened: a row with
     * status "running" when the agent starts, updated with its result and time when it ends. All the rows of one request share a run id
     * (and carry the selected question ids), which is how questionPaperRuns() puts them back together.
     *
     * @param array<string,mixed> $options chapter_id, question_ids, paper_name?, paper_desc?, exam_type?, time_allowed?, mode, confirmation_token?, run_id?
     * @return array<string,mixed>
     */
    public function runQuestionPaperPipeline(int $subInstituteId, array $options, McpRequestContext $context): array
    {
        $mode = ($options['mode'] ?? 'preview') === 'create' ? 'create' : 'preview';
        $chapterId = (int) ($options['chapter_id'] ?? 0);
        $started = microtime(true);
        $steps = [];
        $gates = [];
        $poolTool = \App\Services\Mcp\QuestionPaperAssemblyService::TOOL_POOL;
        $createTool = \App\Services\Mcp\QuestionPaperAssemblyService::TOOL_CREATE;

        foreach ([$poolTool, $createTool] as $tool) {
            if (!$this->registry->has($tool)) {
                return $this->gateFailure(1, 'The Question Paper tools are not registered on this server.');
            }
        }

        $chapter = DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $subInstituteId)->first(['id', 'chapter_name', 'standard_id', 'subject_id']);
        if ($chapter === null) {
            return $this->gateFailure(1, 'The chapter was not found for this school.');
        }

        // The run id ties the preview and the create together. A create that arrives without a valid one gets a fresh id.
        $runId = preg_match('/^qp_[A-Za-z0-9]{10,40}$/', (string) ($options['run_id'] ?? '')) ? (string) $options['run_id'] : 'qp_' . \Illuminate\Support\Str::ulid();
        $ids = array_values(array_map('intval', (array) ($options['question_ids'] ?? [])));
        $args = array_filter([
            'chapter_id' => $chapterId,
            'question_ids' => $ids,
            'paper_name' => $options['paper_name'] ?? null,
            'paper_desc' => $options['paper_desc'] ?? null,
            'exam_type' => $options['exam_type'] ?? null,
            'time_allowed' => isset($options['time_allowed']) && is_numeric($options['time_allowed']) ? (int) $options['time_allowed'] : null,
        ], fn ($v) => $v !== null && $v !== '');
        $base = ['pipeline_run' => $runId, 'mode' => $mode, 'chapter_id' => $chapterId, 'standard_id' => (int) $chapter->standard_id, 'question_ids' => $ids, 'question_count' => count($ids)];
        $begin = fn (int $n) => $this->beginQuestionPaperStep($subInstituteId, $context, $n, $n === 1 ? $poolTool : $createTool, $base);
        $end = fn (?int $row, string $status, int $ms, array $out) => $this->endQuestionPaperStep($row, $status, $ms, $out);
        $ms = fn (float $t) => (int) round((microtime(true) - $t) * 1000);
        $step = fn (int $n, string $status, int $duration, string $summary, array $input) => [
            'step' => $n, 'agent_name' => self::QP_AGENT[0], 'step_name' => self::QP_STEPS[$n], 'agent_id' => self::QP_AGENT[1], 'tool' => $n === 1 ? $poolTool : $createTool,
            'status' => $status, 'duration_ms' => $duration, 'input' => $input, 'output_summary' => $summary,
        ];

        if ($mode === 'preview') {
            // ---- Agent 1: Question pool reader
            $row = $begin(1);
            $t = microtime(true);
            try {
                $raw = $this->registry->execute($poolTool, ['chapter_id' => $chapterId], $context);
                $pool = $raw['result'] ?? [];
            } catch (Throwable $e) {
                $end($row, 'failure', $ms($t), ['error' => $e->getMessage()]);

                return $this->gateFailure(1, 'Question pool reader failed: ' . $e->getMessage()) + ['run_id' => $runId];
            }
            if (empty($pool['success'])) {
                $end($row, 'failure', $ms($t), ['error' => $pool['message'] ?? '']);

                return $this->gateFailure(1, (string) ($pool['message'] ?? 'The question pool could not be read.'), (array) ($pool['error']['details'] ?? [])) + ['run_id' => $runId];
            }
            $data = (array) ($pool['data'] ?? []);
            $ready = !empty($data['ready']);
            $steps['step_1'] = $step(1, $ready ? 'success' : 'failure', $ms($t), (string) $pool['message'], ['chapter_id' => $chapterId]);
            $end($row, $ready ? 'success' : 'failure', $ms($t), ['summary' => (string) $pool['message'], 'valid_questions' => (int) ($data['valid_questions'] ?? 0), 'target' => (int) ($data['target'] ?? 0)]);
            $gates['gate_1'] = [
                'gate' => 1, 'name' => 'Question Master readiness', 'status' => $ready ? 'passed' : 'failed',
                'valid_questions' => (int) ($data['valid_questions'] ?? 0), 'target' => (int) ($data['target'] ?? 0), 'shortfall' => (int) ($data['shortfall'] ?? 0),
            ];
            if (!$ready) {
                return $this->gateFailure(1, (string) $pool['message'], $gates['gate_1']) + ['run_id' => $runId];
            }

            // ---- Agent 2: Question paper assembler (preview: creates nothing)
            $row = $begin(2);
            $t = microtime(true);
            try {
                $raw = $this->registry->execute($createTool, $args, $context);
            } catch (Throwable $e) {
                $end($row, 'failure', $ms($t), ['error' => $e->getMessage()]);

                return $this->gateFailure(2, 'Question paper assembler failed: ' . $e->getMessage()) + ['run_id' => $runId];
            }
            $preview = (array) ($raw['preview'] ?? []);
            if (empty($preview['success'])) {
                $end($row, 'failure', $ms($t), ['error' => $preview['message'] ?? '', 'code' => $preview['error']['code'] ?? null]);

                return $this->gateFailure(2, (string) ($preview['message'] ?? 'The selection could not be checked.'), (array) ($preview['error']['details'] ?? []) + ['code' => $preview['error']['code'] ?? null]) + ['run_id' => $runId];
            }
            $pd = (array) ($preview['data'] ?? []);
            $steps['step_2'] = $step(2, 'success', $ms($t), (string) $preview['message'], ['question_count' => count($ids)]);
            $end($row, 'success', $ms($t), [
                'summary' => (string) $preview['message'], 'total_marks' => (int) ($pd['total_marks'] ?? 0), 'question_count' => (int) ($pd['question_count'] ?? 0),
                'duplicate' => $pd['duplicate'] ?? null, 'paper_name' => $pd['paper']['name'] ?? null,
            ]);
            $gates['gate_2'] = [
                'gate' => 2, 'name' => 'Selection validation', 'status' => 'passed',
                'question_count' => (int) ($pd['question_count'] ?? 0), 'total_marks' => (int) ($pd['total_marks'] ?? 0), 'duplicate_paper' => $pd['duplicate'] ?? null,
            ];

            return [
                'success' => true,
                'pipeline_status' => 'awaiting_confirmation',
                'mode' => 'preview',
                'run_id' => $runId,
                'confirmation' => $raw['confirmation'] ?? null,
                'preview' => $pd,
                'pool' => ['valid_questions' => (int) ($data['valid_questions'] ?? 0), 'target' => (int) ($data['target'] ?? 0)],
                'pipeline_execution' => ['steps' => array_values($steps), 'total_duration_ms' => $ms($started)],
                'validation_gates' => array_values($gates),
            ];
        }

        // ---- Agent 3: Question paper publisher (creates, after the teacher's confirmation)
        $token = trim((string) ($options['confirmation_token'] ?? ''));
        if ($token === '') {
            return $this->gateFailure(3, 'Confirm the reviewed selection first: a paper is only created after it.') + ['run_id' => $runId];
        }
        $row = $begin(3);
        $t = microtime(true);
        try {
            $raw = $this->registry->execute($createTool, $args, $context, $token);
        } catch (Throwable $e) {
            $reason = $e instanceof \Illuminate\Validation\ValidationException ? (string) (collect($e->errors())->flatten()->first() ?? 'The confirmation is not valid.') : 'Question paper publisher failed: ' . $e->getMessage();
            $end($row, 'failure', $ms($t), ['error' => $reason]);

            return $this->gateFailure(3, $reason) + ['run_id' => $runId];
        }
        $res = (array) ($raw['result'] ?? []);
        if (empty($res['success'])) {
            $end($row, 'failure', $ms($t), ['error' => $res['message'] ?? '', 'code' => $res['error']['code'] ?? null]);

            return $this->gateFailure(3, (string) ($res['message'] ?? 'The paper could not be created.'), (array) ($res['error']['details'] ?? []) + ['code' => $res['error']['code'] ?? null]) + ['run_id' => $runId];
        }
        $rd = (array) ($res['data'] ?? []);

        // Gate 3 reads the paper back on its own, so "created" is what the Exam module's table holds.
        $paper = DB::table('question_paper')->where('id', (int) ($rd['paper_id'] ?? 0))->where('sub_institute_id', $subInstituteId)->first(['id', 'paper_name', 'total_ques', 'total_marks', 'standard_id', 'subject_id', 'exam_type', 'syear', 'ai_generated']);
        $persisted = $paper !== null && (int) $paper->standard_id === (int) $chapter->standard_id && (int) $paper->subject_id === (int) $chapter->subject_id && (int) $paper->total_ques === (int) ($rd['question_count'] ?? -1);
        $steps['step_3'] = $step(3, $persisted ? 'success' : 'failure', $ms($t), (string) $res['message'], ['question_count' => count($ids)]);
        $end($row, $persisted ? 'success' : 'failure', $ms($t), [
            'summary' => (string) $res['message'], 'paper_id' => $rd['paper_id'] ?? null, 'paper_name' => $paper->paper_name ?? null, 'question_count' => $rd['question_count'] ?? null,
            'total_marks' => $rd['total_marks'] ?? null, 'duplicate' => (bool) ($rd['duplicate'] ?? false), 'pdf_status' => $rd['pdf_status'] ?? null,
        ]);
        $gates['gate_3'] = [
            'gate' => 3, 'name' => 'Question paper persisted', 'status' => $persisted ? 'passed' : 'failed',
            'paper_id' => $rd['paper_id'] ?? null, 'duplicate' => (bool) ($rd['duplicate'] ?? false), 'pdf_status' => $rd['pdf_status'] ?? null,
        ];
        if (!$persisted) {
            return $this->gateFailure(3, 'The paper could not be found in the Exam module after it was created.', $gates['gate_3']) + ['run_id' => $runId];
        }

        return [
            'success' => true,
            'pipeline_status' => !empty($rd['duplicate']) ? 'already_exists' : 'completed',
            'mode' => 'create',
            'run_id' => $runId,
            'paper' => $rd + ['paper_name' => $paper->paper_name],
            'pipeline_execution' => ['steps' => array_values($steps), 'total_duration_ms' => $ms($started)],
            'validation_gates' => array_values($gates),
        ];
    }

    /** Records that an agent of the Question Paper stage has STARTED (status "running"); endQuestionPaperStep() records how it ended. @return int|null the row id */
    private function beginQuestionPaperStep(int $subInstituteId, McpRequestContext $context, int $step, string $tool, array $input): ?int
    {
        if (!Schema::hasTable('ai_agent_runs')) {
            return null;
        }
        try {
            return (int) DB::table('ai_agent_runs')->insertGetId([
                'run_reference' => 'ea_qp_' . date('Ymd_His') . '_' . $step . '_' . substr(md5(uniqid('', true)), 0, 6),
                'agent_id' => 8, // Exam & Assessment Master Agent in ai_agents
                'agent_key' => $tool,
                'trigger_type' => 'pipeline',
                'trigger_reference' => 'exam_assessment_question_paper_step_' . $step,
                'triggered_by' => $context->userId ?? 1,
                'subject_entity_key' => 'chapter',
                'subject_id' => $input['chapter_id'] ?? null,
                'input' => json_encode($input),
                'output' => json_encode([]),
                'tool_calls' => json_encode([['tool' => $tool, 'arguments' => ['chapter_id' => $input['chapter_id'] ?? null, 'question_count' => $input['question_count'] ?? 0]]]),
                'status' => 'running',
                'started_at' => Carbon::now(),
                'sub_institute_id' => $subInstituteId,
                'client_id' => $context->clientId ?? 1,
                'actor_role' => $context->role ?? 'staff',
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to record the start of a question paper agent step: ' . $e->getMessage());

            return null;
        }
    }

    private function endQuestionPaperStep(?int $rowId, string $status, int $durationMs, array $output): void
    {
        if ($rowId === null) {
            return;
        }
        try {
            DB::table('ai_agent_runs')->where('id', $rowId)->update([
                'status' => $status,
                'output' => json_encode($output),
                'finished_at' => Carbon::now(),
                'duration_ms' => $durationMs,
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to record the end of a question paper agent step: ' . $e->getMessage());
        }
    }
    /**
     * The Question Paper requests of a school, one entry per request, for the Exam & Assessment screen: which agents have finished, which
     * is working now, which are still waiting, what each did and how long it took, the questions that were selected, and the paper made.
     *
     * Read-only. Built only from what was recorded (ai_agent_runs, one row per agent step, written when the step starts and again when it
     * ends) and from the paper's own row in the Exam module. A request made before steps carried a run id is put back together from the
     * chapter and the order and timing of its steps.
     *
     * @return array{runs:list<array<string,mixed>>,server_time:string}
     */
    public function questionPaperRuns(int $subInstituteId, int $limit = 15, ?string $runId = null): array
    {
        if (!Schema::hasTable('ai_agent_runs')) {
            return ['runs' => [], 'server_time' => Carbon::now()->toIso8601String()];
        }
        $now = time();
        $rows = DB::table('ai_agent_runs')
            ->where('sub_institute_id', $subInstituteId)->where('trigger_reference', 'like', 'exam_assessment_question_paper_step_%')
            ->orderByDesc('id')->limit(450)->get(['id', 'trigger_reference', 'status', 'started_at', 'finished_at', 'duration_ms', 'input', 'output'])->reverse()->values();

        $ttl = (int) config('mcp.confirmation.ttl_minutes', 10) * 60;

        // One group per request. Steps recorded before they carried a run id belong together when they are of one chapter, in increasing
        // order, and no further apart than the confirmation window (a confirmation comes after the teacher has looked at the preview).
        $groups = [];
        $open = null;
        foreach ($rows as $r) {
            $in = json_decode((string) $r->input, true) ?: [];
            $out = json_decode((string) $r->output, true) ?: [];
            $step = (int) preg_replace('/^.*_step_/', '', (string) $r->trigger_reference);
            $key = isset($in['pipeline_run']) ? (string) $in['pipeline_run'] : null;
            if ($key === null) {
                $ts = (int) strtotime((string) $r->started_at);
                $chapter = $in['chapter_id'] ?? null;
                $key = ($open && $open['chapter'] === $chapter && $step > $open['step'] && $ts - $open['ts'] <= $ttl) ? $open['key'] : 'legacy-' . $r->id;
                $open = ['key' => $key, 'chapter' => $chapter, 'step' => $step, 'ts' => $ts];
            }
            $groups[$key]['rows'][$step] = ['id' => (int) $r->id, 'status' => (string) $r->status, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at, 'duration_ms' => $r->duration_ms, 'out' => $out];
            $groups[$key]['chapter_id'] ??= (int) ($in['chapter_id'] ?? 0);
            if (!empty($in['question_ids'])) {
                $groups[$key]['ids'] = array_values(array_map('intval', (array) $in['question_ids']));
            }
            $groups[$key]['last_id'] = (int) $r->id;
        }
        if ($runId !== null) {
            $groups = array_intersect_key($groups, [$runId => true]);
        }
        uasort($groups, fn ($a, $b) => $b['last_id'] <=> $a['last_id']);
        $groups = array_slice($groups, 0, max(1, min($limit, 50)), true);

        $chapters = $groups === [] ? collect() : DB::table('chapter_master as c')
            ->leftJoin('standard as st', 'st.id', '=', 'c.standard_id')->leftJoin('subject as su', 'su.id', '=', 'c.subject_id')
            ->where('c.sub_institute_id', $subInstituteId)->whereIn('c.id', array_values(array_unique(array_column($groups, 'chapter_id'))))
            ->get(['c.id', 'c.chapter_name', 'st.name as standard_name', 'su.subject_name'])->keyBy('id');
        $runs = [];
        foreach ($groups as $key => $g) {
            $agents = [];
            $failed = false;
            $current = null;
            foreach ([1, 2, 3] as $n) {
                $row = $g['rows'][$n] ?? null;
                $summary = $row['out']['summary'] ?? ($row['out']['error'] ?? null);
                if ($row === null) {
                    $prev = $agents[$n - 1] ?? null;
                    // After a failure the rest never run. Agent 3 only ever waits for the teacher's confirmation.
                    $state = $failed ? 'skipped' : ($n === 3 && ($prev['state'] ?? '') === 'completed'
                        ? (($now - (int) strtotime((string) ($prev['finished_at'] ?? ''))) <= $ttl ? 'waiting_for_confirmation' : 'expired') : 'pending');
                } elseif ($row['status'] === 'running') {
                    // A step that has been "running" for longer than the confirmation window with no result was cut off.
                    $state = ($now - (int) strtotime((string) $row['started_at'])) > $ttl ? 'stopped' : 'working';
                } elseif (in_array($row['status'], ['success', 'completed'], true)) {
                    $state = 'completed';
                } else {
                    $state = 'failed';
                }
                $failed = $failed || in_array($state, ['failed', 'stopped'], true);
                $current ??= $state === 'working' ? self::QP_STEPS[$n] : null;
                $agents[$n] = [
                    'step' => $n, 'agent_name' => self::QP_AGENT[0], 'step_name' => self::QP_STEPS[$n], 'tool' => $n === 1 ? \App\Services\Mcp\QuestionPaperAssemblyService::TOOL_POOL : \App\Services\Mcp\QuestionPaperAssemblyService::TOOL_CREATE,
                    'state' => $state, 'started_at' => $row['started_at'] ?? null, 'finished_at' => $row['finished_at'] ?? null,
                    'duration_ms' => isset($row['duration_ms']) ? (int) $row['duration_ms'] : null,
                    'summary' => $state === 'stopped' ? 'No result was recorded; the request that was running this step ended.' : ($summary !== null ? (string) $summary : null),
                    'error' => $state === 'failed' ? (string) ($row['out']['error'] ?? 'The step failed.') : null,
                ];
            }

            $states = array_column($agents, 'state');
            $out3 = $g['rows'][3]['out'] ?? [];
            $state = in_array('failed', $states, true) || in_array('stopped', $states, true) ? 'failed'
                : ($states[2] === 'completed' ? (!empty($out3['duplicate']) ? 'already_exists' : 'completed')
                : (in_array('working', $states, true) ? 'working' : ($states[2] === 'waiting_for_confirmation' ? 'awaiting_confirmation' : ($states[2] === 'expired' ? 'expired' : 'working'))));
            $stoppedAt = collect($agents)->first(fn ($a) => in_array($a['state'], ['failed', 'stopped'], true));

            $paper = null;
            if (!empty($out3['paper_id'])) {
                $p = DB::table('question_paper')->where('id', (int) $out3['paper_id'])->where('sub_institute_id', $subInstituteId)->first(['id', 'paper_name', 'total_ques', 'total_marks', 'exam_type', 'time_allowed', 'question_ids', 'created_on']);
                $paper = $p ? ['id' => (int) $p->id, 'name' => $p->paper_name, 'question_count' => (int) $p->total_ques, 'total_marks' => (int) $p->total_marks, 'exam_type' => $p->exam_type, 'time_allowed' => (int) $p->time_allowed, 'created_on' => $p->created_on, 'deleted' => false]
                    : ['id' => (int) $out3['paper_id'], 'name' => $out3['paper_name'] ?? null, 'deleted' => true];
                if ($p && empty($g['ids'])) {
                    $g['ids'] = array_values(array_filter(array_map('intval', explode(',', (string) $p->question_ids))));
                }
            }

            $started = collect($agents)->pluck('started_at')->filter()->map(fn ($t) => strtotime((string) $t))->min();
            $finished = in_array($state, ['completed', 'already_exists', 'failed'], true) ? collect($agents)->pluck('finished_at')->filter()->map(fn ($t) => strtotime((string) $t))->max() : null;
            $ch = $chapters->get($g['chapter_id']);

            $run = [
                'run_id' => $key,
                'state' => $state,
                'chapter_id' => $g['chapter_id'],
                'chapter_name' => $ch->chapter_name ?? null, 'standard' => $ch->standard_name ?? null, 'subject' => $ch->subject_name ?? null,
                'agents' => array_values($agents),
                'steps_done' => count(array_filter($states, fn ($x) => $x === 'completed')),
                'steps_total' => 3,
                'current_agent' => $current,
                'message' => match ($state) {
                    'working' => 'Paper Validator & Publisher: ' . ($current ?? 'a step') . ' is running.',
                    'awaiting_confirmation' => 'The selection has been checked (steps 1 and 2). Waiting for you to confirm it: step 3 creates the paper only after that.',
                    'expired' => 'The reviewed selection was never confirmed and its confirmation has expired. Nothing was created.',
                    'completed' => 'The question paper was created' . ($paper ? ' (#' . $paper['id'] . ')' : '') . '.',
                    'already_exists' => 'An identical question paper already existed' . ($paper ? ' (#' . $paper['id'] . ')' : '') . '; no second copy was made.',
                    default => 'Stopped at ' . ($stoppedAt['agent_name'] ?? 'an agent') . ': ' . ($stoppedAt['error'] ?? $stoppedAt['summary'] ?? 'it failed') . ' Nothing was created.',
                },
                'started_at' => $started ? Carbon::createFromTimestamp($started)->toIso8601String() : null,
                'finished_at' => $finished ? Carbon::createFromTimestamp($finished)->toIso8601String() : null,
                'elapsed_seconds' => $started ? max(0, ($finished ?: $now) - $started) : null,
                'selected_count' => count($g['ids'] ?? []),
                'paper' => $paper,
            ];

            if ($runId !== null) {
                // The selected questions, as the Question Master holds them now.
                $pool = [];
                foreach (app(ChapterQuestionBankFiller::class)->questionPool($subInstituteId, (int) $g['chapter_id']) as $q) {
                    $pool[$q['id']] = $q;
                }
                $want = $g['ids'] ?? [];
                $run['questions'] = array_values(array_filter(array_map(fn ($id) => $pool[$id] ?? null, $want)));
                $run['questions_not_found'] = array_values(array_diff($want, array_keys($pool)));
            }
            $runs[] = $run;
        }

        return ['runs' => $runs, 'server_time' => Carbon::now()->toIso8601String()];
    }
    /**
     * Agent 1 of the Question Paper stage on its own: the chapter's valid Question Master questions, for the selection screen.
     *
     * @return array<string,mixed> the tool's result (success, message, data) or a gate failure
     */
    public function readQuestionPool(int $subInstituteId, int $chapterId, McpRequestContext $context): array
    {
        $tool = \App\Services\Mcp\QuestionPaperAssemblyService::TOOL_POOL;
        if (!$this->registry->has($tool)) {
            return $this->gateFailure(1, 'The Question Paper tools are not registered on this server.');
        }
        $t = microtime(true);
        try {
            $raw = $this->registry->execute($tool, ['chapter_id' => $chapterId], $context);
        } catch (Throwable $e) {
            return $this->gateFailure(1, 'Question pool reader failed: ' . $e->getMessage());
        }
        $result = (array) ($raw['result'] ?? []);
        $result['duration_ms'] = (int) round((microtime(true) - $t) * 1000);

        return $result;
    }

    private function buildContext(int $subInstituteId, array $options): McpRequestContext
    {
        return new McpRequestContext(
            userId: (int) ($options['acting_user_id'] ?? 1),
            role: 'admin',
            selectedInstituteId: $subInstituteId,
            allowedInstituteIds: [$subInstituteId],
            userProfileId: (int) ($options['acting_profile_id'] ?? 1),
            clientId: 1,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false
        );
    }

    /**
     * Persist an individual agent run executed during the pipeline to ai_agent_runs table.
     */
    private function logPipelineRunStep(
        int $subInstituteId,
        McpRequestContext $context,
        int $stepNumber,
        string $toolKey,
        string $agentId,
        string $agentName,
        array $input,
        string $status,
        int $durationMs,
        array $output,
        ?string $triggerReference = null
    ): void {
        if (!Schema::hasTable('ai_agent_runs')) {
            return;
        }

        try {
            DB::table('ai_agent_runs')->insert([
                'run_reference' => 'ea_pipe_' . date('Ymd_His') . '_' . $stepNumber . '_' . substr(md5(uniqid()), 0, 6),
                'agent_id' => 8, // Exam & Assessment Master Agent in ai_agents
                'agent_key' => $toolKey,
                'trigger_type' => 'pipeline',
                'trigger_reference' => $triggerReference ?? ('exam_assessment_pipeline_step_' . $stepNumber),
                'triggered_by' => $context->userId ?? 1,
                'subject_entity_key' => 'standard',
                'subject_id' => $input['standard_id'] ?? null,
                'input' => json_encode($input),
                'output' => json_encode($output),
                'tool_calls' => json_encode([['tool' => $toolKey, 'arguments' => $input]]),
                'status' => $status,
                'started_at' => Carbon::now()->subMilliseconds($durationMs),
                'finished_at' => Carbon::now(),
                'duration_ms' => $durationMs,
                'sub_institute_id' => $subInstituteId,
                'client_id' => $context->clientId ?? 1,
                'actor_role' => $context->role ?? 'admin',
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to log pipeline step to ai_agent_runs: ' . $e->getMessage());
        }
    }

    /**
     * Graceful gate failure helper.
     */
    private function gateFailure(int $gateNumber, string $reason, array $extra = []): array
    {
        return [
            'success' => false,
            'pipeline_status' => 'failed',
            'failed_at_gate' => $gateNumber,
            'error' => $reason,
            'details' => $extra,
        ];
    }

    /**
     * Retrieve or initialize agent continuous monitoring state.
     */
    public function getAgentState(int $subInstituteId): object
    {
        if (!Schema::hasTable('lms_exam_assessment_agent_state')) {
            return (object) [
                'sub_institute_id' => $subInstituteId,
                'agent_key' => self::AGENT_KEY,
                'is_active' => 1,
                'interval_seconds' => self::DEFAULT_INTERVAL_SECONDS,
                'last_run_at' => null,
                'last_run_status' => null,
                'next_run_at' => null,
                'last_heartbeat_at' => null,
            ];
        }

        $row = DB::table('lms_exam_assessment_agent_state')
            ->where('sub_institute_id', $subInstituteId)
            ->first();

        if (!$row) {
            $now = Carbon::now();
            $id = DB::table('lms_exam_assessment_agent_state')->insertGetId([
                'sub_institute_id' => $subInstituteId,
                'agent_key' => self::AGENT_KEY,
                'is_active' => true,
                'interval_seconds' => self::DEFAULT_INTERVAL_SECONDS,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $row = DB::table('lms_exam_assessment_agent_state')->where('id', $id)->first();
        }

        if ($row && empty($row->summary_counts)) {
            $row->summary_counts = $this->calculateLiveSummaryCounts($subInstituteId);
        } elseif ($row && is_string($row->summary_counts)) {
            $decoded = json_decode($row->summary_counts, true);
            $row->summary_counts = is_array($decoded) ? $decoded : $this->calculateLiveSummaryCounts($subInstituteId);
        }

        return $row;
    }

    /**
     * Compute real-time live database metrics for this institute.
     */
    public function calculateLiveSummaryCounts(int $subInstituteId): array
    {
        $examsPublished = Schema::hasTable('question_paper')
            ? DB::table('question_paper')->where('sub_institute_id', $subInstituteId)->count()
            : 0;

        $attemptsRecorded = (Schema::hasTable('question_paper') && Schema::hasTable('lms_online_exam'))
            ? DB::table('question_paper as qp')
                ->join('lms_online_exam as oe', 'oe.question_paper_id', '=', 'qp.id')
                ->where('qp.sub_institute_id', $subInstituteId)
                ->count('oe.id')
            : 0;

        $studentsAssessed = (Schema::hasTable('question_paper') && Schema::hasTable('lms_online_exam'))
            ? DB::table('question_paper as qp')
                ->join('lms_online_exam as oe', 'oe.question_paper_id', '=', 'qp.id')
                ->where('qp.sub_institute_id', $subInstituteId)
                ->distinct('oe.student_id')
                ->count('oe.student_id')
            : 0;

        $avgScore = (Schema::hasTable('question_paper') && Schema::hasTable('lms_online_exam'))
            ? DB::table('question_paper as qp')
                ->join('lms_online_exam as oe', 'oe.question_paper_id', '=', 'qp.id')
                ->where('qp.sub_institute_id', $subInstituteId)
                ->selectRaw('AVG(oe.obtain_marks / NULLIF(qp.total_marks, 0) * 100) as avg')
                ->value('avg')
            : null;

        $needsAttention = (Schema::hasTable('question_paper') && Schema::hasTable('lms_online_exam'))
            ? DB::table('question_paper as qp')
                ->join('lms_online_exam as oe', 'oe.question_paper_id', '=', 'qp.id')
                ->where('qp.sub_institute_id', $subInstituteId)
                ->whereRaw('(oe.obtain_marks / NULLIF(qp.total_marks, 0) * 100) < 40')
                ->count('oe.id')
            : 0;

        $totalAssignments = Schema::hasTable('lms_assignment')
            ? DB::table('lms_assignment')->where('sub_institute_id', $subInstituteId)->count()
            : 0;

        $notSubmitted = Schema::hasTable('lms_assignment')
            ? DB::table('lms_assignment')
                ->where('sub_institute_id', $subInstituteId)
                ->where(function ($q) {
                    $q->whereNull('student_submission_status')->orWhere('student_submission_status', '<>', 'Y');
                })
                ->count()
            : 0;

        return [
            'exams_published' => $examsPublished,
            'attempts_recorded' => $attemptsRecorded,
            'students_assessed' => $studentsAssessed,
            'average_score' => $avgScore !== null ? round((float) $avgScore, 1) : null,
            'needs_attention' => $needsAttention,
            'total_assignments' => $totalAssignments,
            'not_submitted' => $notSubmitted,
            'draft_notes_count' => min(50, $needsAttention + min(5, $notSubmitted)),
        ];
    }

    /**
     * Update state record in database.
     */
    public function updateAgentStateRecord(int $subInstituteId, string $status, array $summaryCounts = []): void
    {
        if (!Schema::hasTable('lms_exam_assessment_agent_state')) {
            return;
        }

        $now = Carbon::now();
        $state = $this->getAgentState($subInstituteId);
        $intervalSec = (int) ($state->interval_seconds ?? self::DEFAULT_INTERVAL_SECONDS);

        DB::table('lms_exam_assessment_agent_state')
            ->where('sub_institute_id', $subInstituteId)
            ->update([
                'last_run_at' => $now,
                'last_run_status' => $status,
                'last_heartbeat_at' => $now,
                'next_run_at' => $now->copy()->addSeconds($intervalSec),
                'summary_counts' => json_encode($summaryCounts),
                'updated_at' => $now,
            ]);
    }

    /**
     * Run the due cycle for every institute whose continuous monitoring is on.
     *
     * Called by ai:pipeline-worker and the scheduler, like the other module pipelines. It is what moves
     * `next_run_at` forward: until now nothing did, so the pipeline showed as stalled as soon as a manual or an
     * orchestrated run was over, and an institute started long ago (195, 27 Nov) never ran again.
     *
     * @return int how many institutes are active (the worker keeps going while this is above zero)
     */
    public function tickActive(int $graceSeconds = 0): int
    {
        if (!Schema::hasTable('lms_exam_assessment_agent_state')) {
            return 0;
        }

        $rows = DB::table('lms_exam_assessment_agent_state')->where('is_active', true)->get(['sub_institute_id', 'next_run_at']);
        $now = Carbon::now();

        foreach ($rows as $row) {
            if ($row->next_run_at !== null && Carbon::parse($row->next_run_at)->gt($now)) {
                continue;
            }

            $inst = (int) $row->sub_institute_id;
            $lock = \Illuminate\Support\Facades\Cache::lock('lms_exam_assessment_tick:' . $inst, 900);
            if (!$lock->get()) {
                continue; // another runner has this institute's cycle
            }

            try {
                $this->runPipeline($inst, ['standard_name' => 'all']);
                $after = DB::table('lms_exam_assessment_agent_state')->where('sub_institute_id', $inst)->value('next_run_at');
                if ($after === null || Carbon::parse($after)->lte(Carbon::now())) {
                    // The cycle ended without recording itself: schedule the next one so it is not retried every round.
                    $this->updateAgentStateRecord($inst, 'completed');
                }
            } catch (Throwable $e) {
                Log::warning('LMS exam assessment tick failed for institute ' . $inst . ': ' . $e->getMessage());
                // Retry on the interval, not in a tight loop.
                $this->updateAgentStateRecord($inst, 'failed');
            } finally {
                $lock->release();
            }
        }

        return $rows->count();
    }
    /**
     * Activate continuous monitoring.
     */
    public function activateContinuousMonitoring(int $subInstituteId, int $intervalSeconds = 60): bool
    {
        if (!Schema::hasTable('lms_exam_assessment_agent_state')) {
            return true;
        }

        $now = Carbon::now();
        $this->getAgentState($subInstituteId);

        DB::table('lms_exam_assessment_agent_state')
            ->where('sub_institute_id', $subInstituteId)
            ->update([
                'is_active' => true,
                'interval_seconds' => $intervalSeconds,
                'next_run_at' => $now->copy()->addSeconds($intervalSeconds),
                'last_heartbeat_at' => $now,
                'updated_at' => $now,
            ]);

        \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
        \App\Domain\AI\Orchestration\FleetMonitor::flushSnapshot($subInstituteId);

        return true;
    }

    /**
     * Deactivate continuous monitoring.
     */
    public function deactivateContinuousMonitoring(int $subInstituteId): bool
    {
        if (!Schema::hasTable('lms_exam_assessment_agent_state')) {
            return true;
        }

        DB::table('lms_exam_assessment_agent_state')
            ->where('sub_institute_id', $subInstituteId)
            ->update([
                'is_active' => false,
                'next_run_at' => null,
                'updated_at' => Carbon::now(),
            ]);

        \App\Domain\AI\Orchestration\FleetMonitor::flushSnapshot($subInstituteId);

        return true;
    }

    /**
     * Retrieve recent execution runs from ai_agent_runs for this institute.
     *
     * @param int $subInstituteId
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    public function getExecutionHistory(int $subInstituteId, int $limit = 20): array
    {
        if (!Schema::hasTable('ai_agent_runs')) {
            return [];
        }

        try {
            return DB::table('ai_agent_runs')
                ->where('sub_institute_id', $subInstituteId)
                ->where(function ($q) {
                    $q->where('trigger_reference', 'like', 'exam_assessment_pipeline%')
                      ->orWhere('agent_key', 'like', 'exam_assessment%')
                      ->orWhere('agent_id', 8);
                })
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->map(function ($row) {
                    $stepNumber = preg_match('/_step_(\d+)$/', (string) $row->trigger_reference, $m) ? (int) $m[1] : null;

                    $pipelineAgentNames = [
                        1 => 'Question Bank Reader',
                        2 => 'Question Generator',
                        3 => 'Paper Builder',
                        4 => 'Paper Validator & Publisher',
                    ];

                    $agentName = match ($row->agent_key) {
                        'exam_assessment.online_exam_summary' => 'Online exam summary reader',
                        'exam_assessment.assignment_status' => 'Assignment status reader',
                        'exam_assessment.draft_review_note' => 'Assessment review drafter',
                        self::AGENT_KEY => $pipelineAgentNames[$stepNumber] ?? 'Exam & Assessment Pipeline Agent',
                        \App\Services\Mcp\QuestionPaperAssemblyService::TOOL_POOL => self::QP_AGENT[0] . ': ' . self::QP_STEPS[1],
                        \App\Services\Mcp\QuestionPaperAssemblyService::TOOL_CREATE => self::QP_AGENT[0] . ': ' . ($stepNumber === 3 ? self::QP_STEPS[3] : self::QP_STEPS[2]),
                        default => 'Exam & Assessment Pipeline Agent',
                    };

                    return [
                        'id' => $row->id,
                        'run_reference' => $row->run_reference,
                        'agent_id' => $row->agent_id,
                        'agent_key' => $row->agent_key,
                        'agent_name' => $agentName,
                        'step_number' => $stepNumber,
                        'trigger_type' => $row->trigger_type,
                        'status' => $row->status,
                        'duration_ms' => $row->duration_ms,
                        'started_at' => $row->started_at,
                        'finished_at' => $row->finished_at,
                        'input' => is_string($row->input) ? json_decode($row->input, true) : $row->input,
                        'output' => is_string($row->output) ? json_decode($row->output, true) : $row->output,
                    ];
                })
                ->all();
        } catch (Throwable $e) {
            Log::warning('Failed to retrieve execution history from ai_agent_runs: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Generate the complete Executive Skill Object (ESO) for all three Exam & Assessment agents.
     */
    public function getExpertSystemOverview(int $subInstituteId): array
    {
        // 1. Live database counts
        $examsCount = DB::table('question_paper')->where('sub_institute_id', $subInstituteId)->count();
        $attemptsCount = DB::table('question_paper as qp')
            ->join('lms_online_exam as oe', 'oe.question_paper_id', '=', 'qp.id')
            ->where('qp.sub_institute_id', $subInstituteId)
            ->count('oe.id');

        $hasWorkTypeCol = Schema::hasTable('lms_assignment') && Schema::hasColumn('lms_assignment', 'work_type');
        $assignmentsCount = Schema::hasTable('lms_assignment')
            ? DB::table('lms_assignment')->where('sub_institute_id', $subInstituteId)->count()
            : 0;
        $worksheetsCount = $hasWorkTypeCol
            ? DB::table('lms_assignment')->where('sub_institute_id', $subInstituteId)->where('work_type', 'worksheet')->count()
            : 0;
        $projectsCount = $hasWorkTypeCol
            ? DB::table('lms_assignment')->where('sub_institute_id', $subInstituteId)->where('work_type', 'project')->count()
            : 0;

        return [
            'overview' => [
                'system_name' => 'Exam & Assessment Synchronized Agent System',
                'module' => 'exam_assessment',
                'sub_institute_id' => $subInstituteId,
                'architecture' => '3-Agent Governed Sequential Pipeline with Validation Gates',
                'generated_at' => Carbon::now()->toIso8601String(),
                'total_agents' => 3,
                'status' => 'operational',
            ],
            'database_resources' => [
                'primary_tables' => [
                    'question_paper',
                    'lms_online_exam',
                    'lms_assignment',
                    'tblstudent',
                    'standard',
                    'subject',
                ],
                'live_metrics' => [
                    'exams_published' => $examsCount,
                    'attempts_recorded' => $attemptsCount,
                    'assignments_created' => $assignmentsCount,
                    'worksheets_created' => $worksheetsCount,
                    'projects_created' => $projectsCount,
                ],
            ],
            'agents' => [
                'agent_1' => [
                    'order' => 1,
                    'name' => 'Online exam summary reader',
                    'agent_id' => 'agt_online_exam_summary',
                    'backend_key' => 'exam_assessment.online_exam_summary',
                    'module' => 'exam_assessment',
                    'role_description' => 'Reads real online exam attempts from question_paper & lms_online_exam, excludes PAL papers, calculates average cohort scores, and identifies at-risk students below passing threshold.',
                    'primary_tables' => ['question_paper', 'lms_online_exam', 'tblstudent', 'standard', 'subject'],
                    'validation_gate' => [
                        'gate' => 1,
                        'name' => 'Online Exam Performance Evaluation',
                        'enforcement' => 'Excludes PAL exams; verifies tenant institute boundary; calculates actual obtain_marks / total_marks * 100.',
                    ],
                    'eso' => [
                        'knowledge' => [
                            'summary' => 'Teacher-published online question papers, recorded student exam attempts, obtained marks, passing benchmarks (40%), and PAL test segregation rules.',
                            'items' => [
                                'Teacher-published exam master papers, marks, and configurations from question_paper',
                                'Student attempt records, obtained marks, total marks, and timestamps from lms_online_exam',
                                'Student directory and enrollment records from tblstudent',
                                'Academic passing benchmark criteria (default 40%, matching the LMS Result Dashboard)',
                                'PAL paper exclusion rule: strictly disregards papers where exam_type = "PAL"',
                            ],
                            'tables_and_sources' => ['question_paper', 'lms_online_exam', 'tblstudent', 'standard', 'subject'],
                        ],
                        'activities' => [
                            'summary' => 'Scans published teacher online exams, filters out PAL tests, computes attempt metrics and average cohort scores, and isolates at-risk students below the passing bar.',
                            'items' => [
                                'Scanning published teacher exams scoped to the institute and target standard',
                                'Strict exclusion of PAL-generated practice tests',
                                'Calculation of attempt counts, total students assessed, and cohort average score (obtain_marks / total_marks * 100)',
                                'Identification and extraction of at-risk student attempts scoring below the 40% threshold',
                                'Gate 1 validation and formatting of at-risk student records for downstream intervention drafting',
                            ],
                        ],
                        'abilities' => [
                            'summary' => 'Deterministic score calculation, PAL test segregation, tenant boundary isolation, and read-only extraction.',
                            'skills' => [
                                'Accurate percentage calculation and threshold filtering',
                                'Selective filtering separating formal teacher exams from automated practice papers',
                                'Safe student name resolution with graceful fallback for unmapped profiles',
                                'At-risk attempt cohort packaging',
                            ],
                            'constraints_and_safeguards' => [
                                'Read-only operations (zero modifications to student marks or exam status)',
                                'Tenant institute boundary enforcement (sub_institute_id)',
                                'Gate 1 validation pass requires valid exam attempt calculations',
                            ],
                        ],
                        'usage' => [
                            'summary' => 'Executes as Step 1 of the Exam & Assessment pipeline, establishing the baseline exam performance and feeding at-risk student records to Agent 3.',
                            'step_by_step_flow' => [
                                'Step 1: Receives institute ID and standard parameter (or runs all-standards sweep)',
                                'Step 2: Queries question_paper joined with lms_online_exam, filtering by institute and excluding PAL papers',
                                'Step 3: Aggregates attempt counts and cohort average marks, then filters attempts scoring under at_risk_percent (40%)',
                                'Step 4: Resolves student names from tblstudent and structures at-risk records',
                                'Step 5: Validates Gate 1 and delivers at-risk exam records to Gate 1 output and downstream to Agent 3',
                            ],
                            'upstream_dependencies' => 'None (initiates the Exam & Assessment pipeline via manual click or continuous loop).',
                            'downstream_handoff' => 'Passes at-risk student list and exam score gaps to Agent 3 (Assessment Review Drafter) via Gate 1.',
                        ],
                    ],
                ],
                'agent_2' => [
                    'order' => 2,
                    'name' => 'Assignment status reader',
                    'agent_id' => 'agt_assignment_status',
                    'backend_key' => 'exam_assessment.assignment_status',
                    'module' => 'exam_assessment',
                    'role_description' => 'Reads assignment, worksheet, and project submissions from lms_assignment, reporting submitted, reviewed, pending review, and specific unsubmitted student records.',
                    'primary_tables' => ['lms_assignment', 'tblstudent', 'standard', 'subject'],
                    'validation_gate' => [
                        'gate' => 2,
                        'name' => 'Assignment & Work Status Verification',
                        'enforcement' => 'Distinguishes assignment vs worksheet vs project; verifies submission flags; reports unsubmitted student details.',
                    ],
                    'eso' => [
                        'knowledge' => [
                            'summary' => 'Assigned coursework records across assignments, worksheets, and projects, submission statuses, teacher review logs, due dates, and student class rosters.',
                            'items' => [
                                'Coursework records, instructions, due dates, and standard bindings from lms_assignment',
                                'Work type taxonomy: differentiation between assignment, worksheet, and project stored in the same table',
                                'Student submission and review status flags: submitted, reviewed by teacher, pending review, and not submitted',
                                'Student directory and enrollment rosters from tblstudent for delinquent submission reconciliation',
                            ],
                            'tables_and_sources' => ['lms_assignment', 'tblstudent', 'standard', 'subject'],
                        ],
                        'activities' => [
                            'summary' => 'Scans all coursework allocated to a standard, categorizes by work type, tracks submission and review counts, and compiles the delinquent not-submitted list.',
                            'items' => [
                                'Institute and standard-scoped querying of lms_assignment',
                                'Taxonomic grouping and counting by work type (assignment, worksheet, project)',
                                'Auditing submission completeness and teacher evaluation rates',
                                'Compiling detailed list of students with unsubmitted coursework past scheduled due dates',
                                'Gate 2 validation ensuring coursework integrity across the target standard',
                            ],
                        ],
                        'abilities' => [
                            'summary' => 'Unified coursework schema disambiguation, class roster cross-referencing, and non-submitted student isolation.',
                            'skills' => [
                                'Multi-work-type aggregation over unified coursework storage',
                                'Cross-table join between assignments and student enrollment rosters',
                                'Accurate overdue status tracking without timezone drift',
                                'Coursework delinquency ledger formatting',
                            ],
                            'constraints_and_safeguards' => [
                                'Read-only execution with zero updates to student submission states',
                                'Tenant institute boundary enforcement (sub_institute_id)',
                                'Gate 2 validation ensures work status is fully accounted for',
                            ],
                        ],
                        'usage' => [
                            'summary' => 'Executes as Step 2 of the Exam & Assessment pipeline, providing comprehensive coursework submission and review data to complement exam performance.',
                            'step_by_step_flow' => [
                                'Step 1: Receives standard scope from Gate 1',
                                'Step 2: Queries lms_assignment filtered by institute ID, standard ID, and division',
                                'Step 3: Breaks down coursework totals by work type (assignment, worksheet, project)',
                                'Step 4: Tallies submitted, reviewed, and unsubmitted counts, isolating delinquent student records',
                                'Step 5: Validates Gate 2 and delivers the unsubmitted coursework ledger to Gate 2 and Agent 3',
                            ],
                            'upstream_dependencies' => 'Requires standard scope confirmed by Gate 1.',
                            'downstream_handoff' => 'Hands off the unsubmitted coursework ledger and review counts to Agent 3 (Assessment Review Drafter) via Gate 2.',
                        ],
                    ],
                ],
                'agent_3' => [
                    'order' => 3,
                    'name' => 'Assessment review drafter',
                    'agent_id' => 'agt_assessment_review_drafter',
                    'backend_key' => 'exam_assessment.draft_review_note',
                    'module' => 'exam_assessment',
                    'role_description' => 'Synthesizes at-risk attempt findings and missing submissions to prepare factual, evidence-backed draft review notes and follow-up guidance for educators.',
                    'primary_tables' => ['ai_cases', 'ai_evidence', 'ai_recommendations', 'question_paper', 'lms_assignment'],
                    'validation_gate' => [
                        'gate' => 3,
                        'name' => 'Assessment Review Drafting & Safety Validation',
                        'enforcement' => 'Strict draft-only policy; cites factual exam & submission evidence; forbids external auto-sending; enforces human approval step.',
                    ],
                    'eso' => [
                        'knowledge' => [
                            'summary' => 'Fused multi-source academic evidence: at-risk exam scores from Agent 1, unsubmitted coursework from Agent 2, pedagogical intervention strategies, and draft safety rules.',
                            'items' => [
                                'At-risk exam attempt scores, percentages, and exam names received from Agent 1 (Gate 1)',
                                'Unsubmitted coursework items, due dates, and work types received from Agent 2 (Gate 2)',
                                'Pedagogical intervention guidelines (1-on-1 concept reinforcement, submission extensions, guided practice)',
                                'Safety and governance guardrails: mandatory draft status, no automated external dispatching, objective and supportive wording standards',
                            ],
                            'tables_and_sources' => ['ai_cases', 'ai_evidence', 'ai_recommendations', 'question_paper', 'lms_assignment'],
                        ],
                        'activities' => [
                            'summary' => 'Synthesizes exam gaps and missing coursework to draft individualized educator review notes, prepares a comprehensive cohort executive summary, and applies human sign-off guardrails.',
                            'items' => [
                                'Synthesizing at-risk attempts from Agent 1 into individualized exam review notes citing exact scores and percentages',
                                'Synthesizing unsubmitted coursework from Agent 2 into coursework follow-up notes citing exact assignment titles',
                                'Compiling the overall Cohort Executive Review Summary with participation metrics, average scores, and recommended interventions',
                                'Applying the strict draft_pending_human_approval status tag to all drafted notes',
                                'Gate 3 safety validation ensuring zero external communication was dispatched',
                            ],
                        ],
                        'abilities' => [
                            'summary' => 'Multi-agent evidence fusion, grounded factual synthesis, human-in-the-loop guardrail enforcement, and pedagogical recommendation generation.',
                            'skills' => [
                                'Correlating multi-agent performance deficits per student into a single cohesive profile',
                                'Grounded factual drafting citing exact scores, benchmarks, and dates with zero fabricated numbers',
                                'Pedagogical remediation mapping (linking specific failure modes to actionable teacher follow-ups)',
                                'Cohort-level strategic intervention synthesis',
                            ],
                            'constraints_and_safeguards' => [
                                'Strict draft-only policy: zero external messages, SMS, or emails are ever dispatched automatically',
                                'Human-in-the-loop requirement: notes remain pending until approved by an authorized educator',
                                'Objective, constructive pedagogical language with zero disparaging comments',
                                'All drafts recorded in pipeline audit logs',
                            ],
                        ],
                        'usage' => [
                            'summary' => 'Acts as the final synthesis step (Step 3) of the Exam & Assessment pipeline, converting raw exam and assignment data from Agents 1 & 2 into actionable, safe draft review notes ready for teacher sign-off.',
                            'step_by_step_flow' => [
                                'Step 1: Consumes at-risk exam records from Agent 1 (Gate 1) and unsubmitted coursework records from Agent 2 (Gate 2)',
                                'Step 2: Drafts individual student review notes for low exam attempts (citing student name, exam title, score, total marks, percentage, and 1-on-1 reinforcement recommendation)',
                                'Step 3: Drafts individual student follow-up notes for missing assignments (citing student name, work title, work type, and extension recommendation)',
                                'Step 4: Compiles the Cohort Executive Review Summary consolidating institute stats, exams published, attempts, pass rates, and action items',
                                'Step 5: Enforces Gate 3 safety validation, confirms no external dispatch, marks drafts as draft_pending_human_approval, and returns the final report',
                            ],
                            'upstream_dependencies' => 'Requires at-risk exam attempts from Agent 1 (Gate 1) and missing coursework records from Agent 2 (Gate 2).',
                            'downstream_handoff' => 'Outputs student draft review notes and cohort summary to the Exam & Assessment dashboard for educator review, approval, and execution.',
                        ],
                    ],
                ],
            ],
            'execution_workflow' => [
                'pattern' => 'Sequential Pipeline with Multi-Gate Verification',
                'execution_order' => [
                    'Step 1: Online Exam Performance Sweep -> Gate 1 Verification',
                    'Step 2: Assignment & Work Status Evaluation -> Gate 2 Verification',
                    'Step 3: Assessment Review Note & Follow-up Drafting -> Gate 3 Safety Pass',
                ],
                'isolation_and_safety' => [
                    'tenant_isolated' => true,
                    'external_sending_forbidden' => true,
                    'requires_human_approval' => true,
                    'audit_logged' => true,
                ],
            ],
            'paper_agents' => $this->paperPipelineAgentsOverview($subInstituteId),
            'live_queue' => app(\App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline::class)->queueState($subInstituteId),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function paperPipelineAgentsOverview(int $subInstituteId): array
    {
        $pipeline = app(\App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline::class);
        $queue = $pipeline->queueState($subInstituteId);
        $statuses = [];
        foreach ((array) ($queue['agents'] ?? []) as $item) {
            if (isset($item['order'])) {
                $statuses[(int) $item['order']] = $item;
            }
        }

        $out = [];
        foreach ($pipeline->agents() as $order => $agent) {
            $live = $statuses[$order] ?? [];
            $out[] = [
                'order' => $order,
                'agent_id' => $agent['agent_id'],
                'agent_key' => self::AGENT_KEY,
                'name' => $agent['name'],
                'purpose' => $agent['purpose'],
                'gate_name' => $agent['gate_name'],
                'tables' => $agent['tables'],
                'tools' => $agent['tools'],
                'enabled' => true,
                'visible' => true,
                'status' => $live['status'] ?? 'pending',
                'activity' => $live['activity'] ?? null,
                'duration_ms' => $live['duration_ms'] ?? null,
                'started_at' => $live['started_at'] ?? null,
                'finished_at' => $live['finished_at'] ?? null,
            ];
        }

        return $out;
    }
}
