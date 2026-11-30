<?php

namespace App\Services\AI\Exam;

use App\Domain\KnowledgeGraph\Academic\AcademicGraphService;
use App\Services\AI\Pipeline\Concerns\RecordsTraversal;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\AI\Pipeline\Weekday;
use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Exam (Institute ERP) — the continuous, sequential agent automation. Same engine and screen as Users / Attendance / Time Table.
 *
 * It reads ONLY the ERP exam module's data: the exams of the year (`result_create_exam`) with their types
 * (`result_exam_master`), the marks entered (`result_marks`) and their approval (`result_exam_approve`), the published
 * schedules (`exam_schedule`), and — as cross-references — the timetable, the subject allocation and the enrolment.
 * Nothing from the LMS online-exam / PAL side (question papers, online attempts, concepts) is read.
 *
 *   1 Exam Data Reader               — exams, types, marks entered, approval status, schedules, enrolled students
 *   2 Exam Knowledge Graph Analyst   — Examination / ExamSchedule / Subject / Student(ENROLLED_IN) nodes against the database
 *   3 Exam Validation Agent          — clashes, dates, timetable, results missing, entry completeness, approval, maximum marks, allocation
 *   4 Exam Performance Analyst       — subject-wise and standard-wise results, grades, score bands, students needing attention
 *   5 Exam Recommendation Agent      — corrections, results to enter, approvals, support. Nothing is changed or sent.
 *   6 Exam Summary Agent             — the report in plain language
 */
class ExamSequencePipeline extends ModuleAgentPipeline
{
    use RecordsTraversal;

    public const MAX_EXAMS = 5000;
    public const MAX_ISSUES = 1000;
    /** Marks entered for fewer than this share of the standard's enrolled students count as an incomplete entry. */
    public const ENTRY_COMPLETE_RATIO = 0.5;
    /** Fewest students before a subject can be called weak. */
    public const MIN_STUDENTS = 10;

    private const SEV = ['high' => 0, 'medium' => 1, 'low' => 2];
    private const ABSENT = "m.is_absent IS NOT NULL AND m.is_absent NOT IN ('', '0')";

    public function module(): string
    {
        return 'exam';
    }

    public function auditModule(): string
    {
        return 'exam_sequence';
    }

    protected function persistAgentKey(): ?string
    {
        return 'k12_exam';
    }

    protected function optionKeys(): array
    {
        return ['persist'];
    }

    /** The exam data is the thing being inspected: keep far more of each table than the default. */
    protected function auditRowCap(): int
    {
        return 300;
    }

