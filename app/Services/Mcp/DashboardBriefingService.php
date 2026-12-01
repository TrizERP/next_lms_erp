<?php

namespace App\Services\Mcp;

use App\Http\Controllers\api\RoleWorkspaceApiController;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a school leader should hear when they ask the dashboard assistant "what are the three most important things I
 * should do today?", "which classes need my attention?" or "what changed since yesterday?".
 *
 * WHY THIS READS THE DASHBOARD'S OWN FIGURES
 *
 * Those questions are about the dashboard the person is looking at, but the chat used to answer them from whichever one
 * tool it guessed (fees collected, a staff list), so it said the system holds "no task list" while the page showed signals,
 * pending approvals and unmarked attendance. The answer is now ranked from the same widgets the dashboard shows
 * (`RoleWorkspaceApiController::briefing`), so what the assistant says and what the page shows cannot disagree.
 *
 * NOTHING HERE IS WRITTEN BY A MODEL
 *
 * Each line is a rule over a figure: a signal that is open, periods with no substitute, attendance not marked, approvals
 * waiting. A figure that cannot be worked out is left out rather than guessed, and when nothing trips a rule the answer
 * says that and no more.
 */
class DashboardBriefingService
{
    /** Every topic any dashboard can be asked; which of them a role gets is `RoleBriefings::ROLE_TOPICS`. */
    public const TOPICS = [
        'priorities', 'attention', 'changes', 'decisions', 'health', 'fees',
        'followups', 'absence', 'risks', 'substitutes', 'guidance', 'missing', 'parent_overdue', 'fee_followup', 'enquiries',
        'waiting', 'overdue_books', 'ordering', 'requisitions', 'exams_next', 'marks_pending', 'today', 'support_students',
        'teach_differently', 'learn_today', 'weak', 'homework_due',
    ];

    /** @var array<string, string|null> */
    private array $roles = [];

    /** Whether the briefing can be worked out for this person, and for this topic when one is named. */
    public function supports(McpRequestContext $context, ?string $topic = null): bool
    {
        $role = $this->roleKey($context);

        if ($role === null) {
            return false;
        }

        return $topic === null || in_array($topic, RoleBriefings::ROLE_TOPICS[$role], true);
    }

