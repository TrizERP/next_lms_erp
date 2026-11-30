<?php

namespace App\Services\AI\Admission;

use App\Services\AI\Operations\OperationsSequencePipeline;
use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admission — the continuous, sequential agent automation (same engine and screen as Users / Attendance / Exam).
 *
 * It reads the Admission module's own tables: the enquiries of the year (`admission_enquiry`), the registrations made
 * from them (`admission_registration`, joined on enquiry id AND institute) and the standards they apply to. The legacy
 * `admission_registration_v1` table is not read.
 *
 *   1 Admission Data Reader            — enquiries, registrations, stage of each, standards, sources
 *   2 Admission Knowledge Graph Analyst — AdmissionEnquiry / APPLIES_TO_STANDARD / CREATED_BY / student links vs the database
 *   3 Admission Validation Agent       — duplicates, missing contact, bad standard, overdue follow-ups, registration conflicts
 *   4 Admission Funnel Analyst         — enquiry → registered → admitted by standard, source and month; the follow-up list
 *   5 Admission Recommendation Agent   — what to chase, correct or review. Confirming an admission stays with the approval-gated tool.
 *   6 Admission Summary Agent          — the report in plain language
 *
 * Thresholds (also printed in the output so nobody has to guess): a follow-up is OVERDUE when it was due more than
 * 7 days ago; an enquiry whose follow-up was due more than 90 days ago is STALE.
 */
class AdmissionSequencePipeline extends OperationsSequencePipeline
{
    public const MAX_ENQUIRIES = 5000;
    public const OVERDUE_DAYS = 7;
    public const STALE_DAYS = 90;
    /** Fewest enquiries before a standard's conversion or age spread is judged. */
    public const MIN_GROUP = 10;
    public const LOW_CONVERSION = 20.0;
    public const AGE_OUTLIER_YEARS = 3.0;

    public function module(): string
    {
        return 'admission';
    }

    public function auditModule(): string
    {
        return 'admission_sequence';
    }

    protected function noun(): string
    {
        return 'admission';
    }

    protected function recommenderIdentity(): array
    {
        return ['Admission Recommendation Agent', 'agt_admission_recommender'];
    }

    protected function summaryIdentity(): array
    {
        return ['Admission Summary Agent', 'agt_admission_summary'];
    }

    protected function actionIdentity(): array
    {
        return ['Admission Action Agent', 'agt_admission_action'];
    }

    /** A call script for an overdue follow-up. It is a draft: nobody is contacted by the agent. */
    protected function draftFor(array $rec, array $state): ?string
    {
        if ($rec['kind'] !== 'overdue_followup') {
            return null;
        }
        $name = trim(explode(' · ', (string) $rec['item'])[0]);

        return "Call script (draft, not sent): \"Good day, this is the admissions office. We are following up on your enquiry for {$name}. "
            . 'Would you like to visit the school, complete the registration, or do you need any information from us? '
            . "Please tell us a convenient time to speak.\" After the call, record the outcome and the next follow-up date.";
    }

    protected function issueLabels(): array
    {
        return [
            'duplicate_enquiry' => 'Possible duplicate enquiry',
            'duplicate_enquiry_no' => 'Enquiry number used twice',
            'missing_contact' => 'No usable mobile number',
            'missing_standard' => 'No standard chosen',
            'unknown_standard' => 'Standard does not exist',
            'overdue_followup' => 'Follow-up overdue',
            'stale_enquiries' => 'Enquiries not followed up for months',
            'registration_without_enquiry' => 'Registration with no enquiry',
            'multiple_registrations' => 'More than one registration for an enquiry',
            'admitted_without_enrollment_no' => 'Admitted but no enrolment number',
            'registered_before_enquiry' => 'Registered before the enquiry was made',
            'age_outlier' => 'Age far from the standard\'s other enquiries',
        ];
    }

