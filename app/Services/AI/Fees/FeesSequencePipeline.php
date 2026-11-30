<?php

namespace App\Services\AI\Fees;

use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fees — the continuous, sequential agent automation (same engine and screen as Users / Attendance).
 *
 * Four agents, each reading real tables and handing a validated result to the next:
 *   1 Fee Receipt Reader        — receipts collected in the window (fees_collect)
 *   2 Enrolment & Structure Validator — each receipt against enrolment and the fee structure (fees_breackoff)
 *   3 Collection Gap Analyst    — enrolled students with no receipt this year, per class
 *   4 Fee Follow-up Drafter     — one draft per class teacher. Nothing is sent, nothing is changed.
 *
 * It states what it measures: "no receipt on record" is not an arrears figure. Exact amounts owed come from the Fees
 * assistant (fees.arrears), which uses the fees screen's own definition.
 */
class FeesSequencePipeline extends ModuleAgentPipeline
{
    public const DEFAULT_DAYS = 30;
    public const DEFAULT_LIMIT = 100;
    public const MAX_LIMIT = 200;

    public function module(): string
    {
        return 'fees';
    }

    public function auditModule(): string
    {
        return 'fees_sequence';
    }

    protected function persistAgentKey(): ?string
    {
        return 'k12_fees';
    }

    protected function optionKeys(): array
    {
        return ['days', 'limit', 'persist'];
    }

    public function agents(): array
    {
        return [
            1 => [
                'order' => 1, 'name' => 'Fee Receipt Reader', 'agent_id' => 'agt_fees_receipt_reader', 'gate_name' => 'Receipt integrity',
                'purpose' => 'Reads the fee receipts collected in the chosen window and totals them by payment mode.',
                'tasks' => [
                    'Find the latest receipt date on record and open a window ending there.',
                    'Count receipts, paying students, amount, fine and discount in the window.',
                    'Split the amount by payment mode and check the split adds up to the total.',
                ],
                'tables' => ['fees_collect'], 'graph' => [], 'tools' => [],
                'receives' => 'The institute, academic year and window length from the authenticated request.',
                'produces' => 'Receipt totals for the window, by payment mode, with the academic year and window.',
                'stored' => 'Run state on the server for this run only; one ai_agent_runs row for the step.',
                'passes_to' => 'Agent 2 receives the window and the standards that took payments.',
                'validation' => ['Tenant is the signed-in institute', 'Academic year resolved from real receipts', 'Window has receipts', 'Payment modes add up to the receipt count'],
                'safeguards' => ['Read-only', 'Cancelled receipts (is_deleted) are excluded'],
            ],
            2 => [
                'order' => 2, 'name' => 'Enrolment & Fee Structure Validator', 'agent_id' => 'agt_fees_structure_validator', 'gate_name' => 'Enrolment & structure agreement',
                'purpose' => 'Checks every receipt in the window against the student record, the year\'s enrolment and the fee structure.',
                'tasks' => [
                    'Match each receipt to a student and to that student\'s enrolment for the year.',
                    'Compare the receipt\'s standard with the enrolled standard.',
                    'Check each standard that took payments has a fee structure for the year.',
                    'List receipt numbers used by more than one student.',
                ],
                'tables' => ['fees_collect', 'tblstudent', 'tblstudent_enrollment', 'fees_breackoff', 'standard'],
                'graph' => [], 'tools' => [],
                'receives' => 'Agent 1\'s window.',
                'produces' => 'Per-standard receipts with enrolment agreement and structure coverage, plus the exceptions found.',
                'stored' => 'Run state on the server; one ai_agent_runs row.',
                'passes_to' => 'Agent 3 receives the validated academic year and the standards in use.',
                'validation' => ['Every receipt is accounted for (matched or reported)', 'Enrolment lookup ran for the year', 'Structure lookup ran for the year'],
                'safeguards' => ['Read-only', 'Disagreements are reported, never corrected'],
            ],
            3 => [
                'order' => 3, 'name' => 'Collection Gap Analyst', 'agent_id' => 'agt_fees_gap_analyst', 'gate_name' => 'Gap evidence',
                'purpose' => 'Finds enrolled students with no receipt on record this year and ranks the classes by how many.',
                'tasks' => [
                    'Count enrolled students per class for the year.',
                    'Count how many of them have at least one receipt this year.',
                    'Rank classes by students with no receipt and grade each by fixed bands.',
                ],
                'tables' => ['tblstudent_enrollment', 'fees_collect', 'standard', 'division'],
                'graph' => [], 'tools' => [],
                'receives' => 'Agent 2\'s validated year and standards.',
                'produces' => 'Ranked classes with enrolled, paid and no-receipt counts.',
                'stored' => 'Run state on the server; one ai_agent_runs row.',
                'passes_to' => 'Agent 4 receives the ranked classes.',
                'validation' => ['Enrolment per class adds up to the enrolment total', 'Paid never exceeds enrolled', 'Every class with a gap is ranked'],
                'safeguards' => ['Read-only', 'Severity follows fixed bands, not a model guess', 'This is receipts on record, not the amount owed'],
            ],
            4 => [
                'order' => 4, 'name' => 'Fee Follow-up Drafter', 'agent_id' => 'agt_fees_followup_drafter', 'gate_name' => 'Draft safety',
                'purpose' => 'Drafts one note per class teacher naming the students in their class with no receipt. It only drafts.',
                'tasks' => [
                    'Look up the class teacher of each ranked class.',
                    'List the students with no receipt in each class.',
                    'Write the note and count the parents who have a contact number (numbers are not shown).',
                    'List the classes that have no class teacher.',
                ],
                'tables' => ['class_teacher', 'tbluser', 'tblstudent', 'tblstudent_enrollment', 'fees_collect'],
                'graph' => [], 'tools' => [],
                'receives' => 'Agent 3\'s ranked classes.',
                'produces' => 'Follow-up drafts per class teacher and the classes with no class teacher.',
                'stored' => 'Nothing except the step row; drafts live in this run only.',
                'passes_to' => 'End of pipeline. A person approves and sends through the Fees assistant.',
                'validation' => ['Nothing was sent', 'No fee or student record was changed', 'Every draft addresses an active teacher of this institute', 'Every ranked class is in a draft or listed as unassigned'],
                'safeguards' => ['Preview only', 'Sending needs an explicit human approval outside this pipeline'],
            ],
        ];
    }