    public function agents(): array
    {
        return [
            1 => [
                'order' => 1, 'name' => 'Exam Data Reader', 'agent_id' => 'agt_exam_data_reader', 'gate_name' => 'Exam register integrity',
                'purpose' => 'Reads this year\'s exams exactly as the Exam module holds them: which standard and subject, what type, the maximum marks, the date, how many marks have been entered and whether they are approved.',
                'tasks' => ['Read every exam of the academic year with its standard, subject, exam type, maximum marks and date.', 'Count the marks entered for each exam, the students marked and the absences.', 'Read the approval status of the marks entry and the published exam schedules.', 'Count the students enrolled in each standard.'],
                'tables' => ['result_create_exam', 'result_exam_master', 'result_marks', 'result_exam_approve', 'exam_schedule', 'tblstudent_enrollment', 'standard', 'subject'], 'graph' => [], 'tools' => [],
                'receives' => 'The institute and academic year from the signed-in session.',
                'produces' => 'The list of exams with their marks coverage and approval status, per-standard and per-type summaries, and the published schedules.',
                'stored' => 'Run state on the server for this run only; one stored step record.',
                'passes_to' => 'Agent 2 receives every exam (standard, subject, date) and the enrolment counts to check against the Knowledge Graph.',
                'validation' => ['Tenant is the signed-in institute', 'Academic year resolved from real exam rows', 'The register has exams', 'Per-standard counts add up to the exam count', 'Every exam was read'],
                'safeguards' => ['Read-only', 'Names come only from this institute\'s own tables'],
            ],
            2 => [
                'order' => 2, 'name' => 'Exam Knowledge Graph Analyst', 'agent_id' => 'agt_exam_kg_analyst', 'gate_name' => 'Knowledge Graph agreement',
                'purpose' => 'Checks that the Knowledge Graph knows the same exams, schedules, subjects and students as the database, and lists every relationship the graph is missing.',
                'tasks' => ['Read the year\'s Examination nodes and compare each with its exam in the database (standard, subject, date).', 'Check each examined subject is allocated to its standard in the graph.', 'Compare the number of published schedules and of enrolled students per standard with the graph.', 'Walk a sample standard through the graph service.'],
                'tables' => ['result_create_exam', 'exam_schedule', 'tblstudent_enrollment'],
                'graph' => ['(Standard)-[:HAS_EXAMINATION]->(Examination)', '(Standard)-[:HAS_EXAM_SCHEDULE]->(ExamSchedule)', '(Standard)-[:HAS_SUBJECT]->(Subject)', '(Student)-[:ENROLLED_IN]->(Standard)', 'GraphQueryService::traverse (standard → subject)'],
                'tools' => [],
                'receives' => 'Agent 1\'s exams, schedules and enrolment counts.',
                'produces' => 'For each standard, subject and exam: confirmed by the graph, differing, or missing.',
                'stored' => 'Run state on the server; one stored step record with every graph query and its row count.',
                'passes_to' => 'Agent 3 receives the exams together with what the graph confirmed and what it lacks.',
                'validation' => ['Every graph read was answered', 'Confirmed + missing equals the exams checked', 'Every graph query is bound to this institute'],
                'safeguards' => ['Read-only', 'A relationship that is not in the graph is reported missing, never assumed'],
            ],
            3 => [
                'order' => 3, 'name' => 'Exam Validation Agent', 'agent_id' => 'agt_exam_validator', 'gate_name' => 'Validation evidence',
                'purpose' => 'Checks the exam records for problems an administrator would otherwise find by hand: two exams on one day, wrong dates, results never entered, marks not approved, marks above the maximum.',
                'tasks' => ['Find a standard with two subjects examined on the same date (and recount it separately in SQL).', 'Find exams dated outside the academic year, or on a weekday the standard has no timetable.', 'Find past exams with no marks, marks entered for too few students, and marks not yet approved.', 'Find marks above the exam\'s maximum and examined subjects not allocated to the standard.'],
                'tables' => ['result_create_exam', 'result_marks', 'result_exam_approve', 'timetable', 'sub_std_map'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 2\'s exams and graph agreement.',
                'produces' => 'A ranked list of problems, each naming the standard, subject, exam and date; and what passed.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 4 receives the exams and the problems found.',
                'validation' => ['Clashes found in memory equal clashes counted in SQL', 'Problem totals reconcile', 'Every problem points at an exam that was read'],
                'safeguards' => ['Read-only', 'Problems are reported, never corrected'],
            ],
            4 => [
                'order' => 4, 'name' => 'Exam Performance Analyst', 'agent_id' => 'agt_exam_performance_analyst', 'gate_name' => 'Performance evidence',
                'purpose' => 'Turns the recorded marks into results an administrator can read: how each subject and standard performed, the grade and score spread, and which students need attention.',
                'tasks' => ['Compute average, pass rate, highest and lowest score for every standard and subject (absences are not counted as zero).', 'Summarise by standard and by exam type, and count the grades and score bands.', 'Find students whose average over two or more exams is below 40%.'],
                'tables' => ['result_marks', 'result_create_exam', 'tblstudent', 'tblstudent_enrollment'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 3\'s exams and problems.',
                'produces' => 'Subject-wise and standard-wise results, grade and score distribution, and the students needing attention.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 5 receives the weak subjects and the students needing attention, with Agent 3\'s problems.',
                'validation' => ['Per-subject marks add up to per-student marks', 'Grade counts add up to the marks analysed', 'Every marked student exists in this institute'],
                'safeguards' => ['Read-only', 'Absences are never averaged in as zero', 'Percentages are recomputed from marks ÷ the exam maximum because result_marks.per is not reliable', 'A mark describes one performance, not the child'],
            ],
            5 => [
                'order' => 5, 'name' => 'Exam Recommendation Agent', 'agent_id' => 'agt_exam_recommender', 'gate_name' => 'Recommendation safety',
                'purpose' => 'Turns the problems and results into a to-do list, and separates what needs a person\'s approval from what is only a suggestion. It never changes a record or sends a message.',
                'tasks' => ['For each upcoming exam clash, find free dates where the standard has classes and no other exam (re-checked in the database).', 'List the corrections, the results still to be entered and the marks waiting for approval.', 'Recommend support for weak subjects and for students needing attention.'],
                'tables' => ['result_create_exam', 'timetable'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 4\'s findings and Agent 3\'s problems.',
                'produces' => 'Recommendations, each marked with what has to be approved or done by a person, and the problems with no safe suggestion.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 6 receives the recommendations and the approvals still needed.',
                'validation' => ['Nothing was sent', 'No exam or mark was changed', 'Every suggested date is free in the database', 'Every problem has a recommendation or is listed unresolved'],
                'safeguards' => ['Preview only — official exam records are never modified'],
            ],
            6 => [
                'order' => 6, 'name' => 'Exam Summary Agent', 'agent_id' => 'agt_exam_summary', 'gate_name' => 'Report completeness',
                'purpose' => 'Writes the cycle report in plain language: what was checked, what is fine, what needs attention, how the exams performed and what happens next.',
                'tasks' => ['Compute coverage and the overall result from the earlier agents.', 'Count problems by type and severity.', 'List the graph queries made in the cycle.', 'Store the report and the cycle history.'],
                'tables' => [], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 5\'s recommendations and everything before it.',
                'produces' => 'The final exam report.',
                'stored' => 'One stored cycle report per run.',
                'passes_to' => 'End of cycle. A person reviews and approves; the next cycle starts on schedule.',
                'validation' => ['Problem totals reconcile with Agent 3', 'Recommendation totals reconcile with Agent 5', 'Nothing was written to exam records'],
                'safeguards' => ['Report only'],
            ],
        ];
    }

    // ───────────────────────── scope & live state ─────────────────────────

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        $has = fn (int $y) => DB::table('result_create_exam')->where('sub_institute_id', $inst)->where('syear', $y)->exists();

        if (! empty($options['academic_year']) && $has((int) $options['academic_year'])) {
            return ['year' => (int) $options['academic_year'], 'source' => 'request'];
        }
        if ($base->academicYear && $has($base->academicYear)) {
            return ['year' => $base->academicYear, 'source' => 'session'];
        }
        $latest = (int) DB::table('result_create_exam')->where('sub_institute_id', $inst)->max('syear');
        if ($latest) {
            return ['year' => $latest, 'source' => 'latest_recorded_exams'];
        }

        return ['year' => null, 'source' => 'unresolved', 'error' => 'this institute has no exams at all.'];
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        $scope = $this->resolveScope($inst, $base, $options);
        $live = [];
        if ($scope['year']) {
            $row = DB::table('result_create_exam')->where('sub_institute_id', $inst)->where('syear', $scope['year'])->selectRaw('COUNT(*) AS exams, COUNT(DISTINCT standard_id) AS standards')->first();
            $live = ['exams' => (int) $row->exams, 'standards' => (int) $row->standards];
        }

        return [
            'sub_institute_id' => $inst, 'academic_year' => $scope['year'], 'academic_year_source' => $scope['source'], 'live' => $live,
            'knowledge_graph' => app(AcademicGraphService::class)->ping(),
            'defaults' => [],
            'recent_runs' => $this->recentRuns($inst),
        ];
    }

    protected function execute(int $n, array $state, McpRequestContext $ctx): array
    {
        return match ($n) {
            1 => $this->agent1($state),
            2 => $this->agent2($state, $ctx),
            3 => $this->agent3($state),
            4 => $this->agent4($state),
            5 => $this->agent5($state),
            default => $this->agent6($state),
        };
    }

    // ───────────────────────── helpers ─────────────────────────

    private function stdLabel(array $lk, int $std): string
    {
        $n = $lk['standards'][$std] ?? null;

        return $n === null ? "Standard #{$std}" : (preg_match('/^(std|standard)\b/i', (string) $n) ? (string) $n : 'Standard ' . $n);
    }

    private function subLabel(array $lk, int $sub): string
    {
        return $lk['subjects'][$sub] ?? "Subject #{$sub}";
    }

    private function typeLabel(array $lk, int $t): string
    {
        return $lk['types'][$t] ?? "Exam type #{$t}";
    }

    /** "Unit Test 1" — the exam's own title, else its type. */
    private function examName(array $lk, array $e): string
    {
        return $e['title'] !== '' ? $e['title'] : $this->typeLabel($lk, $e['t']);
    }

    private function examLine(array $lk, array $e): string
    {
        return $this->stdLabel($lk, $e['s']) . ' · ' . $this->subLabel($lk, $e['u']) . ' · ' . $this->examName($lk, $e) . ($e['date'] ? ' · ' . $e['date'] : '');
    }

    /** An exam date belongs to the academic year when it falls in the year it starts or the next one. */
    private function inYear(?string $date, int $year): bool
    {
        if (! $date) {
            return false;
        }
        $y = (int) substr($date, 0, 4);

        return $y === $year || $y === $year + 1;
    }

    private function clip(array $rows, int $n = 300): array
    {
        return array_slice($rows, 0, $n);
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2), '0'), '.');
    }

    private function pct(float $v): string
    {
        return round($v, 1) . '%';
    }

    // ───────────────────────── Agent 1 — read ─────────────────────────

    private function agent1(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];

        $examTotal = (int) $this->sql('Exam count', ['result_create_exam'], fn () => DB::table('result_create_exam')->where('sub_institute_id', $inst)->where('syear', $year)->count());
        $rows = $this->sql('Exams of the year', ['result_create_exam'], fn () => DB::table('result_create_exam')->where('sub_institute_id', $inst)->where('syear', $year)
            ->orderBy('id')->limit(self::MAX_EXAMS)->get(['id', 'standard_id', 'subject_id', 'exam_id', 'term_id', 'title', 'points', 'exam_date']));
        $examIds = $rows->pluck('id')->all();

        $marks = $this->sql('Marks entered per exam', ['result_marks'], fn () => DB::table('result_marks as m')->where('m.sub_institute_id', $inst)->whereIn('m.exam_id', $examIds ?: [0])
            ->selectRaw('m.exam_id, COUNT(*) AS n, COUNT(DISTINCT m.student_id) AS st, SUM(CASE WHEN ' . self::ABSENT . ' THEN 1 ELSE 0 END) AS ab, MAX(m.points) AS mx')
            ->groupBy('m.exam_id')->get()->keyBy('exam_id'));
        $approval = $this->sql('Approval of the marks entry', ['result_exam_approve'], fn () => DB::table('result_exam_approve')->where('sub_institute_id', $inst)->whereIn('exam_id', $examIds ?: [0])
            ->selectRaw('exam_id, SUM(status = 1) AS approved, SUM(status = 0) AS pending')->groupBy('exam_id')->get()->keyBy('exam_id'));
        $col = fn (string $c) => array_values(array_unique(array_filter($rows->pluck($c)->map(fn ($v) => (int) $v)->all())));
        $types = $this->sql('Exam types', ['result_exam_master'], fn () => DB::table('result_exam_master')->where('SubInstituteId', $inst)->whereIn('Id', $col('exam_id') ?: [0])->pluck('ExamTitle', 'Id'));
        $standards = $this->sql('Standards', ['standard'], fn () => DB::table('standard')->where('sub_institute_id', $inst)->whereIn('id', $col('standard_id') ?: [0])->pluck('name', 'id'));
        $subjects = $this->sql('Subjects', ['subject'], fn () => DB::table('subject')->where('sub_institute_id', $inst)->whereIn('id', $col('subject_id') ?: [0])->pluck('subject_name', 'id'));
        $schedules = $this->sql('Published exam schedules', ['exam_schedule'], fn () => DB::table('exam_schedule')->where('sub_institute_id', $inst)->where('syear', $year)
            ->orderBy('date_')->limit(300)->get(['standard_id', 'title', 'date_', 'file_name']));
        $enrolled = $this->sql('Enrolled students per standard', ['tblstudent_enrollment'], fn () => DB::table('tblstudent_enrollment')->where('sub_institute_id', $inst)->where('syear', $year)->whereNull('end_date')
            ->whereIn('standard_id', $col('standard_id') ?: [0])->selectRaw('standard_id, COUNT(DISTINCT student_id) AS n')->groupBy('standard_id')->pluck('n', 'standard_id'));

        $exams = [];
        foreach ($rows as $r) {
            $m = $marks[$r->id] ?? null;
            $a = $approval[$r->id] ?? null;
            $exams[] = [
                'id' => (int) $r->id, 's' => (int) $r->standard_id, 'u' => (int) $r->subject_id, 't' => (int) $r->exam_id, 'title' => (string) $r->title,
                'pts' => (float) $r->points, 'date' => $r->exam_date ? (string) $r->exam_date : null, 'term' => (int) $r->term_id,
                'n' => $m ? (int) $m->n : 0, 'st' => $m ? (int) $m->st : 0, 'ab' => $m ? (int) $m->ab : 0, 'mx' => $m ? (float) $m->mx : 0.0,
                'ap' => $a ? (int) $a->approved : 0, 'pe' => $a ? (int) $a->pending : 0,
            ];
        }
        $lk = ['standards' => $standards->all(), 'subjects' => $subjects->all(), 'types' => $types->all(), 'enrolled' => $enrolled->all()];

        $withMarks = count(array_filter($exams, fn ($e) => $e['n'] > 0));
        $dated = count(array_filter($exams, fn ($e) => $e['date']));
        $usable = count(array_filter($exams, fn ($e) => $e['pts'] > 0 && $e['s'] > 0 && $e['u'] > 0));
        $marksTotal = array_sum(array_column($exams, 'n'));
        $absences = array_sum(array_column($exams, 'ab'));
        $pendingRows = array_sum(array_column($exams, 'pe'));
        $approvedRows = array_sum(array_column($exams, 'ap'));

        $examRows = [];
        foreach ($exams as $e) {
            $approvalText = $e['n'] === 0 ? 'no marks yet' : ($e['pe'] > 0 ? "waiting ({$e['pe']} division(s))" : ($e['ap'] > 0 ? 'approved' : 'no approval recorded'));
            $examRows[] = [
                'standard' => $this->stdLabel($lk, $e['s']), 'subject' => $this->subLabel($lk, $e['u']), 'type' => $this->typeLabel($lk, $e['t']), 'exam' => $e['title'] !== '' ? $e['title'] : '—',
                'maximum' => $this->num($e['pts']), 'date' => $e['date'] ?? 'no date', 'marks' => $e['n'], 'students' => $e['st'], 'absent' => $e['ab'], 'approval' => $approvalText, 'id' => '#' . $e['id'],
                '_o' => [$e['s'], $e['u'], $e['date'] ?? '9999'],
            ];
        }
        usort($examRows, fn ($a, $b) => $a['_o'] <=> $b['_o']);
        $examRows = array_map(function ($r) {
            unset($r['_o']);

            return $r;
        }, $examRows);

        $byStd = [];
        foreach ($exams as $e) {
            $byStd[$e['s']]['exams'] = ($byStd[$e['s']]['exams'] ?? 0) + 1;
            $byStd[$e['s']]['with'] = ($byStd[$e['s']]['with'] ?? 0) + ($e['n'] > 0 ? 1 : 0);
        }
        $schedByStd = [];
        foreach ($schedules as $s) {
            $schedByStd[(int) $s->standard_id] = ($schedByStd[(int) $s->standard_id] ?? 0) + 1;
        }
        $stdRows = [];
        foreach ($byStd as $s => $v) {
            $stdRows[] = ['standard' => $this->stdLabel($lk, $s), 'exams' => $v['exams'], 'with_marks' => $v['with'], 'without_marks' => $v['exams'] - $v['with'], 'students' => (int) ($lk['enrolled'][$s] ?? 0), 'schedule_files' => $schedByStd[$s] ?? 0];
        }
        usort($stdRows, fn ($a, $b) => $a['standard'] <=> $b['standard']);
        $byType = [];
        foreach ($exams as $e) {
            $label = $this->typeLabel($lk, $e['t']);
            $byType[$label]['exams'] = ($byType[$label]['exams'] ?? 0) + 1;
            $byType[$label]['with'] = ($byType[$label]['with'] ?? 0) + ($e['n'] > 0 ? 1 : 0);
        }
        $typeRows = [];
        foreach ($byType as $label => $v) {
            $typeRows[] = ['type' => $label, 'exams' => $v['exams'], 'with_marks' => $v['with']];
        }
        usort($typeRows, fn ($a, $b) => $b['exams'] <=> $a['exams']);
        $schedRows = array_map(fn ($s) => ['standard' => $this->stdLabel($lk, (int) $s->standard_id), 'title' => (string) $s->title, 'date' => $s->date_ ? (string) $s->date_ : '—', 'file' => (string) $s->file_name], $schedules->all());
        $stdSum = array_sum(array_column($stdRows, 'exams'));
        $noMarksRows = [];
        foreach ($exams as $e) {
            if ($e['n'] === 0) {
                $noMarksRows[] = ['standard' => $this->stdLabel($lk, $e['s']), 'subject' => $this->subLabel($lk, $e['u']), 'type' => $this->typeLabel($lk, $e['t']), 'exam' => $e['title'] !== '' ? $e['title'] : '—', 'date' => $e['date'] ?? 'no date', 'maximum' => $this->num($e['pts']), 'id' => '#' . $e['id'], '_o' => [$e['date'] ?? '9999', $e['s']]];
            }
        }
        usort($noMarksRows, fn ($a, $b) => $a['_o'] <=> $b['_o']);
        $noMarksRows = array_map(function ($r) {
            unset($r['_o']);

            return $r;
        }, $noMarksRows);

        return [
            'tool' => 'result_create_exam + result_marks + result_exam_approve + exam_schedule',
            'input' => ['academic_year' => $year],
            'summary' => ['exams' => $examTotal, 'exams_with_marks' => $withMarks, 'marks_entered' => $marksTotal, 'absences' => $absences],
            'records' => ['fetched' => $examTotal + $marksTotal, 'processed' => count($exams), 'produced' => $usable],
            'metrics' => [
                ['label' => 'Exams read', 'value' => $examTotal],
                ['label' => 'Standards with exams', 'value' => count($byStd)],
                ['label' => 'Exams with a date', 'value' => $dated . ' of ' . $examTotal],
                ['label' => 'Exams that already have marks', 'value' => $withMarks . ' of ' . $examTotal],
                ['label' => 'Marks entered (records)', 'value' => $marksTotal],
                ['label' => 'Absences recorded', 'value' => $absences],
                ['label' => 'Marks entries approved / waiting', 'value' => $approvedRows . ' / ' . $pendingRows],
                ['label' => 'Published exam schedules', 'value' => $schedules->count()],
                ['label' => 'Exams usable for analysis (standard, subject, maximum known)', 'value' => $usable],
                ['label' => 'Exams skipped for analysis', 'value' => $examTotal - $usable],
            ],
            'tables' => [
                $this->table('exams', 'Exams read — one row per exam (standard, subject, type, date, marks entered, approval)', [['standard', 'Standard'], ['subject', 'Subject'], ['type', 'Exam type'], ['exam', 'Exam name'], ['maximum', 'Maximum marks'], ['date', 'Date'], ['marks', 'Marks entered'], ['students', 'Students marked'], ['absent', 'Absent'], ['approval', 'Marks approval'], ['id', 'Exam record']], $this->clip($examRows), count($examRows), 'These are the exam records Agent 2 receives. Use the search box to find a standard, subject or date.', null, true),
                $this->table('by_standard', 'By standard — exams, marks entered and enrolled students', [['standard', 'Standard'], ['exams', 'Exams'], ['with_marks', 'With marks'], ['without_marks', 'Without marks'], ['students', 'Students enrolled'], ['schedule_files', 'Schedule files']], $stdRows, null, null, ['label' => 'standard', 'value' => 'exams', 'unit' => 'exams']),
                $this->table('by_type', 'By exam type', [['type', 'Exam type'], ['exams', 'Exams'], ['with_marks', 'With marks']], $typeRows, null, null, ['label' => 'type', 'value' => 'exams', 'unit' => 'exams']),
                $this->table('schedules', 'Published exam schedules', [['standard', 'Standard'], ['title', 'Schedule'], ['date', 'Date'], ['file', 'File']], $this->clip($schedRows), $schedules->count()),
                $this->table('no_marks', 'Exams with no marks entered yet — the records still to be filled', [['standard', 'Standard'], ['subject', 'Subject'], ['type', 'Exam type'], ['exam', 'Exam name'], ['date', 'Date'], ['maximum', 'Maximum marks'], ['id', 'Exam record']], $this->clip($noMarksRows), count($noMarksRows)),
            ],
            'findings' => array_values(array_filter([
                "{$examTotal} exam(s) are set up for {$year} across " . count($byStd) . " standard(s); {$withMarks} already have marks entered ({$marksTotal} marks, {$absences} absences).",
                $pendingRows > 0 ? "{$pendingRows} marks entr" . ($pendingRows === 1 ? 'y is' : 'ies are') . ' waiting for approval.' : null,
                $examTotal > count($exams) ? 'The register is larger than one cycle reads (' . self::MAX_EXAMS . ' exams).' : null,
            ])),
            'sources' => ['result_create_exam', 'result_exam_master', 'result_marks', 'result_exam_approve', 'exam_schedule', 'tblstudent_enrollment'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst} from the signed-in session."],
                'academic_year_resolved' => [(bool) $year, "Academic year {$year} ({$state['year_source']})."],
                'register_has_exams' => [$examTotal > 0, "{$examTotal} exam(s) in {$year}."],
                'standard_counts_reconcile' => [$stdSum === count($exams), "Per-standard exam counts add up to {$stdSum} of " . count($exams) . ' exams.'],
                'register_read_in_full' => [$examTotal === count($exams), count($exams) . " of {$examTotal} exams read."],
            ],
            'handoff' => ['exams_to_check' => [$exams !== [], count($exams) . ' exam(s) to check.']],
            'handoff_message' => count($exams) . ' exams (' . count($byStd) . ' standards, ' . $withMarks . ' with marks, ' . $schedules->count() . ' published schedules, enrolment of ' . array_sum($lk['enrolled']) . ' students) were handed to Agent 2, which checks them against the Knowledge Graph.',
            'stop' => $exams === [] ? "No exam exists for {$year}, so Agents 2–6 had nothing to do." : null,
            'final' => $exams === [] ? ['headline' => "No exam exists for {$year}.", 'next_action' => 'Create the exams first.'] : null,
            'data' => ['exams' => $exams, 'lk' => $lk, 'exam_total' => $examTotal, 'with_marks' => $withMarks, 'usable' => $usable, 'marks_total' => $marksTotal, 'absences' => $absences, 'pending_rows' => $pendingRows, 'schedule_count' => $schedules->count(), 'schedule_by_std' => $schedByStd],
        ];
    }

    // ───────────────────────── Agent 2 — Knowledge Graph ─────────────────────────

    private function agent2(array $state, McpRequestContext $ctx): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $exams = $state['data']['exams'];
        $lk = $state['data']['lk'];
        $g = app(AcademicGraphService::class);

        $gEx = $this->graph('Examinations of the year', '(Standard)-[:HAS_EXAMINATION]->(Examination)', fn () => [$g->examinations($inst, $year)], fn ($r) => count($r[0] ?? []));
        $gSch = $this->graph('Exam schedule nodes', '(Standard)-[:HAS_EXAM_SCHEDULE]->(ExamSchedule)', fn () => [$g->examScheduleCount($inst, $year)], fn ($r) => (int) ($r[0] ?? 0));
        $gSub = $this->graph('Subjects allocated to each standard', '(Standard)-[:HAS_SUBJECT]->(Subject)', fn () => [$g->standardSubjects($inst)], fn ($r) => array_sum(array_map('count', $r[0] ?? [])));
        $gStu = $this->graph('Students enrolled per standard', '(Student)-[:ENROLLED_IN]->(Standard)', fn () => [$g->studentsPerStandard($inst, $year)], fn ($r) => array_sum($r[0] ?? []));

        $sid = $exams[0]['s'] ?? 0;
        $trace = $sid ? $this->traversalEvidence('Sample traversal from ' . $this->stdLabel($lk, $sid), 'standard', $sid, ['subject'], $ctx, 50) : ['ok' => true, 'nodes' => 0, 'edges' => 0, 'sources' => [], 'error' => null];
        $okAll = $gEx['ok'] && $gSch['ok'] && $gSub['ok'] && $gStu['ok'];
        $graphEx = $gEx['rows'][0] ?? [];
        $stdSub = $gSub['rows'][0] ?? [];
        $graphStu = $gStu['rows'][0] ?? [];

        // Each exam against its Examination node.
        $missing = [];
        $differ = [];
        $present = 0;
        $perStd = [];
        foreach ($exams as $e) {
            $x = $graphEx[$e['id']] ?? null;
            $perStd[$e['s']]['sql'] = ($perStd[$e['s']]['sql'] ?? 0) + 1;
            if ($x === null) {
                $missing[] = $e['id'];
                $perStd[$e['s']]['missing'] = ($perStd[$e['s']]['missing'] ?? 0) + 1;
                continue;
            }
            $present++;
            $perStd[$e['s']]['graph'] = ($perStd[$e['s']]['graph'] ?? 0) + 1;
            if ($x['standard_id'] !== $e['s'] || $x['subject_id'] !== $e['u'] || ($x['exam_date'] ?? null) !== $e['date']) {
                $differ[] = $e['id'];
                $perStd[$e['s']]['differ'] = ($perStd[$e['s']]['differ'] ?? 0) + 1;
            }
        }
        $staleInGraph = count(array_diff(array_keys($graphEx), array_column($exams, 'id')));
        $detailRows = [];
        foreach ($exams as $e) {
            $x = $graphEx[$e['id']] ?? null;
            if ($x === null) {
                $detailRows[] = ['exam' => '#' . $e['id'], 'standard' => $this->stdLabel($lk, $e['s']), 'subject' => $this->subLabel($lk, $e['u']), 'date' => $e['date'] ?? 'no date', 'graph' => 'no Examination node', 'result' => 'missing from the graph'];
            } elseif ($x['standard_id'] !== $e['s'] || $x['subject_id'] !== $e['u'] || ($x['exam_date'] ?? null) !== $e['date']) {
                $detailRows[] = ['exam' => '#' . $e['id'], 'standard' => $this->stdLabel($lk, $e['s']), 'subject' => $this->subLabel($lk, $e['u']), 'date' => $e['date'] ?? 'no date', 'graph' => 'standard ' . ($x['standard_id'] ?? '—') . ', subject ' . ($x['subject_id'] ?? '—') . ', date ' . ($x['exam_date'] ?? '—'), 'result' => 'differs from the database'];
            }
        }

        // (standard, subject) of every exam against HAS_SUBJECT.
        $pairs = [];
        foreach ($exams as $e) {
            if ($e['s'] > 0 && $e['u'] > 0) {
                $pairs[$e['s'] . '|' . $e['u']] = ($pairs[$e['s'] . '|' . $e['u']] ?? 0) + 1;
            }
        }
        $missPairs = array_values(array_filter(array_keys($pairs), function ($k) use ($stdSub) {
            [$s, $u] = array_map('intval', explode('|', $k));

            return ! in_array($u, $stdSub[$s] ?? [], true);
        }));
        $pairRows = [];
        foreach ($pairs as $k => $n) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $pairRows[] = ['standard' => $this->stdLabel($lk, $s), 'subject' => $this->subLabel($lk, $u), 'exams' => $n, 'graph' => in_array($k, $missPairs, true) ? 'not allocated in the graph' : 'confirmed'];
        }
        usort($pairRows, fn ($a, $b) => ($b['graph'] !== 'confirmed') <=> ($a['graph'] !== 'confirmed') ?: $a['standard'] <=> $b['standard']);

        $examRows = [];
        foreach ($perStd as $s => $v) {
            $examRows[] = ['standard' => $this->stdLabel($lk, $s), 'database' => $v['sql'], 'in_graph' => $v['graph'] ?? 0, 'differ' => $v['differ'] ?? 0, 'missing' => $v['missing'] ?? 0, 'result' => (($v['missing'] ?? 0) + ($v['differ'] ?? 0)) === 0 ? 'agrees' : 'graph needs a refresh'];
        }
        usort($examRows, fn ($a, $b) => [$b['result'] !== 'agrees', $a['standard']] <=> [$a['result'] !== 'agrees', $b['standard']]);

        // Enrolment per standard: database vs graph.
        $stuRows = [];
        $stuAgree = 0;
        foreach (array_keys($perStd) as $s) {
            $sql = (int) ($lk['enrolled'][$s] ?? 0);
            $gr = (int) ($graphStu[$s] ?? 0);
            $agree = $sql === $gr;
            $stuAgree += $agree ? 1 : 0;
            $stuRows[] = ['standard' => $this->stdLabel($lk, $s), 'database' => $sql, 'graph' => $gr, 'result' => $agree ? 'agrees' : ($gr === 0 ? 'no students in the graph for this year' : 'counts differ')];
        }
        usort($stuRows, fn ($a, $b) => [$b['result'] !== 'agrees', $a['standard']] <=> [$a['result'] !== 'agrees', $b['standard']]);

        $schedSql = (int) $state['data']['schedule_count'];
        $schedGraph = (int) ($gSch['rows'][0] ?? 0);
        $used = [
            ['edge' => '(Standard)-[:HAS_EXAMINATION]->(Examination)', 'checked' => count($exams), 'confirmed' => $present - count($differ), 'purpose' => 'Is each exam in the graph with the same standard, subject and date?'],
            ['edge' => '(Standard)-[:HAS_SUBJECT]->(Subject)', 'checked' => count($pairs), 'confirmed' => count($pairs) - count($missPairs), 'purpose' => 'Is the examined subject allocated to that standard?'],
            ['edge' => '(Standard)-[:HAS_EXAM_SCHEDULE]->(ExamSchedule)', 'checked' => $schedSql, 'confirmed' => min($schedSql, $schedGraph), 'purpose' => 'Are the published schedules in the graph?'],
            ['edge' => '(Student)-[:ENROLLED_IN]->(Standard)', 'checked' => count($perStd), 'confirmed' => $stuAgree, 'purpose' => 'Does the graph enrol the same number of students per standard?'],
        ];
        $missRows = [];
        if ($missing !== []) {
            $missRows[] = ['relationship' => '(Standard)-[:HAS_EXAMINATION]->(Examination)', 'missing' => count($missing) . " exam(s) of {$year} have no Examination node", 'records' => count($missing)];
        }
        if ($differ !== []) {
            $missRows[] = ['relationship' => '(Standard)-[:HAS_EXAMINATION]->(Examination)', 'missing' => count($differ) . ' Examination node(s) differ from the database (standard, subject or date)', 'records' => count($differ)];
        }
        foreach (array_slice($missPairs, 0, 30) as $k) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $missRows[] = ['relationship' => '(Standard)-[:HAS_SUBJECT]->(Subject)', 'missing' => $this->stdLabel($lk, $s) . ' → ' . $this->subLabel($lk, $u), 'records' => $pairs[$k]];
        }
        if ($schedSql > $schedGraph) {
            $missRows[] = ['relationship' => '(Standard)-[:HAS_EXAM_SCHEDULE]->(ExamSchedule)', 'missing' => ($schedSql - $schedGraph) . " of {$schedSql} published schedule(s) are not in the graph", 'records' => $schedSql - $schedGraph];
        }
        $missNames = array_slice(array_map(fn ($r) => $r['standard'] . ' → ' . $r['subject'], array_filter($pairRows, fn ($r) => $r['graph'] !== 'confirmed')), 0, 3);

        return [
            'tool' => 'GraphQueryService + AcademicGraphService (Cypher, read-only)',
            'input' => ['exams' => count($exams), 'academic_year' => $year],
            'summary' => ['kg_ok' => $okAll, 'exams_in_graph' => $present, 'exams_missing_from_graph' => count($missing), 'exams_differing' => count($differ), 'traversal_nodes' => $trace['nodes'], 'traversal_edges' => $trace['edges']],
            'records' => ['fetched' => count($exams), 'processed' => count($exams) + count($pairs) + count($perStd), 'produced' => count($missRows)],
            'metrics' => [
                ['label' => 'Graph queries answered', 'value' => count(array_filter([$gEx, $gSch, $gSub, $gStu], fn ($x) => $x['ok'])) . ' of 4'],
                ['label' => 'Exams found in the graph', 'value' => $present . ' of ' . count($exams)],
                ['label' => 'Exams that agree with the database', 'value' => ($present - count($differ)) . ' of ' . count($exams)],
                ['label' => 'Exams missing from the graph', 'value' => count($missing)],
                ['label' => 'Exams that differ (standard, subject or date)', 'value' => count($differ)],
                ['label' => 'Examination nodes with no exam row', 'value' => $staleInGraph],
                ['label' => 'Standard–subject pairs confirmed', 'value' => (count($pairs) - count($missPairs)) . ' of ' . count($pairs)],
                ['label' => 'Standards whose student count agrees', 'value' => $stuAgree . ' of ' . count($perStd)],
                ['label' => 'Sample traversal', 'value' => $trace['nodes'] . ' nodes / ' . $trace['edges'] . ' edges'],
            ],
            'tables' => [
                $this->table('kg_used', 'What the Knowledge Graph was asked', [['edge', 'Relationship'], ['checked', 'Checked'], ['confirmed', 'Confirmed'], ['purpose', 'In plain words']], $used),
                $this->table('kg_exams', 'Exams: database vs graph, by standard', [['standard', 'Standard'], ['database', 'Exams in the database'], ['in_graph', 'Found in the graph'], ['differ', 'Differ'], ['missing', 'Missing'], ['result', 'Result']], $examRows),
                $this->table('kg_students', 'Enrolled students: database vs graph, by standard', [['standard', 'Standard'], ['database', 'Students in the database'], ['graph', 'Students in the graph'], ['result', 'Result']], $stuRows),
                $this->table('kg_pairs', 'Examined subjects: allocated to the standard in the graph?', [['standard', 'Standard'], ['subject', 'Subject'], ['exams', 'Exams'], ['graph', 'Graph says']], $this->clip($pairRows), count($pairRows), null, null, true),
                $this->table('kg_exam_detail', 'Exam records the graph is missing or has different — one row per exam', [['exam', 'Exam record'], ['standard', 'Standard'], ['subject', 'Subject'], ['date', 'Date (database)'], ['graph', 'What the graph holds'], ['result', 'Result']], $this->clip($detailRows), count($detailRows)),
                $this->table('kg_missing', 'What the graph is missing', [['relationship', 'Relationship'], ['missing', 'Missing'], ['records', 'Records']], $this->clip($missRows), count($missRows), 'Reported, not assumed: a missing edge may mean the graph has not been refreshed for this year, or that the record is wrong. Agent 3 checks the database. This is the graph agreement Agent 3 receives.', null, true),
            ],
            'findings' => array_values(array_filter([
                $okAll ? null : 'Part of the Knowledge Graph could not be read: ' . implode(' | ', array_filter([$gEx['error'], $gSch['error'], $gSub['error'], $gStu['error']])),
                count($missing) > 0 ? count($missing) . ' of ' . count($exams) . " exam(s) for {$year} are not in the graph yet; the graph has not been refreshed for them." : 'Every exam of the year is an Examination node in the graph.',
                $stuAgree < count($perStd) ? 'The graph\'s enrolled-student counts differ from the database for ' . (count($perStd) - $stuAgree) . ' standard(s).' : 'The graph enrols the same number of students as the database in every standard.',
                $trace['ok'] ? "The graph service walked {$trace['nodes']} node(s) and {$trace['edges']} edge(s) from " . $this->stdLabel($lk, $sid) . '.' : 'Sample traversal failed: ' . $trace['error'],
            ])),
            'sources' => ['Neo4j: Standard, Examination, ExamSchedule, Subject, Student', 'result_create_exam', 'exam_schedule', 'tblstudent_enrollment'],
            'gate_checks' => [
                'graph_queries_answered' => [$okAll, $okAll ? 'All four graph reads were answered.' : 'A graph read failed; see the technical trace.'],
                'tenant_bound' => [$inst > 0, "Every graph pattern binds sub_institute_id = {$inst} on each node; the graph service re-applies the caller's tenant on each hop."],
                'exams_reconcile' => [$present + count($missing) === count($exams), "{$present} found + " . count($missing) . ' missing = ' . count($exams) . ' exams.'],
            ],
            'handoff' => ['exams_and_graph' => [$exams !== [], count($exams) . ' exam(s) and the graph agreement.']],
            'handoff_message' => count($exams) . ' exams were handed to Agent 3 together with the graph\'s answer: ' . ($present - count($differ)) . ' of ' . count($exams) . ' exams agree, ' . count($missing) . ' are missing from the graph' . ($missNames ? '; subjects not allocated in the graph: ' . implode(', ', $missNames) . (count($missPairs) > 3 ? ', …' : '') : '') . '.',
            'data' => ['kg_pairs_missing' => $missPairs, 'kg_exam_missing' => count($missing), 'kg_exam_differ' => count($differ), 'kg_used' => $used],
        ];
    }

    // ───────────────────────── Agent 3 — validation ─────────────────────────

    private function agent3(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $exams = $state['data']['exams'];
        $lk = $state['data']['lk'];
        $today = Carbon::today()->toDateString();
        $kgMissing = array_flip($state['data']['kg_pairs_missing']);
        $issues = [];
        $add = function (array $i) use (&$issues) {
            $i['id'] = 'E' . (count($issues) + 1);
            $issues[] = $i;
        };

        // 1. Two subjects of one standard on one date (dates inside the academic year only).
        $byDay = [];
        foreach ($exams as $e) {
            if ($e['s'] > 0 && $e['u'] > 0 && $this->inYear($e['date'], $year)) {
                $byDay[$e['s'] . '|' . $e['date']][$e['u']][] = $e;
            }
        }
        $clashes = 0;
        foreach ($byDay as $k => $subs) {
            if (count($subs) < 2) {
                continue;
            }
            $clashes++;
            [$s, $date] = explode('|', $k, 2);
            $upcoming = $date >= $today;
            $add(['type' => 'exam_clash', 'severity' => $upcoming ? 'high' : 'low', 'standard_id' => (int) $s, 'date' => $date, 'upcoming' => $upcoming,
                'standard' => $this->stdLabel($lk, (int) $s), 'subject' => implode(', ', array_map(fn ($u) => $this->subLabel($lk, (int) $u), array_keys($subs))), 'when' => $date,
                'detail' => $this->stdLabel($lk, (int) $s) . ' has ' . count($subs) . " subjects examined on {$date}: " . implode(' and ', array_map(fn ($u) => $this->subLabel($lk, (int) $u), array_keys($subs))) . ($upcoming ? '. Students cannot sit both on one day.' : ' (a past date: confirm the record, it is not an upcoming clash).'),
                'refs' => array_merge(...array_map(fn ($list) => array_column($list, 'id'), array_values($subs)))]);
        }

        // 2. Dates outside the academic year, grouped per standard.
        $outside = [];
        foreach ($exams as $e) {
            if (! $this->inYear($e['date'], $year)) {
                $outside[$e['s']][] = $e;
            }
        }
        foreach ($outside as $s => $list) {
            $undated = count(array_filter($list, fn ($e) => ! $e['date']));
            $dates = array_values(array_unique(array_filter(array_column($list, 'date'))));
            sort($dates);
            $add(['type' => 'exam_date_outside_year', 'severity' => 'medium', 'standard_id' => (int) $s, 'standard' => $this->stdLabel($lk, (int) $s), 'subject' => 'several', 'when' => $dates ? $dates[0] . ($dates[count($dates) - 1] !== $dates[0] ? ' to ' . $dates[count($dates) - 1] : '') : 'no date',
                'detail' => count($list) . ' exam(s) of ' . $this->stdLabel($lk, (int) $s) . " are dated outside academic year {$year}" . ($dates ? ' (' . $dates[0] . ($dates[count($dates) - 1] !== $dates[0] ? ' to ' . $dates[count($dates) - 1] : '') . ')' : '') . ($undated ? ", {$undated} have no date" : '') . '. The date is probably carried over from an earlier year.',
                'refs' => array_column($list, 'id')]);
        }

        // 3. In-year exam on a weekday the standard has no timetable (database truth).
        $stdIds = array_values(array_unique(array_filter(array_column($exams, 's'))));
        $ttRows = $this->sql('Weekdays each standard has classes', ['timetable'], fn () => DB::table('timetable')->where('sub_institute_id', $inst)->where('syear', $year)->whereIn('standard_id', $stdIds ?: [0])->distinct()->get(['standard_id', 'week_day']));
        $ttDays = [];
        foreach ($ttRows as $r) {
            $c = Weekday::code($r->week_day);
            if ($c !== '') {
                $ttDays[(int) $r->standard_id][$c] = true;
            }
        }
        $offDay = [];
        $noTimetable = [];
        foreach ($exams as $e) {
            if (! $this->inYear($e['date'], $year) || $e['s'] <= 0) {
                continue;
            }
            if (empty($ttDays[$e['s']])) {
                $noTimetable[$e['s']] = true;
                continue;
            }
            $c = Weekday::fromDate($e['date']);
            if ($c !== '' && empty($ttDays[$e['s']][$c])) {
                $offDay[$e['s'] . '|' . $e['date']][] = $e;
            }
        }
        foreach ($offDay as $k => $list) {
            [$s, $date] = explode('|', $k, 2);
            $add(['type' => 'exam_on_non_teaching_day', 'severity' => $date >= $today ? 'medium' : 'low', 'standard_id' => (int) $s, 'standard' => $this->stdLabel($lk, (int) $s), 'subject' => implode(', ', array_unique(array_map(fn ($e) => $this->subLabel($lk, $e['u']), $list))), 'when' => $date,
                'detail' => count($list) . ' exam(s) of ' . $this->stdLabel($lk, (int) $s) . " fall on {$date}, a " . Weekday::name(Weekday::fromDate($date)) . ', when the standard has no timetable.', 'refs' => array_column($list, 'id')]);
        }

        // 4. Results never entered, entered for too few students, entered but not approved, above the maximum.
        $noMarks = [];
        $thin = [];
        $unapproved = [];
        $above = [];
        foreach ($exams as $e) {
            $past = $this->inYear($e['date'], $year) && $e['date'] < $today;
            if ($past && $e['n'] === 0) {
                $noMarks[$e['s'] . '|' . $e['u']][] = $e;
            }
            $enr = (int) ($lk['enrolled'][$e['s']] ?? 0);
            if ($e['n'] > 0 && $enr > 0 && $e['st'] < $enr * self::ENTRY_COMPLETE_RATIO) {
                $thin[$e['s'] . '|' . $e['u']][] = $e;
            }
            if ($e['n'] > 0 && $e['pe'] > 0) {
                $unapproved[$e['s'] . '|' . $e['u']][] = $e;
            }
            if ($e['pts'] > 0 && $e['mx'] > $e['pts'] + 0.001) {
                $above[] = $e;
            }
        }
        foreach ($noMarks as $k => $list) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $add(['type' => 'exam_without_marks', 'severity' => 'medium', 'standard_id' => $s, 'standard' => $this->stdLabel($lk, $s), 'subject' => $this->subLabel($lk, $u), 'when' => $list[0]['date'],
                'detail' => count($list) . ' past exam(s) of ' . $this->stdLabel($lk, $s) . ' · ' . $this->subLabel($lk, $u) . ' have no marks entered yet: ' . implode(', ', array_slice(array_map(fn ($e) => $this->examName($lk, $e) . ' (' . $e['date'] . ')', $list), 0, 3)) . (count($list) > 3 ? ', …' : '') . '.', 'refs' => array_column($list, 'id')]);
        }
        foreach ($thin as $k => $list) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $enr = (int) ($lk['enrolled'][$s] ?? 0);
            $add(['type' => 'marks_entry_incomplete', 'severity' => 'medium', 'standard_id' => $s, 'standard' => $this->stdLabel($lk, $s), 'subject' => $this->subLabel($lk, $u), 'when' => $list[0]['date'] ?? '—',
                'detail' => 'Marks for ' . $this->stdLabel($lk, $s) . ' · ' . $this->subLabel($lk, $u) . ' were entered for only ' . max(array_column($list, 'st')) . " of {$enr} enrolled students (exam: " . $this->examName($lk, $list[0]) . '). Marks entry looks unfinished.', 'refs' => array_column($list, 'id')]);
        }
        foreach ($unapproved as $k => $list) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $add(['type' => 'marks_not_approved', 'severity' => 'medium', 'standard_id' => $s, 'standard' => $this->stdLabel($lk, $s), 'subject' => $this->subLabel($lk, $u), 'when' => $list[0]['date'] ?? '—',
                'detail' => 'Marks of ' . $this->stdLabel($lk, $s) . ' · ' . $this->subLabel($lk, $u) . ' (' . count($list) . ' exam(s), ' . array_sum(array_column($list, 'pe')) . ' division entr' . (array_sum(array_column($list, 'pe')) === 1 ? 'y' : 'ies') . ') are entered but still waiting for approval. A person with the right must approve them.', 'refs' => array_column($list, 'id')]);
        }
        foreach ($above as $e) {
            $add(['type' => 'marks_above_maximum', 'severity' => 'high', 'standard_id' => $e['s'], 'standard' => $this->stdLabel($lk, $e['s']), 'subject' => $this->subLabel($lk, $e['u']), 'when' => $e['date'] ?? '—',
                'detail' => $this->examLine($lk, $e) . ': a recorded mark of ' . $this->num($e['mx']) . ' is above the maximum ' . $this->num($e['pts']) . '.', 'refs' => [$e['id']]]);
        }

        // 5. Examined subject not allocated to the standard — database truth first, graph as second opinion.
        $alloc = $this->sql('Subject allocation (sub_std_map)', ['sub_std_map'], fn () => DB::table('sub_std_map')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereIn('standard_id', $stdIds ?: [0])->get(['standard_id', 'subject_id']));
        $allocated = [];
        foreach ($alloc as $r) {
            $allocated[(int) $r->standard_id . '|' . (int) $r->subject_id] = true;
        }
        $unalloc = [];
        $graphOnly = 0;
        foreach ($exams as $e) {
            if ($e['s'] > 0 && $e['u'] > 0) {
                $k = $e['s'] . '|' . $e['u'];
                if (! isset($allocated[$k])) {
                    $unalloc[$e['s']][$e['u']][] = $e;
                } elseif (isset($kgMissing[$k])) {
                    $graphOnly++;
                }
            }
        }
        foreach ($unalloc as $s => $subs) {
            $names = array_map(fn ($u) => $this->subLabel($lk, (int) $u), array_keys($subs));
            $inGraph = count(array_filter(array_keys($subs), fn ($u) => ! isset($kgMissing[$s . '|' . $u])));
            $add(['type' => 'exam_subject_not_allocated', 'severity' => 'medium', 'standard_id' => (int) $s, 'standard' => $this->stdLabel($lk, (int) $s), 'subject' => implode(', ', array_slice($names, 0, 4)) . (count($names) > 4 ? ', …' : ''), 'when' => '—',
                'detail' => count($subs) . ' subject(s) examined for ' . $this->stdLabel($lk, (int) $s) . ' are not allocated to it in the subject-standard map (' . implode(', ', array_slice($names, 0, 6)) . (count($names) > 6 ? ', …' : '') . ')' . ($inGraph === 0 ? '; the graph does not allocate them either.' : "; the graph does allocate {$inGraph} of them."),
                'refs' => array_merge(...array_map(fn ($list) => array_column($list, 'id'), array_values($subs)))]);
        }

        // Independent re-check of the clash count in SQL.
        $sqlClashes = $this->sql('Exam clashes re-counted in SQL', ['result_create_exam'], fn () => DB::table('result_create_exam')->where('sub_institute_id', $inst)->where('syear', $year)
            ->where('standard_id', '>', 0)->where('subject_id', '>', 0)->whereNotNull('exam_date')->whereBetween('exam_date', ["{$year}-01-01", ($year + 1) . '-12-31'])
            ->groupBy('standard_id', 'exam_date')->havingRaw('COUNT(DISTINCT subject_id) > 1')->selectRaw('standard_id, exam_date')->get());
        $sqlClashCount = count($sqlClashes);
        $this->note('Clash cross-check', "In memory: {$clashes} clash day(s). SQL re-count: {$sqlClashCount}.", $clashes === $sqlClashCount);

        $known = array_flip(array_column($exams, 'id'));
        $dangling = 0;
        $badExams = [];
        foreach ($issues as $i) {
            foreach ($i['refs'] as $r) {
                $dangling += isset($known[$r]) ? 0 : 1;
                $badExams[$r] = true;
            }
        }
        $failedExams = count($badExams);

        usort($issues, fn ($a, $b) => [self::SEV[$a['severity']], $a['type']] <=> [self::SEV[$b['severity']], $b['type']]);
        $total = count($issues);
        $byType = [];
        $bySev = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($issues as $i) {
            $byType[$i['type']] = ($byType[$i['type']] ?? 0) + 1;
            $bySev[$i['severity']]++;
        }
        $kept = array_slice($issues, 0, self::MAX_ISSUES);
        $labels = [
            'exam_clash' => 'Two subjects on one date', 'exam_date_outside_year' => 'Exam dated outside the academic year', 'exam_on_non_teaching_day' => 'Exam on a day the class has no timetable',
            'exam_without_marks' => 'Past exam with no marks entered', 'marks_entry_incomplete' => 'Marks entered for too few students', 'marks_not_approved' => 'Marks waiting for approval',
            'marks_above_maximum' => 'Mark above the exam maximum', 'exam_subject_not_allocated' => 'Subject not allocated to the standard',
        ];
        // Exam by exam: which exact records have which problems.
        $perExam = [];
        foreach ($issues as $i) {
            foreach ($i['refs'] as $ref) {
                $perExam[$ref][$labels[$i['type']] ?? $i['type']] = true;
            }
        }
        $examById = array_column($exams, null, 'id');
        $problemExamRows = [];
        foreach ($perExam as $ref => $ls) {
            $e = $examById[$ref] ?? null;
            if ($e) {
                $problemExamRows[] = ['exam' => '#' . $ref, 'standard' => $this->stdLabel($lk, $e['s']), 'subject' => $this->subLabel($lk, $e['u']), 'name' => $e['title'] !== '' ? $e['title'] : $this->typeLabel($lk, $e['t']), 'date' => $e['date'] ?? 'no date', 'problems' => implode('; ', array_keys($ls)), 'count' => count($ls), '_o' => [-count($ls), $e['s'], $e['date'] ?? '9999']];
            }
        }
        usort($problemExamRows, fn ($a, $b) => $a['_o'] <=> $b['_o']);
        $problemExamRows = array_map(function ($r) {
            unset($r['_o']);

            return $r;
        }, $problemExamRows);
        $typeRows = [];
        foreach ($byType as $t => $n) {
            $typeRows[] = ['issue' => $labels[$t] ?? $t, 'count' => $n, 'severity' => array_values(array_filter($issues, fn ($i) => $i['type'] === $t))[0]['severity']];
        }
        usort($typeRows, fn ($a, $b) => self::SEV[$a['severity']] <=> self::SEV[$b['severity']] ?: $b['count'] <=> $a['count']);
        $issueRows = array_map(fn ($i) => ['severity' => $i['severity'], 'issue' => $labels[$i['type']] ?? $i['type'], 'standard' => $i['standard'], 'subject' => $i['subject'], 'when' => $i['when'], 'detail' => $i['detail']], $kept);

        $okRow = fn (string $check, string $examined, int $problems, string $good, string $bad) => ['check' => $check, 'examined' => $examined, 'result' => $problems === 0 ? 'Passed' : "{$problems} problem(s)", 'meaning' => $problems === 0 ? $good : $bad];
        $dated = count(array_filter($exams, fn ($e) => $e['date']));
        $withMarks = count(array_filter($exams, fn ($e) => $e['n'] > 0));
        $validatedRows = [
            $okRow('No standard has two subjects on one date', count($byDay) . ' standard-days with an exam', $clashes, 'Every standard has at most one subject per exam day.', 'Some standards have two subjects on one day (see the problems).'),
            $okRow('Exam dates fall in the academic year', "{$dated} dated exams of " . count($exams), count($outside), "Every exam is dated in {$year} or " . ($year + 1) . '.', 'Some exams are dated outside the academic year.'),
            $okRow('Exams fall on a day the class has a timetable', count($exams) - count($noTimetable) . ' exams of standards that have a timetable', count($offDay), 'Every exam is on a normal school day for its standard.', 'Some exams fall on a day the standard has no classes.'),
            $okRow('Past exams have marks', count(array_filter($exams, fn ($e) => $this->inYear($e['date'], $year) && $e['date'] < $today)) . ' past exams', count($noMarks), 'Every past exam has marks entered.', 'Some past exams have no marks yet.'),
            $okRow('Marks are entered for most students', "{$withMarks} exams with marks", count($thin), 'Marks cover at least half of each standard\'s enrolled students.', 'Some exams have marks for too few students.'),
            $okRow('Marks are approved', "{$withMarks} exams with marks", count($unapproved), 'All entered marks are approved.', 'Some entered marks are still waiting for approval.'),
            $okRow('Marks are within the maximum', "{$withMarks} exams with marks", count($above), 'No mark is above its exam\'s maximum.', 'Some marks are above the exam maximum.'),
            $okRow('Examined subjects belong to the standard', count($allocated) . ' allocations checked', count($unalloc), 'Every examined subject is allocated to its standard.', 'Some examined subjects are not allocated to the standard.'),
        ];

        return [
            'tool' => 'result_create_exam + result_marks + result_exam_approve + timetable + sub_std_map',
            'input' => ['academic_year' => $year, 'exams' => count($exams)],
            'summary' => ['issues' => $total, 'exam_clash_days' => $clashes, 'dates_outside_year' => count($outside), 'exams_without_marks' => count($noMarks), 'marks_not_approved' => count($unapproved)],
            'records' => ['fetched' => count($exams), 'processed' => count($exams), 'produced' => $total],
            'metrics' => [
                ['label' => 'Exams checked', 'value' => count($exams)],
                ['label' => 'Exams that passed every check', 'value' => count($exams) - $failedExams],
                ['label' => 'Exams with at least one problem', 'value' => $failedExams],
                ['label' => 'Problems found (high / medium / low)', 'value' => $total . ' (' . $bySev['high'] . ' / ' . $bySev['medium'] . ' / ' . $bySev['low'] . ')'],
                ['label' => 'Standard-days with two subjects', 'value' => $clashes],
                ['label' => 'Standards with dates outside the year', 'value' => count($outside)],
                ['label' => 'Past exams with no marks (standard · subject)', 'value' => count($noMarks)],
                ['label' => 'Marks waiting for approval (standard · subject)', 'value' => count($unapproved)],
                ['label' => 'Marks above the maximum', 'value' => count($above)],
                ['label' => 'Standards with no timetable to compare', 'value' => count($noTimetable)],
            ],
            'tables' => [
                $this->table('validated', 'What was checked and the result', [['check', 'Check'], ['examined', 'What was examined'], ['result', 'Result'], ['meaning', 'In plain words']], $validatedRows),
                $this->table('by_type', 'Problems by type', [['issue', 'Problem'], ['count', 'Count'], ['severity', 'Severity']], $typeRows, null, null, ['label' => 'issue', 'value' => 'count', 'unit' => 'problem(s)']),
                $this->table('issues', 'Problems found (high first) — which standard, subject and date', [['severity', 'Severity'], ['issue', 'Problem'], ['standard', 'Standard'], ['subject', 'Subject'], ['when', 'Date'], ['detail', 'What was found']], $this->clip($issueRows), $total, 'These are the problems Agent 4 receives together with the exams. Search by standard, subject or date.', null, true),
                $this->table('problem_exams', 'Exam by exam — which exact exam records have which problems', [['exam', 'Exam record'], ['standard', 'Standard'], ['subject', 'Subject'], ['name', 'Exam'], ['date', 'Date'], ['problems', 'Problems found'], ['count', 'How many']], $this->clip($problemExamRows), count($problemExamRows)),
            ],
            'findings' => array_values(array_filter([
                $clashes === 0 ? 'No standard has two subjects on one in-year date.' : "{$clashes} standard-day(s) have two subjects on one date, confirmed by an independent SQL count ({$sqlClashCount}).",
                count($noTimetable) > 0 ? count($noTimetable) . ' standard(s) with exams have no timetable this year, so their exam weekdays could not be compared.' : null,
                $graphOnly > 0 ? "{$graphOnly} examined subject(s) are allocated in the database but the graph lacks the edge: a graph refresh gap, not an exam error." : null,
                'Dates are judged against the academic year (' . $year . ' or ' . ($year + 1) . '); a date outside it is reported, never corrected.',
            ])),
            'sources' => ['result_create_exam', 'result_marks', 'result_exam_approve', 'timetable', 'sub_std_map', 'Neo4j agreement from Agent 2'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst}."],
                'clashes_match_database' => [$clashes === $sqlClashCount, "In-memory clash days {$clashes} = SQL clash days {$sqlClashCount}."],
                'problems_point_at_real_exams' => [$dangling === 0, $dangling === 0 ? 'Every problem points at exams that were read.' : "{$dangling} reference(s) point at unknown exams."],
                'problem_totals_reconcile' => [array_sum($byType) === $total, array_sum($byType) . " problems by type = {$total} total."],
            ],
            'handoff' => ['exams_and_problems' => [true, "{$total} problem(s) and " . count($exams) . ' exam(s) to analyse.']],
            'handoff_message' => "{$total} problem(s) ({$bySev['high']} high, {$bySev['medium']} medium, {$bySev['low']} low) were handed to Agent 4" . ($kept ? ', starting with: ' . mb_substr($kept[0]['detail'], 0, 200) : '') . ', together with the ' . count($exams) . ' exams, so it can analyse their results.',
            'data' => ['issues' => $kept, 'issue_total' => $total, 'issue_by_type' => $byType, 'issue_by_severity' => $bySev, 'issue_labels' => $labels, 'sql_clashes' => $sqlClashCount, 'tt_days' => $ttDays, 'exam_dates_by_std' => $this->datesByStandard($exams), 'failed_exams' => $failedExams],
        ];
    }

    /** @return array<int, array<string, bool>> standard => set of dates already holding an exam */
    private function datesByStandard(array $exams): array
    {
        $out = [];
        foreach ($exams as $e) {
            if ($e['date']) {
                $out[$e['s']][$e['date']] = true;
            }
        }

        return $out;
    }

    // ───────────────────────── Agent 4 — performance ─────────────────────────

    private function agent4(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $exams = $state['data']['exams'];
        $lk = $state['data']['lk'];
        $absent = self::ABSENT;
        $pctExpr = 'm.points / e.points * 100';

        // Marks per standard · subject · exam type. Absences are excluded; the percentage is marks ÷ the exam maximum.
        $groups = $this->sql('Marks by standard, subject and exam type', ['result_marks', 'result_create_exam'], fn () => DB::table('result_marks as m')->join('result_create_exam as e', 'e.id', '=', 'm.exam_id')
            ->where('m.sub_institute_id', $inst)->where('e.sub_institute_id', $inst)->where('e.syear', $year)->where('e.points', '>', 0)->whereRaw("NOT ({$absent})")
            ->selectRaw("e.standard_id AS s, e.subject_id AS u, e.exam_id AS t, COUNT(*) AS n, COUNT(DISTINCT m.student_id) AS st, SUM({$pctExpr}) AS sp, SUM(m.points / e.points >= 0.4) AS passed,
                MIN({$pctExpr}) AS mn, MAX({$pctExpr}) AS mx, SUM({$pctExpr} < 40) AS b1, SUM({$pctExpr} >= 40 AND {$pctExpr} < 60) AS b2, SUM({$pctExpr} >= 60 AND {$pctExpr} < 80) AS b3, SUM({$pctExpr} >= 80) AS b4,
                SUM(m.points > e.points) AS over_max, SUM(m.per = 0 AND m.points > 0) AS per_zero")
            ->groupBy('e.standard_id', 'e.subject_id', 'e.exam_id')->get());
        $grades = $this->sql('Grades awarded', ['result_marks', 'result_create_exam'], fn () => DB::table('result_marks as m')->join('result_create_exam as e', 'e.id', '=', 'm.exam_id')
            ->where('m.sub_institute_id', $inst)->where('e.sub_institute_id', $inst)->where('e.syear', $year)->where('e.points', '>', 0)->whereRaw("NOT ({$absent})")
            ->selectRaw("COALESCE(NULLIF(TRIM(m.grade), ''), '-') AS g, COUNT(*) AS c")->groupBy('g')->orderByDesc('c')->get());
        $byStudent = $this->sql('Marks per student', ['result_marks', 'result_create_exam'], fn () => DB::table('result_marks as m')->join('result_create_exam as e', 'e.id', '=', 'm.exam_id')
            ->where('m.sub_institute_id', $inst)->where('e.sub_institute_id', $inst)->where('e.syear', $year)->where('e.points', '>', 0)->whereRaw("NOT ({$absent})")
            ->selectRaw("m.student_id, COUNT(*) AS n, AVG({$pctExpr}) AS avgp")->groupBy('m.student_id')->get());

        // Roll the groups up by subject, by standard and by exam type.
        $sub = [];
        $std = [];
        $typ = [];
        $bands = [0, 0, 0, 0];
        $totalMarks = 0;
        $overMax = 0;
        $perZero = 0;
        $sumAll = 0.0;
        $passAll = 0;
        foreach ($groups as $r) {
            $n = (int) $r->n;
            $totalMarks += $n;
            $overMax += (int) $r->over_max;
            $perZero += (int) $r->per_zero;
            $sumAll += (float) $r->sp;
            $passAll += (int) $r->passed;
            foreach ([(int) $r->b1, (int) $r->b2, (int) $r->b3, (int) $r->b4] as $bi => $bv) {
                $bands[$bi] += $bv;
            }
            $keys = ['sub' => $r->s . '|' . $r->u, 'std' => (string) $r->s, 'typ' => (string) $r->t];
            foreach ($keys as $kind => $key) {
                $bucket = match ($kind) {
                    'sub' => $sub,
                    'std' => $std,
                    default => $typ,
                };
                $a = $bucket[$key] ?? ['n' => 0, 'sp' => 0.0, 'pass' => 0, 'st' => 0, 'mn' => (float) $r->mn, 'mx' => 0.0];
                $a['n'] += $n;
                $a['sp'] += (float) $r->sp;
                $a['pass'] += (int) $r->passed;
                $a['st'] = max($a['st'], (int) $r->st);
                $a['mn'] = min($a['mn'], (float) $r->mn);
                $a['mx'] = max($a['mx'], (float) $r->mx);
                if ($kind === 'sub') {
                    $sub[$key] = $a;
                } elseif ($kind === 'std') {
                    $std[$key] = $a;
                } else {
                    $typ[$key] = $a;
                }
            }
        }
        $absentBySub = [];
        foreach ($exams as $e) {
            $absentBySub[$e['s'] . '|' . $e['u']] = ($absentBySub[$e['s'] . '|' . $e['u']] ?? 0) + $e['ab'];
        }

        $subjectRows = [];
        $weak = [];
        foreach ($sub as $k => $a) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $avg = $a['sp'] / max(1, $a['n']);
            $sev = $a['st'] >= self::MIN_STUDENTS ? ($avg < 40 ? 'high' : ($avg < 50 ? 'medium' : null)) : null;
            $row = ['group' => $this->stdLabel($lk, $s) . ' · ' . $this->subLabel($lk, $u), 'standard' => $this->stdLabel($lk, $s), 'subject' => $this->subLabel($lk, $u), 'students' => $a['st'], 'marks' => $a['n'], 'average' => $this->pct($avg), 'pass_rate' => round($a['pass'] / max(1, $a['n']) * 100) . '%', 'highest' => $this->pct($a['mx']), 'lowest' => $this->pct($a['mn']), 'absent' => $absentBySub[$k] ?? 0, 'severity' => $sev ?? 'ok', 'avg_value' => round($avg, 1), 's' => $s, 'u' => $u];
            $subjectRows[] = $row;
            if ($sev) {
                $weak[] = $row;
            }
        }
        usort($weak, fn ($a, $b) => $a['avg_value'] <=> $b['avg_value']);
        $rank = fn (string $s) => self::SEV[$s] ?? 3;
        usort($subjectRows, fn ($a, $b) => $rank($a['severity']) <=> $rank($b['severity']) ?: $a['avg_value'] <=> $b['avg_value']);

        $standardRows = [];
        foreach ($std as $s => $a) {
            $standardRows[] = ['standard' => $this->stdLabel($lk, (int) $s), 'students' => $a['st'], 'marks' => $a['n'], 'average' => $this->pct($a['sp'] / max(1, $a['n'])), 'pass_rate' => round($a['pass'] / max(1, $a['n']) * 100) . '%', 'avg_value' => round($a['sp'] / max(1, $a['n']), 1)];
        }
        usort($standardRows, fn ($a, $b) => $a['avg_value'] <=> $b['avg_value']);
        $typeRows = [];
        foreach ($typ as $t => $a) {
            $typeRows[] = ['type' => $this->typeLabel($lk, (int) $t), 'marks' => $a['n'], 'average' => $this->pct($a['sp'] / max(1, $a['n'])), 'pass_rate' => round($a['pass'] / max(1, $a['n']) * 100) . '%', 'avg_value' => round($a['sp'] / max(1, $a['n']), 1)];
        }
        usort($typeRows, fn ($a, $b) => $b['marks'] <=> $a['marks']);
        $gradeTotal = (int) $grades->sum('c');
        $gradeRows = $grades->map(fn ($g) => ['grade' => $g->g === '-' ? 'not graded' : $g->g, 'count' => (int) $g->c, 'share' => round((int) $g->c / max(1, $gradeTotal) * 100, 1) . '%'])->all();
        $bandLabels = ['Below 40% (fail)', '40–59%', '60–79%', '80% and above'];
        $bandRows = [];
        foreach ($bands as $i => $c) {
            $bandRows[] = ['band' => $bandLabels[$i], 'count' => $c, 'share' => round($c / max(1, $totalMarks) * 100, 1) . '%'];
        }

        $examResultRows = [];
        foreach ($groups as $r) {
            $n = (int) $r->n;
            $examResultRows[] = ['standard' => $this->stdLabel($lk, (int) $r->s), 'subject' => $this->subLabel($lk, (int) $r->u), 'type' => $this->typeLabel($lk, (int) $r->t), 'students' => (int) $r->st, 'marks' => $n, 'average' => $this->pct((float) $r->sp / max(1, $n)), 'pass_rate' => round((int) $r->passed / max(1, $n) * 100) . '%', 'highest' => $this->pct((float) $r->mx), 'lowest' => $this->pct((float) $r->mn), '_a' => (float) $r->sp / max(1, $n)];
        }
        usort($examResultRows, fn ($a, $b) => $a['_a'] <=> $b['_a']);
        $examResultRows = array_map(function ($r) {
            unset($r['_a']);

            return $r;
        }, $examResultRows);
        $totalStudentMarks = (int) $byStudent->sum('n');
        $lowStudents = $byStudent->filter(fn ($r) => (int) $r->n >= 2 && (float) $r->avgp < 40)->sortBy('avgp')->values();
        $lowIds = $lowStudents->pluck('student_id')->take(60)->map(fn ($v) => (int) $v)->all();
        $names = $this->sql('Names of students needing attention', ['tblstudent', 'tblstudent_enrollment'], fn () => DB::table('tblstudent as s')
            ->leftJoin('tblstudent_enrollment as en', function ($j) use ($inst, $year) {
                $j->on('en.student_id', '=', 's.id')->where('en.sub_institute_id', '=', $inst)->where('en.syear', '=', $year)->whereNull('en.end_date');
            })
            ->where('s.sub_institute_id', $inst)->whereIn('s.id', $lowIds ?: [0])
            ->get(['s.id', DB::raw("TRIM(CONCAT_WS(' ', s.first_name, s.last_name)) AS name"), 'en.standard_id'])->keyBy('id'));
        $students = [];
        foreach ($lowStudents->take(60) as $r) {
            $n = $names[(int) $r->student_id] ?? null;
            if (! $n) {
                continue; // a mark for a student who is not in this institute is never reported by name
            }
            $students[] = ['student' => $n->name, 'standard' => $n->standard_id ? $this->stdLabel($lk, (int) $n->standard_id) : '—', 'exams' => (int) $r->n, 'average' => $this->pct((float) $r->avgp), 'avg_value' => round((float) $r->avgp, 1)];
        }
        $zeroAvg = count(array_filter($students, fn ($s) => $s['avg_value'] < 0.05));
        $overall = $totalMarks > 0 ? $sumAll / $totalMarks : null;
        $best = array_values(array_filter($subjectRows, fn ($r) => $r['students'] >= self::MIN_STUDENTS));
        usort($best, fn ($a, $b) => $b['avg_value'] <=> $a['avg_value']);

        return [
            'tool' => 'result_marks + result_create_exam',
            'input' => ['academic_year' => $year, 'standard_subject_groups' => count($sub)],
            'summary' => ['marks_analysed' => $totalMarks, 'weak_subjects' => count($weak), 'students_needing_attention' => $lowStudents->count()],
            'records' => ['fetched' => $totalMarks, 'processed' => $totalMarks, 'produced' => count($subjectRows)],
            'metrics' => [
                ['label' => 'Marks analysed (absences left out)', 'value' => $totalMarks],
                ['label' => 'Overall average', 'value' => $overall === null ? '—' : $this->pct($overall)],
                ['label' => 'Overall pass rate (40% and above)', 'value' => $totalMarks ? round($passAll / $totalMarks * 100) . '%' : '—'],
                ['label' => 'Standard · subject groups', 'value' => count($sub)],
                ['label' => 'Weak groups (average below 50%, 10+ students)', 'value' => count($weak)],
                ['label' => 'Students analysed', 'value' => $byStudent->count()],
                ['label' => 'Students needing attention (average below 40%, 2+ exams)', 'value' => $lowStudents->count()],
                ['label' => 'Absences left out of the averages', 'value' => array_sum(array_values($absentBySub))],
                ['label' => 'Marks skipped (exam has no maximum)', 'value' => max(0, array_sum(array_column($exams, 'n')) - $totalMarks)],
            ],
            'tables' => [
                $this->table('subject_results', 'Subject-wise results — each standard and subject (weakest first)', [['standard', 'Standard'], ['subject', 'Subject'], ['students', 'Students'], ['marks', 'Marks'], ['average', 'Average'], ['pass_rate', 'Pass rate'], ['highest', 'Highest'], ['lowest', 'Lowest'], ['absent', 'Absent'], ['severity', 'Status']], $this->clip($subjectRows), count($subjectRows), 'Average = marks ÷ the exam maximum; an absence is never counted as zero. Status needs 10+ students: below 40% = high, below 50% = medium. These results are what Agent 5 uses to recommend support.', ['label' => 'group', 'value' => 'avg_value', 'unit' => '%'], true),
                $this->table('standard_results', 'Standard-wise results', [['standard', 'Standard'], ['students', 'Students'], ['marks', 'Marks'], ['average', 'Average'], ['pass_rate', 'Pass rate']], $standardRows, null, null, ['label' => 'standard', 'value' => 'avg_value', 'unit' => '%']),
                $this->table('type_results', 'Results by exam type', [['type', 'Exam type'], ['marks', 'Marks'], ['average', 'Average'], ['pass_rate', 'Pass rate']], $typeRows, null, null, ['label' => 'type', 'value' => 'avg_value', 'unit' => '%']),
                $this->table('exam_results', 'Exam-by-exam results — every standard, subject and exam type (weakest first)', [['standard', 'Standard'], ['subject', 'Subject'], ['type', 'Exam type'], ['students', 'Students'], ['marks', 'Marks'], ['average', 'Average'], ['pass_rate', 'Pass rate'], ['highest', 'Highest'], ['lowest', 'Lowest']], $this->clip($examResultRows), count($examResultRows)),
                $this->table('score_bands', 'How the scores are spread', [['band', 'Score band'], ['count', 'Marks'], ['share', 'Share']], $bandRows, null, null, ['label' => 'band', 'value' => 'count', 'unit' => 'marks']),
                $this->table('grades', 'Grades awarded', [['grade', 'Grade'], ['count', 'Marks'], ['share', 'Share']], $this->clip($gradeRows, 30), null, null, ['label' => 'grade', 'value' => 'count', 'unit' => 'marks']),
                $this->table('students', 'Students needing attention (lowest average first)', [['student', 'Student'], ['standard', 'Standard'], ['exams', 'Exams'], ['average', 'Average']], $this->clip($students), $lowStudents->count(), 'These students are passed to Agent 5 for support recommendations. A mark describes one performance, not the child.', null, true),
            ],
            'findings' => array_values(array_filter([
                $totalMarks === 0 ? 'No usable marks were entered for this year, so there is no result to analyse.' : null,
                $overall !== null ? 'Overall the recorded marks average ' . $this->pct($overall) . ' with a ' . round($passAll / max(1, $totalMarks) * 100) . '% pass rate (40% and above).' : null,
                $weak ? 'Weakest: ' . $weak[0]['standard'] . ' · ' . $weak[0]['subject'] . ' at ' . $weak[0]['average'] . '.' : null,
                $best ? 'Strongest: ' . $best[0]['standard'] . ' · ' . $best[0]['subject'] . ' at ' . $best[0]['average'] . '.' : null,
                $zeroAvg > 0 ? "{$zeroAvg} of the listed students average exactly 0%, which usually means marks were never entered rather than scored; confirm before treating it as performance." : null,
                $perZero > 0 ? "{$perZero} mark row(s) have a stored percentage of 0 although marks were awarded; percentages were recomputed from marks ÷ exam maximum." : null,
                $overMax > 0 ? "{$overMax} mark(s) are above their exam maximum; reported by Agent 3, not corrected." : null,
            ])),
            'sources' => ['result_marks', 'result_create_exam', 'tblstudent', 'tblstudent_enrollment'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst}; marks are joined only to this institute's exams."],
                'subject_rows_reconcile' => [$totalMarks === $totalStudentMarks, "Per-subject marks {$totalMarks} = per-student marks {$totalStudentMarks}."],
                'grades_reconcile' => [$gradeTotal === $totalMarks, "{$gradeTotal} grade entries = the {$totalMarks} analysed marks."],
                'bands_reconcile' => [array_sum($bands) === $totalMarks, array_sum($bands) . " banded marks = {$totalMarks} analysed."],
            ],
            'handoff' => ['findings_for_recommendations' => [true, count($weak) . ' weak group(s) and ' . $lowStudents->count() . ' student(s).']],
            'handoff_message' => count($weak) . ' weak standard·subject group(s), ' . $lowStudents->count() . ' student(s) needing attention and the overall result (' . ($overall === null ? 'no marks' : $this->pct($overall) . ' average') . ') were handed to Agent 5, together with Agent 3\'s problems.',
            'data' => ['weak' => array_slice($weak, 0, 50), 'weak_total' => count($weak), 'students' => array_slice($students, 0, 60), 'students_total' => $lowStudents->count(), 'analysed_students' => $byStudent->count(), 'marks_analysed' => $totalMarks, 'overall_avg' => $overall === null ? null : round($overall, 1), 'overall_pass' => $totalMarks ? round($passAll / $totalMarks * 100) : null, 'best' => array_slice($best, 0, 1), 'worst' => array_slice($weak, 0, 1)],
        ];
    }

    // ───────────────────────── Agent 5 — recommendations ─────────────────────────

    private function agent5(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $d = $state['data'];
        $issues = $d['issues'];
        $today = Carbon::today()->toDateString();
        $recs = [];
        $unresolved = [];
        $add = function (string $kind, string $priority, string $action, string $needs, string $headline, array $options, ?string $issueId = null, string $standard = '—') use (&$recs) {
            $recs[] = ['id' => 'R' . (count($recs) + 1), 'kind' => $kind, 'issue_id' => $issueId, 'priority' => $priority, 'action' => $action, 'needs' => $needs, 'standard' => $standard, 'headline' => $headline, 'options' => $options, 'requires_authorization' => true, 'status' => 'draft'];
        };

        // Clashes: real free dates (the standard has classes that weekday, no exam of it that day), verified in the database.
        $suggest = [];
        foreach ($issues as $i) {
            if ($i['type'] !== 'exam_clash' || ! $i['upcoming']) {
                continue;
            }
            $s = (int) $i['standard_id'];
            $cands = [];
            for ($k = 1; $k <= 14 && count($cands) < 3; $k++) {
                foreach ([$k, -$k] as $off) {
                    $ds = Carbon::parse($i['date'])->addDays($off)->toDateString();
                    $code = Weekday::fromDate($ds);
                    if ($ds >= $today && $this->inYear($ds, $year) && ! empty($d['tt_days'][$s][$code]) && empty($d['exam_dates_by_std'][$s][$ds]) && count($cands) < 3) {
                        $cands[] = $ds;
                    }
                }
            }
            $suggest[$i['id']] = $cands;
        }
        $allCands = array_values(array_unique(array_merge([], ...array_values($suggest))));
        $taken = [];
        if ($allCands !== []) {
            $rows = $this->sql('Re-check suggested dates', ['result_create_exam'], fn () => DB::table('result_create_exam')->where('sub_institute_id', $inst)->where('syear', $year)->whereIn('exam_date', $allCands)->distinct()->get(['standard_id', 'exam_date']));
            foreach ($rows as $r) {
                $taken[(int) $r->standard_id . '|' . $r->exam_date] = true;
            }
        }
        $verified = 0;
        $bad = 0;
        $needsAuth = 'Authorised correction — Exam Creation screen';
        foreach ($issues as $i) {
            $p = $i['severity'];
            $std = $i['standard'];
            switch ($i['type']) {
                case 'exam_clash':
                    if (! $i['upcoming']) {
                        $add('correction', $p, 'Confirm a past record', $needsAuth, $i['detail'], [['kind' => 'confirm', 'text' => 'Confirm whether the subjects really sat on ' . $i['date'] . ' or one date was entered wrongly.']], $i['id'], $std);
                        break;
                    }
                    $ok = [];
                    foreach ($suggest[$i['id']] ?? [] as $ds) {
                        if (isset($taken[$i['standard_id'] . '|' . $ds])) {
                            $bad++;
                            continue;
                        }
                        $verified++;
                        $ok[] = ['kind' => 'move_exam', 'text' => "Move one subject to {$ds} (" . Weekday::name(Weekday::fromDate($ds)) . '): ' . $std . ' has classes that day and no exam.'];
                    }
                    if ($ok === []) {
                        $unresolved[] = ['issue_id' => $i['id'], 'issue' => $i['detail'], 'severity' => $p, 'why' => 'No free in-year date within two weeks where the standard has classes. The examination officer must choose.'];
                    }
                    $add('correction', $p, 'Resolve the clash', $needsAuth, $i['detail'], $ok, $i['id'], $std);
                    break;
                case 'exam_date_outside_year':
                    $add('correction', $p, 'Correct the exam dates', $needsAuth, $i['detail'], [['kind' => 'fix_dates', 'text' => "Re-date these exams inside academic year {$year}, or confirm they are carried-over copies that are not scheduled."]], $i['id'], $std);
                    break;
                case 'exam_on_non_teaching_day':
                    $add('correction', $p, 'Check the exam date', $needsAuth, $i['detail'], [['kind' => 'confirm', 'text' => 'Confirm the exam is meant for that day, or move it to a weekday the standard has classes.']], $i['id'], $std);
                    break;
                case 'exam_without_marks':
                    $add('assessment_gap', $p, 'Enter the missing marks', 'Teacher action — Marks Entry screen', $i['detail'], [['kind' => 'enter_marks', 'text' => 'The subject teacher enters the marks; if the exam was not held, remove or re-date it so it stops showing as an open result.']], $i['id'], $std);
                    break;
                case 'marks_entry_incomplete':
                    $add('assessment_gap', $p, 'Finish the marks entry', 'Teacher action — Marks Entry screen', $i['detail'], [['kind' => 'finish_entry', 'text' => 'The subject teacher completes the marks for the remaining students, or records them as absent.']], $i['id'], $std);
                    break;
                case 'marks_not_approved':
                    $add('approval', $p, 'Approve the entered marks', 'MANUAL APPROVAL — an authorised person approves in Marks Entry', $i['detail'], [['kind' => 'approve_marks', 'text' => 'After checking them, an authorised person approves the marks so they can be used in report cards. The agents never approve marks.']], $i['id'], $std);
                    break;
                case 'marks_above_maximum':
                    $add('correction', $p, 'Correct the mark or the maximum', $needsAuth, $i['detail'], [['kind' => 'fix_marks', 'text' => 'Check the mark against the answer sheet, or raise the exam maximum if it was set wrongly.']], $i['id'], $std);
                    break;
                case 'exam_subject_not_allocated':
                    $add('correction', $p, 'Confirm the subject allocation', 'Authorised correction — Subject-standard mapping', $i['detail'], [['kind' => 'confirm_allocation', 'text' => 'Confirm the subject belongs to the standard and allocate it, otherwise correct the exam.']], $i['id'], $std);
                    break;
            }
        }
        foreach ($d['weak'] as $w) {
            $add('student_support', $w['severity'], 'Plan support for a weak subject', 'Teacher / academic head decision', $w['standard'] . ' · ' . $w['subject'] . ': average ' . $w['average'] . ' with a ' . $w['pass_rate'] . ' pass rate across ' . $w['students'] . ' students.', [['kind' => 'remedial', 'text' => 'Review the question paper and the teaching of ' . $w['subject'] . ' in ' . $w['standard'] . ' and arrange remedial sessions.']], null, $w['standard']);
        }
        if ($d['students_total'] > 0) {
            $add('student_support', 'medium', 'Support students with low averages', 'Class teacher / counsellor decision', $d['students_total'] . ' student(s) average below 40% across two or more exams.', array_map(fn ($s) => ['kind' => 'student', 'text' => $s['student'] . ' (' . $s['standard'] . ') — average ' . $s['average'] . ' over ' . $s['exams'] . ' exams.'], array_slice($d['students'], 0, 10)));
        }

        $byKind = [];
        foreach ($recs as $r) {
            $byKind[$r['kind']] = ($byKind[$r['kind']] ?? 0) + 1;
        }
        $covered = array_filter(array_column($recs, 'issue_id'));
        $uncovered = count(array_filter($issues, fn ($i) => ! in_array($i['id'], $covered, true)));
        $recRows = array_map(fn ($r) => ['priority' => $r['priority'], 'kind' => str_replace('_', ' ', $r['kind']), 'action' => $r['action'], 'standard' => $r['standard'], 'issue' => $r['headline'], 'options' => $r['options'] === [] ? 'No safe suggestion — see the unresolved list' : implode("\n", array_map(fn ($o) => '• ' . mb_substr($o['text'], 0, 220), array_slice($r['options'], 0, 3))), 'needs' => $r['needs']], array_slice($recs, 0, 150));
        $manual = [];
        foreach ($recs as $r) {
            $manual[$r['needs']]['n'] = ($manual[$r['needs']]['n'] ?? 0) + 1;
            $manual[$r['needs']]['what'][$r['action']] = true;
        }
        $manualRows = [];
        foreach ($manual as $needs => $v) {
            $manualRows[] = ['who' => $needs, 'items' => $v['n'], 'what' => implode('; ', array_slice(array_keys($v['what']), 0, 4))];
        }
        usort($manualRows, fn ($a, $b) => (! str_starts_with($a['who'], 'MANUAL APPROVAL')) <=> (! str_starts_with($b['who'], 'MANUAL APPROVAL')) ?: $b['items'] <=> $a['items']);
        $unresolvedRows = array_map(fn ($u) => ['severity' => $u['severity'], 'issue' => $u['issue'], 'why' => $u['why']], array_slice($unresolved, 0, 50));

        return [
            'tool' => 'recommendations (preview only)',
            'input' => ['problems' => count($issues), 'weak_groups' => $d['weak_total'], 'students' => $d['students_total']],
            'summary' => ['recommendations' => count($recs), 'by_kind' => $byKind, 'unresolved' => count($unresolved), 'needs_manual_approval' => $byKind['approval'] ?? 0, 'sent' => 0, 'records_changed' => 0],
            'records' => ['fetched' => count($issues), 'processed' => count($recs), 'produced' => count($recs)],
            'metrics' => [
                ['label' => 'Problems turned into recommendations', 'value' => (count($issues) - $uncovered) . ' of ' . count($issues)],
                ['label' => 'Corrections to make', 'value' => $byKind['correction'] ?? 0],
                ['label' => 'Results still to be entered', 'value' => $byKind['assessment_gap'] ?? 0],
                ['label' => 'Marks waiting for MANUAL approval', 'value' => $byKind['approval'] ?? 0],
                ['label' => 'Student and subject support', 'value' => $byKind['student_support'] ?? 0],
                ['label' => 'Left unresolved (no safe suggestion)', 'value' => count($unresolved)],
                ['label' => 'Suggested dates re-checked in the database', 'value' => $verified . ' free / ' . $bad . ' taken'],
                ['label' => 'Messages sent / records changed', 'value' => '0 / 0'],
            ],
            'tables' => [
                $this->table('manual', 'Who has to act — nothing is done automatically', [['who', 'Who must act'], ['items', 'Items'], ['what', 'What']], $manualRows, null, 'Agent 6 receives this table and the recommendations below.', ['label' => 'who', 'value' => 'items', 'unit' => 'item(s)'], true),
                $this->table('recs', 'Recommendations (preview — nothing applied)', [['priority', 'Priority'], ['kind', 'Type'], ['action', 'What to do'], ['standard', 'Standard'], ['issue', 'Why'], ['options', 'Suggested fix'], ['needs', 'Needs']], $recRows, count($recs), 'These recommendations are handed to Agent 6 for the final report.', null, true),
                $this->table('unresolved', 'Problems with no safe suggestion', [['severity', 'Severity'], ['issue', 'Problem'], ['why', 'Why']], $unresolvedRows, count($unresolved)),
            ],
            'findings' => array_values(array_filter([
                'Every suggested date was checked again in result_create_exam: it is in the academic year, the standard has classes that weekday, and no exam of that standard is on it.',
                ($byKind['approval'] ?? 0) > 0 ? $byKind['approval'] . ' recommendation(s) are marks waiting for approval. Only an authorised person can approve marks; the agents never do.' : null,
                'These are drafts. Official exam, marks and approval records are never changed, and nothing is sent.',
            ])),
            'sources' => ['Agent 3 problems', 'Agent 4 results', 'result_create_exam', 'timetable'],
            'gate_checks' => [
                'nothing_sent' => [true, 'No message, SMS or email was sent by this pipeline.'],
                'no_records_changed' => [true, 'No exam, mark or approval record was written.'],
                'suggested_dates_are_free' => [$bad === 0, $bad === 0 ? "All {$verified} suggested date(s) were re-checked as free in the database." : "{$bad} suggested date(s) were already taken and were dropped."],
                'every_problem_covered' => [$uncovered === 0, $uncovered === 0 ? 'Every problem has a recommendation.' : "{$uncovered} problem(s) have no recommendation."],
                'authorization_required' => [count(array_filter($recs, fn ($r) => ! $r['requires_authorization'])) === 0, 'Every recommendation is marked as needing a person\'s action.'],
            ],
            'handoff' => ['recommendations_to_report' => [true, count($recs) . ' recommendation(s) to report.']],
            'handoff_message' => count($recs) . ' recommendation(s) (' . ($byKind['correction'] ?? 0) . ' corrections, ' . ($byKind['assessment_gap'] ?? 0) . ' results to enter, ' . ($byKind['approval'] ?? 0) . ' approvals, ' . ($byKind['student_support'] ?? 0) . ' support) and ' . count($unresolved) . ' unresolved problem(s) were handed to Agent 6, which writes the final report.',
            'data' => ['recommendations' => $recs, 'unresolved' => $unresolved, 'rec_by_kind' => $byKind, 'manual_rows' => $manualRows],
        ];
    }

    // ───────────────────────── Agent 6 — summary ─────────────────────────

    private function agent6(array $state): array
    {
        $d = $state['data'];
        $sev = $d['issue_by_severity'];
        $total = $d['issue_total'];
        $recs = $d['recommendations'];
        $unresolved = $d['unresolved'];
        $examTotal = $d['exam_total'];
        $withMarks = $d['with_marks'];
        $covPct = $examTotal > 0 ? round($withMarks / $examTotal * 100, 1) : null;
        $approvals = (int) ($d['rec_by_kind']['approval'] ?? 0);

        $graphRows = [];
        foreach ($state['steps'] as $s) {
            foreach ($s['actions'] as $a) {
                if ($a['type'] === 'graph') {
                    $graphRows[] = ['agent' => 'Agent ' . $s['step'], 'query' => $a['tool'], 'pattern' => $a['pattern'] ?? '', 'rows' => $a['rows'] ?? 0, 'ms' => $a['duration_ms'], 'result' => $a['success'] ? 'answered' : 'failed'];
                }
            }
        }
        $graphFailed = count(array_filter($graphRows, fn ($r) => $r['result'] === 'failed'));
        $typeRows = [];
        foreach ($d['issue_by_type'] as $t => $n) {
            $typeRows[] = ['issue' => $d['issue_labels'][$t] ?? $t, 'count' => $n];
        }
        $recSum = count($recs);
        $perf = $d['overall_avg'] === null ? 'no marks entered yet' : $d['overall_avg'] . '% average, ' . $d['overall_pass'] . '% pass rate';
        $reportRows = [
            ['item' => 'Exams read', 'value' => $examTotal],
            ['item' => 'Exams that already have marks', 'value' => $covPct === null ? '—' : "{$withMarks} of {$examTotal} ({$covPct}%)"],
            ['item' => 'Exams that passed every check', 'value' => ($examTotal - $d['failed_exams']) . ' of ' . $examTotal],
            ['item' => 'Problems (high / medium / low)', 'value' => "{$total} ({$sev['high']} / {$sev['medium']} / {$sev['low']})"],
            ['item' => 'Results (all marks analysed)', 'value' => $perf],
            ['item' => 'Weak subject groups', 'value' => $d['weak_total']],
            ['item' => 'Students needing attention', 'value' => $d['students_total']],
            ['item' => 'Exams missing from the Knowledge Graph', 'value' => $d['kg_exam_missing']],
            ['item' => 'Recommendations / unresolved', 'value' => "{$recSum} / " . count($unresolved)],
            ['item' => 'Waiting for MANUAL approval', 'value' => $approvals . ' marks approval(s)'],
            ['item' => 'Graph queries', 'value' => count($graphRows) . ($graphFailed ? " ({$graphFailed} failed)" : ' (all answered)')],
        ];
        $headline = sprintf(
            '%d exam(s) checked: %d problem(s) (%d high), results %s, %d weak subject group(s), %d student(s) needing attention, %d recommendation(s), %d marks approval(s) waiting for a person. Nothing was changed or sent.',
            $examTotal, $total, $sev['high'], $perf, $d['weak_total'], $d['students_total'], $recSum, $approvals
        );
        $topRecs = array_map(fn ($r) => ['priority' => $r['priority'], 'kind' => str_replace('_', ' ', $r['kind']), 'action' => $r['action'], 'standard' => $r['standard'], 'issue' => $r['headline'], 'first_option' => mb_substr($r['options'][0]['text'] ?? 'No safe suggestion — see unresolved', 0, 200), 'needs' => $r['needs']], array_slice($recs, 0, 25));

        $sections = array_values(array_filter([
                'WHAT WAS CHECKED: ' . $examTotal . ' exams of ' . $state['year'] . ' against the exam records, the timetable, the subject allocation, the marks entry and approval, and the Knowledge Graph.',
                'WHAT IS FINE: ' . (implode(' ', array_filter([
                    ($d['issue_by_type']['exam_clash'] ?? 0) === 0 ? 'No standard has two subjects on one day.' : null,
                    ($d['issue_by_type']['marks_above_maximum'] ?? 0) === 0 ? 'No mark is above its maximum.' : null,
                    ($d['issue_by_type']['exam_subject_not_allocated'] ?? 0) === 0 ? 'Every examined subject belongs to its standard.' : null,
                    ($d['issue_by_type']['exam_date_outside_year'] ?? 0) === 0 ? 'Every exam date is in the academic year.' : null,
                    ($d['issue_by_type']['marks_not_approved'] ?? 0) === 0 ? 'All entered marks are approved.' : null,
                ])) ?: 'Nothing passed every check.'),
                'HOW THE EXAMS PERFORMED: ' . $perf . ($d['worst'] ? '; weakest ' . $d['worst'][0]['standard'] . ' · ' . $d['worst'][0]['subject'] . ' (' . $d['worst'][0]['average'] . ')' : '') . ($d['best'] ? '; strongest ' . $d['best'][0]['standard'] . ' · ' . $d['best'][0]['subject'] . ' (' . $d['best'][0]['average'] . ')' : '') . '.',
                $total === 0 ? 'NOTHING NEEDS ATTENTION IN THE RECORDS.' : 'NEEDS ATTENTION (' . $total . '): ' . implode(' | ', array_map(fn ($i) => mb_substr($i['detail'], 0, 180), array_slice($d['issues'], 0, 3))) . ($total > 3 ? ' … and ' . ($total - 3) . ' more, listed in the tables.' : ''),
                'WHAT HAPPENS NEXT: the ' . $recSum . ' recommendation(s) are drafts' . ($approvals > 0 ? "; {$approvals} are marks that only an authorised person can approve" : '') . '. These agents never change an exam, a mark or an approval, and never send a message.',
        ]));

        $problemRows = array_map(fn ($i) => ['severity' => $i['severity'], 'problem' => $d['issue_labels'][$i['type']] ?? $i['type'], 'standard' => $i['standard'], 'subject' => $i['subject'], 'date' => $i['when'], 'detail' => $i['detail']], array_slice($d['issues'], 0, 60));
        $weakRows = array_map(fn ($w) => ['standard' => $w['standard'], 'subject' => $w['subject'], 'students' => $w['students'], 'average' => $w['average'], 'pass_rate' => $w['pass_rate'], 'status' => $w['severity']], array_slice($d['weak'], 0, 20));
        $studentRows = array_map(fn ($s) => ['student' => $s['student'], 'standard' => $s['standard'], 'exams' => $s['exams'], 'average' => $s['average']], array_slice($d['students'], 0, 25));

        return [
            'tool' => 'report',
            'input' => ['problems' => $total, 'recommendations' => $recSum],
            'summary' => ['problems' => $total, 'recommendations' => $recSum, 'unresolved' => count($unresolved), 'marks_coverage_percent' => $covPct],
            'records' => ['fetched' => $total, 'processed' => $recSum, 'produced' => 1],
            'metrics' => [
                ['label' => 'Exams', 'value' => $examTotal],
                ['label' => 'Marks coverage', 'value' => $covPct === null ? '—' : $covPct . '%'],
                ['label' => 'Problems', 'value' => $total],
                ['label' => 'High severity', 'value' => $sev['high']],
                ['label' => 'Recommendations', 'value' => $recSum],
                ['label' => 'Waiting for manual approval', 'value' => $approvals],
                ['label' => 'Unresolved', 'value' => count($unresolved)],
            ],
            'tables' => [
                $this->table('report', 'Examination report', [['item', 'Item'], ['value', 'Result']], $reportRows),
                $this->table('conflicts', 'Validation results by type', [['issue', 'Problem'], ['count', 'Count']], $typeRows, null, null, ['label' => 'issue', 'value' => 'count', 'unit' => 'problem(s)']),
                $this->table('manual', 'Who has to act — nothing is done automatically', [['who', 'Who must act'], ['items', 'Items'], ['what', 'What']], $d['manual_rows']),
                $this->table('top_recs', 'Recommendations to review', [['priority', 'Priority'], ['kind', 'Type'], ['action', 'What to do'], ['standard', 'Standard'], ['issue', 'Why'], ['first_option', 'Suggested fix'], ['needs', 'Needs']], $topRecs, $recSum),
                $this->table('unresolved', 'Unresolved problems', [['severity', 'Severity'], ['issue', 'Problem'], ['why', 'Why']], array_slice(array_map(fn ($u) => ['severity' => $u['severity'], 'issue' => $u['issue'], 'why' => $u['why']], $unresolved), 0, 30), count($unresolved)),
                $this->table('kg', 'Knowledge Graph queries made in this cycle', [['agent', 'Agent'], ['query', 'Query'], ['pattern', 'Relationship'], ['rows', 'Rows'], ['ms', 'ms'], ['result', 'Result']], $graphRows),
            ],
            'findings' => $sections,
            'sources' => ['Agents 1–5 of this run'],
            'gate_checks' => [
                'problem_totals_reconcile' => [array_sum($d['issue_by_type']) === $total, array_sum($d['issue_by_type']) . " problems by type = {$total}."],
                'recommendations_reconcile' => [$recSum === array_sum($d['rec_by_kind']), "{$recSum} recommendation(s) = " . array_sum($d['rec_by_kind']) . ' by type.'],
                'nothing_written' => [true, 'No exam, mark or approval record was written by this pipeline.'],
                'graph_evidence_present' => [count($graphRows) > 0, count($graphRows) . ' graph quer' . (count($graphRows) === 1 ? 'y' : 'ies') . ' recorded in the trace.'],
            ],
            'final' => [
                'headline' => $headline,
                'next_action' => $total + $d['weak_total'] + $d['students_total'] === 0 ? 'Nothing to follow up.' : 'An examination officer reviews the recommendations: marks waiting for approval and high-severity corrections first, then missing results, then student support. Nothing is changed until they act.',
                'severity' => $sev, 'status' => 'draft',
                'sections' => $sections,
                'report_tables' => [
                    $this->table('problems', 'Problems found in the exam records (high first)', [['severity', 'Severity'], ['problem', 'Problem'], ['standard', 'Standard'], ['subject', 'Subject'], ['date', 'Date'], ['detail', 'What was found']], $problemRows, $total),
                    $this->table('weak', 'Weak subjects — average below 50%', [['standard', 'Standard'], ['subject', 'Subject'], ['students', 'Students'], ['average', 'Average'], ['pass_rate', 'Pass rate'], ['status', 'Status']], $weakRows, $d['weak_total']),
                    $this->table('students', 'Students needing attention', [['student', 'Student'], ['standard', 'Standard'], ['exams', 'Exams'], ['average', 'Average']], $studentRows, $d['students_total']),
                    $this->table('manual', 'Who has to act', [['who', 'Who must act'], ['items', 'Items'], ['what', 'What']], $d['manual_rows']),
                ],
                'report' => ['exams' => $examTotal, 'marks_coverage_percent' => $covPct, 'problems_by_type' => $d['issue_by_type'], 'overall_average_percent' => $d['overall_avg'], 'overall_pass_rate_percent' => $d['overall_pass'], 'weak_groups' => $d['weak_total'], 'students_needing_attention' => $d['students_total'], 'marks_waiting_for_manual_approval' => $approvals, 'exams_missing_from_graph' => $d['kg_exam_missing'], 'unresolved' => count($unresolved), 'graph_queries' => count($graphRows)],
                'recommendations' => array_map(fn ($r) => ['priority' => $r['priority'], 'type' => $r['kind'], 'action' => $r['action'], 'issue' => $r['headline'], 'needs' => $r['needs'], 'options' => array_column(array_slice($r['options'], 0, 3), 'text')], array_slice($recs, 0, 100)),
                'unresolved' => array_slice($unresolved, 0, 100),
            ],
            'data' => [],
        ];
    }
}