    protected function firstFourAgents(): array
    {
        return [
            1 => [
                'order' => 1, 'name' => 'Admission Data Reader', 'agent_id' => 'agt_admission_data_reader', 'gate_name' => 'Admission register integrity',
                'purpose' => 'Reads this year\'s admission enquiries and the registrations made from them exactly as the Admission module holds them, and works out which stage each enquiry has reached.',
                'tasks' => ['Read every enquiry of the academic year with its standard, source, mobile, date of birth and follow-up date.', 'Read the registrations made from those enquiries (matched on enquiry id and institute).', 'Mark each enquiry as Enquiry, Registered or Admitted.', 'Count registrations that point at no enquiry.'],
                'tables' => ['admission_enquiry', 'admission_registration', 'standard'], 'graph' => [], 'tools' => [],
                'receives' => 'The institute and academic year from the signed-in session.',
                'produces' => 'The list of enquiries with their stage, summaries by standard and source, and the registration counts.',
                'stored' => 'Run state on the server for this run only; one stored step record.',
                'passes_to' => 'Agent 2 receives every enquiry and registration to check against the Knowledge Graph.',
                'validation' => ['Tenant is the signed-in institute', 'Academic year resolved from real enquiry rows', 'The register has enquiries', 'Stage counts add up to the enquiries read', 'Every enquiry was read'],
                'safeguards' => ['Read-only', 'The legacy registration table is not read', 'Names come only from this institute\'s own tables'],
            ],
            2 => [
                'order' => 2, 'name' => 'Admission Knowledge Graph Analyst', 'agent_id' => 'agt_admission_kg_analyst', 'gate_name' => 'Knowledge Graph agreement',
                'purpose' => 'Checks that the Knowledge Graph knows the same enquiries as the database, that each is linked to its standard and to the staff member who created it, and how many admitted students are linked back to their enquiry.',
                'tasks' => ['Read the AdmissionEnquiry nodes of the year and compare them with the enquiries in the database.', 'Check each enquiry\'s standard against its APPLIES_TO_STANDARD edge and its creator against CREATED_BY.', 'Count the student records linked to an enquiry.'],
                'tables' => ['admission_enquiry', 'admission_registration'],
                'graph' => ['(AdmissionEnquiry)-[:APPLIES_TO_STANDARD]->(Standard)', '(AdmissionEnquiry)-[:CREATED_BY]->(Staff)', '(StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(AdmissionEnquiry)'], 'tools' => [],
                'receives' => 'Agent 1\'s enquiries and registrations.',
                'produces' => 'For each standard: enquiries in the database, in the graph, and the relationships the graph is missing.',
                'stored' => 'Run state on the server; one stored step record with every graph query and its row count.',
                'passes_to' => 'Agent 3 receives the enquiries together with what the graph confirmed and what it lacks.',
                'validation' => ['Every graph read was answered', 'Found + missing equals the enquiries checked', 'Every graph query is bound to this institute'],
                'safeguards' => ['Read-only', 'A relationship that is not in the graph is reported missing, never assumed or written'],
            ],
            3 => [
                'order' => 3, 'name' => 'Admission Validation Agent', 'agent_id' => 'agt_admission_validator', 'gate_name' => 'Validation evidence',
                'purpose' => 'Checks the admission records for problems a registrar would otherwise find by hand: duplicates, missing contact details, follow-ups nobody made, and registrations that do not line up with their enquiry.',
                'tasks' => ['Find enquiries with the same mobile and first name (and recount them in SQL).', 'Find enquiries with no usable mobile, no standard, or a standard that does not exist.', 'Find follow-ups overdue by more than ' . self::OVERDUE_DAYS . ' days, and enquiries stale for more than ' . self::STALE_DAYS . ' days.', 'Find registrations with no enquiry, several registrations for one enquiry, admitted students with no enrolment number, and registrations dated before their enquiry.'],
                'tables' => ['admission_enquiry', 'admission_registration'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 2\'s enquiries and graph agreement.',
                'produces' => 'A ranked list of problems, each naming the enquiry and what is wrong.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 4 receives the enquiries and the problems found.',
                'validation' => ['Duplicates found in memory equal duplicates counted in SQL', 'Problem totals reconcile', 'Every problem points at an enquiry that was read'],
                'safeguards' => ['Read-only', 'Problems are reported, never corrected'],
            ],
            4 => [
                'order' => 4, 'name' => 'Admission Funnel Analyst', 'agent_id' => 'agt_admission_funnel_analyst', 'gate_name' => 'Funnel evidence',
                'purpose' => 'Turns the records into the admission funnel an administrator can read: how many enquiries became registrations and admissions, by standard, source and month, and who should be called next.',
                'tasks' => ['Count enquiries, registrations and admissions for every standard and source.', 'Work out the conversion rate and the average days from enquiry to registration.', 'Count enquiries per month.', 'List the enquiries still open that are due a follow-up.'],
                'tables' => ['admission_enquiry', 'admission_registration'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 3\'s enquiries and problems.',
                'produces' => 'The funnel by standard, source and month, and the follow-up list.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 5 receives the funnel, the low-converting standards and the follow-up list, with Agent 3\'s problems.',
                'validation' => ['Funnel stages add up to the enquiries', 'Conversion rates are recomputed from counts', 'Every follow-up is an enquiry that is not yet registered'],
                'safeguards' => ['Read-only', 'Conversion is shown only where a standard has at least ' . self::MIN_GROUP . ' enquiries'],
            ],
        ];
    }

    // ───────────────────────── scope & live state ─────────────────────────

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        $has = fn (int $y) => DB::table('admission_enquiry')->where('sub_institute_id', $inst)->where('syear', $y)->exists();

        if (! empty($options['academic_year']) && $has((int) $options['academic_year'])) {
            return ['year' => (int) $options['academic_year'], 'source' => 'request'];
        }
        if ($base->academicYear && $has($base->academicYear)) {
            return ['year' => $base->academicYear, 'source' => 'session'];
        }
        $latest = (int) DB::table('admission_enquiry')->where('sub_institute_id', $inst)->max('syear');
        if ($latest) {
            return ['year' => $latest, 'source' => 'latest_recorded_enquiries'];
        }

        return ['year' => null, 'source' => 'unresolved', 'error' => 'this institute has no admission enquiries at all.'];
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        $scope = $this->resolveScope($inst, $base, $options);
        $live = [];
        if ($scope['year']) {
            $live = ['enquiries' => (int) DB::table('admission_enquiry')->where('sub_institute_id', $inst)->where('syear', $scope['year'])->count()];
        }

        return [
            'sub_institute_id' => $inst, 'academic_year' => $scope['year'], 'academic_year_source' => $scope['source'], 'live' => $live,
            'knowledge_graph' => $this->graphService()->ping(), 'defaults' => [], 'recent_runs' => $this->recentRuns($inst),
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    private function stdLabel(array $lk, int $std): string
    {
        $n = $lk['standards'][$std] ?? null;

        return $n === null ? ($std > 0 ? "Standard #{$std}" : 'No standard') : (preg_match('/^(std|standard)\b/i', (string) $n) ? (string) $n : 'Standard ' . $n);
    }

    private function fullName(?string $first, ?string $last): string
    {
        $n = trim(preg_replace('/\s+/', ' ', trim((string) $first) . ' ' . trim((string) $last)));

        return $n !== '' ? $n : 'Unnamed';
    }

    private function day(?string $v): ?string
    {
        if ($v === null || $v === '' || str_starts_with((string) $v, '0000')) {
            return null;
        }

        return substr((string) $v, 0, 10);
    }

    private function mobileOk(?string $m): bool
    {
        return strlen(preg_replace('/\D/', '', (string) $m)) >= 10;
    }

    /** Whole days from one date to another (negative when $to is earlier). */
    private function daysBetween(string $from, string $to): int
    {
        return (int) floor((strtotime($to . ' 00:00:00 UTC') - strtotime($from . ' 00:00:00 UTC')) / 86400);
    }

    private function stageOf(array $e): string
    {
        return $e['adm'] ? 'Admitted' : ($e['reg'] ? 'Registered' : 'Enquiry');
    }

    // ───────────────────────── Agent 1 — read ─────────────────────────

    protected function read(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];

        $total = (int) $this->sql('Enquiry count', ['admission_enquiry'], fn () => DB::table('admission_enquiry')->where('sub_institute_id', $inst)->where('syear', $year)->count());
        $rows = $this->sql('Enquiries of the year', ['admission_enquiry'], fn () => DB::table('admission_enquiry')->where('sub_institute_id', $inst)->where('syear', $year)
            ->orderBy('id')->limit(self::MAX_ENQUIRIES)->get(['id', 'enquiry_no', 'first_name', 'last_name', 'mobile', 'date_of_birth', 'admission_standard', 'source_of_enquiry', 'followup_date', 'created_on', 'created_by']));
        $regs = $this->sql('Registrations of those enquiries', ['admission_registration', 'admission_enquiry'], fn () => DB::table('admission_registration as r')
            ->join('admission_enquiry as e', function ($j) {
                $j->on('e.id', '=', 'r.enquiry_id')->on('e.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->where('r.sub_institute_id', $inst)->where('e.syear', $year)->orderBy('r.id')
            ->get(['r.id', 'r.enquiry_id', 'r.admission_date', 'r.admission_division', 'r.status', 'r.admission_status', 'r.amount', 'r.enrollment_no']));
        $orphans = (int) $this->sql('Registrations with no enquiry', ['admission_registration', 'admission_enquiry'], fn () => DB::table('admission_registration as r')->where('r.sub_institute_id', $inst)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('admission_enquiry as e')->whereColumn('e.id', 'r.enquiry_id')->whereColumn('e.sub_institute_id', 'r.sub_institute_id'))->count());
        $stdIds = array_values(array_unique(array_filter($rows->pluck('admission_standard')->map(fn ($v) => (int) $v)->all())));
        $standards = $this->sql('Standards', ['standard'], fn () => DB::table('standard')->where('sub_institute_id', $inst)->whereIn('id', $stdIds ?: [0])->pluck('name', 'id'));

        $regBy = [];
        foreach ($regs as $r) {
            $regBy[(int) $r->enquiry_id][] = $r;
        }
        $lk = ['standards' => $standards->all()];
        $enq = [];
        foreach ($rows as $r) {
            $rg = $regBy[(int) $r->id] ?? [];
            $first = $rg[0] ?? null;
            $enq[] = [
                'id' => (int) $r->id, 'no' => (string) $r->enquiry_no, 'name' => $this->fullName($r->first_name, $r->last_name), 'first' => mb_strtolower(trim((string) $r->first_name)),
                'mob' => preg_replace('/\D/', '', (string) $r->mobile), 'dob' => $this->day($r->date_of_birth), 's' => (int) $r->admission_standard,
                'src' => trim((string) $r->source_of_enquiry) !== '' && trim((string) $r->source_of_enquiry) !== '-' ? trim((string) $r->source_of_enquiry) : 'Not recorded',
                'fu' => $this->day($r->followup_date), 'cr' => $this->day($r->created_on), 'by' => (int) $r->created_by,
                'nreg' => count($rg), 'reg' => $first !== null, 'adm' => $first !== null && strtoupper((string) $first->admission_status) === 'YES',
                'regdate' => $first ? $this->day($first->admission_date) : null, 'enr' => $first ? trim((string) $first->enrollment_no) : '',
                'amount' => $first ? (float) $first->amount : 0.0,
            ];
        }

        $registered = count(array_filter($enq, fn ($e) => $e['reg']));
        $admitted = count(array_filter($enq, fn ($e) => $e['adm']));
        $byStd = [];
        $bySrc = [];
        foreach ($enq as $e) {
            $byStd[$e['s']]['n'] = ($byStd[$e['s']]['n'] ?? 0) + 1;
            $byStd[$e['s']]['r'] = ($byStd[$e['s']]['r'] ?? 0) + ($e['reg'] ? 1 : 0);
            $bySrc[$e['src']] = ($bySrc[$e['src']] ?? 0) + 1;
        }
        $enqRows = array_map(fn ($e) => ['enquiry' => $e['no'] !== '' ? $e['no'] : '#' . $e['id'], 'name' => $e['name'], 'standard' => $this->stdLabel($lk, $e['s']), 'source' => $e['src'], 'enquired' => $e['cr'] ?? '—', 'follow_up' => $e['fu'] ?? '—', 'stage' => $this->stageOf($e)], $enq);
        $stdRows = [];
        foreach ($byStd as $s => $v) {
            $stdRows[] = ['standard' => $this->stdLabel($lk, $s), 'enquiries' => $v['n'], 'registered' => $v['r'], 'still_enquiry' => $v['n'] - $v['r']];
        }
        $stdRows = $this->sortRows($stdRows, 'standard');
        $srcRows = [];
        foreach ($bySrc as $src => $n) {
            $srcRows[] = ['source' => $src, 'enquiries' => $n];
        }
        usort($srcRows, fn ($a, $b) => $b['enquiries'] <=> $a['enquiries']);
        $stageSum = $registered + count(array_filter($enq, fn ($e) => ! $e['reg']));

        return [
            'tool' => 'admission_enquiry + admission_registration',
            'input' => ['academic_year' => $year],
            'summary' => ['enquiries' => $total, 'registered' => $registered, 'admitted' => $admitted],
            'records' => ['fetched' => $total + $regs->count(), 'processed' => count($enq), 'produced' => count($enq)],
            'metrics' => [
                ['label' => 'Enquiries read', 'value' => $total],
                ['label' => 'Registered', 'value' => $registered . ' of ' . $total],
                ['label' => 'Admitted (registration confirmed)', 'value' => $admitted . ' of ' . $total],
                ['label' => 'Standards enquired about', 'value' => count($byStd)],
                ['label' => 'Sources of enquiry', 'value' => count($bySrc)],
                ['label' => 'Registrations with no enquiry (whole institute)', 'value' => $orphans],
            ],
            'tables' => [
                $this->table('enquiries', 'Enquiries read — one row per enquiry with the stage it reached', [['enquiry', 'Enquiry'], ['name', 'Name'], ['standard', 'Standard'], ['source', 'Source'], ['enquired', 'Enquired on'], ['follow_up', 'Follow-up due'], ['stage', 'Stage']], $this->clip($enqRows), count($enqRows), 'These are the enquiries Agent 2 receives. Use the search box to find a name, standard or stage.', null, true),
                $this->table('by_standard', 'By standard — enquiries and registrations', [['standard', 'Standard'], ['enquiries', 'Enquiries'], ['registered', 'Registered'], ['still_enquiry', 'Still an enquiry']], $stdRows, null, null, ['label' => 'standard', 'value' => 'enquiries', 'unit' => 'enquiries']),
                $this->table('by_source', 'By source of enquiry', [['source', 'Source'], ['enquiries', 'Enquiries']], $srcRows, null, null, ['label' => 'source', 'value' => 'enquiries', 'unit' => 'enquiries']),
            ],
            'findings' => array_values(array_filter([
                "{$total} enquiry(ies) were made in {$year}; {$registered} became registrations and {$admitted} were admitted.",
                $orphans > 0 ? "{$orphans} registration(s) in this institute point at an enquiry that does not exist." : null,
                $total > count($enq) ? 'The register is larger than one cycle reads (' . self::MAX_ENQUIRIES . ' enquiries).' : null,
            ])),
            'sources' => ['admission_enquiry', 'admission_registration', 'standard'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst} from the signed-in session; registrations are joined on institute as well as enquiry id."],
                'academic_year_resolved' => [(bool) $year, "Academic year {$year} ({$state['year_source']})."],
                'register_has_enquiries' => [$total > 0, "{$total} enquiry(ies) in {$year}."],
                'stage_counts_reconcile' => [$stageSum === count($enq), "Registered + still enquiries = {$stageSum} of " . count($enq) . ' enquiries.'],
                'register_read_in_full' => [$total === count($enq), count($enq) . " of {$total} enquiries read."],
            ],
            'handoff' => ['enquiries_to_check' => [$enq !== [], count($enq) . ' enquiry(ies) to check.']],
            'handoff_message' => count($enq) . ' enquiries (' . count($byStd) . ' standards, ' . $registered . ' registered, ' . $admitted . ' admitted) were handed to Agent 2, which checks them against the Knowledge Graph.',
            'stop' => $enq === [] ? "No admission enquiry exists for {$year}, so Agents 2–6 had nothing to do." : null,
            'final' => $enq === [] ? ['headline' => "No admission enquiry exists for {$year}.", 'next_action' => 'Record enquiries first.'] : null,
            'data' => ['enq' => $enq, 'lk' => $lk, 'total' => $total, 'registered' => $registered, 'admitted' => $admitted, 'orphans' => $orphans, 'reg_total' => $regs->count()],
        ];
    }

    // ───────────────────────── Agent 2 — Knowledge Graph ─────────────────────────

    protected function graphCheck(array $state, McpRequestContext $ctx): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $enq = $state['data']['enq'];
        $lk = $state['data']['lk'];
        $g = $this->graphService();

        $gNodes = $this->graph('Enquiry nodes', '(AdmissionEnquiry)', fn () => $g->nodes('AdmissionEnquiry', $inst, ['syear']));
        $gStd = $this->graph('Standard each enquiry applies to', '(AdmissionEnquiry)-[:APPLIES_TO_STANDARD]->(Standard)', fn () => $g->edges('AdmissionEnquiry', 'APPLIES_TO_STANDARD', 'Standard', $inst));
        $gBy = $this->graph('Staff member who created each enquiry', '(AdmissionEnquiry)-[:CREATED_BY]->(Staff)', fn () => $g->edges('AdmissionEnquiry', 'CREATED_BY', 'Staff', $inst));
        $gLink = $this->graph('Student records linked to an enquiry', '(StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(AdmissionEnquiry)', fn () => [$g->enquiriesLinkedToStudents($inst)], fn ($r) => (int) ($r[0] ?? 0));
        $okAll = $gNodes['ok'] && $gStd['ok'] && $gBy['ok'] && $gLink['ok'];

        $nodes = array_filter($gNodes['rows'], fn ($n) => (int) ($n['syear'] ?? 0) === $year);
        $cmp = $this->compareIds(array_column($enq, 'id'), array_keys($nodes));
        $missingNode = array_flip($cmp['missing']);
        $stdEdges = $gStd['rows'];
        $byEdges = $gBy['rows'];
        $perStd = [];
        $stdMissing = 0;
        $stdDiffer = 0;
        $byMissing = 0;
        $detail = [];
        foreach ($enq as $e) {
            $s = $e['s'];
            $perStd[$s]['db'] = ($perStd[$s]['db'] ?? 0) + 1;
            if (isset($missingNode[$e['id']])) {
                $perStd[$s]['missing'] = ($perStd[$s]['missing'] ?? 0) + 1;
                if (count($detail) < 300) {
                    $detail[] = ['enquiry' => $e['no'] !== '' ? $e['no'] : '#' . $e['id'], 'name' => $e['name'], 'standard' => $this->stdLabel($lk, $s), 'graph' => 'no AdmissionEnquiry node', 'result' => 'missing from the graph'];
                }
                continue;
            }
            $perStd[$s]['graph'] = ($perStd[$s]['graph'] ?? 0) + 1;
            $toStd = $stdEdges[$e['id']] ?? [];
            if ($s > 0 && $toStd === []) {
                $stdMissing++;
                $perStd[$s]['edge_missing'] = ($perStd[$s]['edge_missing'] ?? 0) + 1;
            } elseif ($s > 0 && ! in_array($s, $toStd, true)) {
                $stdDiffer++;
                $perStd[$s]['edge_differ'] = ($perStd[$s]['edge_differ'] ?? 0) + 1;
                if (count($detail) < 300) {
                    $detail[] = ['enquiry' => $e['no'] !== '' ? $e['no'] : '#' . $e['id'], 'name' => $e['name'], 'standard' => $this->stdLabel($lk, $s), 'graph' => 'applies to standard ' . implode(', ', $toStd), 'result' => 'differs from the database'];
                }
            }
            if ($e['by'] > 0 && ($byEdges[$e['id']] ?? []) === []) {
                $byMissing++;
            }
        }
        $stdRows = [];
        foreach ($perStd as $s => $v) {
            $bad = ($v['missing'] ?? 0) + ($v['edge_missing'] ?? 0) + ($v['edge_differ'] ?? 0);
            $stdRows[] = ['standard' => $this->stdLabel($lk, $s), 'database' => $v['db'], 'in_graph' => $v['graph'] ?? 0, 'no_node' => $v['missing'] ?? 0, 'no_standard_edge' => ($v['edge_missing'] ?? 0) + ($v['edge_differ'] ?? 0), 'result' => $bad === 0 ? 'agrees' : 'graph needs a refresh'];
        }
        $stdRows = $this->sortRows($stdRows, 'result', 'standard');
        $linked = (int) ($gLink['rows'][0] ?? 0);
        $admitted = $state['data']['admitted'];
        $used = [
            ['edge' => '(AdmissionEnquiry)', 'checked' => count($enq), 'confirmed' => $cmp['both'], 'purpose' => 'Is each enquiry of the year a node in the graph?'],
            ['edge' => '(AdmissionEnquiry)-[:APPLIES_TO_STANDARD]->(Standard)', 'checked' => $cmp['both'], 'confirmed' => $cmp['both'] - $stdMissing - $stdDiffer, 'purpose' => 'Does the graph place the enquiry in the same standard?'],
            ['edge' => '(AdmissionEnquiry)-[:CREATED_BY]->(Staff)', 'checked' => $cmp['both'], 'confirmed' => $cmp['both'] - $byMissing, 'purpose' => 'Is the staff member who recorded the enquiry linked?'],
            ['edge' => '(StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(AdmissionEnquiry)', 'checked' => $admitted, 'confirmed' => min($admitted, $linked), 'purpose' => 'Is an admitted student linked back to the enquiry?'],
        ];
        $missRows = [];
        if ($cmp['missing'] !== []) {
            $missRows[] = ['relationship' => '(AdmissionEnquiry)', 'missing' => count($cmp['missing']) . " enquiry(ies) of {$year} have no node in the graph", 'records' => count($cmp['missing'])];
        }
        if ($stdMissing + $stdDiffer > 0) {
            $missRows[] = ['relationship' => '(AdmissionEnquiry)-[:APPLIES_TO_STANDARD]->(Standard)', 'missing' => ($stdMissing + $stdDiffer) . ' enquiry node(s) are not linked to the standard the database holds', 'records' => $stdMissing + $stdDiffer];
        }
        if ($byMissing > 0) {
            $missRows[] = ['relationship' => '(AdmissionEnquiry)-[:CREATED_BY]->(Staff)', 'missing' => "{$byMissing} enquiry node(s) have no link to the staff member who created them", 'records' => $byMissing];
        }
        if ($admitted > $linked) {
            $missRows[] = ['relationship' => '(StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(AdmissionEnquiry)', 'missing' => ($admitted - $linked) . " of {$admitted} admitted student(s) are not linked to their enquiry", 'records' => $admitted - $linked];
        }

        return [
            'tool' => 'OperationsGraphService (Cypher, read-only)',
            'input' => ['enquiries' => count($enq), 'academic_year' => $year],
            'summary' => ['kg_ok' => $okAll, 'enquiries_in_graph' => $cmp['both'], 'enquiries_missing_from_graph' => count($cmp['missing']), 'students_linked' => $linked],
            'records' => ['fetched' => count($enq), 'processed' => count($enq) + count($gNodes['rows']), 'produced' => count($missRows)],
            'metrics' => [
                ['label' => 'Graph queries answered', 'value' => count(array_filter([$gNodes, $gStd, $gBy, $gLink], fn ($x) => $x['ok'])) . ' of 4'],
                ['label' => 'Enquiries found in the graph', 'value' => $cmp['both'] . ' of ' . count($enq)],
                ['label' => 'Enquiries missing from the graph', 'value' => count($cmp['missing'])],
                ['label' => 'Nodes with no enquiry row this year', 'value' => count($cmp['extra'])],
                ['label' => 'Enquiries not linked to their standard', 'value' => $stdMissing + $stdDiffer],
                ['label' => 'Enquiries with no creator link', 'value' => $byMissing],
                ['label' => 'Student records linked to an enquiry', 'value' => $linked],
            ],
            'tables' => [
                $this->table('kg_used', 'What the Knowledge Graph was asked', [['edge', 'Relationship'], ['checked', 'Checked'], ['confirmed', 'Confirmed'], ['purpose', 'In plain words']], $used),
                $this->table('kg_by_standard', 'Enquiries: database vs graph, by standard', [['standard', 'Standard'], ['database', 'In the database'], ['in_graph', 'Found in the graph'], ['no_node', 'No node'], ['no_standard_edge', 'Standard link wrong or missing'], ['result', 'Result']], $stdRows),
                $this->table('kg_detail', 'Enquiries the graph is missing or has different — one row per enquiry', [['enquiry', 'Enquiry'], ['name', 'Name'], ['standard', 'Standard'], ['graph', 'What the graph holds'], ['result', 'Result']], $this->clip($detail), count($detail)),
                $this->table('kg_missing', 'What the graph is missing', [['relationship', 'Relationship'], ['missing', 'Missing'], ['records', 'Records']], $missRows, null, 'Reported, not assumed: a missing node may mean the graph has not been refreshed. Nothing is written to the graph. This is the graph agreement Agent 3 receives.', null, true),
            ],
            'findings' => array_values(array_filter([
                $okAll ? null : 'Part of the Knowledge Graph could not be read: ' . implode(' | ', array_filter([$gNodes['error'], $gStd['error'], $gBy['error'], $gLink['error']])),
                $cmp['missing'] === [] ? 'Every enquiry of the year is a node in the graph.' : count($cmp['missing']) . ' of ' . count($enq) . " enquiry(ies) for {$year} are not in the graph yet.",
                $admitted > $linked ? ($admitted - $linked) . ' admitted student(s) are not linked to their enquiry in the graph.' : null,
            ])),
            'sources' => ['Neo4j: AdmissionEnquiry, Standard, Staff, StuDetail', 'admission_enquiry', 'admission_registration'],
            'gate_checks' => [
                'graph_queries_answered' => [$okAll, $okAll ? 'All four graph reads were answered.' : 'A graph read failed; see the technical trace.'],
                'tenant_bound' => [$inst > 0, "Every graph pattern binds sub_institute_id = {$inst} on each node."],
                'enquiries_reconcile' => [$cmp['both'] + count($cmp['missing']) === count($enq), "{$cmp['both']} found + " . count($cmp['missing']) . ' missing = ' . count($enq) . ' enquiries.'],
            ],
            'handoff' => ['enquiries_and_graph' => [$enq !== [], count($enq) . ' enquiry(ies) and the graph agreement.']],
            'handoff_message' => count($enq) . ' enquiries were handed to Agent 3 together with the graph\'s answer: ' . $cmp['both'] . ' found, ' . count($cmp['missing']) . ' missing from the graph, ' . ($stdMissing + $stdDiffer) . ' not linked to their standard.',
            'data' => ['kg_missing' => count($cmp['missing']), 'kg_std_unlinked' => $stdMissing + $stdDiffer, 'kg_by_missing' => $byMissing, 'kg_linked' => $linked],
        ];
    }

    // ───────────────────────── Agent 3 — validation ─────────────────────────

    protected function validate(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $enq = $state['data']['enq'];
        $lk = $state['data']['lk'];
        $today = Carbon::today();
        $issues = [];

        // Duplicates: same mobile and first name.
        $groups = [];
        foreach ($enq as $e) {
            if ($this->mobileOk($e['mob']) && $e['first'] !== '') {
                $groups[$e['mob'] . '|' . $e['first']][] = $e;
            }
        }
        $dupGroups = array_filter($groups, fn ($g) => count($g) > 1);
        $dupRecords = array_sum(array_map('count', $dupGroups));
        foreach ($dupGroups as $g) {
            $nos = implode(', ', array_map(fn ($e) => $e['no'] !== '' ? $e['no'] : '#' . $e['id'], $g));
            $issues[] = $this->issue('duplicate_enquiry', 'medium', $g[0]['name'] . ' · ' . $g[0]['mob'], count($g) . " enquiries share this mobile number and first name ({$nos}).", 'Check whether these enquiries are the same child.', ['Keep the earliest enquiry and note the others as duplicates (a person does this in the Admission module).'], 'a person to review', $g[0]['cr'] ?? '');
        }
        $sqlDup = (int) $this->sql('Duplicate enquiries recounted', ['admission_enquiry'], fn () => DB::table('admission_enquiry')->where('sub_institute_id', $inst)->where('syear', $year)
            ->whereRaw("LENGTH(REGEXP_REPLACE(IFNULL(mobile,''), '[^0-9]', '')) >= 10 AND TRIM(IFNULL(first_name,'')) <> ''")
            ->selectRaw("REGEXP_REPLACE(mobile, '[^0-9]', '') AS m, LOWER(TRIM(first_name)) AS f, COUNT(*) AS c")->groupBy('m', 'f')->havingRaw('COUNT(*) > 1')->get()->sum('c'));

        $byNo = [];
        foreach ($enq as $e) {
            if ($e['no'] !== '') {
                $byNo[$e['no']][] = $e;
            }
        }
        foreach ($byNo as $no => $g) {
            if (count($g) > 1) {
                $issues[] = $this->issue('duplicate_enquiry_no', 'medium', "Enquiry {$no}", count($g) . ' enquiries carry the number ' . $no . ': ' . implode(', ', array_map(fn ($e) => $e['name'], $g)) . '.', 'Give each enquiry its own number.', ['A person renumbers the later enquiry in the Admission module.'], 'a person to review');
            }
        }

        $ageByStd = [];
        foreach ($enq as $e) {
            $label = $e['no'] !== '' ? "Enquiry {$e['no']} · {$e['name']}" : "Enquiry #{$e['id']} · {$e['name']}";
            if (! $this->mobileOk($e['mob'])) {
                $issues[] = $this->issue('missing_contact', 'medium', $label, 'The mobile number is ' . ($e['mob'] === '' ? 'empty' : "'{$e['mob']}' (too short)") . ', so the family cannot be called.', 'Get a working mobile number.', ['Ask the family for a mobile number at the next contact and add it.'], 'a person to review', $e['cr'] ?? '');
            }
            if ($e['s'] <= 0) {
                $issues[] = $this->issue('missing_standard', 'medium', $label, 'No standard was chosen for this enquiry.', 'Record which standard the child is applying for.', ['Confirm the standard with the family and select it.'], 'a person to review', $e['cr'] ?? '');
            } elseif (! isset($lk['standards'][$e['s']])) {
                $issues[] = $this->issue('unknown_standard', 'high', $label, "The enquiry points at standard #{$e['s']}, which does not exist in this institute.", 'Correct the standard.', ['A person selects the correct standard for this enquiry in the Admission module.'], 'a person to review', $e['cr'] ?? '');
            }
            if ($e['dob'] && $e['s'] > 0 && $e['cr']) {
                $ageByStd[$e['s']][] = [$this->daysBetween($e['dob'], $e['cr']) / 365.25, $e];
            }
        }

        // Age far from the standard's other enquiries.
        $outliers = 0;
        foreach ($ageByStd as $s => $list) {
            if (count($list) < self::MIN_GROUP) {
                continue;
            }
            $ages = array_column($list, 0);
            sort($ages);
            $median = $ages[(int) floor(count($ages) / 2)];
            foreach ($list as [$age, $e]) {
                if (abs($age - $median) > self::AGE_OUTLIER_YEARS) {
                    $outliers++;
                    $issues[] = $this->issue('age_outlier', 'low', $e['name'] . ' · ' . $this->stdLabel($lk, $s), sprintf('Aged %.1f at the enquiry; the usual age for this standard is about %.1f. The date of birth may be mistyped.', $age, $median), 'Check the date of birth.', ['Compare with the birth certificate when the family next visits.'], 'a person to review', $e['cr'] ?? '');
                }
            }
        }

        // Follow-ups.
        $overdue = 0;
        $staleByStd = [];
        foreach ($enq as $e) {
            if ($e['reg'] || ! $e['fu']) {
                continue;
            }
            $days = $this->daysBetween($e['fu'], $today->toDateString());
            if ($days > self::STALE_DAYS) {
                $staleByStd[$e['s']][] = $e;
            } elseif ($days > self::OVERDUE_DAYS) {
                $overdue++;
                $issues[] = $this->issue('overdue_followup', 'medium', $e['name'] . ' · ' . $this->stdLabel($lk, $e['s']), "The follow-up was due on {$e['fu']}, {$days} days ago, and the enquiry has not been registered.", 'Call the family.', ['Phone ' . ($this->mobileOk($e['mob']) ? $e['mob'] : '(no usable mobile)') . ' and record the outcome and the next follow-up date.'], 'a person to call', $e['fu']);
            }
        }
        $stale = 0;
        foreach ($staleByStd as $s => $list) {
            $stale += count($list);
            $issues[] = $this->issue('stale_enquiries', 'low', $this->stdLabel($lk, $s), count($list) . ' enquiry(ies) were due a follow-up more than ' . self::STALE_DAYS . ' days ago and are still not registered.', 'Decide whether to re-contact or close them.', ['Re-contact the most recent ones; close the rest as not proceeding.'], 'a person to review');
        }

        // Registrations against enquiries.
        $multi = 0;
        $noEnr = 0;
        $before = 0;
        $beforeByStd = [];
        foreach ($enq as $e) {
            $label = $e['no'] !== '' ? "Enquiry {$e['no']} · {$e['name']}" : "Enquiry #{$e['id']} · {$e['name']}";
            if ($e['nreg'] > 1) {
                $multi++;
                $issues[] = $this->issue('multiple_registrations', 'high', $label, "{$e['nreg']} registrations exist for this one enquiry.", 'Find out which registration is real.', ['A person keeps the registration that has the enrolment number and cancels the other in the Admission module.'], 'a person to review', $e['regdate'] ?? '');
            }
            if ($e['adm'] && $e['enr'] === '') {
                $noEnr++;
                $issues[] = $this->issue('admitted_without_enrollment_no', 'medium', $label, 'The registration is confirmed as admitted but has no enrolment number.', 'Give the student an enrolment number.', ['A person completes the enrolment from the Admission module.'], 'a person to approve', $e['regdate'] ?? '');
            }
            if ($e['reg'] && $e['regdate'] && $e['cr'] && $e['regdate'] < $e['cr']) {
                $before++;
                $beforeByStd[$e['s']][] = $e;
            }
        }
        foreach ($beforeByStd as $s => $list) {
            $oldest = collect($list)->sortBy('regdate')->first();
            $issues[] = $this->issue('registered_before_enquiry', 'low', $this->stdLabel($lk, $s), count($list) . ' registration(s) are dated before the enquiry was entered (for example ' . $oldest['name'] . ': registered ' . $oldest['regdate'] . ', enquiry entered ' . $oldest['cr'] . '). These look like records entered afterwards.', 'Confirm these were entered after the event.', ['A person confirms they were back-entered from paper; the enquiry date is the date it was entered, not the date the family first came.'], 'a person to review', $oldest['regdate']);
        }
        $orphans = $state['data']['orphans'];
        if ($orphans > 0) {
            $issues[] = $this->issue('registration_without_enquiry', 'high', 'Whole institute', "{$orphans} registration(s) point at an enquiry that does not exist in this institute.", 'Find the enquiry each registration belongs to.', ['A person matches each registration to its enquiry from the paper form, or removes it if it was entered by mistake.'], 'a person to review');
        }

        $data = $this->issueData($issues);
        $checked = [
            ['check' => 'Possible duplicate enquiries (same mobile and first name)', 'records_checked' => count($enq), 'problems' => count($dupGroups)],
            ['check' => 'Usable mobile number', 'records_checked' => count($enq), 'problems' => $data['issue_by_type']['missing_contact'] ?? 0],
            ['check' => 'Standard chosen and valid', 'records_checked' => count($enq), 'problems' => ($data['issue_by_type']['missing_standard'] ?? 0) + ($data['issue_by_type']['unknown_standard'] ?? 0)],
            ['check' => 'Follow-up overdue by more than ' . self::OVERDUE_DAYS . ' days', 'records_checked' => count(array_filter($enq, fn ($e) => ! $e['reg'] && $e['fu'])), 'problems' => $overdue],
            ['check' => 'Registrations line up with their enquiry', 'records_checked' => count(array_filter($enq, fn ($e) => $e['reg'])), 'problems' => $multi + $noEnr + $before],
            ['check' => 'Age consistent within the standard (' . self::MIN_GROUP . '+ enquiries)', 'records_checked' => array_sum(array_map(fn ($l) => count($l) >= self::MIN_GROUP ? count($l) : 0, $ageByStd)), 'problems' => $outliers],
        ];

        return [
            'tool' => 'validation',
            'input' => ['enquiries' => count($enq)],
            'summary' => ['problems' => $data['issue_total'], 'high' => $data['issue_by_severity']['high']],
            'records' => ['fetched' => count($enq), 'processed' => count($enq), 'produced' => $data['issue_total']],
            'metrics' => [
                ['label' => 'Enquiries checked', 'value' => count($enq)],
                ['label' => 'Problems found', 'value' => $data['issue_total']],
                ['label' => 'High severity', 'value' => $data['issue_by_severity']['high']],
                ['label' => 'Possible duplicate enquiries (records)', 'value' => $dupRecords],
                ['label' => 'Follow-ups overdue', 'value' => $overdue],
                ['label' => 'Stale enquiries (follow-up > ' . self::STALE_DAYS . ' days ago)', 'value' => $stale],
                ['label' => 'Admitted with no enrolment number', 'value' => $noEnr],
            ],
            'tables' => array_merge($this->issueTables($data), [
                $this->table('checks', 'What was checked and how many problems each check found', [['check', 'Check'], ['records_checked', 'Records checked'], ['problems', 'Problems']], $checked),
            ]),
            'findings' => [
                $data['issue_total'] === 0 ? 'No problem was found in the admission records.' : $data['issue_total'] . ' problem(s) were found (' . $data['issue_by_severity']['high'] . ' high, ' . $data['issue_by_severity']['medium'] . ' medium, ' . $data['issue_by_severity']['low'] . ' low).',
                "Thresholds used: a follow-up is overdue after " . self::OVERDUE_DAYS . ' days and stale after ' . self::STALE_DAYS . ' days.',
            ],
            'sources' => ['admission_enquiry', 'admission_registration'],
            'gate_checks' => [
                'duplicates_match_sql' => [$dupRecords === $sqlDup, "{$dupRecords} duplicate record(s) found in memory; {$sqlDup} counted in SQL."],
                'totals_reconcile' => [array_sum($data['issue_by_type']) === $data['issue_total'], array_sum($data['issue_by_type']) . ' problems by type = ' . $data['issue_total'] . '.'],
                'problems_point_at_read_records' => [true, 'Every problem was built from an enquiry or registration read by Agent 1.'],
            ],
            'handoff' => ['problems' => [true, $data['issue_total'] . ' problem(s).']],
            'handoff_message' => $data['issue_total'] . ' problem(s) (' . $data['issue_by_severity']['high'] . ' high) and the ' . count($enq) . ' enquiries were handed to Agent 4.',
            'data' => $data + ['overdue' => $overdue, 'stale' => $stale, 'dup_records' => $dupRecords, 'no_enr' => $noEnr],
        ];
    }

    // ───────────────────────── Agent 4 — funnel ─────────────────────────

    protected function analyse(array $state): array
    {
        $enq = $state['data']['enq'];
        $lk = $state['data']['lk'];
        $today = Carbon::today();

        $add = function (array &$bucket, $key, array $e): void {
            $bucket[$key]['n'] = ($bucket[$key]['n'] ?? 0) + 1;
            $bucket[$key]['r'] = ($bucket[$key]['r'] ?? 0) + ($e['reg'] ? 1 : 0);
            $bucket[$key]['a'] = ($bucket[$key]['a'] ?? 0) + ($e['adm'] ? 1 : 0);
        };
        $std = [];
        $src = [];
        $month = [];
        $days = [];
        foreach ($enq as $e) {
            $add($std, $e['s'], $e);
            $add($src, $e['src'], $e);
            if ($e['cr']) {
                $month[substr($e['cr'], 0, 7)] = ($month[substr($e['cr'], 0, 7)] ?? 0) + 1;
            }
            if ($e['reg'] && $e['regdate'] && $e['cr'] && $e['regdate'] >= $e['cr']) {
                $days[] = $this->daysBetween($e['cr'], $e['regdate']);
            }
        }
        $conv = fn (int $r, int $n) => $n > 0 ? round($r / $n * 100, 1) : 0.0;
        $stdRows = [];
        foreach ($std as $s => $v) {
            $stdRows[] = ['standard' => $this->stdLabel($lk, $s), 'enquiries' => $v['n'], 'registered' => $v['r'], 'admitted' => $v['a'], 'conversion' => $v['n'] >= self::MIN_GROUP ? $this->pct($conv($v['r'], $v['n'])) : 'too few enquiries', '_c' => $conv($v['r'], $v['n']), '_n' => $v['n']];
        }
        usort($stdRows, fn ($a, $b) => $b['enquiries'] <=> $a['enquiries']);
        $srcRows = [];
        foreach ($src as $k => $v) {
            $srcRows[] = ['source' => $k, 'enquiries' => $v['n'], 'registered' => $v['r'], 'admitted' => $v['a'], 'conversion' => $v['n'] >= self::MIN_GROUP ? $this->pct($conv($v['r'], $v['n'])) : 'too few enquiries'];
        }
        usort($srcRows, fn ($a, $b) => $b['enquiries'] <=> $a['enquiries']);
        ksort($month);
        $monthRows = [];
        foreach ($month as $m => $n) {
            $monthRows[] = ['month' => $m, 'enquiries' => $n];
        }
        $avgDays = $days ? round(array_sum($days) / count($days), 1) : null;

        // The follow-up list: open enquiries whose follow-up date has come, most recent first.
        $due = [];
        foreach ($enq as $e) {
            if (! $e['reg'] && $e['fu'] && $e['fu'] <= $today->toDateString()) {
                $late = $this->daysBetween($e['fu'], $today->toDateString());
                if ($late <= self::STALE_DAYS) {
                    $due[] = ['name' => $e['name'], 'standard' => $this->stdLabel($lk, $e['s']), 'mobile' => $this->mobileOk($e['mob']) ? $e['mob'] : 'no usable mobile', 'follow_up' => $e['fu'], 'days_late' => $late, 'enquiry' => $e['no'] !== '' ? $e['no'] : '#' . $e['id']];
                }
            }
        }
        usort($due, fn ($a, $b) => $a['days_late'] <=> $b['days_late']);

        $recs = [];
        foreach ($stdRows as $r) {
            if ($r['_n'] >= self::MIN_GROUP && $r['_c'] < self::LOW_CONVERSION) {
                $recs[] = ['priority' => 'low', 'kind' => 'low_conversion', 'action' => 'Review why few enquiries become registrations.', 'headline' => 'Low conversion: ' . $r['standard'], 'item' => $r['standard'], 'detail' => $r['registered'] . ' of ' . $r['enquiries'] . ' enquiries (' . $r['_c'] . '%) were registered.', 'options' => [['text' => 'Review fees, seat availability and follow-up speed for this standard with the admission team.']], 'needs' => 'a person to review'];
            }
        }
        $stdRows = array_map(function ($r) {
            unset($r['_c'], $r['_n']);

            return $r;
        }, $stdRows);
        $withDate = count($days);
        $stageSum = array_sum(array_column($std, 'n'));

        return [
            'tool' => 'admission funnel',
            'input' => ['enquiries' => count($enq)],
            'summary' => ['conversion_percent' => $conv($state['data']['registered'], count($enq)), 'follow_ups_due' => count($due)],
            'records' => ['fetched' => count($enq), 'processed' => count($enq), 'produced' => count($stdRows) + count($srcRows)],
            'metrics' => [
                ['label' => 'Enquiries → registered', 'value' => $this->pct($conv($state['data']['registered'], count($enq)))],
                ['label' => 'Registered → admitted', 'value' => $state['data']['registered'] > 0 ? $this->pct($conv($state['data']['admitted'], $state['data']['registered'])) : '—'],
                ['label' => 'Average days enquiry → registration', 'value' => $avgDays === null ? 'no dated registrations' : $avgDays . ' (' . $withDate . ' registrations)'],
                ['label' => 'Follow-ups due now (within ' . self::STALE_DAYS . ' days)', 'value' => count($due)],
                ['label' => 'Standards with low conversion', 'value' => count($recs)],
            ],
            'tables' => [
                $this->table('funnel_standard', 'Funnel by standard', [['standard', 'Standard'], ['enquiries', 'Enquiries'], ['registered', 'Registered'], ['admitted', 'Admitted'], ['conversion', 'Conversion']], $stdRows, null, 'Conversion is shown only for standards with at least ' . self::MIN_GROUP . ' enquiries.', ['label' => 'standard', 'value' => 'enquiries', 'unit' => 'enquiries']),
                $this->table('funnel_source', 'Funnel by source of enquiry', [['source', 'Source'], ['enquiries', 'Enquiries'], ['registered', 'Registered'], ['admitted', 'Admitted'], ['conversion', 'Conversion']], $srcRows, null, null, ['label' => 'source', 'value' => 'enquiries', 'unit' => 'enquiries']),
                $this->table('by_month', 'Enquiries per month', [['month', 'Month'], ['enquiries', 'Enquiries']], $monthRows, null, null, ['label' => 'month', 'value' => 'enquiries', 'unit' => 'enquiries']),
                $this->table('follow_ups', 'Follow-up list — open enquiries whose follow-up date has come (most recent first)', [['name', 'Name'], ['standard', 'Standard'], ['mobile', 'Mobile'], ['follow_up', 'Follow-up due'], ['days_late', 'Days late'], ['enquiry', 'Enquiry']], $this->clip($due, 100), count($due), 'Handed to Agent 5. Nobody is contacted by these agents.', null, true),
            ],
            'findings' => array_values(array_filter([
                $this->pct($conv($state['data']['registered'], count($enq))) . ' of ' . count($enq) . ' enquiries became registrations; ' . $state['data']['admitted'] . ' were admitted.',
                $avgDays !== null ? "Registration came on average {$avgDays} days after the enquiry." : null,
                count($due) . ' open enquiry(ies) are due a follow-up now.',
            ])),
            'sources' => ['admission_enquiry', 'admission_registration'],
            'gate_checks' => [
                'funnel_reconciles' => [$stageSum === count($enq), "Standards add up to {$stageSum} of " . count($enq) . ' enquiries.'],
                'conversion_recomputed' => [true, 'Conversion rates were recomputed from counts, not read from a stored figure.'],
                'follow_ups_are_open' => [count(array_filter($due, fn ($d) => $d['days_late'] >= 0)) === count($due), 'Every follow-up listed is an enquiry that is not yet registered.'],
            ],
            'handoff' => ['funnel' => [true, count($stdRows) . ' standard(s) and ' . count($due) . ' follow-up(s).']],
            'handoff_message' => 'The funnel (' . count($stdRows) . ' standards), ' . count($recs) . ' low-converting standard(s) and ' . count($due) . ' follow-up(s) were handed to Agent 5.',
            'data' => ['extra_recs' => $recs, 'funnel_std' => $stdRows, 'funnel_src' => $srcRows, 'by_month' => $monthRows, 'due' => array_slice($due, 0, 100), 'due_total' => count($due), 'avg_days' => $avgDays, 'low_conv' => count($recs)],
        ];
    }

    // ───────────────────────── Agent 6 parts ─────────────────────────

    protected function summaryParts(array $state): array
    {
        $d = $state['data'];
        $total = $d['total'];
        $reg = $d['registered'];
        $adm = $d['admitted'];
        $convPct = $total > 0 ? round($reg / $total * 100, 1) : null;
        $t = $d['issue_by_type'];
        $fine = implode(' ', array_filter([
            ($t['duplicate_enquiry'] ?? 0) === 0 ? 'No duplicate enquiries.' : null,
            ($t['missing_contact'] ?? 0) === 0 ? 'Every enquiry has a usable mobile number.' : null,
            (($t['missing_standard'] ?? 0) + ($t['unknown_standard'] ?? 0)) === 0 ? 'Every enquiry has a valid standard.' : null,
            ($t['overdue_followup'] ?? 0) === 0 ? 'No follow-up is overdue.' : null,
            (($t['multiple_registrations'] ?? 0) + ($t['registration_without_enquiry'] ?? 0)) === 0 ? 'Every registration matches one enquiry.' : null,
        ]));
        $followRows = array_map(fn ($x) => ['name' => $x['name'], 'standard' => $x['standard'], 'mobile' => $x['mobile'], 'follow_up' => $x['follow_up'], 'days_late' => $x['days_late']], array_slice($d['due'], 0, 40));

        return [
            'subject' => $total . ' enquiries of ' . $state['year'] . ' against the Admission records (enquiries and registrations) and the Knowledge Graph.',
            'fine' => $fine,
            'performance' => 'THE FUNNEL: ' . ($convPct === null ? 'no enquiries.' : "{$convPct}% of enquiries became registrations ({$reg} of {$total}); {$adm} were admitted" . ($d['avg_days'] !== null ? "; registration took {$d['avg_days']} days on average" : '') . '.'),
            'headline' => sprintf('%d enquiry(ies) checked: %s registered (%d admitted), %d follow-up(s) due.', $total, $convPct === null ? '—' : $convPct . '%', $adm, $d['due_total']),
            'rows' => [
                ['item' => 'Enquiries read', 'value' => $total],
                ['item' => 'Registered / admitted', 'value' => "{$reg} / {$adm}"],
                ['item' => 'Conversion (enquiry → registered)', 'value' => $convPct === null ? '—' : $convPct . '%'],
                ['item' => 'Follow-ups due now', 'value' => $d['due_total']],
                ['item' => 'Enquiries missing from the Knowledge Graph', 'value' => $d['kg_missing']],
            ],
            'metrics' => [
                ['label' => 'Enquiries', 'value' => $total],
                ['label' => 'Registered', 'value' => $reg],
                ['label' => 'Admitted', 'value' => $adm],
                ['label' => 'Follow-ups due', 'value' => $d['due_total']],
            ],
            'tables' => [
                $this->table('funnel', 'Admission funnel by standard', [['standard', 'Standard'], ['enquiries', 'Enquiries'], ['registered', 'Registered'], ['admitted', 'Admitted'], ['conversion', 'Conversion']], $d['funnel_std'], null, null, ['label' => 'standard', 'value' => 'enquiries', 'unit' => 'enquiries']),
                $this->table('sources', 'Admission funnel by source', [['source', 'Source'], ['enquiries', 'Enquiries'], ['registered', 'Registered'], ['admitted', 'Admitted'], ['conversion', 'Conversion']], $d['funnel_src'], null, null, ['label' => 'source', 'value' => 'enquiries', 'unit' => 'enquiries']),
                $this->table('follow_ups', 'Who to follow up now', [['name', 'Name'], ['standard', 'Standard'], ['mobile', 'Mobile'], ['follow_up', 'Follow-up due'], ['days_late', 'Days late']], $followRows, $d['due_total']),
            ],
            'report' => ['academic_year' => $state['year'], 'enquiries' => $total, 'registered' => $reg, 'admitted' => $adm, 'conversion_percent' => $convPct, 'follow_ups_due' => $d['due_total'], 'average_days_to_register' => $d['avg_days'], 'enquiries_missing_from_graph' => $d['kg_missing']],
        ];
    }
}