    /** The role key (admin, trustee, teacher, student, ...) whose dashboard this person has, or null. */
    public function role(McpRequestContext $context): ?string
    {
        return $this->roleKey($context);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function briefing(McpRequestContext $context, array $arguments): array
    {
        $role = $this->roleKey($context);

        if ($role === null) {
            return [
                'status' => 'unavailable',
                'message' => 'This briefing is for people who have a dashboard here (staff and students).',
            ];
        }

        $allowed = RoleBriefings::ROLE_TOPICS[$role];
        $asked = $arguments['topic'] ?? null;
        // A topic this dashboard does not have (a model may ask a trustee for "priorities") gets the overview instead.
        $topic = in_array($asked, $allowed, true) ? (string) $asked : $allowed[0];

        $widgets = app(RoleWorkspaceApiController::class)->briefing(
            $role,
            $context->selectedInstituteId,
            $context->academicYear,
            $context->userId,
            RoleBriefings::TOPIC_WIDGETS[$topic]
        );

        $today = Carbon::today();
        $schoolDay = ! $today->isSunday();

        $result = [
            'status' => 'ok',
            'topic' => $topic,
            'role' => $role,
            'topics' => $allowed,
            'date' => $today->toDateString(),
            'is_school_day' => $schoolDay,
        ];

        return $result + match ($topic) {
            'priorities' => ['priorities' => array_slice(self::rank($widgets, $schoolDay), 0, 3)],
            'attention' => ['attention' => self::attention($widgets, $schoolDay)],
            'changes' => ['changes' => self::changes($widgets)],
            'decisions' => ['decisions' => self::decisions($widgets)],
            'health' => ['health' => self::health($widgets)],
            'fees' => ['fees' => self::fees($widgets)],
            default => ['spec' => RoleBriefings::build($topic, $role, $widgets)],
        };
    }

    private function roleKey(McpRequestContext $context): ?string
    {
        // A student has the student dashboard, and every figure on it is read for their own login.
        if ($context->isStudent) {
            return 'student';
        }

        $profileId = (int) ($context->userProfileId ?? 0);

        if ($profileId <= 0) {
            return null;
        }

        $memo = $profileId.':'.$context->selectedInstituteId;

        if (array_key_exists($memo, $this->roles)) {
            return $this->roles[$memo];
        }

        $name = Schema::hasTable('tbluserprofilemaster')
            ? (string) DB::table('tbluserprofilemaster')->where('id', $profileId)->value('name')
            : '';

        return $this->roles[$memo] = $name === '' ? null : RoleWorkspaceApiController::roleKeyFor($name);
    }

    // ------------------------------------------------------------------ rules

    /**
     * Everything that needs the person, most urgent first.
     *
     * @param  array<string, mixed>  $w  the briefing widgets
     * @return array<int, array{key:string, score:int, title:string, detail:string, do:string, where:string, dept:string}>
     */
    public static function rank(array $w, bool $schoolDay = true): array
    {
        $out = [];
        $add = function (string $key, int $score, string $title, string $detail, string $do, string $where, string $dept) use (&$out) {
            $out[] = compact('key', 'score', 'title', 'detail', 'do', 'where', 'dept');
        };

        // Open signals the Brain has raised and nobody has approved a decision for.
        $signals = 0;
        foreach ((array) ($w['signals']['items'] ?? []) as $s) {
            if (($s['decision']['status'] ?? null) === 'approved' || $signals >= 3) {
                continue;
            }
            $signals++;

            $score = ['critical' => 100, 'high' => 92, 'medium' => 70, 'low' => 40][$s['severity'] ?? 'low'] ?? 40;
            $scale = isset($s['affected']) && $s['affected'] !== null
                ? number_format((int) $s['affected']).(isset($s['total']) && $s['total'] ? ' of '.number_format((int) $s['total']) : '').' '.($s['unit'] ?: 'records')
                : null;
            $detail = trim(implode(' ', array_filter([
                $scale !== null ? ucfirst($scale).'.' : null,
                isset($s['why']) ? self::sentence((string) $s['why'], 170) : null,
            ])));

            $add(
                'signal:'.($s['id'] ?? $signals),
                $score,
                (string) $s['title'],
                $detail !== '' ? $detail : 'Raised on '.($s['raised'] ?? 'an earlier day').' and still open.',
                ! empty($s['recommendation']['title']) ? (string) $s['recommendation']['title'] : 'Review this signal and decide what to do.',
                'Signals',
                'Intelligence'
            );
        }

        $sub = $w['substitutes_needed'] ?? null;
        if (is_array($sub) && (int) ($sub['uncovered'] ?? 0) > 0) {
            $add(
                'substitutes',
                90,
                self::count((int) $sub['uncovered'], 'period').' today '.((int) $sub['uncovered'] === 1 ? 'has' : 'have').' no substitute teacher',
                self::count((int) ($sub['teachers'] ?? 0), 'teacher').' on approved leave, '.self::count((int) ($sub['periods'] ?? 0), 'period').' affected.',
                'Arrange proxies for the uncovered periods.',
                'Timetable',
                'Timetable'
            );
        }

        $att = $w['attendance_today'] ?? null;
        if (is_array($att) && $schoolDay) {
            $marked = (int) ($att['present'] ?? 0) + (int) ($att['absent'] ?? 0);
            $total = (int) ($att['total_students'] ?? 0);

            if ($total > 0 && $marked === 0) {
                $add('attendance_unmarked', 85, 'Attendance has not been marked today', '0 of '.number_format($total).' students marked so far.', 'Ask class teachers to mark attendance.', 'Attendance', 'Attendance');
            } elseif ($marked > 0 && $att['present'] / $marked < 0.85) {
                $add('attendance_low', 88, 'Attendance is low today: '.round($att['present'] / $marked * 100).'% present', number_format((int) $att['absent']).' of '.number_format($marked).' marked students are absent.', 'Check which classes are low and call the absentees\' parents.', 'Attendance', 'Attendance');
            } elseif ($marked > 0 && (int) ($att['not_marked'] ?? 0) > 0) {
                $add('attendance_partial', 60, 'Attendance is not complete today', number_format((int) $att['not_marked']).' students have not been marked yet.', 'Ask the classes that have not marked to do so.', 'Attendance', 'Attendance');
            }
        }

        $approvals = $w['pending_approvals'] ?? null;
        if (is_array($approvals) && (int) ($approvals['total'] ?? 0) > 0) {
            $parts = array_filter([
                (int) ($approvals['leaves'] ?? 0) > 0 ? self::count((int) $approvals['leaves'], 'leave request') : null,
                (int) ($approvals['requisitions'] ?? 0) > 0 ? self::count((int) $approvals['requisitions'], 'requisition') : null,
                (int) ($approvals['purchase_orders'] ?? 0) > 0 ? self::count((int) $approvals['purchase_orders'], 'purchase order') : null,
            ]);
            $add(
                'approvals',
                80,
                self::count((int) $approvals['total'], 'approval').' '.((int) $approvals['total'] === 1 ? 'is' : 'are').' waiting for you',
                ucfirst(implode(', ', $parts)).'.',
                'Approve or decline them so staff are not left waiting.',
                'Approvals',
                'Leave and purchase approvals'
            );
        }

        $messages = $w['parent_msg_age'] ?? null;
        if (is_array($messages) && (int) ($messages['total'] ?? 0) > 0) {
            $old = (int) ($messages['gt7'] ?? 0);
            $oldest = $messages['oldest_days'] ?? null;
            $add(
                'parent_messages',
                $old > 0 ? 75 : 40,
                $old > 0
                    ? self::count($old, 'parent message').' '.($old === 1 ? 'has' : 'have').' waited over a week'
                    : self::count((int) $messages['total'], 'parent message').' '.((int) $messages['total'] === 1 ? 'is' : 'are').' unanswered',
                number_format((int) $messages['total']).' unanswered in all'.($oldest !== null ? ', the oldest '.self::count((int) $oldest, 'day').' old' : '').'.',
                'Reply, or hand them to the class teachers.',
                'Parent messages',
                'Parent communication'
            );
        }

        $absentees = $w['chronic_absentees'] ?? null;
        if (is_array($absentees) && (int) ($absentees['total'] ?? 0) > 0) {
            $add(
                'chronic_absentees',
                70,
                self::count((int) $absentees['total'], 'student').' '.((int) $absentees['total'] === 1 ? 'has' : 'have').' missed '.(int) $absentees['threshold'].' or more of the last '.(int) $absentees['days'].' school days',
                'Long absence is the clearest early sign that a family needs a call.',
                'Call their parents. The dashboard lists the students and their numbers.',
                'Students absent for long',
                'Student support'
            );
        }

        $followups = $w['followups_due'] ?? null;
        if (is_array($followups) && (int) ($followups['total'] ?? 0) > 0) {
            $add(
                'admission_followups',
                65,
                self::count((int) $followups['total'], 'admission enquiry', 'admission enquiries').' '.((int) $followups['total'] === 1 ? 'is' : 'are').' past the follow-up date',
                'Enquiries that are not followed up on time are the ones that do not become admissions.',
                'Call these families.',
                'Admission follow-ups',
                'Admissions'
            );
        }

        $tasks = $w['task_aging'] ?? null;
        if (is_array($tasks)) {
            $late = (int) ($tasks['late_7'] ?? 0) + (int) ($tasks['late_30'] ?? 0) + (int) ($tasks['late_over'] ?? 0);
            if ($late > 0) {
                $oldest = $tasks['oldest_days'] ?? null;
                $add(
                    'tasks_overdue',
                    60 + ((int) ($tasks['late_over'] ?? 0) > 0 ? 5 : 0),
                    self::count($late, 'task').' '.($late === 1 ? 'is' : 'are').' overdue',
                    ($oldest !== null ? 'The oldest is '.self::count((int) $oldest, 'day').' late; ' : '').number_format((int) ($tasks['total'] ?? 0)).' tasks are open in all.',
                    'Chase the owners or reassign them.',
                    'Tasks',
                    'Tasks and management follow-up'
                );
            }
        }

        $complaints = $w['complaints'] ?? null;
        if (is_array($complaints) && (int) ($complaints['open'] ?? 0) > 0) {
            $add(
                'complaints',
                55,
                self::count((int) $complaints['open'], 'complaint').' '.((int) $complaints['open'] === 1 ? 'has' : 'have').' no solution recorded',
                number_format((int) ($complaints['total'] ?? 0)).' complaints are on record.',
                'Look at the open ones and record what was done.',
                'Complaints',
                'Complaints'
            );
        }

        usort($out, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return $out;
    }

    /**
     * Classes and departments that need a look, and why.
     *
     * @param  array<string, mixed>  $w
     * @return array{classes: array<int, array{name:string, issues:array<int,string>}>, departments: array<int, array{name:string, issue:string, do:string}>, attendance_date: ?string}
     */
    public static function attention(array $w, bool $schoolDay = true): array
    {
        $classes = [];
        $note = function (string $name, string $issue) use (&$classes) {
            // Standards are stored as "9" or "IX"; a lone number or numeral is not a name on its own.
            $label = preg_match('/^(\d{1,2}|[IVX]{1,4})$/i', $name) ? 'Class '.$name : $name;
            $classes[$name] ??= ['name' => $label, 'issues' => [], 'rank' => 0];
            $classes[$name]['issues'][] = $issue;
        };

        $attendance = $w['class_attendance'] ?? null;
        $date = is_array($attendance) ? ($attendance['date'] ?? null) : null;
        foreach (array_slice((array) ($attendance['rows'] ?? []), 0, 12) as $row) {
            if (($row['rate'] ?? 100) < 90) {
                $note((string) $row['standard_name'], 'Attendance was '.rtrim(rtrim(number_format((float) $row['rate'], 1), '0'), '.').'% on '.self::day($date).', with '.number_format((int) $row['absent']).' absent.');
                $classes[(string) $row['standard_name']]['rank'] += 100 - (float) $row['rate'];
            }
        }

        $homework = $w['homework_rate'] ?? null;
        foreach ((array) ($homework['rows'] ?? []) as $row) {
            if (($row['rate'] ?? 100) < 60 && (int) ($row['total'] ?? 0) >= 3) {
                $note((string) $row['standard_name'], 'Only '.round((float) $row['rate']).'% of homework was completed in the last '.(int) ($homework['days'] ?? 30).' days ('.(int) $row['done'].' of '.(int) $row['total'].').');
                $classes[(string) $row['standard_name']]['rank'] += 60 - (float) $row['rate'];
            }
        }

        usort($classes, static fn (array $a, array $b) => $b['rank'] <=> $a['rank']);
        $classes = array_map(static fn (array $c) => ['name' => $c['name'], 'issues' => $c['issues']], array_slice($classes, 0, 5));

        $departments = [];
        foreach (self::rank($w, $schoolDay) as $item) {
            if (str_starts_with($item['key'], 'signal:') || in_array($item['key'], ['attendance_unmarked', 'attendance_low', 'attendance_partial'], true)) {
                continue;
            }
            $departments[] = ['name' => $item['dept'], 'issue' => $item['title'].'. '.$item['detail'], 'do' => $item['do']];
        }

        return ['classes' => $classes, 'departments' => array_slice($departments, 0, 5), 'attendance_date' => $date];
    }

    /**
     * Today against yesterday, for the figures the dashboard keeps by day.
     *
     * @param  array<string, mixed>  $w
     * @return array<int, array{label:string, today:string, yesterday:string, direction:string}>
     */
    public static function changes(array $w): array
    {
        $rows = [];

        $trend = is_array($w['attendance_trend'] ?? null) ? array_values($w['attendance_trend']) : [];
        if (count($trend) >= 2) {
            $today = $trend[count($trend) - 1];
            $yesterday = $trend[count($trend) - 2];
            $fmt = static fn (array $d) => $d['rate'] === null ? 'not marked' : rtrim(rtrim(number_format((float) $d['rate'], 1), '0'), '.').'% present';
            $rows[] = [
                'label' => 'Student attendance',
                'today' => $fmt($today),
                'yesterday' => $fmt($yesterday),
                'direction' => self::direction($today['rate'], $yesterday['rate']),
            ];
        }

        $fees = $w['fees_period'] ?? null;
        if (is_array($fees) && isset($fees['amount'], $fees['previous'])) {
            $rows[] = [
                'label' => 'Fees collected',
                'today' => '₹'.number_format((float) $fees['amount']),
                'yesterday' => '₹'.number_format((float) $fees['previous']),
                'direction' => self::direction((float) $fees['amount'], (float) $fees['previous']),
            ];
        }

        $adm = $w['admissions_period'] ?? null;
        if (is_array($adm) && isset($adm['count'], $adm['previous'])) {
            $rows[] = [
                'label' => 'New admission enquiries',
                'today' => number_format((int) $adm['count']),
                'yesterday' => number_format((int) $adm['previous']),
                'direction' => self::direction((int) $adm['count'], (int) $adm['previous']),
            ];
        }

        $since = Carbon::yesterday()->toDateString();
        $new = array_values(array_filter((array) ($w['signals']['items'] ?? []), static fn (array $s) => ($s['raised'] ?? '') >= $since));
        if ($new !== []) {
            $rows[] = [
                'label' => 'New signals since yesterday',
                'today' => implode('; ', array_map(static fn (array $s) => (string) $s['title'], array_slice($new, 0, 3))),
                'yesterday' => '',
                'direction' => 'new',
            ];
        }

        return $rows;
    }

    // ------------------------------------------------------------- the board

    /**
     * Recommendations waiting for the trustee's decision, most urgent first.
     *
     * @param  array<string, mixed>  $w
     * @return array{known: bool, total: int, urgent: int, items: array<int, array<string, mixed>>}
     */
    public static function decisions(array $w): array
    {
        $d = $w['decisions_for_me'] ?? null;

        if (! is_array($d)) {
            return ['known' => false, 'total' => 0, 'urgent' => 0, 'items' => []];
        }

        return [
            'known' => true,
            'total' => (int) ($d['total'] ?? 0),
            'urgent' => (int) ($d['urgent'] ?? 0),
            'items' => array_map(static fn (array $i) => [
                'title' => (string) $i['title'],
                'why' => ! empty($i['why']) ? self::sentence((string) $i['why'], 220) : null,
                'impact' => ! empty($i['impact']) ? self::sentence((string) $i['impact'], 160) : null,
                'urgent' => ($i['urgency'] ?? '') === 'high',
                'confidence' => isset($i['confidence']) ? (int) round((float) $i['confidence'] * 100) : null,
            ], array_slice((array) ($d['items'] ?? []), 0, 5)),
        ];
    }

    /**
     * Is the school healthy, and where should the board step in?
     *
     * A measure is judged only against a target the school itself set; with none, it is shown and not judged.
     *
     * @param  array<string, mixed>  $w
     * @return array{measures: array<int, array<string, mixed>>, counts: array<string, int>, intervene: array<int, array{title:string, detail:string}>}
     */
    public static function health(array $w): array
    {
        $measures = [];
        foreach ((array) ($w['health'] ?? []) as $m) {
            $unit = (string) ($m['unit'] ?? '');
            $fmt = static fn ($v) => $v === null ? null : ($unit === '%' ? rtrim(rtrim(number_format((float) $v, 1), '0'), '.').'%' : number_format((float) $v));
            $measures[] = [
                'label' => (string) $m['label'],
                'status' => (string) $m['status'],
                'value' => $fmt($m['value'] ?? null),
                'target' => $fmt($m['target'] ?? null),
                'detail' => (string) ($m['detail'] ?? ''),
            ];
        }

        $counts = ['good' => 0, 'watch' => 0, 'act' => 0, 'no_target' => 0, 'no_data' => 0];
        foreach ($measures as $m) {
            $counts[$m['status']] = ($counts[$m['status']] ?? 0) + 1;
        }

        $intervene = [];
        foreach ($measures as $m) {
            if ($m['status'] === 'act' || $m['status'] === 'watch') {
                $intervene[] = [
                    'title' => $m['label'].' is '.($m['status'] === 'act' ? 'below its target' : 'close to missing its target'),
                    'detail' => $m['value'].' against a target of '.$m['target'].'. '.$m['detail'].'.',
                ];
            }
        }

        $delivery = $w['management_delivery'] ?? null;
        if (is_array($delivery) && (int) ($delivery['overdue'] ?? 0) > 0) {
            $owners = array_map(static fn (array $o) => $o['owner'].' ('.(int) $o['overdue'].')', array_slice((array) ($delivery['by_owner'] ?? []), 0, 3));
            $intervene[] = [
                'title' => self::count((int) $delivery['overdue'], 'management instruction').' '.((int) $delivery['overdue'] === 1 ? 'is' : 'are').' overdue',
                'detail' => $owners === [] ? 'Management has not delivered what was asked.' : 'Most overdue with: '.implode(', ', $owners).'.',
            ];
        }

        $shown = 0;
        foreach ((array) ($w['signals']['items'] ?? []) as $s) {
            if (! in_array($s['severity'] ?? '', ['critical', 'high'], true) || ($s['decision']['status'] ?? null) === 'approved' || $shown >= 2) {
                continue;
            }
            $shown++;
            $intervene[] = [
                'title' => (string) $s['title'],
                'detail' => trim((! empty($s['why']) ? self::sentence((string) $s['why'], 200) : '').' '.(! empty($s['recommendation']['title']) ? 'Recommended: '.self::sentence((string) $s['recommendation']['title'], 200) : '')),
            ];
        }

        return ['measures' => $measures, 'counts' => $counts, 'intervene' => $intervene];
    }

    /**
     * Why fee collection is where it is: the figures, and what the system's own analysis has noticed.
     *
     * The reasons come only from the Brain's recorded signals about fees. Nothing is guessed beyond them.
     *
     * @param  array<string, mixed>  $w
     * @return array<string, mixed>
     */
    public static function fees(array $w): array
    {
        $rate = null;
        foreach ((array) ($w['health'] ?? []) as $m) {
            if (($m['key'] ?? '') === 'fees_collection_rate') {
                $rate = ['value' => $m['value'] ?? null, 'target' => $m['target'] ?? null, 'status' => $m['status'] ?? 'no_data', 'detail' => (string) ($m['detail'] ?? '')];
            }
        }

        $month = $w['fees_month'] ?? null;
        $year = null;
        foreach ((array) ($w['year_compare']['items'] ?? []) as $i) {
            if (($i['label'] ?? '') === 'Fees collected') {
                $year = ['current' => (float) $i['current'], 'previous' => (float) $i['previous'], 'previous_syear' => $w['year_compare']['previous_syear'] ?? null];
            }
        }

        $signals = [];
        foreach ((array) ($w['signals']['items'] ?? []) as $s) {
            if (! preg_match('/fee|arrear|collection|receipt|defaulter|overdue account/i', ($s['title'] ?? '').' '.($s['topic'] ?? ''))) {
                continue;
            }
            $signals[] = [
                'title' => (string) $s['title'],
                'why' => ! empty($s['why']) ? self::sentence((string) $s['why'], 240) : null,
                'recommendation' => ! empty($s['recommendation']['title']) ? (string) $s['recommendation']['title'] : null,
                'handled' => ($s['decision']['status'] ?? null) === 'approved',
            ];
        }

        return [
            'rate' => $rate,
            'month' => is_array($month) ? [
                'this' => (float) $month['this_month'], 'last' => (float) $month['last_month_same_days'],
                'label' => (string) $month['month_label'], 'last_label' => (string) $month['last_month_label'],
            ] : null,
            'year' => $year,
            'year_caution' => $w['year_compare']['caution'] ?? null,
            'signals' => array_slice($signals, 0, 3),
        ];
    }

    // ---------------------------------------------------------------- helpers

    private static function direction(int|float|null $today, int|float|null $yesterday): string
    {
        if ($today === null || $yesterday === null) {
            return 'unknown';
        }

        return $today > $yesterday ? 'up' : ($today < $yesterday ? 'down' : 'same');
    }

    private static function count(int $n, string $singular, ?string $plural = null): string
    {
        return number_format($n).' '.($n === 1 ? $singular : ($plural ?? $singular.'s'));
    }

    private static function sentence(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        if (mb_strlen($text) > $max) {
            $text = rtrim(mb_substr($text, 0, $max - 1), " ,;:-").'…';
        }

        return preg_match('/[.!?…]$/u', $text) ? $text : $text.'.';
    }

    private static function day(?string $date): string
    {
        return $date === null ? 'the latest marked day' : Carbon::parse($date)->format('j M');
    }
}
