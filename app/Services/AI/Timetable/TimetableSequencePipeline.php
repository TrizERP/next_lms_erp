<?php

namespace App\Services\AI\Timetable;

use App\Domain\KnowledgeGraph\Academic\AcademicGraphService;
use App\Services\AI\Pipeline\Concerns\RecordsTraversal;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;

/**
 * Time Table — the continuous, sequential agent automation (same engine and screen as Users / Attendance / Exam).
 *
 *   1 Timetable Data Reader       — timetable, period, subject, standard, division, tbluser, tblstudent_enrollment
 *   2 Timetable Knowledge Graph Analyst — (Standard)-[:HAS_SUBJECT|HAS_DIVISION]->…, (Division)-[:SCHEDULED]->(Subject), (Staff) via GraphQueryService + Cypher
 *   3 Timetable Validation Agent  — teacher clashes, double-booked classes, overlapping periods, subject allocation, coverage
 *   4 Timetable Recommendation Agent — options built only from real availability. Nothing is changed.
 *   5 Timetable Summary Agent     — the report, the unresolved list and the graph evidence used
 *
 * The timetable table records no room and no teacher availability calendar, so a room conflict can
 * not be judged. That is said in the output rather than guessed.
 */
class TimetableSequencePipeline extends ModuleAgentPipeline
{
    use RecordsTraversal;

    public const MAX_ENTRIES = 20000;
    public const MAX_ISSUES = 1000;
    public const MAX_RECOMMENDATIONS_BUILT = 300;

    /** `timetable.week_day` is a one-letter code (M T W H F S, U for Sunday), not a number. */
    private const DAYS = ['M' => 'Monday', 'T' => 'Tuesday', 'W' => 'Wednesday', 'H' => 'Thursday', 'F' => 'Friday', 'S' => 'Saturday', 'U' => 'Sunday'];
    private const DAY_ORDER = ['M' => 1, 'T' => 2, 'W' => 3, 'H' => 4, 'F' => 5, 'S' => 6, 'U' => 7];
    private const SEVERITY_RANK = ['high' => 0, 'medium' => 1, 'low' => 2];

    public function module(): string
    {
        return 'timetable';
    }

    public function auditModule(): string
    {
        return 'timetable_sequence';
    }

    /** No `ai_agents` row exists for the Time Table module (adding one is a data change); history is in ai_audit_logs. */
    protected function persistAgentKey(): ?string
    {
        return null;
    }

    protected function optionKeys(): array
    {
        return ['persist'];
    }

    /** The timetable is the data being inspected: keep far more of each table than the default. */
    protected function auditRowCap(): int
    {
        return 200;
    }

