<?php

namespace App\Services\Mcp;

use Carbon\Carbon;

/**
 * The answers to the questions each role's dashboard suggests, beyond the leadership ones in `DashboardBriefingService`.
 *
 * Every builder is a pure function of the dashboard's own widgets (see `RoleWorkspaceApiController::briefing`) and
 * returns a small "spec": a headline and sections the chat panel already knows how to draw. Nothing is written by a
 * model, a figure that could not be worked out is said to be unreadable rather than shown as zero, and a topic with
 * nothing outstanding says so plainly instead of padding.
 *
 * A spec section is one of
 *   ['kind' => 'records', 'title' => ..., 'items' => [['title', 'badge', 'tone', 'lines', 'meta'], ...]]
 *   ['kind' => 'text', 'title' => ..., 'body' => ...]
 *   ['kind' => 'key_values', 'title' => ..., 'pairs' => [label => value]]
 */
class RoleBriefings
{
    /** What each role's dashboard can be asked; the first is what a vague question gets. */
    public const ROLE_TOPICS = [
        'admin' => ['priorities', 'attention', 'changes'],
        'assistant_admin' => ['priorities', 'followups', 'absence', 'attention', 'changes'],
        'principal' => ['priorities', 'attention', 'risks', 'changes'],
        'vice_principal' => ['priorities', 'attention', 'substitutes', 'changes'],
        'trustee' => ['health', 'decisions', 'fees', 'changes'],
        'counsellor' => ['guidance', 'missing', 'parent_overdue'],
        'clerk' => ['fee_followup', 'enquiries', 'waiting'],
        'assistant_clerk' => ['enquiries', 'waiting'],
        'librarian' => ['overdue_books', 'waiting'],
        'store_keeper' => ['ordering', 'requisitions', 'waiting'],
        'exam_department' => ['exams_next', 'marks_pending'],
        'teacher' => ['today', 'support_students', 'teach_differently'],
        'student' => ['learn_today', 'weak', 'homework_due'],
        'peon' => ['today'],
        'workspace' => ['today'],
    ];

    /** The widgets each topic is worked out from; null means everything the leadership briefing knows. */
    public const TOPIC_WIDGETS = [
        'priorities' => null,
        'attention' => null,
        'changes' => ['attendance_trend', 'fees_period', 'admissions_period', 'signals'],
        'decisions' => ['decisions_for_me'],
        'health' => ['health', 'management_delivery', 'signals'],
        'fees' => ['health', 'fees_month', 'year_compare', 'signals'],
        'followups' => ['followups_due', 'parent_msg_age', 'task_aging', 'chronic_absentees'],
        'absence' => ['absent_today', 'staff_on_leave_list', 'substitutes_needed'],
        'risks' => ['signals', 'substitutes_needed', 'chronic_absentees', 'parent_msg_age', 'task_aging', 'complaints'],
        'substitutes' => ['substitutes_needed', 'staff_on_leave_today'],
        'guidance' => ['chronic_absentees', 'signals', 'absent_today'],
        'missing' => ['chronic_absentees', 'absent_today'],
        'parent_overdue' => ['parent_msg_age', 'recent_parent_messages'],
        'fee_followup' => ['signals', 'fees_today', 'fees_period', 'fees_month'],
        'enquiries' => ['followups_due', 'recent_enquiries'],
        'waiting' => ['tasks_pending_me', 'followups_due', 'visitors_today', 'library_overdue', 'my_leaves_pending', 'requisitions', 'po_status', 'stock_reorder'],
        'overdue_books' => ['library_overdue'],
        'ordering' => ['stock_reorder', 'requisitions', 'po_status'],
        'requisitions' => ['requisitions_waiting', 'requisitions'],
        'exams_next' => ['upcoming_exams', 'exam_evaluation'],
        'marks_pending' => ['marks_pending'],
        'today' => ['today_schedule', 'attendance_pending', 'homework_pending', 'assignments_to_grade', 'tasks_pending_me', 'my_leaves_pending', 'recent_circulars'],
        'support_students' => ['support_students'],
        'teach_differently' => ['class_mastery', 'teaching_impact'],
        'learn_today' => ['my_next', 'my_work', 'my_streak'],
        'weak' => ['my_mastery'],
        'homework_due' => ['my_work'],
    ];

    /** Widgets that exist only to be asked for; they are never part of a dashboard. */
    public const BRIEFING_ONLY = ['requisitions_waiting', 'marks_pending'];

    /** The question each topic is the answer to, as the dashboard suggests it. Used to offer the next question. */
    public const QUESTIONS = [
        'priorities' => 'What are the three most important things I should do today?',
        'attention' => 'Which classes or departments need my attention, and why?',
        'changes' => 'What changed since yesterday?',
        'decisions' => 'What decisions need my approval?',
        'health' => 'Is the school healthy? Where should I intervene?',
        'fees' => 'Why is fee collection where it is?',
        'followups' => 'Which follow-ups should I make first?',
        'absence' => 'Who is absent or on leave that affects today?',
        'risks' => 'Summarise the biggest risks to the school this week.',
        'substitutes' => 'Which periods have no substitute?',
        'guidance' => 'Which students need guidance this week?',
        'missing' => 'Which students keep missing school?',
        'parent_overdue' => 'Which parent messages are most overdue?',
        'fee_followup' => 'Which fee issues should I follow up first?',
        'enquiries' => 'Which enquiries should I call today?',
        'waiting' => 'What is waiting on me today?',
        'overdue_books' => 'Which overdue books should I chase first?',
        'ordering' => 'What needs ordering or approving?',
        'requisitions' => 'Which requisitions are waiting the longest?',
        'exams_next' => 'Which exams need preparation next?',
        'marks_pending' => 'Which classes have marks still to enter?',
        'today' => 'What do I need to do today?',
        'support_students' => 'Which of my students need help this week, and why?',
        'teach_differently' => 'What should I teach differently for the concepts my students find hard?',
        'learn_today' => 'What should I learn today?',
        'weak' => 'Which concepts am I weak at, and how can I improve?',
        'homework_due' => 'Which homework is due first?',
    ];