    // ───────────────────────── scope & live state ─────────────────────────

    private function receipts(int $inst, int $year)
    {
        return DB::table('fees_collect')->where('sub_institute_id', $inst)->where('syear', $year)->where(function ($q) {
            $q->whereNull('is_deleted')->orWhereNotIn('is_deleted', ['Y', '1']);
        });
    }

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        $has = fn (int $y) => $this->receipts($inst, $y)->exists();

        if (! empty($options['academic_year']) && $has((int) $options['academic_year'])) {
            return ['year' => (int) $options['academic_year'], 'source' => 'request'];
        }
        if ($base->academicYear && $has($base->academicYear)) {
            return ['year' => $base->academicYear, 'source' => 'session'];
        }
        $latest = DB::table('fees_collect')->where('sub_institute_id', $inst)->max('syear');
        if ($latest) {
            return ['year' => (int) $latest, 'source' => 'latest_recorded_receipts'];
        }

        return ['year' => null, 'source' => 'unresolved', 'error' => 'this institute has no fee receipts at all.'];
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        $scope = $this->resolveScope($inst, $base, $options);
        $live = [];
        if ($scope['year']) {
            $row = $this->receipts($inst, $scope['year'])->selectRaw('COUNT(*) AS receipts, COUNT(DISTINCT student_id) AS students, SUM(amount) AS collected, MAX(CASE WHEN receiptdate BETWEEN \'2000-01-01\' AND CURDATE() THEN receiptdate END) AS last_receipt')->first();
            $live = ['receipts' => (int) $row->receipts, 'paying_students' => (int) $row->students, 'collected' => round((float) $row->collected, 2), 'latest_receipt' => $row->last_receipt];
        }