    public function agents(): array
    {
        return [
            1 => [
                'order' => 1, 'name' => 'Timetable Data Reader', 'agent_id' => 'agt_tt_data_reader', 'gate_name' => 'Timetable register integrity',
                'purpose' => 'Reads every timetable entry of the academic year with its class, subject, teacher and period, and checks the register is complete.',
                'tasks' => ['Read the timetable entries and the periods, subjects, standards, divisions and teachers they point at.', 'Find entries with a missing or unknown teacher, subject, period or class.', 'Compare the classes that have students enrolled with the classes that have a timetable.'],
                'tables' => ['timetable', 'period', 'subject', 'standard', 'division', 'tbluser', 'tblstudent_enrollment'], 'graph' => [], 'tools' => [],
                'receives' => 'The institute and academic year from the authenticated request.',
                'produces' => 'The entries with resolved names, a completeness report and the classes that have no timetable.',
                'stored' => 'Run state on the server; one pipeline_step audit row.',
                'passes_to' => 'Agent 2 receives every entry and its class, subject and teacher ids.',
                'validation' => ['Tenant is the signed-in institute', 'Academic year resolved from real timetable rows', 'Register has entries', 'Weekday totals add up to the entry count'],
                'safeguards' => ['Read-only', 'Names come only from this institute\'s own tables'],
            ],
            2 => [
                'order' => 2, 'name' => 'Timetable Knowledge Graph Analyst', 'agent_id' => 'agt_tt_kg_analyst', 'gate_name' => 'Knowledge Graph agreement',
                'purpose' => 'Connects the timetable to the Knowledge Graph and reports which subjects, divisions, teachers and schedules the graph confirms — and which relationships are missing.',
                'tasks' => ['Read the standard→subject, standard→division and division→subject (SCHEDULED) edges of this institute.', 'Check each timetabled class, subject and teacher against them.', 'Walk a sample standard through GraphQueryService.', 'List every relationship that is not in the graph.'],
                'tables' => ['timetable'],
                'graph' => ['(Standard)-[:HAS_SUBJECT]->(Subject)', '(Standard)-[:HAS_DIVISION]->(Division)', '(Division)-[:SCHEDULED]->(Subject)', '(Staff) nodes', '(Staff)-[:CLASS_TEACHER_OF]->(Division)', 'GraphQueryService::traverse(standard → subject)'],
                'tools' => [],
                'receives' => 'Agent 1\'s entries.',
                'produces' => 'For each class, subject and teacher: confirmed by the graph, or reported missing.',
                'stored' => 'Run state on the server; one pipeline_step audit row with the graph queries and their row counts.',
                'passes_to' => 'Agent 3 receives the entries and the graph agreement.',
                'validation' => ['Every graph query was answered', 'Confirmed + missing equals the pairs checked', 'Every graph query is bound to this institute'],
                'safeguards' => ['Read-only', 'A relationship that is not in the graph is reported missing, never assumed'],
            ],
            3 => [
                'order' => 3, 'name' => 'Timetable Validation Agent', 'agent_id' => 'agt_tt_validator', 'gate_name' => 'Validation evidence',
                'purpose' => 'Finds teacher clashes, double-booked classes, overlapping periods, subjects not allocated to a standard and classes with no timetable, and re-checks the clashes against the database.',
                'tasks' => ['Group entries by teacher, weekday and period to find a teacher in two classes at once.', 'Find a class with two subjects in one period (batches excluded).', 'Find periods whose times overlap.', 'Compare timetabled subjects with sub_std_map and with the graph.', 'Re-run the clash query in SQL and compare the count.'],
                'tables' => ['timetable', 'period', 'sub_std_map'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 2\'s entries and graph agreement.',
                'produces' => 'A ranked list of issues, each with the entries behind it.',
                'stored' => 'Run state on the server; one pipeline_step audit row.',
                'passes_to' => 'Agent 4 receives the issues.',
                'validation' => ['Clashes found in memory equal clashes found by SQL', 'Every issue points at real entries', 'Merged sessions are not counted as clashes'],
                'safeguards' => ['Read-only', 'Room conflicts are not judged: the table records no room'],
            ],
            4 => [
                'order' => 4, 'name' => 'Timetable Recommendation Agent', 'agent_id' => 'agt_tt_recommender', 'gate_name' => 'Recommendation safety',
                'purpose' => 'Suggests corrections built only from who is actually free and which slots are actually empty. It never changes the timetable.',
                'tasks' => ['For each clash, list teachers of the same subject who are free in that period and free slots where the class and teacher are both free.', 'For allocation and coverage issues, state what must be confirmed.', 'Mark every suggestion as needing authorization.'],
                'tables' => ['timetable'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 3\'s issues.',
                'produces' => 'Recommendations with concrete options, and the issues that have no safe suggestion.',
                'stored' => 'Run state on the server; one pipeline_step audit row.',
                'passes_to' => 'Agent 5 receives the recommendations and the unresolved issues.',
                'validation' => ['Nothing was changed', 'Every suggested teacher is free in the slot suggested', 'Every issue has a recommendation or is listed unresolved'],
                'safeguards' => ['Preview only — the official timetable is never modified'],
            ],
            5 => [
                'order' => 5, 'name' => 'Timetable Summary Agent', 'agent_id' => 'agt_tt_summary', 'gate_name' => 'Report completeness',
                'purpose' => 'Writes the final report: coverage, conflicts, validation results, recommendations, unresolved issues and the graph relationships that were used.',
                'tasks' => ['Compute coverage from Agent 1.', 'Count issues by type and severity.', 'List the graph queries every agent made.', 'Store the report and the cycle history.'],
                'tables' => [], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 4\'s recommendations and everything before it.',
                'produces' => 'The final timetable report.',
                'stored' => 'One pipeline_final audit row for the cycle (once per run id).',
                'passes_to' => 'End of cycle. A person reviews and acts outside this pipeline; the next cycle starts on schedule.',
                'validation' => ['Issue totals reconcile with Agent 3', 'Recommendation totals reconcile with Agent 4', 'Nothing was written to the timetable'],
                'safeguards' => ['Report only'],
            ],
        ];
    }

    // ───────────────────────── scope & live state ─────────────────────────

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        $has = fn (int $y) => DB::table('timetable')->where('sub_institute_id', $inst)->where('syear', $y)->exists();

        if (! empty($options['academic_year']) && $has((int) $options['academic_year'])) {
            return ['year' => (int) $options['academic_year'], 'source' => 'request'];
        }
        if ($base->academicYear && $has($base->academicYear)) {
            return ['year' => $base->academicYear, 'source' => 'session'];
        }
        $latest = DB::table('timetable')->where('sub_institute_id', $inst)->max('syear');
        if ($latest) {
            return ['year' => (int) $latest, 'source' => 'latest_recorded_timetable'];
        }

        return ['year' => null, 'source' => 'unresolved', 'error' => 'this institute has no timetable entries at all.'];
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        $scope = $this->resolveScope($inst, $base, $options);
        $live = [];
        if ($scope['year']) {
            $row = DB::table('timetable')->where('sub_institute_id', $inst)->where('syear', $scope['year'])
                ->selectRaw('COUNT(*) AS entries, COUNT(DISTINCT teacher_id) AS teachers, COUNT(DISTINCT standard_id, division_id) AS classes')->first();
            $live = ['entries' => (int) $row->entries, 'teachers' => (int) $row->teachers, 'classes' => (int) $row->classes];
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
            default => $this->agent5($state),
        };
    }

    // ───────────────────────── small helpers ─────────────────────────

    private function merged(mixed $v): bool
    {
        return ! empty($v) && (string) $v !== '0';
    }

    private function classKey(int $std, int $div): string
    {
        return $std . '|' . $div;
    }

    /** "8 - A" from the lookups, never a borrowed name. */
    private function classLabel(array $lk, int $std, int $div): string
    {
        return $this->stdLabel($lk, $std) . ' · Division ' . ($lk['divisions'][$div] ?? "#{$div}");
    }

    /** The stored week_day as a one-letter code, accepting legacy numbers 1-7 and full names. Empty when unrecognised. */
    private function weekCode(mixed $raw): string
    {
        $v = strtoupper(trim((string) $raw));
        if ($v === '') {
            return '';
        }
        if (ctype_digit($v)) {
            return array_search((int) $v, self::DAY_ORDER, true) ?: '';
        }
        if (strlen($v) > 1) {
            foreach (self::DAYS as $code => $name) {
                if (strcasecmp($name, $v) === 0) {
                    return $code;
                }
            }

            return '';
        }

        return isset(self::DAYS[$v]) ? $v : '';
    }

    private function stdLabel(array $lk, int $std): string
    {
        $n = $lk['standards'][$std] ?? null;

        return $n === null ? "Standard #{$std}" : (preg_match('/^(std|standard)\b/i', (string) $n) ? (string) $n : 'Standard ' . $n);
    }

    private function slot(array $lk, string $day, int $period): string
    {
        $p = $lk['periods'][$period] ?? null;
        $time = $p && $p['start'] !== '' ? ' (' . substr($p['start'], 0, 5) . '–' . substr($p['end'], 0, 5) . ')' : '';

        return (self::DAYS[$day] ?? 'Unknown day') . ', ' . ($p['title'] ?? "Period #{$period}") . $time;
    }

    /** One timetable entry in words: "Entry #12: Standard 7 · Division A — Mathematics — Demo Teacher — Monday, Period 1 (08:00–08:45)". */
    private function entryLine(array $lk, array $e): string
    {
        return "Entry #{$e['id']}: " . $this->classLabel($lk, $e['s'], $e['v']) . ' — ' . ($lk['subjects'][$e['u']] ?? 'no subject') . ' — ' . ($e['t'] > 0 ? $this->teacherName($lk, $e['t']) : 'no teacher') . ' — ' . $this->slot($lk, $e['d'], $e['p']);
    }

    /** Plain-text lists of the standards, divisions, subjects, teachers and entry numbers a set of entries refers to. */
    private function describe(array $lk, array $rows): array
    {
        $std = [];
        $div = [];
        $sub = [];
        $tea = [];
        $ids = [];
        foreach ($rows as $e) {
            $std[$this->stdLabel($lk, $e['s'])] = true;
            $div[$lk['divisions'][$e['v']] ?? "#{$e['v']}"] = true;
            $sub[$lk['subjects'][$e['u']] ?? 'no subject'] = true;
            if ($e['t'] > 0) {
                $tea[$this->teacherName($lk, $e['t'])] = true;
            }
            $ids[] = $e['id'];
        }

        return [
            'standard' => $std ? implode(', ', array_keys($std)) : '—', 'division' => $div ? implode(', ', array_keys($div)) : '—',
            'subject' => $sub ? implode(', ', array_keys($sub)) : '—', 'teacher' => $tea ? implode(', ', array_keys($tea)) : '—',
            'entries' => $ids ? '#' . implode(', #', array_slice($ids, 0, 6)) . (count($ids) > 6 ? ' …' : '') : '—',
        ];
    }

    private function teacherName(array $lk, int $id): string
    {
        return $lk['teachers'][$id]['name'] ?? "Teacher #{$id}";
    }

    private function clip(array $rows, int $n = 50): array
    {
        return array_slice($rows, 0, $n);
    }

    // ───────────────────────── Agent 1 — read ─────────────────────────

    private function agent1(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];

        $total = (int) $this->sql('Timetable size', ['timetable'], fn () => DB::table('timetable')->where('sub_institute_id', $inst)->where('syear', $year)->count());
        $rows = $this->sql('Timetable entries', ['timetable'], fn () => DB::table('timetable')->where('sub_institute_id', $inst)->where('syear', $year)
            ->orderBy('id')->limit(self::MAX_ENTRIES)->get(['id', 'week_day', 'period_id', 'standard_id', 'division_id', 'subject_id', 'teacher_id', 'batch_id', 'merge']));

        $entries = [];
        foreach ($rows as $r) {
            $entries[] = [
                'id' => (int) $r->id, 'd' => $this->weekCode($r->week_day), 'p' => (int) $r->period_id, 's' => (int) $r->standard_id, 'v' => (int) $r->division_id,
                'u' => (int) $r->subject_id, 't' => (int) $r->teacher_id, 'b' => (int) $r->batch_id, 'm' => $this->merged($r->merge) ? 1 : 0,
            ];
        }

        $col = fn (string $k) => array_values(array_unique(array_filter(array_column($entries, $k))));
        $periods = $this->sql('Periods', ['period'], fn () => DB::table('period')->where('sub_institute_id', $inst)->orderBy('sort_order')
            ->get(['id', 'title', 'start_time', 'end_time', 'sort_order', 'academic_section_id']));
        $subjects = $this->sql('Subjects', ['subject'], fn () => DB::table('subject')->where('sub_institute_id', $inst)->whereIn('id', $col('u') ?: [0])->pluck('subject_name', 'id'));
        $standards = $this->sql('Standards', ['standard'], fn () => DB::table('standard')->where('sub_institute_id', $inst)->whereIn('id', $col('s') ?: [0])->pluck('name', 'id'));
        $divisions = $this->sql('Divisions', ['division'], fn () => DB::table('division')->where('sub_institute_id', $inst)->whereIn('id', $col('v') ?: [0])->pluck('name', 'id'));
        $teachers = $this->sql('Teachers', ['tbluser'], fn () => DB::table('tbluser')->where('sub_institute_id', $inst)->whereIn('id', $col('t') ?: [0])
            ->get(['id', 'status', DB::raw("TRIM(CONCAT_WS(' ', first_name, last_name)) AS name")])->keyBy('id'));
        $enrolled = $this->sql('Classes with enrolled students', ['tblstudent_enrollment'], fn () => DB::table('tblstudent_enrollment')
            ->where('sub_institute_id', $inst)->where('syear', $year)->whereNull('end_date')
            ->selectRaw('standard_id, section_id, COUNT(DISTINCT student_id) AS n')->groupBy('standard_id', 'section_id')->get());

        $lk = ['periods' => [], 'subjects' => $subjects->all(), 'standards' => $standards->all(), 'divisions' => $divisions->all(), 'teachers' => []];
        foreach ($periods as $p) {
            $lk['periods'][(int) $p->id] = ['title' => (string) $p->title, 'start' => (string) $p->start_time, 'end' => (string) $p->end_time, 'section' => (int) $p->academic_section_id, 'sort' => (int) $p->sort_order];
        }
        foreach ($teachers as $id => $t) {
            $lk['teachers'][(int) $id] = ['name' => (string) $t->name, 'active' => (string) $t->status === '1'];
        }

        // Completeness — each count is a real filter over the entries just read.
        $c = ['no_weekday' => 0, 'no_teacher' => 0, 'teacher_not_in_institute' => 0, 'teacher_inactive' => 0, 'no_subject' => 0, 'unknown_subject' => 0, 'no_period' => 0, 'unknown_period' => 0, 'unknown_class' => 0];
        $weekdays = [];
        foreach ($entries as $e) {
            $weekdays[$e['d']] = ($weekdays[$e['d']] ?? 0) + 1;
            if ($e['d'] === '') {
                $c['no_weekday']++;
            }
            if ($e['t'] <= 0) {
                $c['no_teacher']++;
            } elseif (! isset($lk['teachers'][$e['t']])) {
                $c['teacher_not_in_institute']++;
            } elseif (! $lk['teachers'][$e['t']]['active']) {
                $c['teacher_inactive']++;
            }
            if ($e['u'] <= 0) {
                $c['no_subject']++;
            } elseif (! isset($lk['subjects'][$e['u']])) {
                $c['unknown_subject']++;
            }
            if ($e['p'] <= 0) {
                $c['no_period']++;
            } elseif (! isset($lk['periods'][$e['p']])) {
                $c['unknown_period']++;
            }
            if ($e['s'] <= 0 || $e['v'] <= 0 || ! isset($lk['standards'][$e['s']]) || ! isset($lk['divisions'][$e['v']])) {
                $c['unknown_class']++;
            }
        }
        uksort($weekdays, fn ($a, $b) => (self::DAY_ORDER[$a] ?? 9) <=> (self::DAY_ORDER[$b] ?? 9));

        $ttClasses = [];
        foreach ($entries as $e) {
            $ttClasses[$this->classKey($e['s'], $e['v'])] = ($ttClasses[$this->classKey($e['s'], $e['v'])] ?? 0) + 1;
        }
        $students = [];
        $gaps = [];
        foreach ($enrolled as $r) {
            if ((int) $r->standard_id <= 0 || (int) $r->section_id <= 0) {
                continue;
            }
            $k = $this->classKey((int) $r->standard_id, (int) $r->section_id);
            $students[$k] = (int) $r->n;
            if (! isset($ttClasses[$k])) {
                $gaps[] = ['key' => $k, 'standard_id' => (int) $r->standard_id, 'division_id' => (int) $r->section_id, 'students' => (int) $r->n];
            }
        }
        // Names for classes that only exist in the enrolment (no timetable row names them).
        $gapStd = array_values(array_unique(array_column($gaps, 'standard_id')));
        $gapDiv = array_values(array_unique(array_column($gaps, 'division_id')));
        if ($gaps !== []) {
            $lk['standards'] += $this->sql('Standards without a timetable', ['standard'], fn () => DB::table('standard')->where('sub_institute_id', $inst)->whereIn('id', $gapStd)->pluck('name', 'id'))->all();
            $lk['divisions'] += $this->sql('Divisions without a timetable', ['division'], fn () => DB::table('division')->where('sub_institute_id', $inst)->whereIn('id', $gapDiv)->pluck('name', 'id'))->all();
        }
        $expected = count($students);
        $covered = count(array_intersect_key($students, $ttClasses));
        $weekdayTotal = array_sum($weekdays);
        $problemEntries = array_sum($c);

        $dayRows = [];
        foreach ($weekdays as $d => $n) {
            $dayRows[] = ['day' => self::DAYS[$d] ?? 'Unrecognised', 'entries' => $n];
        }
        $compRows = [];
        foreach ([
            'no_weekday' => 'Entry has no recognisable weekday', 'no_teacher' => 'Entry has no teacher', 'teacher_not_in_institute' => 'Teacher is not a user of this institute', 'teacher_inactive' => 'Teacher account is inactive',
            'no_subject' => 'Entry has no subject', 'unknown_subject' => 'Subject is not in this institute', 'no_period' => 'Entry has no period', 'unknown_period' => 'Period is not in this institute', 'unknown_class' => 'Class is incomplete or unknown',
        ] as $k => $label) {
            $compRows[] = ['check' => $label, 'entries' => $c[$k], 'result' => $c[$k] === 0 ? 'complete' : 'needs correction'];
        }
        // The records themselves: who is where, when — built from the entries just read.
        $dayRank = fn (string $d) => self::DAY_ORDER[$d] ?? 9;
        $classStat = [];
        $teacherStat = [];
        $subjectStat = [];
        $periodUse = [];
        foreach ($entries as $e) {
            $ck = $this->classKey($e['s'], $e['v']);
            $classStat[$ck]['entries'] = ($classStat[$ck]['entries'] ?? 0) + 1;
            $classStat[$ck]['teachers'][$e['t']] = true;
            $classStat[$ck]['subjects'][$e['u']] = true;
            $teacherStat[$e['t']]['entries'] = ($teacherStat[$e['t']]['entries'] ?? 0) + 1;
            $teacherStat[$e['t']]['classes'][$ck] = true;
            $subjectStat[$e['u']]['entries'] = ($subjectStat[$e['u']]['entries'] ?? 0) + 1;
            $subjectStat[$e['u']]['standards'][$e['s']] = true;
            $periodUse[$e['p']] = ($periodUse[$e['p']] ?? 0) + 1;
        }
        $entryRows = [];
        foreach ($entries as $e) {
            $per = $lk['periods'][$e['p']] ?? null;
            $entryRows[] = [
                'standard' => $this->stdLabel($lk, $e['s']), 'division' => $lk['divisions'][$e['v']] ?? "#{$e['v']}", 'day' => self::DAYS[$e['d']] ?? '—',
                'period' => $per ? $per['title'] : "Period #{$e['p']}",
                'time' => $per && $per['start'] !== '' ? substr($per['start'], 0, 5) . '–' . substr($per['end'], 0, 5) : '—',
                'subject' => $lk['subjects'][$e['u']] ?? ($e['u'] ? "Subject #{$e['u']}" : '—'), 'teacher' => $e['t'] > 0 ? $this->teacherName($lk, $e['t']) : '—',
                'entry' => '#' . $e['id'] . trim(($e['m'] ? ' merged' : '') . ($e['b'] > 0 ? ' batch ' . $e['b'] : '')),
                '_o' => [$e['s'], $e['v'], $dayRank($e['d']), $per['sort'] ?? 99],
                '_t' => [$e['t'] > 0 ? $this->teacherName($lk, $e['t']) : '~', $dayRank($e['d']), $per['sort'] ?? 99],
            ];
        }
        usort($entryRows, fn ($a, $b) => $a['_o'] <=> $b['_o']);
        $teacherSchedule = $entryRows;
        usort($teacherSchedule, fn ($a, $b) => $a['_t'] <=> $b['_t']);
        $scheduleRows = array_map(fn ($r) => ['teacher' => $r['teacher'], 'day' => $r['day'], 'period' => $r['period'], 'time' => $r['time'], 'standard' => $r['standard'], 'division' => $r['division'], 'subject' => $r['subject'], 'entry' => $r['entry']], $teacherSchedule);
        $entryRows = array_map(function ($r) {
            unset($r['_o'], $r['_t']);

            return $r;
        }, $entryRows);
        $classRows = [];
        foreach ($classStat as $ck => $s) {
            [$cs, $cv] = array_map('intval', explode('|', $ck));
            $classRows[] = ['class' => $this->classLabel($lk, $cs, $cv), 'students' => $students[$ck] ?? '—', 'entries' => $s['entries'], 'teachers' => count($s['teachers']), 'subjects' => count($s['subjects'])];
        }
        usort($classRows, fn ($a, $b) => $a['class'] <=> $b['class']);
        $teacherRows = [];
        foreach ($teacherStat as $tid => $s) {
            $teacherRows[] = ['teacher' => $tid > 0 ? $this->teacherName($lk, $tid) : '(no teacher)', 'account' => $tid > 0 ? (isset($lk['teachers'][$tid]) ? ($lk['teachers'][$tid]['active'] ? 'active' : 'inactive') : 'not in this institute') : '—', 'entries' => $s['entries'], 'classes' => count($s['classes'])];
        }
        usort($teacherRows, fn ($a, $b) => $b['entries'] <=> $a['entries']);
        $subjectRows = [];
        foreach ($subjectStat as $uid => $s) {
            $subjectRows[] = ['subject' => $lk['subjects'][$uid] ?? ($uid ? "Subject #{$uid}" : '(no subject)'), 'entries' => $s['entries'], 'standards' => count($s['standards'])];
        }
        usort($subjectRows, fn ($a, $b) => $b['entries'] <=> $a['entries']);
        $periodRows = [];
        foreach ($lk['periods'] as $pid => $p) {
            $periodRows[] = ['period' => $p['title'], 'start' => substr($p['start'], 0, 5) ?: '—', 'end' => substr($p['end'], 0, 5) ?: '—', 'entries' => $periodUse[$pid] ?? 0, '_o' => $p['sort']];
        }
        usort($periodRows, fn ($a, $b) => $a['_o'] <=> $b['_o']);
        $periodRows = array_map(function ($r) {
            unset($r['_o']);

            return $r;
        }, $periodRows);

        $gapRows = array_map(fn ($g) => ['class' => $this->classLabel($lk, $g['standard_id'], $g['division_id']), 'students' => $g['students'], 'result' => 'students enrolled, no timetable'], $gaps);
        usort($gapRows, fn ($a, $b) => $b['students'] <=> $a['students']);

        return [
            'tool' => 'timetable + period + subject + standard + division + tbluser + tblstudent_enrollment',
            'input' => ['academic_year' => $year],
            'summary' => ['entries' => $total, 'classes' => count($ttClasses), 'teachers' => count($col('t')), 'classes_without_timetable' => count($gaps)],
            'records' => ['fetched' => $total, 'processed' => count($entries), 'produced' => count($entries)],
            'metrics' => [
                ['label' => 'Timetable entries', 'value' => $total],
                ['label' => 'Classes with a timetable', 'value' => count($ttClasses)],
                ['label' => 'Teachers scheduled', 'value' => count($col('t'))],
                ['label' => 'Subjects scheduled', 'value' => count($col('u'))],
                ['label' => 'Entries needing correction', 'value' => $problemEntries],
                ['label' => 'Classes with students but no timetable', 'value' => count($gaps)],
            ],
            'tables' => [
                $this->table('entries', 'Timetable entries read — one row per class period (standard, division, day, period, subject, teacher)', [['standard', 'Standard'], ['division', 'Division'], ['day', 'Day'], ['period', 'Period'], ['time', 'Time'], ['subject', 'Subject'], ['teacher', 'Teacher'], ['entry', 'Timetable entry']], $this->clip($entryRows, 200), count($entryRows)),
                $this->table('teacher_schedule', 'Who teaches what, when (grouped by teacher)', [['teacher', 'Teacher'], ['day', 'Day'], ['period', 'Period'], ['time', 'Time'], ['standard', 'Standard'], ['division', 'Division'], ['subject', 'Subject'], ['entry', 'Timetable entry']], $this->clip($scheduleRows, 200), count($scheduleRows)),
                $this->table('classes', 'Classes in the timetable', [['class', 'Class'], ['students', 'Students enrolled'], ['entries', 'Entries'], ['teachers', 'Teachers'], ['subjects', 'Subjects']], $this->clip($classRows, 200), count($classRows)),
                $this->table('teachers', 'Teachers scheduled', [['teacher', 'Teacher'], ['account', 'Account'], ['entries', 'Entries'], ['classes', 'Classes']], $this->clip($teacherRows, 200), count($teacherRows)),
                $this->table('subjects', 'Subjects scheduled', [['subject', 'Subject'], ['entries', 'Entries'], ['standards', 'Standards']], $this->clip($subjectRows, 200), count($subjectRows)),
                $this->table('periods', 'Periods of the institute', [['period', 'Period'], ['start', 'Start'], ['end', 'End'], ['entries', 'Entries using it']], $periodRows, count($periodRows)),
                $this->table('days', 'Entries by weekday', [['day', 'Weekday'], ['entries', 'Entries']], $dayRows),
                $this->table('completeness', 'Completeness of the register', [['check', 'Check'], ['entries', 'Entries'], ['result', 'Result']], $compRows),
                $this->table('coverage', 'Classes with enrolled students and no timetable', [['class', 'Class'], ['students', 'Students'], ['result', 'Result']], $this->clip($gapRows, 200), count($gapRows)),
            ],
            'findings' => array_values(array_filter([
                $classRows ? 'Classes read: ' . implode('; ', array_slice(array_column($classRows, 'class'), 0, 8)) . (count($classRows) > 8 ? '; … and ' . (count($classRows) - 8) . ' more' : '') . '.' : null,
                "{$total} timetable entr" . ($total === 1 ? 'y' : 'ies') . " for {$year}, across " . count($ttClasses) . ' class(es) and ' . count($col('t')) . ' teacher(s).',
                $expected > 0 ? "{$covered} of {$expected} class(es) that have students enrolled in {$year} have a timetable." : 'No enrolled students were found for this year, so coverage could not be compared.',
                $total > count($entries) ? 'The register is larger than this agent reads in one cycle (' . self::MAX_ENTRIES . ' entries).' : null,
            ])),
            'sources' => ['timetable', 'period', 'subject', 'standard', 'division', 'tbluser', 'tblstudent_enrollment'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst} from the signed-in session."],
                'academic_year_resolved' => [(bool) $year, "Academic year {$year} ({$state['year_source']})."],
                'register_has_entries' => [$total > 0, "{$total} entr" . ($total === 1 ? 'y' : 'ies') . " in {$year}."],
                'weekday_totals_reconcile' => [$weekdayTotal === count($entries), "Weekday totals add up to {$weekdayTotal} of " . count($entries) . ' entries read.'],
                'register_read_in_full' => [$total === count($entries), count($entries) . " of {$total} entries read."],
            ],
            'handoff' => ['entries_to_analyse' => [$entries !== [], count($entries) . ' entr' . (count($entries) === 1 ? 'y' : 'ies') . ' to analyse.']],
            'handoff_message' => count($entries) . ' timetable entries (' . count($ttClasses) . ' classes' . ($classRows ? ', e.g. ' . implode('; ', array_slice(array_column($classRows, 'class'), 0, 3)) : '') . '; ' . count($col('t')) . ' teachers; ' . count($col('u')) . ' subjects; ' . count($lk['periods']) . ' periods) were handed to Agent 2, which checks them against the Knowledge Graph.',
            'stop' => $entries === [] ? "No timetable entry exists for {$year}, so Agents 2–5 had nothing to do." : null,
            'final' => $entries === [] ? ['headline' => "No timetable entry exists for {$year}.", 'next_action' => 'Create the timetable first.'] : null,
            'data' => ['teacher_count' => count($col('t')), 'subject_count' => count($col('u')), 'entries' => $entries, 'lk' => $lk, 'completeness' => $c, 'class_students' => $students, 'class_entries' => $ttClasses, 'coverage_gaps' => $gaps, 'expected_classes' => $expected, 'covered_classes' => $covered, 'entry_total' => $total],
        ];
    }

    // ───────────────────────── Agent 2 — Knowledge Graph ─────────────────────────

    private function agent2(array $state, McpRequestContext $ctx): array
    {
        $inst = $state['inst'];
        $entries = $state['data']['entries'];
        $lk = $state['data']['lk'];
        $g = app(AcademicGraphService::class);

        $teacherIds = array_values(array_unique(array_filter(array_column($entries, 't'))));
        $stdSub = $this->graph('Subjects allocated to each standard', '(Standard)-[:HAS_SUBJECT]->(Subject)', fn () => [$g->standardSubjects($inst)], fn ($r) => array_sum(array_map('count', $r[0] ?? [])));
        $stdDiv = $this->graph('Divisions of each standard', '(Standard)-[:HAS_DIVISION]->(Division)', fn () => [$g->standardDivisions($inst)], fn ($r) => array_sum(array_map('count', $r[0] ?? [])));
        $sched = $this->graph('Subjects scheduled per division', '(Division)-[:SCHEDULED]->(Subject)', fn () => [$g->scheduledSubjects($inst)], fn ($r) => array_sum(array_map('count', $r[0] ?? [])));
        $staff = $this->graph('Teachers present as Staff nodes', '(Staff)', fn () => $g->staffPresent($inst, $teacherIds));
        $cteach = $this->graph('Class teachers', '(Staff)-[:CLASS_TEACHER_OF]->(Division)', fn () => [$g->classTeachers($inst)], fn ($r) => array_sum(array_map('count', $r[0] ?? [])));

        $firstStd = null;
        $perStd = array_count_values(array_column($entries, 's'));
        arsort($perStd);
        foreach (array_keys($perStd) as $sid) {
            if ($sid > 0) {
                $firstStd = (int) $sid;
                break;
            }
        }
        $trace = $firstStd ? $this->traversalEvidence('Sample traversal from ' . $this->stdLabel($lk, $firstStd), 'standard', $firstStd, ['subject'], $ctx, 50) : ['ok' => true, 'nodes' => 0, 'edges' => 0, 'sources' => [], 'truncated' => false, 'error' => null, 'relations' => []];

        $okAll = $stdSub['ok'] && $stdDiv['ok'] && $sched['ok'] && $staff['ok'] && $cteach['ok'];
        $stdSubMap = $stdSub['rows'][0] ?? [];
        $stdDivMap = $stdDiv['rows'][0] ?? [];
        $schedMap = $sched['rows'][0] ?? [];
        $staffSet = array_flip($staff['rows']);
        $ctMap = $cteach['rows'][0] ?? [];

        // Distinct things the timetable asserts, each checked against the graph.
        $pairs = [];
        $divs = [];
        $schedPairs = [];
        $classes = [];
        foreach ($entries as $e) {
            if ($e['s'] > 0 && $e['u'] > 0) {
                $pairs[$e['s'] . '|' . $e['u']] = ($pairs[$e['s'] . '|' . $e['u']] ?? 0) + 1;
            }
            if ($e['s'] > 0 && $e['v'] > 0) {
                $divs[$e['s'] . '|' . $e['v']] = ($divs[$e['s'] . '|' . $e['v']] ?? 0) + 1;
                $classes[$e['v']] = true;
            }
            if ($e['v'] > 0 && $e['u'] > 0) {
                $schedPairs[$e['v'] . '|' . $e['u']] = true;
            }
        }
        $missSub = [];
        $missDiv = [];
        $missSched = 0;
        foreach ($pairs as $k => $n) {
            [$s, $u] = array_map('intval', explode('|', $k));
            if (! in_array($u, $stdSubMap[$s] ?? [], true)) {
                $missSub[$k] = $n;
            }
        }
        foreach ($divs as $k => $n) {
            [$s, $v] = array_map('intval', explode('|', $k));
            if (! in_array($v, $stdDivMap[$s] ?? [], true)) {
                $missDiv[$k] = $n;
            }
        }
        foreach (array_keys($schedPairs) as $k) {
            [$v, $u] = array_map('intval', explode('|', $k));
            if (! in_array($u, $schedMap[$v] ?? [], true)) {
                $missSched++;
            }
        }
        $missTeachers = array_values(array_filter($teacherIds, fn ($t) => ! isset($staffSet[$t])));
        $classesWithCt = count(array_filter(array_keys($classes), fn ($v) => ! empty($ctMap[$v])));

        $missRows = [];
        foreach ($missSub as $k => $n) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $missRows[] = ['relationship' => '(Standard)-[:HAS_SUBJECT]->(Subject)', 'missing' => $this->stdLabel($lk, $s) . ' → ' . ($lk['subjects'][$u] ?? "Subject #{$u}"), 'timetable_entries' => $n];
        }
        foreach ($missDiv as $k => $n) {
            [$s, $v] = array_map('intval', explode('|', $k));
            $missRows[] = ['relationship' => '(Standard)-[:HAS_DIVISION]->(Division)', 'missing' => $this->classLabel($lk, $s, $v), 'timetable_entries' => $n];
        }
        foreach ($missTeachers as $t) {
            $missRows[] = ['relationship' => '(Staff) node', 'missing' => $this->teacherName($lk, $t), 'timetable_entries' => count(array_filter($entries, fn ($e) => $e['t'] === $t))];
        }
        usort($missRows, fn ($a, $b) => $b['timetable_entries'] <=> $a['timetable_entries']);

        $pairRows = [];
        foreach ($pairs as $k => $n) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $pairRows[] = ['standard' => $this->stdLabel($lk, $s), 'subject' => $lk['subjects'][$u] ?? "Subject #{$u}", 'entries' => $n, 'graph' => isset($missSub[$k]) ? 'no HAS_SUBJECT edge' : 'confirmed'];
        }
        usort($pairRows, fn ($a, $b) => ($b['graph'] !== 'confirmed') <=> ($a['graph'] !== 'confirmed') ?: $a['standard'] <=> $b['standard']);
        $teacherGraphRows = [];
        foreach ($teacherIds as $t) {
            $teacherGraphRows[] = ['teacher' => $this->teacherName($lk, $t), 'entries' => count(array_filter($entries, fn ($e) => $e['t'] === $t)), 'graph' => isset($staffSet[$t]) ? 'Staff node found' : 'not in the graph'];
        }
        usort($teacherGraphRows, fn ($a, $b) => ($b['graph'] !== 'Staff node found') <=> ($a['graph'] !== 'Staff node found') ?: $b['entries'] <=> $a['entries']);
        $classGraphRows = [];
        foreach ($divs as $k => $n) {
            [$s, $v] = array_map('intval', explode('|', $k));
            $ct = $ctMap[$v] ?? [];
            $classGraphRows[] = [
                'standard' => $this->stdLabel($lk, $s), 'division' => $lk['divisions'][$v] ?? "#{$v}", 'entries' => $n,
                'division_in_graph' => isset($missDiv[$k]) ? 'not under this standard' : 'confirmed',
                'class_teacher_in_graph' => $ct ? implode(', ', array_map(fn ($id) => $lk['teachers'][$id]['name'] ?? "Staff #{$id}", array_slice($ct, 0, 2))) : 'none recorded',
            ];
        }
        usort($classGraphRows, fn ($a, $b) => [$a['standard'], $a['division']] <=> [$b['standard'], $b['division']]);
        $missNames = array_slice(array_map(fn ($r) => $r['standard'] . ' → ' . $r['subject'], array_filter($pairRows, fn ($r) => $r['graph'] !== 'confirmed')), 0, 3);
        $used = [
            ['edge' => '(Standard)-[:HAS_SUBJECT]->(Subject)', 'checked' => count($pairs), 'confirmed' => count($pairs) - count($missSub), 'purpose' => 'Is the timetabled subject allocated to that standard?'],
            ['edge' => '(Standard)-[:HAS_DIVISION]->(Division)', 'checked' => count($divs), 'confirmed' => count($divs) - count($missDiv), 'purpose' => 'Does that division exist under that standard?'],
            ['edge' => '(Division)-[:SCHEDULED]->(Subject)', 'checked' => count($schedPairs), 'confirmed' => count($schedPairs) - $missSched, 'purpose' => 'Does the graph already schedule that subject for that division?'],
            ['edge' => '(Staff) node', 'checked' => count($teacherIds), 'confirmed' => count($teacherIds) - count($missTeachers), 'purpose' => 'Is the teacher a person the graph knows?'],
            ['edge' => '(Staff)-[:CLASS_TEACHER_OF]->(Division)', 'checked' => count($classes), 'confirmed' => $classesWithCt, 'purpose' => 'Does the class have a class teacher in the graph?'],
        ];

        $subjConfirmed = count($pairs) - count($missSub);
        $divConfirmed = count($divs) - count($missDiv);

        return [
            'tool' => 'GraphQueryService + AcademicGraphService (Cypher, read-only)',
            'input' => ['entries' => count($entries), 'distinct_standard_subject_pairs' => count($pairs), 'teachers' => count($teacherIds)],
            'summary' => ['kg_ok' => $okAll, 'subject_pairs_missing' => count($missSub), 'divisions_missing' => count($missDiv), 'teachers_missing' => count($missTeachers), 'traversal_nodes' => $trace['nodes'], 'traversal_edges' => $trace['edges']],
            'records' => ['fetched' => count($entries), 'processed' => count($pairs) + count($divs) + count($teacherIds), 'produced' => count($missRows)],
            'metrics' => [
                ['label' => 'Graph queries answered', 'value' => count(array_filter([$stdSub, $stdDiv, $sched, $staff, $cteach], fn ($x) => $x['ok'])) . ' of 5'],
                ['label' => 'Standard→subject pairs confirmed', 'value' => $subjConfirmed . ' of ' . count($pairs)],
                ['label' => 'Standard→division pairs confirmed', 'value' => $divConfirmed . ' of ' . count($divs)],
                ['label' => 'Division→subject SCHEDULED edges present', 'value' => (count($schedPairs) - $missSched) . ' of ' . count($schedPairs)],
                ['label' => 'Teachers found as Staff nodes', 'value' => (count($teacherIds) - count($missTeachers)) . ' of ' . count($teacherIds)],
                ['label' => 'Sample traversal', 'value' => $trace['nodes'] . ' nodes / ' . $trace['edges'] . ' edges'],
            ],
            'tables' => [
                $this->table('kg_used', 'Knowledge Graph relationships used', [['edge', 'Relationship'], ['checked', 'Checked'], ['confirmed', 'Confirmed'], ['purpose', 'Why']], $used),
                $this->table('kg_classes', 'Classes: timetable vs graph (division under its standard, class teacher)', [['standard', 'Standard'], ['division', 'Division'], ['entries', 'Timetable entries'], ['division_in_graph', 'Division in graph'], ['class_teacher_in_graph', 'Class teacher in graph']], $this->clip($classGraphRows, 200), count($classGraphRows)),
                $this->table('kg_pairs', 'Standard · subject pairs: timetable vs graph', [['standard', 'Standard'], ['subject', 'Subject'], ['entries', 'Timetable entries'], ['graph', 'Graph says']], $this->clip($pairRows, 200), count($pairRows)),
                $this->table('kg_teachers', 'Teachers: timetable vs graph', [['teacher', 'Teacher'], ['entries', 'Timetable entries'], ['graph', 'Graph says']], $this->clip($teacherGraphRows, 200), count($teacherGraphRows)),
                $this->table('kg_missing', 'Relationships missing from the graph', [['relationship', 'Relationship'], ['missing', 'Missing'], ['timetable_entries', 'Timetable entries']], $this->clip($missRows), count($missRows), 'Reported, not assumed: a missing edge may mean the graph has not been refreshed, or that the timetable is wrong. Agent 3 cross-checks the database.'),
            ],
            'findings' => array_values(array_filter([
                $okAll ? null : 'Part of the Knowledge Graph could not be read: ' . implode(' | ', array_filter([$stdSub['error'], $stdDiv['error'], $sched['error'], $staff['error'], $cteach['error']])),
                'The graph holds no room or period node and no teacher-to-subject edge for this institute, so those relationships cannot be checked against it; the timetable table is the only source for them.',
                count($missSub) > 0 ? count($missSub) . ' timetabled standard→subject pair(s) have no HAS_SUBJECT edge in the graph.' : 'Every timetabled standard→subject pair is confirmed by the graph.',
                $trace['ok'] ? ($firstStd ? "GraphQueryService walked {$trace['nodes']} node(s) and {$trace['edges']} edge(s) from " . $this->stdLabel($lk, $firstStd) . ' (' . json_encode($trace['sources']) . ').' : null) : 'Sample traversal failed: ' . $trace['error'],
            ])),
            'sources' => ['Neo4j: Standard, Subject, Division, Staff', 'timetable'],
            'gate_checks' => [
                'graph_queries_answered' => [$okAll, $okAll ? 'All five graph reads were answered.' : 'A graph read failed; see the trace.'],
                'tenant_bound' => [$inst > 0, "Every Cypher pattern binds sub_institute_id = {$inst} on each node; GraphQueryService re-applies the caller's tenant on each hop."],
                'subject_pairs_reconcile' => [$subjConfirmed + count($missSub) === count($pairs), "{$subjConfirmed} confirmed + " . count($missSub) . ' missing = ' . count($pairs) . ' pairs.'],
                'division_pairs_reconcile' => [$divConfirmed + count($missDiv) === count($divs), "{$divConfirmed} confirmed + " . count($missDiv) . ' missing = ' . count($divs) . ' pairs.'],
            ],
            'handoff' => ['entries_and_graph_agreement' => [$entries !== [], count($entries) . ' entries and the graph agreement for them.']],
            'handoff_message' => count($entries) . ' timetable entries were handed to Agent 3 together with the graph\'s answer: ' . (count($pairs) - count($missSub)) . ' of ' . count($pairs) . ' standard–subject pairs confirmed' . ($missNames ? ' (not in the graph: ' . implode(', ', $missNames) . (count($missSub) > 3 ? ', …' : '') . ')' : '') . '; ' . (count($teacherIds) - count($missTeachers)) . ' of ' . count($teacherIds) . ' teachers found in the graph.',
            'data' => ['kg_missing_pairs' => array_keys($missSub), 'kg_missing_divs' => array_keys($missDiv), 'kg_missing_teachers' => $missTeachers, 'kg_used' => $used, 'kg_trace' => ['nodes' => $trace['nodes'], 'edges' => $trace['edges']], 'kg_missing_rows' => count($missRows)],
        ];
    }

    // ───────────────────────── Agent 3 — validation ─────────────────────────

    private function agent3(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $entries = $state['data']['entries'];
        $lk = $state['data']['lk'];
        $kgMissingPairs = array_flip($state['data']['kg_missing_pairs']);
        $issues = [];
        $byId = array_column($entries, null, 'id');
        $add = function (array $i) use (&$issues, $byId, $lk) {
            $i['id'] = 'T' . (count($issues) + 1);
            $rows = array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, array_slice($i['entry_ids'] ?? [], 0, 30))));
            $d = $this->describe($lk, $rows);
            $i['standard'] = $rows ? $d['standard'] : (! empty($i['standard_id']) ? $this->stdLabel($lk, (int) $i['standard_id']) : '—');
            $i['division'] = $rows ? $d['division'] : (! empty($i['division_id']) ? ($lk['divisions'][(int) $i['division_id']] ?? '—') : '—');
            $i['subject'] = $rows ? $d['subject'] : ($i['subject'] ?? (! empty($i['subject_id']) ? ($lk['subjects'][(int) $i['subject_id']] ?? '—') : '—'));
            $i['teacher'] = $i['teacher'] ?? ($rows ? $d['teacher'] : '—');
            $i['entries'] = $d['entries'];
            $issues[] = $i;
        };

        // 1. Teacher in two different classes at the same weekday + period.
        $slots = [];
        foreach ($entries as $e) {
            if ($e['t'] > 0 && $e['p'] > 0 && $e['d'] !== '') {
                $slots[$e['t'] . '|' . $e['d'] . '|' . $e['p']][] = $e;
            }
        }
        $clashes = 0;
        $mergedSessions = 0;
        foreach ($slots as $k => $group) {
            $cls = array_unique(array_map(fn ($e) => $this->classKey($e['s'], $e['v']), $group));
            if (count($cls) < 2) {
                continue;
            }
            if (count(array_filter($group, fn ($e) => $e['m'] === 0)) === 0) {
                $mergedSessions++;
                continue;
            }
            $clashes++;
            $f = $group[0];
            $add([
                'type' => 'teacher_clash', 'severity' => 'high', 'teacher_id' => $f['t'], 'weekday' => $f['d'], 'period_id' => $f['p'],
                'teacher' => $this->teacherName($lk, $f['t']), 'when' => $this->slot($lk, $f['d'], $f['p']),
                'class' => implode(' and ', array_map(fn ($c) => $this->classLabel($lk, ...array_map('intval', explode('|', $c))), array_values($cls))),
                'detail' => $this->teacherName($lk, $f['t']) . ' is assigned to ' . count($cls) . ' different classes at the same time (' . $this->slot($lk, $f['d'], $f['p']) . '): ' . implode(' and ', array_map(fn ($e) => $this->classLabel($lk, $e['s'], $e['v']) . ' (' . ($lk['subjects'][$e['u']] ?? 'no subject') . ', entry #' . $e['id'] . ')', $group)) . '. One teacher cannot be in both rooms.',
                'entry_ids' => array_column($group, 'id'),
            ]);
        }

        // 2. A class with two subjects in one period (a batch split is legitimate and skipped).
        $classSlots = [];
        foreach ($entries as $e) {
            if ($e['s'] > 0 && $e['v'] > 0 && $e['p'] > 0 && $e['d'] !== '') {
                $classSlots[$e['s'] . '|' . $e['v'] . '|' . $e['d'] . '|' . $e['p']][] = $e;
            }
        }
        $doubleBooked = 0;
        $duplicates = 0;
        foreach ($classSlots as $group) {
            if (count($group) < 2 || count(array_filter($group, fn ($e) => $e['b'] > 0)) > 0 || count(array_filter($group, fn ($e) => $e['m'] === 1)) > 0) {
                continue;
            }
            $subs = array_unique(array_column($group, 'u'));
            $f = $group[0];
            if (count($subs) === 1 && count(array_unique(array_column($group, 't'))) === 1) {
                $duplicates++;
                $add(['type' => 'duplicate_entry', 'severity' => 'low', 'class' => $this->classLabel($lk, $f['s'], $f['v']), 'when' => $this->slot($lk, $f['d'], $f['p']), 'weekday' => $f['d'], 'period_id' => $f['p'], 'standard_id' => $f['s'], 'division_id' => $f['v'], 'subject_id' => $f['u'], 'teacher_id' => $f['t'], 'teacher' => $this->teacherName($lk, $f['t']),
                    'detail' => count($group) . ' identical entries (' . implode(', ', array_map(fn ($e) => '#' . $e['id'], $group)) . ') exist for ' . $this->classLabel($lk, $f['s'], $f['v']) . ', ' . ($lk['subjects'][$f['u']] ?? 'no subject') . ', ' . $this->slot($lk, $f['d'], $f['p']) . '; only one is needed.', 'entry_ids' => array_column($group, 'id')]);
                continue;
            }
            $doubleBooked++;
            $add(['type' => 'class_double_booked', 'severity' => 'medium', 'class' => $this->classLabel($lk, $f['s'], $f['v']), 'when' => $this->slot($lk, $f['d'], $f['p']), 'weekday' => $f['d'], 'period_id' => $f['p'], 'standard_id' => $f['s'], 'division_id' => $f['v'], 'subject_id' => $f['u'], 'teacher_id' => $f['t'], 'teacher' => $this->teacherName($lk, $f['t']),
                'detail' => $this->classLabel($lk, $f['s'], $f['v']) . ' has ' . count($subs) . ' different subjects in the same period (' . $this->slot($lk, $f['d'], $f['p']) . '): ' . implode(' and ', array_map(fn ($e) => ($lk['subjects'][$e['u']] ?? 'no subject') . ' with ' . ($e['t'] > 0 ? $this->teacherName($lk, $e['t']) : 'no teacher') . ' (entry #' . $e['id'] . ')', $group)) . '. A class can only attend one of them.',
                'entry_ids' => array_column($group, 'id')]);
        }

        // 3. Periods whose times overlap inside one academic section.
        $bySection = [];
        foreach ($lk['periods'] as $pid => $p) {
            if ($p['start'] !== '' && $p['end'] !== '') {
                $bySection[$p['section']][] = ['id' => $pid] + $p;
            }
        }
        $usedPeriods = array_count_values(array_column($entries, 'p'));
        $overlaps = 0;
        foreach ($bySection as $list) {
            usort($list, fn ($a, $b) => strcmp($a['start'], $b['start']));
            for ($i = 1; $i < count($list); $i++) {
                if (strcmp($list[$i]['start'], $list[$i - 1]['end']) < 0) {
                    $overlaps++;
                    $a = $list[$i - 1];
                    $b = $list[$i];
                    $add(['type' => 'overlapping_periods', 'severity' => 'medium', 'class' => null, 'teacher' => null, 'when' => "{$a['title']} / {$b['title']}", 'period_id' => $b['id'],
                        'detail' => "Period '{$a['title']}' ({$a['start']}–{$a['end']}) overlaps '{$b['title']}' ({$b['start']}–{$b['end']}); " . (($usedPeriods[$a['id']] ?? 0) + ($usedPeriods[$b['id']] ?? 0)) . ' timetable entries use them.', 'entry_ids' => []]);
                }
            }
        }

        // 4. Subjects not allocated to the standard — database truth first, graph as the second opinion.
        $stdIds = array_values(array_unique(array_filter(array_column($entries, 's'))));
        $mapRows = $this->sql('Subject allocation (sub_std_map)', ['sub_std_map'], fn () => DB::table('sub_std_map')->where('sub_institute_id', $inst)->whereNull('deleted_at')
            ->whereIn('standard_id', $stdIds ?: [0])->get(['standard_id', 'subject_id']));
        $allocated = [];
        foreach ($mapRows as $r) {
            $allocated[(int) $r->standard_id . '|' . (int) $r->subject_id] = true;
        }
        $pairCount = [];
        $pairEntries = [];
        foreach ($entries as $e) {
            if ($e['s'] > 0 && $e['u'] > 0) {
                $k = $e['s'] . '|' . $e['u'];
                $pairCount[$k] = ($pairCount[$k] ?? 0) + 1;
                $pairEntries[$k][] = $e['id'];
            }
        }
        $sqlMissing = 0;
        $kgMissingOnly = 0;
        $both = 0;
        $allocRows = [];
        foreach ($pairCount as $k => $n) {
            [$s, $u] = array_map('intval', explode('|', $k));
            $inSql = isset($allocated[$k]);
            $inKg = ! isset($kgMissingPairs[$k]);
            if (! $inSql) {
                $sqlMissing++;
                $both += $inKg ? 0 : 1;
                $add(['type' => 'subject_not_allocated', 'severity' => 'medium', 'class' => $this->stdLabel($lk, $s), 'teacher' => null, 'standard_id' => $s, 'subject_id' => $u, 'when' => null,
                    'subject' => $lk['subjects'][$u] ?? "Subject #{$u}",
                    'detail' => ($lk['subjects'][$u] ?? "Subject #{$u}") . ' is timetabled for ' . $this->stdLabel($lk, $s) . " ({$n} entries) but is not allocated to it in sub_std_map" . ($inKg ? ', although the graph has the edge.' : '; the graph does not have the edge either.'),
                    'evidence' => $inKg ? 'database says missing; graph says present' : 'confirmed missing by database and graph', 'entry_ids' => array_slice($pairEntries[$k], 0, 20)]);
                $allocRows[] = ['class' => $this->stdLabel($lk, $s), 'subject' => $lk['subjects'][$u] ?? "Subject #{$u}", 'entries' => $n, 'database' => 'not allocated', 'graph' => $inKg ? 'edge present' : 'edge missing'];
            } elseif (! $inKg) {
                $kgMissingOnly++;
            }
        }

        // 5. Entries that cannot be scheduled as written, grouped per class so one defect is one issue.
        $c = $state['data']['completeness'];
        $noTeacher = [];
        $strangeTeacher = [];
        foreach ($entries as $e) {
            $ck = $this->classKey($e['s'], $e['v']);
            if ($e['t'] <= 0) {
                $noTeacher[$ck][] = $e['id'];
            } elseif (! isset($lk['teachers'][$e['t']]) || ! $lk['teachers'][$e['t']]['active']) {
                $strangeTeacher[$e['t']][] = $e['id'];
            }
        }
        foreach ($noTeacher as $ck => $ids) {
            [$s, $v] = array_map('intval', explode('|', $ck));
            $add(['type' => 'entry_without_teacher', 'severity' => 'medium', 'class' => $this->classLabel($lk, $s, $v), 'teacher' => null, 'standard_id' => $s, 'division_id' => $v, 'when' => null, 'detail' => count($ids) . ' timetable entr' . (count($ids) === 1 ? 'y' : 'ies') . ' for ' . $this->classLabel($lk, $s, $v) . ' have no teacher.', 'entry_ids' => array_slice($ids, 0, 20)]);
        }
        foreach ($strangeTeacher as $t => $ids) {
            $known = isset($lk['teachers'][$t]);
            $add(['type' => 'teacher_not_active', 'severity' => 'medium', 'class' => null, 'teacher_id' => $t, 'teacher' => $known ? $this->teacherName($lk, $t) : "Teacher #{$t}", 'when' => null,
                'detail' => ($known ? $this->teacherName($lk, $t) . ' has an inactive account' : "Teacher #{$t} is not a user of this institute") . ' but is timetabled for ' . count($ids) . ' entr' . (count($ids) === 1 ? 'y' : 'ies') . '.', 'entry_ids' => array_slice($ids, 0, 20)]);
        }

        // 6. Classes with students and no timetable (from Agent 1).
        foreach ($state['data']['coverage_gaps'] as $gap) {
            $add(['type' => 'class_without_timetable', 'severity' => 'low', 'class' => $this->classLabel($lk, $gap['standard_id'], $gap['division_id']), 'teacher' => null, 'standard_id' => $gap['standard_id'], 'division_id' => $gap['division_id'], 'when' => null,
                'detail' => $this->classLabel($lk, $gap['standard_id'], $gap['division_id']) . " has {$gap['students']} enrolled student(s) and no timetable entry.", 'entry_ids' => []]);
        }

        // Independent re-check of the clash count in SQL (a different path to the same number).
        $notMerged = "NOT (COALESCE(`merge`, 0) NOT IN ('', '0'))";
        $sqlClashes = $this->sql('Teacher clashes re-counted in SQL', ['timetable'], fn () => DB::table('timetable')->where('sub_institute_id', $inst)->where('syear', $year)
            ->where('teacher_id', '>', 0)->where('period_id', '>', 0)->where('week_day', '<>', '')
            ->groupBy('teacher_id', 'week_day', 'period_id')
            ->havingRaw("COUNT(DISTINCT standard_id, division_id) > 1 AND SUM({$notMerged}) > 0")
            ->selectRaw('teacher_id')->get());
        $sqlClashCount = count($sqlClashes);
        $this->note('Clash cross-check', "In memory: {$clashes} clash(es). SQL re-count: {$sqlClashCount}.", $clashes === $sqlClashCount);

        // Real entries behind every issue.
        $entryIds = [];
        foreach ($issues as $i) {
            foreach ($i['entry_ids'] as $id) {
                $entryIds[$id] = true;
            }
        }
        $known = array_flip(array_column($entries, 'id'));
        $dangling = count(array_diff_key($entryIds, $known));

        usort($issues, fn ($a, $b) => [self::SEVERITY_RANK[$a['severity']], $a['type']] <=> [self::SEVERITY_RANK[$b['severity']], $b['type']]);
        $totalIssues = count($issues);
        $byType = [];
        $bySev = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($issues as $i) {
            $byType[$i['type']] = ($byType[$i['type']] ?? 0) + 1;
            $bySev[$i['severity']]++;
        }
        $kept = array_slice($issues, 0, self::MAX_ISSUES);

        $typeLabel = [
            'teacher_clash' => 'Teacher in two classes at once', 'class_double_booked' => 'Class with two subjects in one period', 'duplicate_entry' => 'Duplicate entry',
            'overlapping_periods' => 'Overlapping periods', 'subject_not_allocated' => 'Subject not allocated to the standard', 'entry_without_teacher' => 'Entries with no teacher',
            'teacher_not_active' => 'Teacher account inactive or foreign', 'class_without_timetable' => 'Class with students and no timetable',
        ];
        $typeRows = [];
        foreach ($byType as $t => $n) {
            $typeRows[] = ['issue' => $typeLabel[$t] ?? $t, 'count' => $n, 'severity' => $kept !== [] ? (array_values(array_filter($issues, fn ($i) => $i['type'] === $t))[0]['severity']) : '-'];
        }
        usort($typeRows, fn ($a, $b) => self::SEVERITY_RANK[$a['severity']] <=> self::SEVERITY_RANK[$b['severity']] ?: $b['count'] <=> $a['count']);
        $issueRows = array_map(fn ($i) => ['severity' => $i['severity'], 'issue' => $typeLabel[$i['type']] ?? $i['type'], 'standard' => $i['standard'], 'division' => $i['division'], 'subject' => $i['subject'], 'teacher' => $i['teacher'], 'when' => $i['when'] ?? '—', 'entries' => $i['entries'], 'detail' => $i['detail']], $kept);

        // What was checked and came out fine, next to what did not — an administrator needs both.
        $teacherSlots = count($slots);
        $okRow = fn (string $check, string $examined, int $problems, string $good, string $bad) => ['check' => $check, 'examined' => $examined, 'result' => $problems === 0 ? 'Passed' : "{$problems} problem(s)", 'meaning' => $problems === 0 ? $good : $bad];
        $validatedRows = [
            $okRow('Teachers are not in two classes at once', $teacherSlots . ' teacher slots (teacher + day + period) from ' . count(array_unique(array_filter(array_column($entries, 't')))) . ' teachers', $clashes, 'Every teacher is in at most one class per period.', 'Some teachers are assigned to two classes at the same time (see the issues).'),
            $okRow('Classes have one subject per period', count($classSlots) . ' class periods', $doubleBooked + $duplicates, 'Every class has a single subject in each period it is scheduled.', 'Some class periods hold two entries (see the issues).'),
            $okRow('Period times do not overlap', count($lk['periods']) . ' periods', $overlaps, 'The periods of each section follow one another without overlapping.', 'Some periods overlap in time (see the issues).'),
            $okRow('Subjects belong to the standard they are timetabled for', count($pairCount) . ' standard–subject pairs against sub_std_map', $sqlMissing, 'Every timetabled subject is allocated to its standard.', 'Some subjects are timetabled for a standard they are not allocated to.'),
            $okRow('Teacher accounts are valid', count(array_unique(array_filter(array_column($entries, 't')))) . ' teachers', count($strangeTeacher) + count($noTeacher), 'Every entry has a teacher with an active account of this institute.', 'Some entries have no teacher, or a teacher whose account is inactive or not in this institute.'),
            $okRow('Classes with students have a timetable', $state['data']['expected_classes'] . ' classes with enrolled students', count($state['data']['coverage_gaps']), 'Every class with students has timetable entries.', 'Some classes with enrolled students have no timetable.'),
            $okRow('Clash count agrees with the database', 'a separate SQL count of the same clashes', $clashes === $sqlClashCount ? 0 : 1, "Memory and SQL both found {$clashes}.", "Memory found {$clashes}, SQL found {$sqlClashCount}."),
        ];

        return [
            'tool' => 'timetable + period + sub_std_map (+ graph agreement from Agent 2)',
            'input' => ['academic_year' => $year, 'entries' => count($entries)],
            'summary' => ['issues' => $totalIssues, 'teacher_clashes' => $clashes, 'class_double_booked' => $doubleBooked, 'overlapping_periods' => $overlaps, 'subjects_not_allocated' => $sqlMissing],
            'records' => ['fetched' => count($entries), 'processed' => count($entries), 'produced' => $totalIssues],
            'metrics' => [
                ['label' => 'Issues found', 'value' => $totalIssues],
                ['label' => 'High / Medium / Low', 'value' => $bySev['high'] . ' / ' . $bySev['medium'] . ' / ' . $bySev['low']],
                ['label' => 'Teacher clashes', 'value' => $clashes],
                ['label' => 'Merged sessions (not clashes)', 'value' => $mergedSessions],
                ['label' => 'Classes with two subjects at once', 'value' => $doubleBooked],
                ['label' => 'Overlapping period pairs', 'value' => $overlaps],
                ['label' => 'Subjects not allocated (database)', 'value' => $sqlMissing],
                ['label' => 'Allocation gaps only in the graph', 'value' => $kgMissingOnly],
                ['label' => 'Room conflicts', 'value' => 'not recorded'],
            ],
            'tables' => [
                $this->table('validated', 'What was checked and the result', [['check', 'Check'], ['examined', 'What was examined'], ['result', 'Result'], ['meaning', 'In plain words']], $validatedRows),
                $this->table('by_type', 'Problems by type', [['issue', 'Problem'], ['count', 'Count'], ['severity', 'Severity']], $typeRows),
                $this->table('issues', 'Problems found (high first) — which class, subject, teacher and period', [['severity', 'Severity'], ['issue', 'Problem'], ['standard', 'Standard'], ['division', 'Division'], ['subject', 'Subject'], ['teacher', 'Teacher'], ['when', 'Day · period · time'], ['entries', 'Timetable entries'], ['detail', 'What was found']], $this->clip($issueRows, 200), $totalIssues),
                $this->table('allocation', 'Subject allocation: database vs graph', [['class', 'Standard'], ['subject', 'Subject'], ['entries', 'Entries'], ['database', 'Database'], ['graph', 'Graph']], $this->clip($allocRows, 200), count($allocRows)),
            ],
            'findings' => array_values(array_filter([
                $clashes === 0 ? 'No teacher is booked into two different classes at the same time.' : "{$clashes} teacher clash(es), confirmed by an independent SQL count ({$sqlClashCount}).",
                $mergedSessions > 0 ? "{$mergedSessions} slot(s) with one teacher in several classes are marked merged sessions and are not counted as clashes." : null,
                'The timetable table records no room, so room conflicts cannot be judged; none are reported.',
                $kgMissingOnly > 0 ? "{$kgMissingOnly} timetabled subject(s) are allocated in the database but the graph lacks the edge; that is a graph refresh gap, not a timetable error." : null,
            ])),
            'sources' => ['timetable', 'period', 'sub_std_map', 'Neo4j agreement from Agent 2'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst}."],
                'clashes_match_database' => [$clashes === $sqlClashCount, "In-memory clashes {$clashes} = SQL clashes {$sqlClashCount}."],
                'issues_point_at_real_entries' => [$dangling === 0, $dangling === 0 ? 'Every issue points at timetable entries that exist in the register.' : "{$dangling} issue(s) point at unknown entries."],
                'issue_totals_reconcile' => [array_sum($byType) === $totalIssues, array_sum($byType) . " issues by type = {$totalIssues} total."],
            ],
            'handoff' => ['issues_to_recommend_for' => [true, "{$totalIssues} issue(s) to recommend for."]],
            'handoff_message' => "{$totalIssues} problem(s) ({$bySev['high']} high, {$bySev['medium']} medium, {$bySev['low']} low) were handed to Agent 4" . ($kept ? ', starting with: ' . mb_substr($kept[0]['detail'], 0, 220) : '') . ', so it can suggest corrections.',
            'data' => ['issues' => $kept, 'issue_total' => $totalIssues, 'issue_by_type' => $byType, 'issue_by_severity' => $bySev, 'merged_sessions' => $mergedSessions, 'sql_clashes' => $sqlClashCount, 'type_labels' => $typeLabel],
        ];
    }

    // ───────────────────────── Agent 4 — recommendations ─────────────────────────

    private function agent4(array $state): array
    {
        $entries = $state['data']['entries'];
        $lk = $state['data']['lk'];
        $issues = $state['data']['issues'];

        $busy = [];
        $load = [];
        $bySubject = [];
        $classBusy = [];
        $classDays = [];
        $classPeriods = [];
        foreach ($entries as $e) {
            if ($e['t'] > 0 && $e['d'] !== '' && $e['p'] > 0) {
                $busy[$e['t']][$e['d']][$e['p']] = true;
                $load[$e['t']] = ($load[$e['t']] ?? 0) + 1;
            }
            if ($e['t'] > 0 && $e['u'] > 0) {
                $bySubject[$e['u']][$e['t']] = true;
            }
            $ck = $this->classKey($e['s'], $e['v']);
            $classBusy[$ck][$e['d']][$e['p']] = true;
            $classDays[$ck][$e['d']] = true;
            $classPeriods[$ck][$e['p']] = true;
        }
        $this->note('Availability index', 'Built from ' . count($entries) . ' entries: ' . count($busy) . ' teacher(s), ' . count($classBusy) . ' class(es).');

        $substitutes = function (int $subject, string $day, int $period, int $exclude) use ($busy, $load, $bySubject, $lk): array {
            $c = [];
            foreach (array_keys($bySubject[$subject] ?? []) as $t) {
                if ($t !== $exclude && empty($busy[$t][$day][$period]) && ($lk['teachers'][$t]['active'] ?? false)) {
                    $c[$t] = $load[$t] ?? 0;
                }
            }
            asort($c);

            return array_slice(array_keys($c), 0, 3, true);
        };
        $freeSlots = function (string $ck, int $teacher, string $prefDay) use ($busy, $classBusy, $classDays, $classPeriods, $lk): array {
            $c = [];
            foreach (array_keys($classDays[$ck] ?? []) as $d) {
                foreach (array_keys($classPeriods[$ck] ?? []) as $p) {
                    if (empty($classBusy[$ck][$d][$p]) && empty($busy[$teacher][$d][$p])) {
                        $c[] = [$d === $prefDay ? 0 : 1, $d, $p];
                    }
                }
            }
            sort($c);

            return array_map(fn ($x) => ['day' => $x[1], 'period' => $x[2], 'label' => $this->slot($lk, $x[1], $x[2])], array_slice($c, 0, 3));
        };

        $recs = [];
        $unresolved = [];
        $byId = array_column($entries, null, 'id');
        foreach (array_slice($issues, 0, self::MAX_RECOMMENDATIONS_BUILT) as $i) {
            $options = [];
            $action = '';
            $headline = '';
            switch ($i['type']) {
                case 'teacher_clash':
                    $moveEntries = array_slice($i['entry_ids'], 1);
                    foreach ($moveEntries as $eid) {
                        $e = $byId[$eid] ?? null;
                        if (! $e || $e['t'] !== $i['teacher_id']) {
                            continue;
                        }
                        $ck = $this->classKey($e['s'], $e['v']);
                        foreach ($substitutes($e['u'], $e['d'], $e['p'], $e['t']) as $t) {
                            $options[] = ['kind' => 'reassign_teacher', 'check' => ['t' => $t, 'd' => $e['d'], 'p' => $e['p']],
                                'text' => 'Assign ' . $this->teacherName($lk, $t) . ' (teaches ' . ($lk['subjects'][$e['u']] ?? 'this subject') . ' elsewhere, free at ' . $this->slot($lk, $e['d'], $e['p']) . ') to ' . $this->classLabel($lk, $e['s'], $e['v']) . '.'];
                        }
                        foreach ($freeSlots($ck, $e['t'], $e['d']) as $s) {
                            $options[] = ['kind' => 'move_slot', 'check' => ['t' => $e['t'], 'd' => $s['day'], 'p' => $s['period'], 's' => $e['s'], 'v' => $e['v']],
                                'text' => 'Move ' . $this->classLabel($lk, $e['s'], $e['v']) . ' ' . ($lk['subjects'][$e['u']] ?? 'lesson') . " to {$s['label']}, where both the class and {$this->teacherName($lk, $e['t'])} are free."];
                        }
                    }
                    $action = 'Resolve the clash';
                    $headline = $i['detail'];
                    break;
                case 'class_double_booked':
                    $ck = $this->classKey($i['standard_id'], $i['division_id']);
                    foreach ($freeSlots($ck, (int) $i['teacher_id'], (string) $i['weekday']) as $s) {
                        $options[] = ['kind' => 'move_slot', 'check' => ['t' => (int) $i['teacher_id'], 'd' => $s['day'], 'p' => $s['period'], 's' => (int) $i['standard_id'], 'v' => (int) $i['division_id']],
                            'text' => "Move one of the subjects to {$s['label']}, where the class is free" . ($i['teacher_id'] ? " and {$i['teacher']} is free." : '.')];
                    }
                    $action = 'Separate the double booking';
                    $headline = $i['detail'];
                    break;
                case 'duplicate_entry':
                    $options[] = ['kind' => 'remove_duplicate', 'text' => 'Keep one entry and remove the other ' . (count($i['entry_ids']) - 1) . ' identical entr' . (count($i['entry_ids']) === 2 ? 'y' : 'ies') . ' (ids ' . implode(', ', array_slice($i['entry_ids'], 1, 5)) . ').'];
                    $action = 'Remove duplicate';
                    $headline = $i['detail'];
                    break;
                case 'subject_not_allocated':
                    $options[] = ['kind' => 'confirm_allocation', 'text' => "Confirm whether {$i['subject']} belongs to {$i['class']}. If yes, allocate it in the subject-standard map; if not, correct the " . count($i['entry_ids']) . ' timetable entr' . (count($i['entry_ids']) === 1 ? 'y' : 'ies') . '.'];
                    $action = 'Confirm subject allocation';
                    $headline = $i['detail'];
                    break;
                case 'overlapping_periods':
                    $options[] = ['kind' => 'fix_period_times', 'text' => 'Correct the start/end times of the two periods so they no longer overlap.'];
                    $action = 'Fix period times';
                    $headline = $i['detail'];
                    break;
                case 'entry_without_teacher':
                    $options[] = ['kind' => 'assign_teacher', 'text' => 'Assign a teacher to the ' . count($i['entry_ids']) . ' entr' . (count($i['entry_ids']) === 1 ? 'y' : 'ies') . ' of ' . $i['class'] . '.'];
                    $action = 'Assign a teacher';
                    $headline = $i['detail'];
                    break;
                case 'teacher_not_active':
                    $options[] = ['kind' => 'replace_teacher', 'text' => 'Reactivate the account or replace ' . $i['teacher'] . ' on the ' . count($i['entry_ids']) . ' entr' . (count($i['entry_ids']) === 1 ? 'y' : 'ies') . '.'];
                    $action = 'Fix teacher account';
                    $headline = $i['detail'];
                    break;
                case 'class_without_timetable':
                    $options[] = ['kind' => 'create_timetable', 'text' => 'Create the timetable for ' . $i['class'] . '.'];
                    $action = 'Create timetable';
                    $headline = $i['detail'];
                    break;
            }

            $recs[] = [
                'id' => 'R' . (count($recs) + 1), 'issue_id' => $i['id'], 'type' => $i['type'], 'severity' => $i['severity'], 'priority' => $i['severity'], 'action' => $action, 'headline' => $headline,
                'options' => $options, 'concrete' => 0, 'requires_authorization' => true, 'status' => 'draft', 'entries' => $i['entries'] ?? '—', 'standard' => $i['standard'] ?? '—', 'division' => $i['division'] ?? '—',
            ];
        }

        // Independent re-check: every suggested teacher / slot is looked up again in the timetable table.
        $teacherChecks = [];
        $classChecks = [];
        foreach ($recs as $r) {
            foreach ($r['options'] as $o) {
                if (isset($o['check'])) {
                    $teacherChecks[$o['check']['t']] = true;
                    if (isset($o['check']['s'])) {
                        $classChecks[$o['check']['s']] = true;
                    }
                }
            }
        }
        $teacherBooked = [];
        $classBooked = [];
        if ($teacherChecks !== []) {
            $rows = $this->sql('Re-check suggested teachers', ['timetable'], fn () => DB::table('timetable')->where('sub_institute_id', $state['inst'])->where('syear', $state['year'])
                ->whereIn('teacher_id', array_keys($teacherChecks))->where('period_id', '>', 0)->distinct()->get(['teacher_id', 'week_day', 'period_id']));
            foreach ($rows as $r) {
                $teacherBooked[(int) $r->teacher_id . '|' . $this->weekCode($r->week_day) . '|' . (int) $r->period_id] = true;
            }
        }
        if ($classChecks !== []) {
            $rows = $this->sql('Re-check suggested class slots', ['timetable'], fn () => DB::table('timetable')->where('sub_institute_id', $state['inst'])->where('syear', $state['year'])
                ->whereIn('standard_id', array_keys($classChecks))->where('period_id', '>', 0)->distinct()->get(['standard_id', 'division_id', 'week_day', 'period_id']));
            foreach ($rows as $r) {
                $classBooked[(int) $r->standard_id . '|' . (int) $r->division_id . '|' . $this->weekCode($r->week_day) . '|' . (int) $r->period_id] = true;
            }
        }
        $verified = 0;
        $bad = 0;
        foreach ($recs as $ri => $r) {
            $keep = [];
            foreach ($r['options'] as $o) {
                if (isset($o['check'])) {
                    $c = $o['check'];
                    $free = ! isset($teacherBooked[$c['t'] . '|' . $c['d'] . '|' . $c['p']]) && (! isset($c['s']) || ! isset($classBooked[$c['s'] . '|' . $c['v'] . '|' . $c['d'] . '|' . $c['p']]));
                    if (! $free) {
                        $bad++;
                        continue; // never offer a slot the database says is taken
                    }
                    $verified++;
                    unset($o['check']);
                }
                $keep[] = $o;
            }
            $recs[$ri]['options'] = $keep;
            $recs[$ri]['concrete'] = count(array_filter($keep, fn ($o) => in_array($o['kind'], ['reassign_teacher', 'move_slot'], true)));
            if (in_array($r['type'], ['teacher_clash', 'class_double_booked'], true) && $recs[$ri]['concrete'] === 0) {
                $issue = array_values(array_filter($issues, fn ($x) => $x['id'] === $r['issue_id']))[0];
                $unresolved[] = ['issue_id' => $r['issue_id'], 'issue' => $issue['detail'], 'severity' => $r['severity'], 'why' => 'No teacher of this subject is free then, and the class has no empty slot where the teacher is also free. Needs a planner\'s decision.'];
            }
        }
        $beyond = max(0, count($issues) - self::MAX_RECOMMENDATIONS_BUILT);
        foreach (array_slice($issues, self::MAX_RECOMMENDATIONS_BUILT) as $i) {
            $unresolved[] = ['issue_id' => $i['id'], 'issue' => $i['detail'], 'severity' => $i['severity'], 'why' => 'Beyond the ' . self::MAX_RECOMMENDATIONS_BUILT . ' issues a cycle builds options for; handled in a later cycle.'];
        }

        $recRows = [];
        foreach (array_slice($recs, 0, 60) as $r) {
            $recRows[] = ['priority' => $r['priority'], 'action' => $r['action'], 'standard' => $r['standard'], 'division' => $r['division'], 'entries' => $r['entries'], 'issue' => $r['headline'], 'options' => $r['options'] === [] ? 'No safe suggestion — see the unresolved list' : implode("\n", array_map(fn ($o) => '• ' . $o['text'], array_slice($r['options'], 0, 3)))];
        }
        $unresolvedRows = array_map(fn ($u) => ['severity' => $u['severity'], 'issue' => $u['issue'], 'why' => $u['why']], array_slice($unresolved, 0, 50));
        $unresolvedIds = array_flip(array_column($unresolved, 'issue_id'));
        $uncovered = count(array_filter($recs, fn ($r) => $r['options'] === [] && ! isset($unresolvedIds[$r['issue_id']])));

        return [
            'tool' => 'recommendations (preview only)',
            'input' => ['issues' => count($issues)],
            'summary' => ['recommendations' => count($recs), 'with_concrete_options' => count(array_filter($recs, fn ($r) => $r['concrete'] > 0)), 'unresolved' => count($unresolved), 'timetable_changed' => 0],
            'records' => ['fetched' => count($issues), 'processed' => count($recs), 'produced' => count($recs)],
            'metrics' => [
                ['label' => 'Issues considered', 'value' => count($issues)],
                ['label' => 'Recommendations written', 'value' => count($recs)],
                ['label' => 'With a concrete teacher or slot', 'value' => count(array_filter($recs, fn ($r) => $r['concrete'] > 0))],
                ['label' => 'Left unresolved', 'value' => count($unresolved)],
                ['label' => 'Suggestions re-checked against availability', 'value' => $verified . ' ok / ' . $bad . ' failed'],
                ['label' => 'Timetable entries changed', 'value' => 0],
            ],
            'tables' => [
                $this->table('recs', 'Recommendations (preview — nothing applied)', [['priority', 'Priority'], ['action', 'What to do'], ['standard', 'Standard'], ['division', 'Division'], ['entries', 'Timetable entries'], ['issue', 'The problem'], ['options', 'Suggested fix (a teacher or slot that is really free)']], $recRows, count($recs)),
                $this->table('unresolved', 'Issues with no safe suggestion', [['severity', 'Severity'], ['issue', 'Issue'], ['why', 'Why']], $unresolvedRows, count($unresolved)),
            ],
            'findings' => array_values(array_filter([
                'Every option is built from the entries just read: a teacher is suggested only if no entry books them in that slot.',
                'These are drafts. The official timetable is never changed without an authorized person applying them.',
                $beyond > 0 ? "{$beyond} further issue(s) will be handled in later cycles." : null,
            ])),
            'sources' => ['timetable (availability index)'],
            'gate_checks' => [
                'nothing_changed' => [true, 'No timetable, period or subject record was written.'],
                'suggestions_are_free_slots' => [$bad === 0, $bad === 0 ? "All {$verified} suggested teacher/slot options were re-checked as free." : "{$bad} suggestion(s) failed the availability re-check."],
                'every_issue_covered' => [$uncovered === 0 && count($recs) + $beyond === count($issues), count($recs) . ' recommendation(s) + ' . $beyond . ' deferred = ' . count($issues) . ' issue(s); ' . count($unresolved) . ' listed unresolved.'],
                'authorization_required' => [count(array_filter($recs, fn ($r) => ! $r['requires_authorization'])) === 0, 'Every recommendation is marked as needing authorization.'],
            ],
            'handoff' => ['recommendations_to_report' => [true, count($recs) . ' recommendation(s) and ' . count($unresolved) . ' unresolved issue(s) to report.']],
            'handoff_message' => count($recs) . ' recommendation(s) (' . count(array_filter($recs, fn ($r) => $r['concrete'] > 0)) . ' with a named free teacher or slot) and ' . count($unresolved) . ' unresolved problem(s) were handed to Agent 5, which writes the final report.',
            'data' => ['recommendations' => $recs, 'unresolved' => $unresolved],
        ];
    }

    // ───────────────────────── Agent 5 — summary ─────────────────────────

    private function agent5(array $state): array
    {
        $d = $state['data'];
        $sev = $d['issue_by_severity'];
        $total = $d['issue_total'];
        $recs = $d['recommendations'];
        $unresolved = $d['unresolved'];
        $expected = $d['expected_classes'];
        $covered = $d['covered_classes'];
        $coveragePct = $expected > 0 ? round($covered / $expected * 100, 1) : null;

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
            $typeRows[] = ['issue' => $d['type_labels'][$t] ?? $t, 'count' => $n];
        }
        $topRecs = array_map(fn ($r) => ['priority' => $r['priority'], 'action' => $r['action'], 'standard' => $r['standard'] ?? '—', 'division' => $r['division'] ?? '—', 'entries' => $r['entries'] ?? '—', 'issue' => $r['headline'], 'first_option' => $r['options'][0]['text'] ?? 'No safe suggestion — see unresolved'], array_slice($recs, 0, 25));
        $recSum = count($recs);
        $reportRows = [
            ['item' => 'Timetable entries read', 'value' => $d['entry_total']],
            ['item' => 'Class coverage', 'value' => $coveragePct === null ? 'no enrolment to compare' : "{$covered} of {$expected} classes with students ({$coveragePct}%)"],
            ['item' => 'Issues (high / medium / low)', 'value' => "{$total} ({$sev['high']} / {$sev['medium']} / {$sev['low']})"],
            ['item' => 'Teacher clashes (database-verified)', 'value' => $d['sql_clashes']],
            ['item' => 'Recommendations', 'value' => $recSum],
            ['item' => 'Unresolved issues', 'value' => count($unresolved)],
            ['item' => 'Graph queries', 'value' => count($graphRows) . ($graphFailed ? " ({$graphFailed} failed)" : ' (all answered)')],
        ];

        $headline = sprintf(
            '%d timetable entr%s checked: %d issue(s) (%d high), %d recommendation(s), %d unresolved. Class coverage %s. Nothing was changed.',
            $d['entry_total'], $d['entry_total'] === 1 ? 'y' : 'ies', $total, $sev['high'], $recSum, count($unresolved), $coveragePct === null ? 'not comparable' : "{$coveragePct}%"
        );

        return [
            'tool' => 'report',
            'input' => ['issues' => $total, 'recommendations' => $recSum],
            'summary' => ['issues' => $total, 'recommendations' => $recSum, 'unresolved' => count($unresolved), 'coverage_percent' => $coveragePct],
            'records' => ['fetched' => $total, 'processed' => $recSum, 'produced' => 1],
            'metrics' => [
                ['label' => 'Entries', 'value' => $d['entry_total']],
                ['label' => 'Coverage', 'value' => $coveragePct === null ? '—' : $coveragePct . '%'],
                ['label' => 'Issues', 'value' => $total],
                ['label' => 'High severity', 'value' => $sev['high']],
                ['label' => 'Recommendations', 'value' => $recSum],
                ['label' => 'Unresolved', 'value' => count($unresolved)],
            ],
            'tables' => [
                $this->table('report', 'Timetable report', [['item', 'Item'], ['value', 'Result']], $reportRows),
                $this->table('conflicts', 'Conflicts and issues by type', [['issue', 'Issue'], ['count', 'Count']], $typeRows),
                $this->table('top_recs', 'Recommendations to review', [['priority', 'Priority'], ['action', 'What to do'], ['standard', 'Standard'], ['division', 'Division'], ['entries', 'Timetable entries'], ['issue', 'The problem'], ['first_option', 'Suggested fix']], $topRecs, $recSum),
                $this->table('unresolved', 'Unresolved issues', [['severity', 'Severity'], ['issue', 'Issue'], ['why', 'Why']], array_slice(array_map(fn ($u) => ['severity' => $u['severity'], 'issue' => $u['issue'], 'why' => $u['why']], $unresolved), 0, 30), count($unresolved)),
                $this->table('kg', 'Knowledge Graph queries made in this cycle', [['agent', 'Agent'], ['query', 'Query'], ['pattern', 'Relationship'], ['rows', 'Rows'], ['ms', 'ms'], ['result', 'Result']], $graphRows),
            ],
            'findings' => array_values(array_filter([
                'WHAT WAS CHECKED: ' . $d['entry_total'] . ' timetable entries of ' . $state['year'] . ' — ' . count($d['class_entries']) . ' classes, ' . ($d['teacher_count'] ?? '?') . ' teachers, ' . ($d['subject_count'] ?? '?') . ' subjects — against the database, the subject allocation of each standard and the Knowledge Graph.',
                'WHAT IS FINE: ' . implode(' ', array_filter([
                    $d['sql_clashes'] === 0 ? 'No teacher is in two classes at once.' : null,
                    ($d['issue_by_type']['class_double_booked'] ?? 0) === 0 ? 'No class has two subjects in one period.' : null,
                    ($d['issue_by_type']['subject_not_allocated'] ?? 0) === 0 ? 'Every timetabled subject belongs to its standard.' : null,
                    ($d['issue_by_type']['overlapping_periods'] ?? 0) === 0 ? 'Period times do not overlap.' : null,
                ])) ?: 'Nothing passed every check.',
                $total === 0 ? 'NOTHING NEEDS ATTENTION.' : 'NEEDS ATTENTION (' . $total . '): ' . implode(' | ', array_map(fn ($i) => mb_substr($i['detail'], 0, 200), array_slice($d['issues'], 0, 3))) . ($total > 3 ? ' … and ' . ($total - 3) . ' more, listed in the tables.' : ''),
                'WHAT HAPPENS NEXT: the ' . $recSum . ' recommendation(s) are drafts. A person with authority applies the ones they approve in the timetable screens; these agents never change a timetable.',
                'Room conflicts are not part of this report: the timetable records no room.',
            ])),
            'sources' => ['Agents 1–4 of this run'],
            'gate_checks' => [
                'issue_totals_reconcile' => [array_sum($d['issue_by_type']) === $total, array_sum($d['issue_by_type']) . " issues by type = {$total}."],
                'recommendations_reconcile' => [$recSum === min($total, count($d['issues']), self::MAX_RECOMMENDATIONS_BUILT), "{$recSum} recommendation(s) written for {$total} issue(s) (up to " . self::MAX_RECOMMENDATIONS_BUILT . ' per cycle).'],
                'nothing_written' => [true, 'No timetable, exam or student record was written by this pipeline.'],
                'graph_evidence_present' => [count($graphRows) > 0, count($graphRows) . ' graph quer' . (count($graphRows) === 1 ? 'y' : 'ies') . ' recorded in the trace.'],
            ],
            'final' => [
                'headline' => $headline,
                'next_action' => $total === 0 ? 'Nothing to correct.' : 'A planner reviews the recommendations and applies the corrections they approve. High-severity clashes first.',
                'severity' => $sev, 'status' => 'draft',
                'report' => ['entries' => $d['entry_total'], 'coverage_percent' => $coveragePct, 'issues_by_type' => $d['issue_by_type'], 'teacher_clashes' => $d['sql_clashes'], 'unresolved' => count($unresolved), 'graph_queries' => count($graphRows)],
                'recommendations' => array_map(fn ($r) => ['priority' => $r['priority'], 'action' => $r['action'], 'issue' => $r['headline'], 'options' => array_column(array_slice($r['options'], 0, 3), 'text')], array_slice($recs, 0, 100)),
                'unresolved' => array_slice($unresolved, 0, 100),
            ],
            'data' => [],
        ];
    }
}