    /**
     * @param  array<string, mixed>  $w  the briefing widgets
     * @return array{headline: string, sections: array<int, array<string, mixed>>}
     */
    public static function build(string $topic, string $role, array $w): array
    {
        return match ($topic) {
            'followups' => self::followups($w),
            'absence' => self::absence($w),
            'risks' => self::risks($w),
            'substitutes' => self::substitutes($w),
            'guidance' => self::guidance($w),
            'missing' => self::missing($w),
            'parent_overdue' => self::parentOverdue($w),
            'fee_followup' => self::feeFollowup($w),
            'enquiries' => self::enquiries($w),
            'waiting' => self::waiting($w, $role),
            'overdue_books' => self::overdueBooks($w),
            'ordering' => self::ordering($w),
            'requisitions' => self::requisitions($w),
            'exams_next' => self::examsNext($w),
            'marks_pending' => self::marksPending($w),
            'today' => self::today($w, $role),
            'support_students' => self::supportStudents($w),
            'teach_differently' => self::teachDifferently($w),
            'learn_today' => self::learnToday($w),
            'weak' => self::weak($w),
            'homework_due' => self::homeworkDue($w),
            default => self::unreadable('this'),
        };
    }

    // ------------------------------------------------------------ assistant admin, principal, vice principal

    /** @param array<string, mixed> $w */
    public static function followups(array $w): array
    {
        $f = $w['followups_due'] ?? null;
        $sections = [];

        if (is_array($f) && (int) ($f['total'] ?? 0) > 0) {
            $sections[] = self::records('Admission enquiries to call first', array_map(static fn (array $i) => [
                'title' => (string) $i['name'].($i['detail'] ? ' ('.$i['detail'].')' : ''),
                'badge' => self::daysAgo($i['date'] ?? null),
                'tone' => 'warning',
                'lines' => array_values(array_filter([
                    'Follow-up was due on '.self::date($i['date'] ?? null).'.',
                    ! empty($i['phone']) ? 'Call '.$i['phone'] : null,
                ])),
            ], array_slice((array) $f['items'], 0, 5)));
        }

        $other = array_filter([
            self::pm($w['parent_msg_age'] ?? null),
            self::overdueTasks($w['task_aging'] ?? null),
            self::absentees($w['chronic_absentees'] ?? null),
        ]);
        if ($other !== []) {
            $sections[] = self::text('Also waiting', implode(' ', $other));
        }

        if (! is_array($f) && $other === []) {
            return self::unreadable('the follow-ups');
        }

        $total = (int) ($f['total'] ?? 0);

        return [
            'headline' => $total > 0
                ? self::n($total, 'admission enquiry', 'admission enquiries').' '.($total === 1 ? 'is' : 'are').' past the follow-up date. Start with the oldest.'
                : ($other === [] ? 'No follow-up is overdue.' : 'No admission enquiry is past its follow-up date, but other follow-ups are waiting.'),
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function absence(array $w): array
    {
        $abs = $w['absent_today'] ?? null;
        $leave = $w['staff_on_leave_list'] ?? null;
        $sub = $w['substitutes_needed'] ?? null;

        if (! is_array($abs) && ! is_array($leave) && ! is_array($sub)) {
            return self::unreadable('who is absent');
        }

        $sections = [];
        $leaveTotal = (int) ($leave['total'] ?? 0);
        $uncovered = (int) ($sub['uncovered'] ?? 0);
        $absTotal = (int) ($abs['total'] ?? 0);

        if ($leaveTotal > 0) {
            $sections[] = self::records('Staff on approved leave today', array_map(static fn (array $i) => [
                'title' => (string) $i['name'], 'badge' => 'On leave', 'tone' => 'neutral', 'lines' => ['Back after '.self::date($i['until'] ?? null).'.'],
            ], (array) $leave['items']));
        }
        if ($uncovered > 0) {
            $sections[] = self::records('Periods with no substitute', array_map(static fn (array $i) => [
                'title' => (string) $i['title'], 'badge' => 'No cover', 'tone' => 'danger', 'lines' => array_values(array_filter([(string) ($i['detail'] ?? '')])),
            ], (array) $sub['items']));
        }
        if ($absTotal > 0) {
            $sections[] = self::records('Students absent on '.self::date($abs['date'] ?? null), array_map(static fn (array $i) => [
                'title' => (string) $i['name'].($i['class_name'] ? ' · '.$i['class_name'] : ''),
                'badge' => 'Absent', 'tone' => 'warning', 'lines' => ! empty($i['phone']) ? ['Parent: '.$i['phone']] : [],
            ], (array) $abs['items']));
            if ($absTotal > count((array) $abs['items'])) {
                $sections[] = self::text('Not all shown', sprintf('Showing %d of %d absent students.', count((array) $abs['items']), $absTotal));
            }
        }

        $parts = array_filter([
            is_array($leave) ? self::n($leaveTotal, 'staff member').' on leave' : null,
            is_array($sub) ? ($uncovered > 0 ? self::n($uncovered, 'period').' without a substitute' : 'every period covered') : null,
            is_array($abs) ? self::n($absTotal, 'student').' absent on the last marked day' : null,
        ]);

        return ['headline' => ucfirst(implode(', ', $parts)).'.', 'sections' => $sections];
    }

    /** @param array<string, mixed> $w */
    public static function risks(array $w): array
    {
        $signals = $w['signals'] ?? null;
        $by = is_array($signals) ? (array) ($signals['by_severity'] ?? []) : [];
        $open = [];
        foreach ((array) ($signals['items'] ?? []) as $s) {
            if (($s['decision']['status'] ?? null) !== 'approved') {
                $open[] = $s;
            }
        }

        $sections = [];
        if ($open !== []) {
            $sections[] = self::records('Open signals, most severe first', array_map(static fn (array $s) => [
                'title' => (string) $s['title'],
                'badge' => ucfirst((string) ($s['severity'] ?? '')),
                'tone' => in_array($s['severity'] ?? '', ['critical', 'high'], true) ? 'danger' : 'warning',
                'lines' => array_values(array_filter([
                    isset($s['affected']) && $s['affected'] !== null ? number_format((int) $s['affected']).(! empty($s['total']) ? ' of '.number_format((int) $s['total']) : '').' '.($s['unit'] ?: 'records').'.' : null,
                    ! empty($s['why']) ? self::sentence((string) $s['why'], 200) : null,
                    ! empty($s['recommendation']['title']) ? 'Recommended: '.self::sentence((string) $s['recommendation']['title'], 160) : null,
                ])),
            ], array_slice($open, 0, 5)));
        }

        $other = array_filter([
            self::subs($w['substitutes_needed'] ?? null),
            self::absentees($w['chronic_absentees'] ?? null),
            self::pm($w['parent_msg_age'] ?? null),
            self::overdueTasks($w['task_aging'] ?? null),
            is_array($w['complaints'] ?? null) && (int) $w['complaints']['open'] > 0 ? self::n((int) $w['complaints']['open'], 'complaint').' with no solution recorded.' : null,
        ]);
        if ($other !== []) {
            $sections[] = self::text('Operational risks', implode(' ', $other));
        }

        if (! is_array($signals) && $other === []) {
            return self::unreadable('the risks');
        }

        $total = (int) ($signals['total'] ?? 0);

        return [
            'headline' => $total > 0
                ? sprintf('%s open signal%s: %s.', number_format($total), $total === 1 ? '' : 's', implode(', ', array_filter([
                    ! empty($by['critical']) ? $by['critical'].' critical' : null,
                    ! empty($by['high']) ? $by['high'].' high' : null,
                    ! empty($by['medium']) ? $by['medium'].' medium' : null,
                    ! empty($by['low']) ? $by['low'].' low' : null,
                ])))
                : ($other === [] ? 'No open risk signal and nothing operational is flagged.' : 'No open risk signal, but some operational items need watching.'),
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function substitutes(array $w): array
    {
        $sub = $w['substitutes_needed'] ?? null;

        if (! is_array($sub)) {
            return self::unreadable('the substitute cover');
        }

        $uncovered = (int) ($sub['uncovered'] ?? 0);

        if ($uncovered === 0) {
            $onLeave = (int) ($w['staff_on_leave_today'] ?? 0);

            return [
                'headline' => $onLeave > 0 ? 'Every period of the teachers on leave today has a substitute.' : 'No period needs a substitute today.',
                'sections' => [self::text('What I checked', $onLeave > 0 ? self::n($onLeave, 'staff member').' on approved leave; each of their periods today has a proxy arranged.' : 'No teacher is on approved leave today, or it is not a school day.')],
            ];
        }

        return [
            'headline' => self::n($uncovered, 'period').' today '.($uncovered === 1 ? 'has' : 'have').' no substitute teacher.',
            'sections' => [
                self::records('Periods with no cover', array_map(static fn (array $i) => [
                    'title' => (string) $i['title'], 'badge' => 'No cover', 'tone' => 'danger', 'lines' => array_values(array_filter([(string) ($i['detail'] ?? '')])),
                ], (array) $sub['items'])),
                self::text('What to do', 'Arrange a proxy for each of these in the timetable before the period starts.'),
            ],
        ];
    }

    // ------------------------------------------------------------------------------------------- counsellor

    /** @param array<string, mixed> $w */
    public static function guidance(array $w): array
    {
        $abs = $w['chronic_absentees'] ?? null;
        $signals = $w['signals'] ?? null;

        if (! is_array($abs) && ! is_array($signals)) {
            return self::unreadable('which students need guidance');
        }

        $sections = [];
        if ((int) ($abs['total'] ?? 0) > 0) {
            $sections[] = self::absenteeRecords('Students who keep missing school', $abs);
        }
        $open = array_values(array_filter((array) ($signals['items'] ?? []), static fn (array $s) => ($s['decision']['status'] ?? null) !== 'approved'));
        if ($open !== []) {
            $sections[] = self::records('What the system has noticed about students', array_map(static fn (array $s) => [
                'title' => (string) $s['title'],
                'badge' => ucfirst((string) ($s['severity'] ?? '')),
                'tone' => in_array($s['severity'] ?? '', ['critical', 'high'], true) ? 'danger' : 'warning',
                'lines' => array_values(array_filter([! empty($s['why']) ? self::sentence((string) $s['why'], 200) : null])),
            ], array_slice($open, 0, 4)));
        }

        $a = (int) ($abs['total'] ?? 0);

        return [
            'headline' => $a > 0 || $open !== []
                ? trim(implode(' ', array_filter([
                    $a > 0 ? self::n($a, 'student').' '.($a === 1 ? 'has' : 'have').' missed '.(int) $abs['threshold'].' or more of the last '.(int) $abs['days'].' school days.' : null,
                    $open !== [] ? self::n(count($open), 'open signal').' about students.' : null,
                ])))
                : 'No student stands out as needing guidance right now.',
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function missing(array $w): array
    {
        $abs = $w['chronic_absentees'] ?? null;

        if (! is_array($abs)) {
            return self::unreadable('attendance');
        }

        if ((int) ($abs['days'] ?? 0) < (int) ($abs['threshold'] ?? 5)) {
            return [
                'headline' => 'There are not enough marked school days yet to say who keeps missing school.',
                'sections' => [self::text('Why', sprintf('Attendance has been marked on %d recent days; at least %d are needed.', (int) $abs['days'], (int) $abs['threshold']))],
            ];
        }

        if ((int) $abs['total'] === 0) {
            return ['headline' => 'No student has missed '.(int) $abs['threshold'].' or more of the last '.(int) $abs['days'].' school days.', 'sections' => []];
        }

        $sections = [self::absenteeRecords('Students who keep missing school', $abs)];
        $day = $w['absent_today'] ?? null;
        if (is_array($day) && (int) ($day['total'] ?? 0) > 0) {
            $sections[] = self::text('Absent on the last marked day', self::n((int) $day['total'], 'student').' '.((int) $day['total'] === 1 ? 'was' : 'were').' absent on '.self::date($day['date'] ?? null).'.');
        }

        return [
            'headline' => self::n((int) $abs['total'], 'student').' '.((int) $abs['total'] === 1 ? 'has' : 'have').' missed '.(int) $abs['threshold'].' or more of the last '.(int) $abs['days'].' school days.',
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function parentOverdue(array $w): array
    {
        $age = $w['parent_msg_age'] ?? null;

        if (! is_array($age)) {
            return self::unreadable('the parent messages');
        }

        if ((int) $age['total'] === 0) {
            return ['headline' => 'Every parent message has been answered.', 'sections' => []];
        }

        $sections = [self::keyValues('How long they have waited', [
            'Over a week' => number_format((int) $age['gt7']),
            '3 to 7 days' => number_format((int) $age['d3_7']),
            'Under 3 days' => number_format((int) $age['lt3']),
        ])];

        $waiting = array_values(array_filter((array) ($w['recent_parent_messages'] ?? []), static fn (array $m) => empty($m['done'])));
        if ($waiting !== []) {
            $sections[] = self::records('Recent messages still unanswered', array_map(static fn (array $m) => [
                'title' => (string) $m['title'],
                'badge' => 'Unanswered',
                'tone' => 'warning',
                'lines' => array_values(array_filter([
                    ! empty($m['detail']) ? 'About '.$m['detail'] : null,
                    ! empty($m['date']) ? 'Sent '.self::date((string) $m['date']).'.' : null,
                ])),
            ], array_slice($waiting, 0, 5)));
        }

        return [
            'headline' => self::n((int) $age['total'], 'parent message').' '.((int) $age['total'] === 1 ? 'is' : 'are').' unanswered'
                .($age['oldest_days'] !== null ? '; the oldest has waited '.self::n((int) $age['oldest_days'], 'day').'.' : '.'),
            'sections' => $sections,
        ];
    }

    // ---------------------------------------------------------------------------------------- clerks

    /** @param array<string, mixed> $w */
    public static function feeFollowup(array $w): array
    {
        $today = $w['fees_period'] ?? null;
        $signals = array_values(array_filter(
            (array) ($w['signals']['items'] ?? []),
            static fn (array $s) => preg_match('/fee|arrear|collection|receipt|defaulter|overdue account/i', ($s['title'] ?? '').' '.($s['topic'] ?? '')) === 1 && ($s['decision']['status'] ?? null) !== 'approved'
        ));

        if (! is_array($today) && $signals === []) {
            return self::unreadable('the fee figures');
        }

        $sections = [];
        if ($signals !== []) {
            $sections[] = self::records('Fee issues the system has flagged', array_map(static fn (array $s) => [
                'title' => (string) $s['title'],
                'badge' => ucfirst((string) ($s['severity'] ?? '')),
                'tone' => in_array($s['severity'] ?? '', ['critical', 'high'], true) ? 'danger' : 'warning',
                'lines' => array_values(array_filter([
                    ! empty($s['why']) ? self::sentence((string) $s['why'], 220) : null,
                    ! empty($s['recommendation']['title']) ? 'Do: '.self::sentence((string) $s['recommendation']['title'], 160) : null,
                ])),
            ], array_slice($signals, 0, 3)));
        }

        $pairs = [];
        if (is_array($today)) {
            $pairs['Collected today'] = '₹'.number_format((float) $today['amount']).' (yesterday ₹'.number_format((float) $today['previous']).')';
        }
        $month = $w['fees_month'] ?? null;
        if (is_array($month)) {
            $pairs[$month['month_label'].' so far'] = '₹'.number_format((float) $month['this_month']).' (same days of '.$month['last_month_label'].': ₹'.number_format((float) $month['last_month_same_days']).')';
        }
        $sections[] = self::keyValues('Collection', $pairs);
        $sections[] = self::text('Who owes', 'For the list of students with fees pending, ask "Which students have pending fees?" and call the largest balances first.');

        return [
            'headline' => $signals !== []
                ? self::n(count($signals), 'fee issue').' '.(count($signals) === 1 ? 'needs' : 'need').' following up first.'
                : 'The system has flagged no fee issue; collection figures are below.',
            'sections' => array_values(array_filter($sections)),
        ];
    }

    /** @param array<string, mixed> $w */
    public static function enquiries(array $w): array
    {
        $f = $w['followups_due'] ?? null;

        if (! is_array($f)) {
            return self::unreadable('the enquiries');
        }

        $sections = [];
        $total = (int) ($f['total'] ?? 0);

        if ($total > 0) {
            $sections[] = self::records('Call these first, oldest follow-up date first', array_map(static fn (array $i) => [
                'title' => (string) $i['name'].($i['detail'] ? ' ('.$i['detail'].')' : ''),
                'badge' => self::daysAgo($i['date'] ?? null),
                'tone' => 'warning',
                'lines' => array_values(array_filter([
                    'Follow-up was due on '.self::date($i['date'] ?? null).'.',
                    ! empty($i['phone']) ? 'Call '.$i['phone'] : 'No phone number is recorded.',
                ])),
            ], array_slice((array) $f['items'], 0, 6)));
            if ($total > count((array) $f['items'])) {
                $sections[] = self::text('Not all shown', sprintf('Showing %d of %d.', count((array) $f['items']), $total));
            }
        }

        $recent = (array) ($w['recent_enquiries'] ?? []);
        if ($total === 0 && $recent !== []) {
            $sections[] = self::records('Newest enquiries', array_map(static fn (array $i) => [
                'title' => (string) $i['title'], 'badge' => 'New', 'tone' => 'neutral', 'lines' => array_values(array_filter([! empty($i['detail']) ? (string) $i['detail'] : null, ! empty($i['date']) ? 'Entered '.self::date((string) $i['date']).'.' : null])),
            ], array_slice($recent, 0, 4)));
        }

        return [
            'headline' => $total > 0
                ? self::n($total, 'enquiry', 'enquiries').' '.($total === 1 ? 'is' : 'are').' past the follow-up date and not yet registered.'
                : 'No enquiry is past its follow-up date.',
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function waiting(array $w, string $role): array
    {
        $items = [];
        $add = static function (string $title, string $detail, string $badge, string $tone = 'warning') use (&$items) {
            $items[] = ['title' => $title, 'badge' => $badge, 'tone' => $tone, 'lines' => [$detail]];
        };

        $tasks = $w['tasks_pending_me'] ?? null;
        if (is_array($tasks) && (int) ($tasks['count'] ?? 0) > 0) {
            $next = $tasks['items'][0] ?? null;
            $add(self::n((int) $tasks['count'], 'task').' assigned to you', $next ? 'First: '.$next['title'].(! empty($next['date']) ? ', due '.self::date((string) $next['date']) : '').'.' : '', (string) $tasks['count']);
        }
        $f = $w['followups_due'] ?? null;
        if (is_array($f) && (int) ($f['total'] ?? 0) > 0) {
            $add(self::n((int) $f['total'], 'admission enquiry', 'admission enquiries').' to follow up', 'Past their follow-up date and not registered yet.', (string) $f['total']);
        }
        $v = $w['visitors_today'] ?? null;
        if (is_array($v) && (int) ($v['inside'] ?? 0) > 0) {
            $add(self::n((int) $v['inside'], 'visitor').' still inside', 'Signed in today and not yet signed out.', (string) $v['inside'], 'neutral');
        }
        $books = $w['library_overdue'] ?? null;
        if (is_array($books) && (int) ($books['total'] ?? 0) > 0) {
            $add(self::n((int) $books['total'], 'book').' overdue', 'Not returned after the due date.', (string) $books['total']);
        }
        $req = $w['requisitions'] ?? null;
        if (is_array($req) && (int) ($req['pending'] ?? 0) > 0) {
            $add(self::n((int) $req['pending'], 'requisition').' pending', 'Requested and not yet approved or rejected.', (string) $req['pending']);
        }
        $po = $w['po_status'] ?? null;
        if (is_array($po) && (int) ($po['awaiting'] ?? 0) > 0) {
            $add(self::n((int) $po['awaiting'], 'purchase order').' awaiting approval', 'Raised and not yet decided.', (string) $po['awaiting']);
        }
        $stock = $w['stock_reorder'] ?? null;
        if (is_array($stock) && (int) ($stock['total'] ?? 0) > 0) {
            $add(self::n((int) $stock['total'], 'item').' at or below the reorder level', 'By the recorded opening stock; check the shelf first.', (string) $stock['total'], 'neutral');
        }
        $leaves = $w['my_leaves_pending'] ?? null;
        if (is_int($leaves) && $leaves > 0) {
            $add(number_format($leaves).' of your leave '.($leaves === 1 ? 'request is' : 'requests are').' pending', 'Waiting for approval.', (string) $leaves, 'neutral');
        }

        if ($w === [] || (array_filter($w, static fn ($v) => $v !== null) === [])) {
            return self::unreadable('what is waiting');
        }

        if ($items === []) {
            return ['headline' => 'Nothing is waiting on you right now.', 'sections' => [self::text('What I checked', 'Your tasks and the desk work for your role. None has anything outstanding.')]];
        }

        return [
            'headline' => count($items) === 1 ? 'One thing is waiting on you.' : sprintf('%d things are waiting on you.', count($items)),
            'sections' => [self::records('Waiting on you', $items)],
        ];
    }

    // ----------------------------------------------------------------------- librarian, store, exams

    /** @param array<string, mixed> $w */
    public static function overdueBooks(array $w): array
    {
        $b = $w['library_overdue'] ?? null;

        if (! is_array($b)) {
            return self::unreadable('the library records');
        }

        if ((int) $b['total'] === 0) {
            return ['headline' => 'No book is overdue.', 'sections' => []];
        }

        $items = (array) $b['items'];

        return [
            'headline' => self::n((int) $b['total'], 'book').' '.((int) $b['total'] === 1 ? 'is' : 'are').' overdue'.(isset($items[0]['days']) ? '; the longest is '.self::n((int) $items[0]['days'], 'day').' late.' : '.'),
            'sections' => array_values(array_filter([
                self::records('Chase these first, longest overdue first', array_map(static fn (array $i) => [
                    'title' => (string) $i['title'],
                    'badge' => self::n((int) $i['days'], 'day').' late',
                    'tone' => (int) $i['days'] > 30 ? 'danger' : 'warning',
                    'lines' => array_values(array_filter(['With '.($i['detail'] ?: 'a student').'.', 'Was due on '.self::date($i['date'] ?? null).'.'])),
                ], $items)),
                (int) $b['total'] > count($items) ? self::text('Not all shown', sprintf('Showing %d of %d.', count($items), (int) $b['total'])) : null,
            ])),
        ];
    }

    /** @param array<string, mixed> $w */
    public static function ordering(array $w): array
    {
        $stock = $w['stock_reorder'] ?? null;
        $req = $w['requisitions'] ?? null;
        $po = $w['po_status'] ?? null;

        if (! is_array($stock) && ! is_array($req) && ! is_array($po)) {
            return self::unreadable('the stock records');
        }

        $sections = [];
        if ((int) ($stock['total'] ?? 0) > 0) {
            $sections[] = self::records('Items at or below the reorder level', array_map(static fn (array $i) => [
                'title' => (string) $i['title'], 'badge' => 'Reorder', 'tone' => 'warning',
                'lines' => [sprintf('Recorded stock %s, reorder level %s.', rtrim(rtrim(number_format((float) $i['recorded'], 2), '0'), '.'), rtrim(rtrim(number_format((float) $i['reorder_at'], 2), '0'), '.'))],
            ], (array) $stock['items']));
            $sections[] = self::text('A caution', 'This school keeps no running stock balance, so these compare the recorded opening stock with the reorder level. Check the shelf before ordering.');
        }

        $approvals = array_filter([
            (int) ($req['pending'] ?? 0) > 0 ? self::n((int) $req['pending'], 'requisition').' waiting for a decision' : null,
            (int) ($po['awaiting'] ?? 0) > 0 ? self::n((int) $po['awaiting'], 'purchase order').' waiting for approval' : null,
        ]);
        if ($approvals !== []) {
            $sections[] = self::text('Waiting for approval', ucfirst(implode(' and ', $approvals)).'.');
        }

        $ord = (int) ($stock['total'] ?? 0);

        return [
            'headline' => $ord > 0 || $approvals !== []
                ? trim(implode(' ', array_filter([
                    $ord > 0 ? self::n($ord, 'item').' '.($ord === 1 ? 'needs' : 'need').' ordering.' : null,
                    $approvals !== [] ? ucfirst(implode(' and ', $approvals)).'.' : null,
                ])))
                : 'Nothing needs ordering or approving right now.',
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function requisitions(array $w): array
    {
        $r = $w['requisitions_waiting'] ?? null;

        if (! is_array($r)) {
            return self::unreadable('the requisitions');
        }

        if ((int) $r['total'] === 0) {
            return ['headline' => 'No requisition is waiting for a decision.', 'sections' => []];
        }

        return [
            'headline' => self::n((int) $r['total'], 'requisition').' '.((int) $r['total'] === 1 ? 'is' : 'are').' waiting for a decision; the longest has waited '.self::n((int) ($r['items'][0]['days'] ?? 0), 'day').'.',
            'sections' => [self::records('Longest waiting first', array_map(static fn (array $i) => [
                'title' => 'Requisition '.$i['number'],
                'badge' => self::n((int) $i['days'], 'day').' waiting',
                'tone' => (int) $i['days'] > 14 ? 'danger' : 'warning',
                'lines' => [self::n((int) $i['items'], 'item').', requested on '.self::date($i['date'] ?? null).'.'],
            ], (array) $r['items']))],
        ];
    }

    /** @param array<string, mixed> $w */
    public static function examsNext(array $w): array
    {
        $e = $w['upcoming_exams'] ?? null;

        if (! is_array($e)) {
            return self::unreadable('the exam schedule');
        }

        $sections = [];
        if ((int) $e['count'] > 0) {
            $sections[] = self::records('Coming up, soonest first', array_map(static fn (array $i) => [
                'title' => (string) $i['title'],
                'badge' => self::inDays($i['date'] ?? null),
                'tone' => 'warning',
                'lines' => array_values(array_filter([! empty($i['detail']) ? 'Class '.$i['detail'] : null, 'On '.self::date($i['date'] ?? null).'.'])),
            ], (array) $e['items']));
        }

        $ev = $w['exam_evaluation'] ?? null;
        if (is_array($ev) && (int) ($ev['sheets'] ?? 0) > 0) {
            $sections[] = self::keyValues('Answer sheet evaluation so far', [
                'Evaluated' => number_format((int) $ev['evaluated']).' of '.number_format((int) $ev['sheets']).' sheets',
                'Approved' => number_format((int) $ev['approved']),
            ]);
        }

        return [
            'headline' => (int) $e['count'] > 0
                ? self::n((int) $e['count'], 'exam').' '.((int) $e['count'] === 1 ? 'is' : 'are').' scheduled; the next is '.($e['items'][0]['title'] ?? 'listed below').' '.self::inDays($e['items'][0]['date'] ?? null).'.'
                : 'No exam is scheduled from today onwards.',
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function marksPending(array $w): array
    {
        $m = $w['marks_pending'] ?? null;

        if (! is_array($m)) {
            return self::unreadable('the marks');
        }

        if ((int) ($m['held'] ?? 0) === 0) {
            return [
                'headline' => 'No exam was held in the last '.(int) $m['days'].' days, so no marks are due.',
                'sections' => [self::text('How this was checked', 'Exams are taken from the exam schedule; none of them has a date in that period.')],
            ];
        }

        if ((int) $m['total'] === 0) {
            return [
                'headline' => 'Marks are entered for every exam held in the last '.(int) $m['days'].' days.',
                'sections' => [self::text('How this was checked', 'An exam counts as entered when marks exist under the same exam title and class.')],
            ];
        }

        return [
            'headline' => self::n((int) $m['total'], 'exam').' held in the last '.(int) $m['days'].' days '.((int) $m['total'] === 1 ? 'has' : 'have').' no marks entered.',
            'sections' => [
                self::records('Marks still to enter', array_map(static fn (array $i) => [
                    'title' => (string) $i['title'].($i['class_name'] ? ' · Class '.$i['class_name'] : ''),
                    'badge' => self::n((int) $i['days'], 'day').' ago',
                    'tone' => (int) $i['days'] > 14 ? 'danger' : 'warning',
                    'lines' => ['Held on '.self::date($i['date'] ?? null).'.'],
                ], (array) $m['items'])),
                self::text('How this was checked', 'An exam counts as entered when marks exist under the same exam title and class.'),
            ],
        ];
    }

    // ----------------------------------------------------------------- teacher, student, peon, workspace

    /** @param array<string, mixed> $w */
    public static function today(array $w, string $role): array
    {
        if (array_filter($w, static fn ($v) => $v !== null) === []) {
            return self::unreadable('your day');
        }

        $sections = [];
        $lines = [];

        $sched = $w['today_schedule'] ?? null;
        if (is_array($sched) && (int) ($sched['total'] ?? 0) > 0) {
            $sections[] = self::records('Your periods today', array_map(static fn (array $i) => [
                'title' => (string) $i['title'], 'badge' => $i['time'] ?? 'Period', 'tone' => 'neutral', 'lines' => array_values(array_filter([(string) ($i['detail'] ?? '')])),
            ], (array) $sched['items']));
            $lines[] = self::n((int) $sched['total'], 'period').' on the timetable';
        }

        $todo = [];
        $att = $w['attendance_pending'] ?? null;
        if (is_array($att) && (int) ($att['total'] ?? 0) > 0) {
            $todo[] = ['title' => 'Mark attendance for '.implode(', ', array_column(array_slice((array) $att['items'], 0, 3), 'label')), 'badge' => 'Today', 'tone' => 'danger', 'lines' => ['Nobody has marked it yet.']];
        }
        $grade = $w['assignments_to_grade'] ?? null;
        if (is_array($grade) && (int) ($grade['count'] ?? 0) > 0) {
            $todo[] = ['title' => self::n((int) $grade['count'], 'assignment').' to grade', 'badge' => (string) $grade['count'], 'tone' => 'warning', 'lines' => array_values(array_filter([isset($grade['items'][0]) ? 'Newest: '.$grade['items'][0]['title'] : null]))];
        }
        $hw = $w['homework_pending'] ?? null;
        if (is_array($hw) && (int) ($hw['total'] ?? 0) > 0) {
            $todo[] = ['title' => self::n((int) $hw['total'], 'homework item').' not completed', 'badge' => (string) $hw['total'], 'tone' => 'warning', 'lines' => [self::n((int) $hw['students'], 'student').' in your classes have work pending.']];
        }
        $tasks = $w['tasks_pending_me'] ?? null;
        if (is_array($tasks) && (int) ($tasks['count'] ?? 0) > 0) {
            $todo[] = ['title' => self::n((int) $tasks['count'], 'task').' assigned to you', 'badge' => (string) $tasks['count'], 'tone' => 'warning', 'lines' => array_values(array_filter([isset($tasks['items'][0]) ? 'First: '.$tasks['items'][0]['title'].(! empty($tasks['items'][0]['date']) ? ', due '.self::date((string) $tasks['items'][0]['date']) : '') : null]))];
        }
        $leaves = $w['my_leaves_pending'] ?? null;
        if (is_int($leaves) && $leaves > 0) {
            $todo[] = ['title' => number_format($leaves).' of your leave '.($leaves === 1 ? 'request is' : 'requests are').' pending', 'badge' => (string) $leaves, 'tone' => 'neutral', 'lines' => ['Waiting for approval.']];
        }
        if ($todo !== []) {
            array_unshift($sections, self::records('To do', $todo));
            $lines[] = self::n(count($todo), 'thing').' to do';
        }

        $circulars = (array) ($w['recent_circulars'] ?? []);
        if (in_array($role, ['peon', 'workspace'], true) && $circulars !== []) {
            $sections[] = self::records('Latest circulars', array_map(static fn (array $c) => [
                'title' => (string) $c['title'], 'badge' => 'Circular', 'tone' => 'neutral', 'lines' => array_values(array_filter([! empty($c['date']) ? 'Dated '.self::date((string) $c['date']).'.' : null])),
            ], array_slice($circulars, 0, 3)));
        }

        if ($todo === [] && (int) ($sched['total'] ?? 0) === 0) {
            return ['headline' => 'You have nothing outstanding today.', 'sections' => array_values(array_filter($sections)) ?: [self::text('What I checked', 'Your timetable, attendance to mark, homework, assignments to grade and your tasks. None has anything for today.')]];
        }

        return ['headline' => 'Today you have '.implode(' and ', $lines).'.', 'sections' => array_values(array_filter($sections))];
    }

    /** @param array<string, mixed> $w */
    public static function supportStudents(array $w): array
    {
        $s = $w['support_students'] ?? null;

        if (! is_array($s)) {
            return self::unreadable('your students');
        }

        if ((int) $s['total'] === 0) {
            return [
                'headline' => 'None of your students trips a support rule right now.',
                'sections' => [self::text('What I checked', 'Long absence, homework left pending, scores under 40% in the last 90 days, and low mastery on concepts they have tried at least three times.')],
            ];
        }

        return [
            'headline' => self::n((int) $s['total'], 'student').' in your classes '.((int) $s['total'] === 1 ? 'needs' : 'need').' help this week.',
            'sections' => array_values(array_filter([
                self::records('Who, why and what to do', array_map(static fn (array $i) => [
                    'title' => (string) $i['title'],
                    'badge' => ($i['severity'] ?? '') === 'high' ? 'Several concerns' : 'Needs help',
                    'tone' => ($i['severity'] ?? '') === 'high' ? 'danger' : 'warning',
                    'lines' => array_values(array_filter([(string) ($i['why'] ?? ''), ! empty($i['next']) ? 'What to do: '.$i['next'] : null])),
                ], (array) $s['items'])),
                (int) $s['total'] > count((array) $s['items']) ? self::text('Not all shown', sprintf('Showing the %d with the most concerns, of %d.', count((array) $s['items']), (int) $s['total'])) : null,
            ])),
        ];
    }

    /** @param array<string, mixed> $w */
    public static function teachDifferently(array $w): array
    {
        $m = $w['class_mastery'] ?? null;

        if (! is_array($m)) {
            return self::unreadable('your class mastery');
        }

        if ((int) $m['learners'] === 0 || (array) ($m['hardest'] ?? []) === []) {
            return [
                'headline' => 'There is no concept mastery data for your students yet.',
                'sections' => [self::text('Why', 'Mastery is recorded as students practise concepts in the learning engine. Once they have, the concepts they find hardest will be listed here.')],
            ];
        }

        $hardest = (array) $m['hardest'];
        $first = $hardest[0];
        $bands = (array) ($m['bands'] ?? []);

        return [
            'headline' => 'Your students find "'.$first['concept'].'" hardest: '.(int) $first['mastery'].'% mastery across '.self::n((int) $first['students'], 'student').'.',
            'sections' => [
                self::records('Hardest concepts, lowest mastery first', array_map(static fn (array $c) => [
                    'title' => (string) $c['concept'],
                    'badge' => (int) $c['mastery'].'% mastery',
                    'tone' => (int) $c['mastery'] < 40 ? 'danger' : 'warning',
                    'lines' => [self::n((int) $c['students'], 'student').((int) $c['students'] === 1 ? ' has' : ' have').' attempted it.'],
                ], $hardest)),
                self::keyValues('Where your students are', [
                    'Still struggling' => number_format((int) ($bands['stream'] ?? 0)),
                    'Approaching mastery' => number_format((int) ($bands['mountain_approach'] ?? 0)),
                    'Mastered' => number_format((int) ($bands['mountain_mastery'] ?? 0) + (int) ($bands['sky_mastery'] ?? 0)),
                ]),
                self::text('What to try', 'Reopen "'.$first['concept'].'" at the start of the next lesson, go back to the idea it rests on, and check mastery again after a week of practice.'),
            ],
        ];
    }

    /** @param array<string, mixed> $w */
    public static function learnToday(array $w): array
    {
        $next = $w['my_next'] ?? null;
        $work = $w['my_work'] ?? null;

        if ($next === null && (! is_array($work) || (int) ($work['total'] ?? 0) === 0)) {
            return ['headline' => 'There is nothing for me to suggest yet.', 'sections' => [self::text('Why', 'You have no learning recommendation, no concept to revisit and no work due.')]];
        }

        $sections = [];
        if (is_array($next)) {
            $sections[] = self::records('Start here', [[
                'title' => (string) $next['title'], 'badge' => ($next['kind'] ?? '') === 'work' ? 'Due soon' : 'For you', 'tone' => 'success', 'lines' => array_values(array_filter([(string) ($next['detail'] ?? '')])),
            ]]);
        }
        if (is_array($work) && (int) ($work['total'] ?? 0) > 0) {
            $sections[] = self::records('Work to hand in', array_map(static fn (array $i) => [
                'title' => (string) $i['title'], 'badge' => ! empty($i['overdue']) ? 'Late' : 'Due', 'tone' => ! empty($i['overdue']) ? 'danger' : 'warning',
                'lines' => array_values(array_filter([(string) ($i['detail'] ?? ''), ! empty($i['date']) ? 'Due '.self::date((string) $i['date']).'.' : null])),
            ], array_slice((array) $work['items'], 0, 3)));
        }
        $streak = $w['my_streak'] ?? null;
        if (is_array($streak) && (int) ($streak['current'] ?? 0) > 0) {
            $sections[] = self::text('Your streak', 'You are on a '.self::n((int) $streak['current'], 'day').' streak. Doing a little today keeps it going.');
        }

        return [
            'headline' => is_array($next) ? $next['title'].'.' : 'Here is what is on your plate today.',
            'sections' => $sections,
        ];
    }

    /** @param array<string, mixed> $w */
    public static function weak(array $w): array
    {
        $m = $w['my_mastery'] ?? null;

        if (! is_array($m)) {
            return self::unreadable('your concepts');
        }

        if ((int) $m['total'] === 0) {
            return ['headline' => 'I have no practice record for you yet.', 'sections' => [self::text('Why', 'Concept mastery builds up as you practise. After a few activities your weak concepts will show here.')]];
        }

        $items = (array) $m['items'];

        return [
            'headline' => (int) $m['needs_work'] > 0
                ? self::n((int) $m['needs_work'], 'concept').' '.((int) $m['needs_work'] === 1 ? 'needs' : 'need').' more work; "'.($items[0]['concept'] ?? '').'" is the weakest at '.(int) ($items[0]['mastery'] ?? 0).'%.'
                : 'No concept is a weak spot right now. You have mastered '.(int) $m['mastered'].' of '.(int) $m['total'].'.',
            'sections' => array_values(array_filter([
                self::records('Your weakest concepts', array_map(static fn (array $c) => [
                    'title' => (string) $c['concept'],
                    'badge' => (int) $c['mastery'].'% mastery',
                    'tone' => (int) $c['mastery'] < 40 ? 'danger' : ((int) $c['mastery'] < 70 ? 'warning' : 'success'),
                    'lines' => [sprintf('You answered %d of %d questions on it correctly.', (int) $c['correct'], (int) $c['attempts'])],
                ], $items)),
                self::keyValues('Your progress', ['Mastered' => (int) $m['mastered'], 'In progress' => (int) $m['in_progress'], 'Needs work' => (int) $m['needs_work']]),
                (int) $m['needs_work'] > 0 ? self::text('How to improve', 'Practise "'.($items[0]['concept'] ?? '').'" first with the practice activity, then check your mastery again tomorrow.') : null,
            ])),
        ];
    }

    /** @param array<string, mixed> $w */
    public static function homeworkDue(array $w): array
    {
        $work = $w['my_work'] ?? null;

        if (! is_array($work)) {
            return self::unreadable('your homework');
        }

        if ((int) $work['total'] === 0) {
            return ['headline' => 'You have no homework or assignment waiting to be handed in.', 'sections' => []];
        }

        $first = $work['items'][0] ?? null;

        return [
            'headline' => $first
                ? '"'.$first['title'].'" is due first'.(! empty($first['date']) ? ' ('.self::date((string) $first['date']).')' : '').(! empty($first['overdue']) ? ' and is already late.' : '.')
                : self::n((int) $work['total'], 'piece').' of work waiting.',
            'sections' => array_values(array_filter([
                self::records('In order of due date', array_map(static fn (array $i) => [
                    'title' => (string) $i['title'],
                    'badge' => ! empty($i['overdue']) ? 'Late' : (! empty($i['date']) ? 'Due '.self::date((string) $i['date']) : 'No due date'),
                    'tone' => ! empty($i['overdue']) ? 'danger' : 'warning',
                    'lines' => array_values(array_filter([(string) ($i['detail'] ?? '')])),
                ], (array) $work['items'])),
                (int) $work['overdue'] > 0 ? self::text('Late work', self::n((int) $work['overdue'], 'piece').' of your work is past its due date. Do the oldest one first, and ask your teacher if you are stuck.') : null,
            ])),
        ];
    }

    // ---------------------------------------------------------------------------------------- helpers

    /** @return array{headline: string, sections: array<int, array<string, mixed>>} */
    private static function unreadable(string $what): array
    {
        return ['headline' => 'I could not read '.$what.' just now, so I will not guess at it. Please try again.', 'sections' => []];
    }

    /** @param array<int, array<string, mixed>> $items */
    private static function records(string $title, array $items): ?array
    {
        return $items === [] ? null : ['kind' => 'records', 'title' => $title, 'items' => array_values($items)];
    }

    private static function text(string $title, string $body): ?array
    {
        return trim($body) === '' ? null : ['kind' => 'text', 'title' => $title, 'body' => $body];
    }

    /** @param array<string, mixed> $pairs */
    private static function keyValues(string $title, array $pairs): ?array
    {
        $pairs = array_filter($pairs, static fn ($v) => $v !== null && $v !== '');

        return $pairs === [] ? null : ['kind' => 'key_values', 'title' => $title, 'pairs' => array_map('strval', $pairs)];
    }

    /** @param array<string, mixed> $abs */
    private static function absenteeRecords(string $title, array $abs): ?array
    {
        return self::records($title, array_map(static fn (array $i) => [
            'title' => (string) $i['name'].($i['class_name'] ? ' · '.$i['class_name'] : ''),
            'badge' => (int) $i['absences'].' absences',
            'tone' => (int) $i['absences'] >= 8 ? 'danger' : 'warning',
            'lines' => array_values(array_filter([
                sprintf('Absent on %d of the last %d school days.', (int) $i['absences'], (int) $abs['days']),
                ! empty($i['phone']) ? 'Parent: '.$i['phone'] : null,
            ])),
        ], (array) $abs['items']));
    }

    private static function pm(mixed $age): ?string
    {
        return is_array($age) && (int) ($age['total'] ?? 0) > 0
            ? self::n((int) $age['total'], 'parent message').' unanswered'.($age['oldest_days'] !== null ? ', the oldest '.self::n((int) $age['oldest_days'], 'day').' old' : '').'.'
            : null;
    }

    private static function overdueTasks(mixed $tasks): ?string
    {
        if (! is_array($tasks)) {
            return null;
        }
        $late = (int) ($tasks['late_7'] ?? 0) + (int) ($tasks['late_30'] ?? 0) + (int) ($tasks['late_over'] ?? 0);

        return $late > 0 ? self::n($late, 'task').' overdue'.($tasks['oldest_days'] !== null ? ', the oldest '.self::n((int) $tasks['oldest_days'], 'day').' late' : '').'.' : null;
    }

    private static function absentees(mixed $abs): ?string
    {
        return is_array($abs) && (int) ($abs['total'] ?? 0) > 0
            ? self::n((int) $abs['total'], 'student').' absent '.(int) $abs['threshold'].' or more of the last '.(int) $abs['days'].' school days.'
            : null;
    }

    private static function subs(mixed $sub): ?string
    {
        return is_array($sub) && (int) ($sub['uncovered'] ?? 0) > 0 ? self::n((int) $sub['uncovered'], 'period').' today with no substitute teacher.' : null;
    }

    private static function n(int $n, string $singular, ?string $plural = null): string
    {
        return number_format($n).' '.($n === 1 ? $singular : ($plural ?? $singular.'s'));
    }

    private static function date(?string $date): string
    {
        if ($date === null || $date === '') {
            return 'an unrecorded date';
        }

        try {
            return Carbon::parse($date)->format('j M');
        } catch (\Throwable) {
            return $date;
        }
    }

    private static function daysAgo(?string $date): string
    {
        if ($date === null || $date === '') {
            return 'Overdue';
        }

        try {
            $d = (int) Carbon::parse($date)->startOfDay()->diffInDays(Carbon::today(), false);
        } catch (\Throwable) {
            return 'Overdue';
        }

        return $d <= 0 ? 'Due today' : self::n($d, 'day').' late';
    }

    private static function inDays(?string $date): string
    {
        if ($date === null || $date === '') {
            return 'soon';
        }

        try {
            $d = (int) Carbon::today()->diffInDays(Carbon::parse($date)->startOfDay(), false);
        } catch (\Throwable) {
            return 'soon';
        }

        return $d <= 0 ? 'today' : ($d === 1 ? 'tomorrow' : 'in '.$d.' days');
    }

    private static function sentence(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        if (mb_strlen($text) > $max) {
            $text = rtrim(mb_substr($text, 0, $max - 1), ' ,;:-').'…';
        }

        return preg_match('/[.!?…]$/u', $text) ? $text : $text.'.';
    }
}