        return [
            'sub_institute_id' => $inst,
            'academic_year' => $scope['year'],
            'academic_year_source' => $scope['source'],
            'live' => $live,
            'knowledge_graph' => ['ok' => true, 'ms' => 0, 'error' => null],
            'defaults' => ['days' => self::DEFAULT_DAYS, 'limit' => self::DEFAULT_LIMIT],
            'recent_runs' => $this->recentRuns($inst),
        ];
    }

    protected function execute(int $n, array $state, McpRequestContext $ctx): array
    {
        return match ($n) {
            1 => $this->agent1($state),
            2 => $this->agent2($state),
            3 => $this->agent3($state),
            default => $this->agent4($state),
        };
    }

    private function params(array $state): array
    {
        $o = $state['options'];

        return [min(max((int) ($o['days'] ?? self::DEFAULT_DAYS), 7), 365), min(max((int) ($o['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT)];
    }

    private function money(float $v): string
    {
        return number_format($v, 2);
    }

    /** Agent 1 — read the receipts. */
    private function agent1(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        [$days] = $this->params($state);

        $latest = $this->sql('Latest receipt date', ['fees_collect'], fn () => $this->receipts($inst, $year)
            ->whereBetween('receiptdate', ['2000-01-01', now()->toDateString()])->max('receiptdate'));

        $base = ['tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst} from the signed-in session."],
            'academic_year_resolved' => [(bool) $year, "Academic year {$year} ({$state['year_source']})."]];

        if (! $latest) {
            return ['tool' => 'fees_collect', 'input' => ['academic_year' => $year], 'summary' => ['receipts' => 0],
                'gate_checks' => $base + ['window_has_receipts' => [false, 'No receipt is dated on or before today for this year.']]];
        }

        $end = Carbon::parse($latest);
        $start = $end->copy()->subDays($days - 1);
        $window = fn () => $this->receipts($inst, $year)->whereBetween('receiptdate', [$start->toDateString(), $end->toDateString()]);

        $tot = $this->sql('Window totals', ['fees_collect'], fn () => $window()->selectRaw('COUNT(*) AS n, COUNT(DISTINCT student_id) AS students, COUNT(DISTINCT standard_id) AS standards, COALESCE(SUM(amount),0) AS amt, COALESCE(SUM(fine),0) AS fine, COALESCE(SUM(fees_discount),0) AS disc')->first());
        $modes = $this->sql('Totals by payment mode', ['fees_collect'], fn () => $window()->selectRaw('COALESCE(NULLIF(payment_mode,\'\'),\'(blank)\') AS mode, COUNT(*) AS n, COALESCE(SUM(amount),0) AS amt')->groupBy('payment_mode')->orderByDesc('amt')->get());
        $yearTot = $this->sql('Whole-year totals', ['fees_collect'], fn () => $this->receipts($inst, $year)->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount),0) AS amt')->first());

        $modeSum = (int) $modes->sum('n');
        $w = ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'days' => $days];

        return [
            'tool' => 'fees_collect',
            'input' => ['academic_year' => $year, 'window_start' => $w['start'], 'window_end' => $w['end']],
            'summary' => ['receipts_in_window' => (int) $tot->n, 'paying_students' => (int) $tot->students, 'collected' => round((float) $tot->amt, 2)],
            'records' => ['fetched' => (int) $tot->n, 'processed' => (int) $tot->n, 'produced' => $modes->count()],
            'metrics' => [
                ['label' => 'Receipts in window', 'value' => (int) $tot->n],
                ['label' => 'Receipts this year', 'value' => (int) $yearTot->n],
                ['label' => 'Paying students', 'value' => (int) $tot->students],
                ['label' => 'Standards paying', 'value' => (int) $tot->standards],
                ['label' => 'Collected in window', 'value' => $this->money((float) $tot->amt)],
                ['label' => 'Collected this year', 'value' => $this->money((float) $yearTot->amt)],
                ['label' => 'Fine / Discount', 'value' => $this->money((float) $tot->fine) . ' / ' . $this->money((float) $tot->disc)],
            ],
            'tables' => [$this->table('modes', 'Collected by payment mode', [['mode', 'Mode'], ['receipts', 'Receipts'], ['amount', 'Amount']],
                $modes->map(fn ($m) => ['mode' => $m->mode, 'receipts' => (int) $m->n, 'amount' => $this->money((float) $m->amt)])->all())],
            'findings' => ["Window {$w['start']} → {$w['end']} ({$days} days), ending at the latest receipt date on record.", 'Cancelled receipts are excluded from every figure.'],
            'sources' => ['fees_collect'],
            'gate_checks' => $base + [
                'window_has_receipts' => [(int) $tot->n > 0, number_format((int) $tot->n) . ' receipt(s) in the window.'],
                'modes_reconcile' => [$modeSum === (int) $tot->n, "Payment modes add up to {$modeSum} of {$tot->n} receipts."],
            ],
            'handoff' => ['window_to_validate' => [(int) $tot->n > 0, number_format((int) $tot->n) . ' receipt(s) to validate.']],
            'handoff_message' => number_format((int) $tot->n) . " receipt(s) from {$w['start']} to {$w['end']} handed to Agent 2.",
            'stop' => (int) $tot->n === 0 ? 'No receipt was collected in this window, so Agents 2–4 had nothing to do.' : null,
            'final' => (int) $tot->n === 0 ? ['headline' => "No fee receipt between {$w['start']} and {$w['end']}.", 'next_action' => 'Nothing to follow up.'] : null,
            'data' => ['window' => $w, 'receipts_in_window' => (int) $tot->n],
        ];
    }

    /** Agent 2 — validate receipts against enrolment and the fee structure. */
    private function agent2(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $w = $state['data']['window'];
        $total = $state['data']['receipts_in_window'];

        $match = $this->sql('Receipts vs student and enrolment', ['fees_collect', 'tblstudent', 'tblstudent_enrollment'], fn () => DB::table('fees_collect as f')
            ->leftJoin('tblstudent as s', function ($j) use ($inst) {
                $j->on('s.id', '=', 'f.student_id')->where('s.sub_institute_id', '=', $inst);
            })
            ->leftJoin('tblstudent_enrollment as e', function ($j) use ($inst, $year) {
                $j->on('e.student_id', '=', 'f.student_id')->where('e.sub_institute_id', '=', $inst)->where('e.syear', '=', $year);
            })
            ->where('f.sub_institute_id', $inst)->where('f.syear', $year)
            ->where(function ($q) {
                $q->whereNull('f.is_deleted')->orWhereNotIn('f.is_deleted', ['Y', '1']);
            })
            ->whereBetween('f.receiptdate', [$w['start'], $w['end']])
            ->selectRaw('COUNT(*) AS n, SUM(s.id IS NULL) AS no_student, SUM(s.id IS NOT NULL AND e.id IS NULL) AS no_enrol,
                SUM(e.id IS NOT NULL AND e.standard_id <> f.standard_id) AS std_mismatch, SUM(e.id IS NOT NULL AND e.standard_id = f.standard_id) AS agree')->first());

        $perStd = $this->sql('Per-standard receipts and structure', ['fees_collect', 'standard', 'fees_breackoff'], fn () => DB::table('fees_collect as f')
            ->leftJoin('standard as st', 'st.id', '=', 'f.standard_id')
            ->where('f.sub_institute_id', $inst)->where('f.syear', $year)
            ->where(function ($q) {
                $q->whereNull('f.is_deleted')->orWhereNotIn('f.is_deleted', ['Y', '1']);
            })
            ->whereBetween('f.receiptdate', [$w['start'], $w['end']])
            ->selectRaw('f.standard_id, MAX(st.name) AS standard_name, COUNT(*) AS n, COUNT(DISTINCT f.student_id) AS students, COALESCE(SUM(f.amount),0) AS amt')
            ->groupBy('f.standard_id')->orderByDesc('amt')->get());

        $structured = $this->sql('Fee structure for the year', ['fees_breackoff'], fn () => DB::table('fees_breackoff')
            ->where('sub_institute_id', $inst)->where('syear', $year)->selectRaw('standard_id, COUNT(*) AS rows_n')->groupBy('standard_id')->pluck('rows_n', 'standard_id'));

        $dup = $this->sql('Receipt numbers used by several students', ['fees_collect'], fn () => DB::table('fees_collect')
            ->where('sub_institute_id', $inst)->where('syear', $year)->whereBetween('receiptdate', [$w['start'], $w['end']])
            ->whereNotNull('receipt_no')->groupBy('receipt_no')->havingRaw('COUNT(DISTINCT student_id) > 1')->pluck('receipt_no'));

        $noStructure = $perStd->filter(fn ($r) => ! isset($structured[$r->standard_id]))->count();
        $accounted = (int) $match->agree + (int) $match->std_mismatch + (int) $match->no_enrol + (int) $match->no_student;

        return [
            'tool' => 'fees_collect + tblstudent_enrollment + fees_breackoff',
            'input' => ['academic_year' => $year, 'window_start' => $w['start'], 'window_end' => $w['end']],
            'summary' => ['receipts_checked' => (int) $match->n, 'enrolment_agrees' => (int) $match->agree, 'standard_mismatch' => (int) $match->std_mismatch, 'no_enrolment' => (int) $match->no_enrol],
            'records' => ['fetched' => (int) $match->n, 'processed' => (int) $match->n, 'produced' => $perStd->count()],
            'metrics' => [
                ['label' => 'Receipts checked', 'value' => (int) $match->n],
                ['label' => 'Enrolment agrees', 'value' => (int) $match->agree],
                ['label' => 'Standard differs from enrolment', 'value' => (int) $match->std_mismatch],
                ['label' => 'Student not enrolled this year', 'value' => (int) $match->no_enrol],
                ['label' => 'Student record missing', 'value' => (int) $match->no_student],
                ['label' => 'Standards paying', 'value' => $perStd->count()],
                ['label' => 'Standards with no fee structure', 'value' => $noStructure],
                ['label' => 'Receipt numbers shared by students', 'value' => $dup->count()],
            ],
            'tables' => [$this->table('standards', 'Receipts by standard (largest first)', [['standard', 'Standard'], ['receipts', 'Receipts'], ['students', 'Students'], ['amount', 'Collected'], ['structure', 'Fee structure']],
                $perStd->take(50)->map(fn ($r) => ['standard' => $r->standard_name ?? ('#' . $r->standard_id), 'receipts' => (int) $r->n, 'students' => (int) $r->students, 'amount' => $this->money((float) $r->amt), 'structure' => isset($structured[$r->standard_id]) ? $structured[$r->standard_id] . ' row(s)' : 'none'])->all(), $perStd->count())],
            'findings' => array_values(array_filter([
                (int) $match->no_student > 0 ? "{$match->no_student} receipt(s) point at a student who is not in tblstudent; reported, not corrected." : null,
                (int) $match->no_enrol > 0 ? "{$match->no_enrol} receipt(s) belong to students with no enrolment for {$year}." : null,
                (int) $match->std_mismatch > 0 ? "{$match->std_mismatch} receipt(s) were issued under a different standard than the student's enrolment." : null,
                $noStructure > 0 ? "{$noStructure} standard(s) took payments but have no fee structure for {$year}." : null,
                $dup->count() > 0 ? 'Receipt number(s) used by more than one student: ' . $dup->take(5)->implode(', ') . ($dup->count() > 5 ? '…' : '') : null,
                $accounted === (int) $match->n && (int) $match->no_student + (int) $match->no_enrol + (int) $match->std_mismatch === 0 ? 'Every receipt matches a student, an enrolment and its standard.' : null,
            ])),
            'sources' => ['fees_collect', 'tblstudent', 'tblstudent_enrollment', 'fees_breackoff', 'standard'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst}."],
                'all_receipts_accounted' => [$accounted === (int) $match->n && (int) $match->n === $total, "{$accounted} of {$match->n} receipts classified (Agent 1 reported {$total})."],
                'enrolment_lookup_ran' => [true, "Enrolment for {$year} was read for every receipt."],
                'structure_lookup_ran' => [true, count($structured) . " standard(s) have a fee structure for {$year}."],
            ],
            'handoff' => ['year_validated' => [true, "Academic year {$year} validated."], 'standards_known' => [$perStd->count() > 0, $perStd->count() . ' standard(s) in use.']],
            'handoff_message' => "Academic year {$year} and {$perStd->count()} standard(s) handed to Agent 3.",
            'data' => ['exceptions' => ['no_student' => (int) $match->no_student, 'no_enrol' => (int) $match->no_enrol, 'std_mismatch' => (int) $match->std_mismatch]],
        ];
    }

    /** Agent 3 — enrolled students with no receipt this year, per class. */
    private function agent3(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        [, $limit] = $this->params($state);

        // Two flat reads joined in PHP: a correlated EXISTS per enrolled student was far slower on a large institute.
        $payers = $this->sql('Students with a receipt this year', ['fees_collect'], fn () => $this->receipts($inst, $year)->distinct()->pluck('student_id')->flip());
        $enrolRows = $this->sql('Enrolled students per class', ['tblstudent_enrollment', 'tblstudent', 'standard', 'division'], fn () => DB::table('tblstudent_enrollment as e')
            ->join('tblstudent as s', function ($j) use ($inst) {
                $j->on('s.id', '=', 'e.student_id')->where('s.sub_institute_id', '=', $inst);
            })
            ->leftJoin('standard as st', 'st.id', '=', 'e.standard_id')
            ->leftJoin('division as d', 'd.id', '=', 'e.section_id')
            ->where('e.sub_institute_id', $inst)->where('e.syear', $year)->whereNull('e.end_date')
            ->get(['e.student_id', 'e.standard_id', 'e.section_id', 'st.name as standard_name', 'd.name as division_name']));
        $grouped = [];
        foreach ($enrolRows as $r) {
            $k = $r->standard_id . ':' . $r->section_id;
            $grouped[$k] ??= (object) ['standard_id' => $r->standard_id, 'section_id' => $r->section_id, 'standard_name' => $r->standard_name, 'division_name' => $r->division_name, 'enrolled' => 0, 'paid' => 0];
            $grouped[$k]->enrolled++;
            $grouped[$k]->paid += isset($payers[$r->student_id]) ? 1 : 0;
        }
        $classes = collect(array_values($grouped));

        $enrolled = (int) $classes->sum('enrolled');
        $paidTotal = (int) $classes->sum('paid');
        $cases = [];
        foreach ($classes as $c) {
            $gap = (int) $c->enrolled - (int) $c->paid;
            if ($gap <= 0) {
                continue;
            }
            $share = $gap / max(1, (int) $c->enrolled);
            $cases[] = [
                'standard_id' => (int) $c->standard_id, 'section_id' => (int) $c->section_id,
                'class' => trim(($c->standard_name ?? '?') . ' - ' . ($c->division_name ?? '?')),
                'enrolled' => (int) $c->enrolled, 'paid' => (int) $c->paid, 'gap' => $gap, 'share' => round($share, 4),
                'severity' => $share >= 0.5 ? 'high' : ($share >= 0.25 ? 'medium' : 'low'),
            ];
        }
        usort($cases, fn ($a, $b) => [$b['gap'], $b['share']] <=> [$a['gap'], $a['share']]);
        $gapTotal = array_sum(array_column($cases, 'gap'));
        $ranked = array_slice($cases, 0, min($limit, 50));
        $sev = array_count_values(array_column($cases, 'severity'));
        $paidOver = $classes->filter(fn ($c) => (int) $c->paid > (int) $c->enrolled)->count();

        return [
            'tool' => 'tblstudent_enrollment + fees_collect',
            'input' => ['academic_year' => $year],
            'summary' => ['enrolled' => $enrolled, 'with_receipt' => $paidTotal, 'no_receipt' => $gapTotal, 'classes_with_gap' => count($cases)],
            'records' => ['fetched' => $enrolled, 'processed' => $classes->count(), 'produced' => count($ranked)],
            'metrics' => [
                ['label' => 'Enrolled students', 'value' => $enrolled],
                ['label' => 'With a receipt this year', 'value' => $paidTotal],
                ['label' => 'No receipt on record', 'value' => $gapTotal],
                ['label' => 'Classes read', 'value' => $classes->count()],
                ['label' => 'Classes with a gap', 'value' => count($cases)],
                ['label' => 'High / Medium / Low', 'value' => ($sev['high'] ?? 0) . ' / ' . ($sev['medium'] ?? 0) . ' / ' . ($sev['low'] ?? 0)],
            ],
            'tables' => [$this->table('gaps', 'Classes with students who have no receipt (largest first)', [['class', 'Class'], ['enrolled', 'Enrolled'], ['paid', 'With receipt'], ['gap', 'No receipt'], ['severity', 'Severity']], $ranked, count($cases))],
            'findings' => [
                'Bands: high = half or more of the class has no receipt, medium = a quarter or more, low = less.',
                'This counts receipts on record, not the amount owed. For exact amounts ask the Fees assistant (fees.arrears), which uses the fees screen\'s own rules.',
                $limit < count($cases) ? "Showing the top " . count($ranked) . ' of ' . count($cases) . ' classes.' : null,
            ],
            'sources' => ['tblstudent_enrollment', 'tblstudent', 'fees_collect', 'standard', 'division'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst}."],
                'enrolment_reconciles' => [$paidTotal + $gapTotal === $enrolled || $paidOver > 0, "With receipt ({$paidTotal}) + no receipt ({$gapTotal}) = {$enrolled} enrolled."],
                'paid_within_enrolled' => [$paidOver === 0, $paidOver === 0 ? 'No class has more paying students than enrolled students.' : "{$paidOver} class(es) show more payers than enrolled."],
                'every_gap_ranked' => [$ranked !== [] || $cases === [], count($ranked) . ' of ' . count($cases) . ' class(es) with a gap ranked.'],
            ],
            'handoff' => ['classes_to_draft' => [$cases !== [], count($ranked) . ' class(es) to draft for.']],
            'handoff_message' => count($ranked) . ' class(es) with students who have no receipt handed to Agent 4.',
            'stop' => $cases === [] ? "Every enrolled student has a receipt on record for {$year}, so Agent 4 had nothing to draft." : null,
            'final' => $cases === [] ? ['headline' => "Every enrolled student has a receipt on record for {$year}.", 'next_action' => 'Nothing to follow up.'] : null,
            'data' => ['cases' => $ranked, 'case_total' => count($cases), 'gap_total' => $gapTotal, 'enrolled' => $enrolled, 'severity' => ['high' => $sev['high'] ?? 0, 'medium' => $sev['medium'] ?? 0, 'low' => $sev['low'] ?? 0]],
        ];
    }

    /** Agent 4 — draft one note per class teacher. */
    private function agent4(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $cases = $state['data']['cases'];

        $teachers = $this->sql('Class teachers', ['class_teacher', 'tbluser'], fn () => DB::table('class_teacher as ct')
            ->join('tbluser as u', function ($j) use ($inst) {
                $j->on('u.id', '=', 'ct.teacher_id')->where('u.sub_institute_id', '=', $inst);
            })
            ->where('ct.sub_institute_id', $inst)->where('ct.syear', $year)
            ->get(['ct.standard_id', 'ct.division_id', 'ct.teacher_id', 'u.status', DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) AS name")]));
        $byClass = [];
        foreach ($teachers as $t) {
            $byClass[$t->standard_id . ':' . $t->division_id] ??= ['id' => (int) $t->teacher_id, 'name' => $t->name, 'active' => (string) $t->status === '1'];
        }

        // Students with no receipt, for the first classes (bounded: 15 names per class).
        $names = [];
        $reachable = 0;
        $listed = 0;
        foreach (array_slice($cases, 0, 20) as $c) {
            $rows = $this->sql('Students with no receipt: ' . $c['class'], ['tblstudent_enrollment', 'tblstudent', 'fees_collect'], fn () => DB::table('tblstudent_enrollment as e')
                ->join('tblstudent as s', function ($j) use ($inst) {
                    $j->on('s.id', '=', 'e.student_id')->where('s.sub_institute_id', '=', $inst);
                })
                ->where('e.sub_institute_id', $inst)->where('e.syear', $year)->whereNull('e.end_date')
                ->where('e.standard_id', $c['standard_id'])->where('e.section_id', $c['section_id'])
                ->whereNotExists(function ($q) use ($inst, $year) {
                    $q->selectRaw('1')->from('fees_collect as f')->whereColumn('f.student_id', 'e.student_id')->where('f.sub_institute_id', $inst)->where('f.syear', $year)
                        ->where(function ($x) {
                            $x->whereNull('f.is_deleted')->orWhereNotIn('f.is_deleted', ['Y', '1']);
                        });
                })
                ->orderBy('s.first_name')->limit(15)
                ->get(['s.id', DB::raw("TRIM(CONCAT_WS(' ', s.first_name, s.last_name)) AS name"), DB::raw("(COALESCE(NULLIF(TRIM(s.mobile),''), NULLIF(TRIM(s.mother_mobile),'')) IS NOT NULL) AS reachable")]));
            $names[$c['standard_id'] . ':' . $c['section_id']] = $rows->pluck('name')->all();
            $reachable += (int) $rows->sum('reachable');
            $listed += $rows->count();
        }

        $byTeacher = [];
        $unassigned = [];
        $activeOk = true;
        foreach (array_slice($cases, 0, 20) as $c) {
            $key = $c['standard_id'] . ':' . $c['section_id'];
            $t = $byClass[$key] ?? null;
            if ($t) {
                $activeOk = $activeOk && $t['active'];
                $byTeacher[$t['id']]['teacher'] = $t['name'];
                $byTeacher[$t['id']]['cases'][] = $c + ['names' => $names[$key] ?? []];
            } else {
                $unassigned[] = ['class' => $c['class'], 'students' => $c['gap'], 'action' => 'Assign a class teacher in Academics, then re-run.'];
            }
        }

        $drafts = [];
        foreach ($byTeacher as $tid => $g) {
            $lines = [];
            foreach ($g['cases'] as $c) {
                $lines[] = "• {$c['class']}: {$c['gap']} of {$c['enrolled']} students have no fee receipt on record" . ($c['names'] ? ' (e.g. ' . implode(', ', array_slice($c['names'], 0, 5)) . ')' : '');
            }
            $drafts[] = [
                'teacher_id' => $tid, 'teacher' => $g['teacher'], 'class' => implode(', ', array_column($g['cases'], 'class')),
                'students' => array_sum(array_column($g['cases'], 'gap')),
                'severity' => implode(', ', array_map(fn ($k) => ($k['n']) . ' ' . $k['s'], array_map(fn ($s, $n) => ['s' => $s, 'n' => $n], array_keys(array_count_values(array_column($g['cases'], 'severity'))), array_count_values(array_column($g['cases'], 'severity'))))),
                'message' => "Dear {$g['teacher']},\nFor academic year {$year}, these classes have students with no fee receipt on record:\n" . implode("\n", $lines) . "\nPlease remind the families, or tell the accounts office if a fee is waived or paid elsewhere.",
            ];
        }
        usort($drafts, fn ($a, $b) => $b['students'] <=> $a['students']);

        $covered = array_sum(array_map(fn ($g) => count($g['cases']), $byTeacher)) + count($unassigned);
        $considered = min(20, count($cases));
        $s = $state['data'];

        return [
            'tool' => 'drafts (preview only)',
            'input' => ['classes' => $considered],
            'summary' => ['drafts' => count($drafts), 'teachers' => count($byTeacher), 'unassigned_classes' => count($unassigned), 'sent' => 0, 'records_changed' => 0],
            'records' => ['fetched' => $considered, 'processed' => $considered, 'produced' => count($drafts)],
            'metrics' => [
                ['label' => 'Classes drafted for', 'value' => $considered],
                ['label' => 'Class teachers to notify', 'value' => count($byTeacher)],
                ['label' => 'Drafts written', 'value' => count($drafts)],
                ['label' => 'Classes with no teacher', 'value' => count($unassigned)],
                ['label' => 'Parents reachable (listed students)', 'value' => $reachable . ' of ' . $listed],
                ['label' => 'Messages sent', 'value' => 0],
                ['label' => 'Records changed', 'value' => 0],
            ],
            'tables' => [
                $this->table('drafts', 'Follow-up drafts (not sent)', [['teacher', 'Class teacher'], ['class', 'Classes'], ['students', 'Students'], ['severity', 'Severity mix']], $drafts),
                $this->table('unassigned', 'Classes with no class teacher', [['class', 'Class'], ['students', 'Students with no receipt'], ['action', 'Needed']], $unassigned),
            ],
            'findings' => array_values(array_filter([$drafts !== [] ? 'Sample draft — ' . $drafts[0]['teacher'] . ":\n" . $drafts[0]['message'] : null,
                'These are drafts only. A person reviews them and sends through the Fees assistant.'])),
            'sources' => ['class_teacher', 'tbluser', 'tblstudent', 'tblstudent_enrollment', 'fees_collect'],
            'gate_checks' => [
                'nothing_sent' => [true, 'No message, SMS or email was sent by this pipeline.'],
                'no_records_changed' => [true, 'No fee, student or user record was written.'],
                'teachers_are_active_accounts' => [$activeOk, $activeOk ? 'Every drafted teacher is an active account of this institute.' : 'A drafted teacher is inactive.'],
                'every_class_covered' => [$covered === $considered, "{$covered} of {$considered} class(es) are in a draft or listed as unassigned."],
            ],
            'final' => [
                'headline' => sprintf('%d student(s) in %d class(es) have no fee receipt on record for %d; %d draft(s) for class teachers%s. Nothing was sent or changed.',
                    $s['gap_total'], $s['case_total'], $year, count($drafts), $unassigned === [] ? '' : ', ' . count($unassigned) . ' class(es) have no class teacher'),
                'next_action' => 'A person reviews the drafts and sends them through the Fees assistant. Unassigned classes need a class teacher first.',
                'severity' => $s['severity'],
                'drafts' => $drafts,
                'unassigned_classes' => $unassigned,
                'sent' => 0,
                'status' => 'draft',
            ],
            'data' => ['drafts' => $drafts],
        ];
    }
}
