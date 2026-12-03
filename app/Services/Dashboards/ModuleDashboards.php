<?php

namespace App\Services\Dashboards;

use App\Services\Fees\FeesDashboardInsights;

/**
 * What each module's dashboard says: a few figures, what needs attention, and a list worth opening.
 *
 * Built only from what the module's own read tools returned (see `ModuleDashboardService`), by rules: no model writes any of
 * it, and nothing is stated that a figure does not show. A tool that could not be read arrives as null and is shown as
 * "could not be read", never as zero. Pure functions of those results, so they are tested with invented figures.
 *
 * Every builder returns the same shape: `kpis`, `attention` (title, detail, do, tone, figure, figure_label) and `lists`.
 */
class ModuleDashboards
{
    /** slug => [label, what the module is, and the read tools its figures come from, keyed by the name the builder uses]. */
    public const MODULES = [
        'attendance' => ['Attendance', 'Daily attendance, who is falling behind, and staff punches.', [
            'overview' => ['attendance.overview', ['days' => 30, 'limit' => 200]],
            'today' => ['attendance.daily', ['limit' => 1]],
            'staff' => ['staff_attendance.summary', []],
        ]],
        'exam' => ['Exam', 'How each class and subject is doing in the current term.', [
            'classes' => ['exams.performance', ['group_by' => 'class']],
            'subjects' => ['exams.performance', ['group_by' => 'subject']],
            'exams' => ['exams.list', ['limit' => 200]],
        ]],
        'timetable' => ['Time Table', 'The published timetable and any teacher booked into two classes at once.', [
            'conflicts' => ['timetable.conflicts', ['limit' => 100]],
            'schedule' => ['timetable.schedule', ['limit' => 1]],
        ]],
        'inventory' => ['Inventory', 'Stock at its minimum, requisitions waiting, and purchase orders.', [
            'low' => ['inventory.items', ['at_or_below_minimum_only' => true, 'limit' => 20]],
            'requisitions' => ['inventory.requisitions', ['limit' => 1]],
            'orders' => ['inventory.purchase_orders', ['limit' => 1]],
        ]],
        'complaint' => ['Complaint', 'Complaints raised, still open, and closed.', [
            'summary' => ['complaints.summary', []],
        ]],
        'visitor-management' => ['Visitor Management', 'Visits recorded and visitors with no exit.', [
            'visits' => ['visitor.visits', ['limit' => 1]],
            'open' => ['visitor.without_exit', ['limit' => 8]],
        ]],
        'petty-cash' => ['Petty Cash', 'What was spent, on what, and what has no bill.', [
            'summary' => ['petty_cash.summary', []],
        ]],
        'ptm' => ['PTM', 'Parent-teacher meetings, bookings and who attended.', [
            'meetings' => ['ptm.meetings', ['limit' => 20]],
        ]],
        'consent' => ['Consent', 'Consents asked for and which are still awaiting a decision.', [
            'summary' => ['consent.summary', []],
        ]],
        'inward-outward' => ['Inward Outward', 'Letters and files received, and which are not filed.', [
            'unfiled' => ['inward.unfiled', ['limit' => 8]],
        ]],
        'communication' => ['Communication', 'Messages sent to parents, by channel.', [
            'channels' => ['communication.channels', []],
        ]],
        'front-desk' => ['Front Desk', 'Front-desk visits and circulars sent.', [
            'visits' => ['front_desk.visits', ['limit' => 1]],
            'circulars' => ['circulars.list', ['limit' => 1]],
        ]],
        'utility' => ['Utility', 'The custom modules this school has set up.', [
            'modules' => ['utility.custom_modules', ['limit' => 20]],
        ]],
        'mobile-apps' => ['Mobile Apps', 'The mobile apps and what each shows.', [
            'apps' => ['mobile_apps.sections', []],
        ]],
        'hostel' => ['Hostel', 'Rooms in use, residents and free rooms.', [
            'occupancy' => ['hostel.occupancy', []],
            'space' => ['hostel.available_rooms', []],
        ]],
        'library' => ['Library', 'Books on loan, overdue, and the collection.', [
            'circulation' => ['library.circulation', ['limit' => 200]],
            'catalogue' => ['library.catalogue', ['limit' => 1]],
        ]],
        'transport' => ['Transport', 'Vehicles, routes, seats and who is on them.', [
            'vehicles' => ['transport.vehicles', ['limit' => 100]],
            'routes' => ['transport.routes', ['limit' => 1]],
            'assignments' => ['transport.assignments', ['limit' => 1]],
        ]],
    ];

    /**
     * @param array<string, array<string, mixed>|null> $d  The tool results by builder name; null for one that could not be read.
     * @return array{kpis: array<int, array<string, mixed>>, attention: array<int, array<string, mixed>>, lists: array<int, array<string, mixed>>}
     */
    public static function compose(string $slug, array $d, ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        return match ($slug) {
            'attendance' => self::attendance($d, $today),
            'exam' => self::exam($d),
            'timetable' => self::timetable($d),
            'inventory' => self::inventory($d),
            'complaint' => self::complaint($d),
            'visitor-management' => self::visitors($d),
            'petty-cash' => self::pettyCash($d),
            'ptm' => self::ptm($d),
            'consent' => self::consent($d),
            'inward-outward' => self::inward($d),
            'communication' => self::communication($d),
            'front-desk' => self::frontDesk($d),
            'utility' => self::utility($d),
            'mobile-apps' => self::mobileApps($d),
            'hostel' => self::hostel($d),
            'library' => self::library($d),
            'transport' => self::transport($d),
            default => self::blank(),
        };
    }

    // ---- Attendance ------------------------------------------------------------------------------------------------

    private static function attendance(array $d, string $today): array
    {
        $o = $d['overview'] ?? null;
        $t = $d['today'] ?? null;
        $s = $d['staff'] ?? null;
        $hasStaff = array_key_exists('staff', $d);
        $unmarked = isset($t['unmarked_classes']) && is_array($t['unmarked_classes']) ? $t['unmarked_classes'] : null;
        $out = self::blank();

        $rate = $o['cohort_attendance_rate'] ?? null;
        $students = (array) ($o['students'] ?? []);
        $under = array_values(array_filter($students, static fn (array $r) => ($r['attendance_rate'] ?? 1) < 0.75));
        $capped = count($students) >= 200;

        $out['kpis'][] = self::kpi('Attendance, last 30 days', $o === null ? null : (string) ($o['cohort_attendance_percent'] ?? '—'), $o === null ? null : self::count((int) ($o['students_judged'] ?? 0)).' students counted', $rate !== null && $rate < 0.85 ? 'warning' : null);
        $out['kpis'][] = self::kpi('Students under 75%', $o === null ? null : ($capped && count($under) >= 200 ? '200+' : (string) count($under)), 'over the last 30 days', count($under) > 0 ? 'warning' : 'good');

        if ($t !== null && $unmarked !== null) {
            // A teacher's own classes: which of them have no attendance today.
            $out['kpis'][] = self::kpi('Today', $unmarked === [] ? 'All marked' : count($unmarked).' not marked', $unmarked === [] ? null : implode(', ', array_slice($unmarked, 0, 4)), $unmarked === [] ? 'good' : 'warning');
        } elseif ($t !== null) {
            $latest = $t['latest_recorded_date'] ?? null;
            $out['kpis'][] = self::kpi('Today', ($t['recorded'] ?? false) ? 'Recorded' : 'Not recorded', ! ($t['recorded'] ?? false) && $latest ? 'Latest recorded day: '.self::day((string) $latest) : null, ($t['recorded'] ?? false) ? 'good' : 'warning');
        } else {
            $out['kpis'][] = self::kpi('Today', null);
        }

        if ($hasStaff) {
            $out['kpis'][] = self::kpi('Staff who punched in, 30 days', $s === null ? null : (string) ($s['distinct_staff'] ?? 0), $s === null ? null : self::count((int) ($s['punches'] ?? 0)).' punches');
        }

        if ($o !== null && $rate !== null && $rate < 0.85) {
            $out['attention'][] = self::attn(
                sprintf('Attendance is %s over the last 30 days', $o['cohort_attendance_percent']),
                sprintf('Across %s students. Below 85%% usually means a class or a few students are pulling it down.', self::count((int) $o['students_judged'])),
                'Open the lowest-attendance list below and ask the class teachers about those students.',
                $rate < 0.75 ? 'danger' : 'warning',
                (string) $o['cohort_attendance_percent'],
                'attendance, last 30 days'
            );
        }

        if (count($under) > 0) {
            $out['attention'][] = self::attn(
                sprintf('%s students are under 75%% attendance', $capped && count($under) >= 200 ? '200 or more' : (string) count($under)),
                'These are the students furthest behind over the last 30 days.',
                'Call their parents this week, and tell the class teachers.',
                'warning',
                $capped && count($under) >= 200 ? '200+' : (string) count($under),
                'students under 75%'
            );
        }

        if ($unmarked !== null && $unmarked !== [] && (int) date('N', strtotime($today)) <= 5) {
            $out['attention'][] = self::attn(
                sprintf('Attendance is not marked today for %s', implode(', ', array_slice($unmarked, 0, 4))),
                'Parents and the office rely on today\'s attendance being marked early in the day.',
                'Mark attendance for these classes now.',
                'warning',
                (string) count($unmarked),
                'of your classes not marked'
            );
        } elseif ($unmarked === null && $t !== null && ! ($t['recorded'] ?? false) && (int) date('N', strtotime($today)) <= 5) {
            $out['attention'][] = self::attn(
                'Attendance has not been recorded today',
                ($t['latest_recorded_date'] ?? null) ? 'The latest day with attendance is '.self::day((string) $t['latest_recorded_date']).'.' : 'No day has attendance recorded yet.',
                'Ask the class teachers to mark attendance.',
                'warning',
                '0',
                'classes recorded today'
            );
        }

        if ($under !== []) {
            $out['lists'][] = self::block('Lowest attendance, last 30 days', 'Students furthest behind, lowest first.', array_map(static fn (array $r) => [
                'title' => (string) ($r['student_name'] ?? 'Student'),
                'detail' => sprintf('Class %s %s · %d present, %d absent', $r['standard_name'] ?? '?', $r['division_name'] ?? '', (int) ($r['present_days'] ?? 0), (int) ($r['absent_days'] ?? 0)),
                'value' => (string) ($r['attendance_percent'] ?? ''),
            ], array_slice($under, 0, 8)), true);
        }

        return self::finish($out, $hasStaff ? [$o, $t, $s] : [$o, $t]);
    }

    // ---- Exam ------------------------------------------------------------------------------------------------------

    private static function exam(array $d): array
    {
        $c = $d['classes'] ?? null;
        $sub = $d['subjects'] ?? null;
        $e = $d['exams'] ?? null;
        $hasExams = array_key_exists('exams', $d);
        $hasSubjects = array_key_exists('subjects', $d);
        $out = self::blank();

        $classes = array_values(array_filter((array) ($c['groups'] ?? []), static fn (array $g) => ($g['average'] ?? null) !== null));
        usort($classes, static fn (array $a, array $b) => $a['average'] <=> $b['average']);
        $subjects = array_values(array_filter((array) ($sub['groups'] ?? []), static fn (array $g) => ($g['average'] ?? null) !== null));
        usort($subjects, static fn (array $a, array $b) => $a['average'] <=> $b['average']);

        if ($hasExams) {
            $out['kpis'][] = self::kpi('Exams set up', $e === null ? null : (string) ($e['count'] ?? 0));
        }
        $out['kpis'][] = self::kpi('Classes with marks', $c === null ? null : (string) count($classes), $c === null || ! ($c['term_id'] ?? null) ? null : 'term '.$c['term_id']);
        $out['kpis'][] = self::kpi('Lowest class average', $c === null ? null : ($classes === [] ? '—' : self::num($classes[0]['average']).'%'), $classes === [] ? null : 'Class '.$classes[0]['label'], $classes !== [] && $classes[0]['average'] < 50 ? 'danger' : null);
        if ($hasSubjects) {
            $out['kpis'][] = self::kpi('Lowest subject average', $sub === null ? null : ($subjects === [] ? '—' : (string) $subjects[0]['label']), $subjects === [] ? null : self::num($subjects[0]['average']).'% average', $subjects !== [] && $subjects[0]['average'] < 50 ? 'danger' : null);
        }
        if ($c !== null && $classes === []) {
            $out['attention'][] = self::attn('No exam marks are entered yet', 'There are no marks for this academic year, so no class or subject can be compared.', 'Ask the subject teachers to enter marks for the exams already held.', 'warning', '0', 'classes with marks');
        }

        foreach (array_filter($classes, static fn (array $g) => $g['average'] < 50) as $g) {
            $out['attention'][] = self::attn(sprintf('Class %s averages %s%%', $g['label'], self::num($g['average'])), sprintf('%d of its %d scored entries are under %d%%.', $g['low'], $g['scored'], (int) ($c['low_mark'] ?? 40)), 'Look at the subject-wise marks for this class and plan support.', 'danger', self::num($g['average']).'%', 'class '.$g['label'].' average');
        }

        if ($classes !== []) {
            $out['lists'][] = self::block('Classes, lowest average first', null, array_map(static fn (array $g) => ['title' => 'Class '.$g['label'], 'detail' => sprintf('%d students · %d absences', $g['students'], $g['absent']), 'value' => self::num($g['average']).'%'], array_slice($classes, 0, 8)));
        }

        if ($hasSubjects && $subjects !== []) {
            $out['lists'][] = self::block('Subjects, weakest first', null, array_map(static fn (array $g) => ['title' => (string) $g['label'], 'detail' => sprintf('%d students', $g['students']), 'value' => self::num($g['average']).'%'], array_slice($subjects, 0, 8)));
        }

        return self::finish($out, array_merge([$c], $hasSubjects ? [$sub] : [], $hasExams ? [$e] : []));
    }

    // ---- Time Table ------------------------------------------------------------------------------------------------

    private static function timetable(array $d): array
    {
        $c = $d['conflicts'] ?? null;
        $s = $d['schedule'] ?? null;
        $out = self::blank();

        $clashes = array_values(array_filter((array) ($c['conflicts'] ?? []), 'is_array'));
        $teachers = array_unique(array_map(static fn (array $r) => (string) ($r['teacher_name'] ?? ''), $clashes));

        $own = ($d['_scope'] ?? null) === 'own_classes';

        $out['kpis'][] = self::kpi($own ? 'Your periods' : 'Periods on the timetable', $s === null ? null : self::count((int) ($s['count'] ?? 0)), 'published only');
        $out['kpis'][] = self::kpi($own ? 'Your double-bookings' : 'Teacher double-bookings', $c === null ? null : (string) ($c['count'] ?? 0), null, ($c['count'] ?? 0) > 0 ? 'danger' : 'good');

        if (! $own) {
            $out['kpis'][] = self::kpi('Teachers affected', $c === null ? null : (string) count($teachers), null, count($teachers) > 0 ? 'warning' : 'good');
        }

        if ($clashes !== []) {
            $out['attention'][] = self::attn(
                sprintf('%d periods have a teacher in two classes at once', (int) $c['count']),
                sprintf('%s affected in the published timetable.', self::plural(count($teachers), 'teacher is', 'teachers are')),
                'Move one of the two classes to another period or teacher.',
                'danger',
                (string) (int) $c['count'],
                'double-bookings'
            );
            $out['lists'][] = self::block('Double-bookings', 'A teacher booked into two classes in one period.', array_map(static fn (array $r) => [
                'title' => sprintf('%s · %s%s', $r['teacher_name'] ?? 'A teacher', ($r['week_day_name'] ?? null) ? $r['week_day_name'].' ' : '', $r['period'] ?? 'a period'),
                'detail' => 'Classes '.str_replace(' | ', ' and ', (string) ($r['classes'] ?? '')),
                'value' => '',
            ], array_slice($clashes, 0, 8)), true);
        }

        return self::finish($out, [$c, $s]);
    }

    // ---- Inventory -------------------------------------------------------------------------------------------------

    private static function inventory(array $d): array
    {
        $low = $d['low'] ?? null;
        $r = $d['requisitions'] ?? null;
        $po = $d['orders'] ?? null;
        $out = self::blank();

        $items = array_values(array_filter((array) ($low['items'] ?? []), 'is_array'));
        $atMin = (int) ($low['at_or_below_minimum'] ?? count($items));
        $waiting = (int) ($r['no_approval_date_recorded'] ?? 0);

        $out['kpis'][] = self::kpi('Items at or below minimum', $low === null ? null : (string) $atMin, null, $atMin > 0 ? 'warning' : 'good');
        $out['kpis'][] = self::kpi('Requisitions', $r === null ? null : self::count((int) ($r['count'] ?? 0)));
        $out['kpis'][] = self::kpi('Waiting for approval', $r === null ? null : (string) $waiting, null, $waiting > 0 ? 'warning' : 'good');
        $out['kpis'][] = self::kpi('Purchase order lines', $po === null ? null : self::count((int) ($po['count'] ?? 0)), $po === null || ! isset($po['total_amount']) ? null : FeesDashboardInsights::rupees((float) $po['total_amount']).' in all');

        if ($atMin > 0) {
            $out['attention'][] = self::attn(sprintf('%s at or below the minimum stock', self::plural($atMin, 'item is', 'items are')), 'Stock this low means the next issue could leave a department without it.', 'Raise a purchase order for the items below.', 'warning', (string) $atMin, 'items to reorder');
        }

        if ($waiting > 0) {
            $out['attention'][] = self::attn(sprintf('%s waiting for an approval date', self::plural($waiting, 'requisition is', 'requisitions are')), 'They have been raised but nobody has recorded an approval.', 'Approve or reject them so the store can order.', 'warning', (string) $waiting, 'requisitions waiting');
        }

        if ($items !== []) {
            $out['lists'][] = self::block('Items to reorder', 'At or below their recorded minimum.', array_map(static fn (array $i) => [
                'title' => (string) ($i['title'] ?? 'Item'),
                'detail' => trim(($i['category'] ?? '').' · minimum '.self::num((float) ($i['minimum_stock'] ?? 0)), ' ·'),
                'value' => 'Stock '.self::num((float) ($i['recorded_stock'] ?? 0)),
            ], array_slice($items, 0, 8)));
        }

        return self::finish($out, [$low, $r, $po]);
    }

    // ---- Complaint -------------------------------------------------------------------------------------------------

    private static function complaint(array $d): array
    {
        $s = $d['summary'] ?? null;
        $out = self::blank();
        $open = (int) ($s['open'] ?? 0);

        $out['kpis'][] = self::kpi('Complaints', $s === null ? null : (string) ($s['count'] ?? 0));
        $out['kpis'][] = self::kpi('Still open', $s === null ? null : (string) $open, null, $open > 0 ? 'warning' : 'good');
        $out['kpis'][] = self::kpi('Closed', $s === null ? null : (string) ($s['closed'] ?? 0), null, null);

        if ($open > 0) {
            $out['attention'][] = self::attn(sprintf('%s still open', self::plural($open, 'complaint is', 'complaints are')), 'An open complaint is a parent or staff member still waiting for an answer.', 'Open the list and assign or close each one.', $open >= 5 ? 'danger' : 'warning', (string) $open, 'open complaints');
        }

        if ($s !== null && ! empty($s['by_status'])) {
            $out['lists'][] = self::block('By status', null, array_map(static fn (array $r) => ['title' => (string) ($r['status'] ?? ''), 'detail' => ($r['means_closed'] ?? false) ? 'counts as closed' : '', 'value' => (string) ($r['complaints'] ?? 0)], (array) $s['by_status']));
        }

        return self::finish($out, [$s]);
    }

    // ---- Visitor management ----------------------------------------------------------------------------------------

    private static function visitors(array $d): array
    {
        $v = $d['visits'] ?? null;
        $open = $d['open'] ?? null;
        $out = self::blank();
        $noExit = (int) ($v['no_exit_recorded'] ?? 0);

        $out['kpis'][] = self::kpi('Visits recorded', $v === null ? null : self::count((int) ($v['count'] ?? 0)));
        $out['kpis'][] = self::kpi('Exit recorded', $v === null ? null : self::count((int) ($v['exit_recorded'] ?? 0)), null, null);
        $out['kpis'][] = self::kpi('No exit recorded', $v === null ? null : self::count($noExit), null, $noExit > 0 ? 'warning' : 'good');

        if ($noExit > 0) {
            $out['attention'][] = self::attn(sprintf('%s no exit recorded', self::plural($noExit, 'visit has', 'visits have')), 'The gate register cannot say whether these visitors left.', 'Close them out in the visitor register, and make exit entry part of the gate routine.', $noExit >= 20 ? 'danger' : 'warning', self::count($noExit), 'visits with no exit');
        }

        $visits = array_values(array_filter((array) ($open['visits'] ?? []), 'is_array'));

        if ($visits !== []) {
            // Names and purpose only: a phone number or e-mail belongs on the register, not on a dashboard.
            $out['lists'][] = self::block('Visitors with no exit', 'Most recent first.', array_map(static fn (array $r) => [
                'title' => (string) ($r['visitor_name'] ?? 'Visitor'),
                'detail' => trim(($r['purpose'] ?? '').' · '.(($r['meet_date'] ?? '') && $r['meet_date'] !== '0000-00-00' ? self::day((string) $r['meet_date']) : 'date not recorded'), ' ·'),
                'value' => (string) ($r['visitor_type'] ?? ''),
            ], $visits), true);
        }

        return self::finish($out, [$v, $open]);
    }

    // ---- Petty cash ------------------------------------------------------------------------------------------------

    private static function pettyCash(array $d): array
    {
        $s = $d['summary'] ?? null;
        $out = self::blank();
        $count = (int) ($s['count'] ?? 0);
        $noBill = (int) ($s['without_bill'] ?? 0);

        $out['kpis'][] = self::kpi('Spent', $s === null ? null : FeesDashboardInsights::rupees((float) ($s['total_amount'] ?? 0)), $s === null ? null : self::count($count).' transactions');
        $out['kpis'][] = self::kpi('Without a bill', $s === null ? null : (string) $noBill, $count > 0 ? self::num($noBill / $count * 100).'% of transactions' : null, $noBill > 0 ? 'warning' : 'good');

        if ($count > 0 && $noBill / $count >= 0.5) {
            $out['attention'][] = self::attn(sprintf('%d of %d expenses have no bill attached', $noBill, $count), 'Spending with no bill cannot be checked at audit.', 'Ask for the missing bills, and require one for each new entry.', 'warning', (string) $noBill, 'expenses without a bill');
        }

        $heads = array_values(array_filter((array) ($s['by_head'] ?? []), 'is_array'));
        usort($heads, static fn (array $a, array $b) => ($b['amount'] ?? 0) <=> ($a['amount'] ?? 0));

        if ($heads !== []) {
            $out['lists'][] = self::block('Where it was spent', 'By head, largest first.', array_map(static fn (array $h) => ['title' => (string) ($h['head'] ?? 'Head'), 'detail' => self::plural((int) ($h['transactions'] ?? 0), 'transaction'), 'value' => FeesDashboardInsights::rupees((float) ($h['amount'] ?? 0))], array_slice($heads, 0, 8)));
        }

        return self::finish($out, [$s]);
    }

    // ---- PTM -------------------------------------------------------------------------------------------------------

    private static function ptm(array $d): array
    {
        $m = $d['meetings'] ?? null;
        $out = self::blank();
        $meetings = array_values(array_filter((array) ($m['meetings'] ?? []), 'is_array'));
        $booked = array_sum(array_column($meetings, 'students_booked'));
        $attended = array_sum(array_column($meetings, 'attended'));
        $unrecorded = array_sum(array_column($meetings, 'attendance_not_recorded'));

        $out['kpis'][] = self::kpi('Meetings', $m === null ? null : (string) ($m['count'] ?? 0));
        $out['kpis'][] = self::kpi('Students booked', $m === null ? null : (string) $booked);
        $out['kpis'][] = self::kpi('Attended', $m === null ? null : (string) $attended, $booked > 0 ? self::num($attended / $booked * 100).'% of those booked' : null);

        if ($unrecorded > 0) {
            $out['attention'][] = self::attn(sprintf('Attendance is not recorded for %s', self::plural($unrecorded, 'booking')), 'The meeting is booked but who came was never marked.', 'Ask the class teachers to mark who attended.', 'warning', (string) $unrecorded, 'bookings not marked');
        }

        if ($meetings !== []) {
            $out['lists'][] = self::block('Meetings', null, array_map(static fn (array $r) => [
                'title' => (string) ($r['title'] ?? 'Meeting'),
                'detail' => sprintf('%s · Class %s %s', self::day((string) ($r['ptm_date'] ?? '')), $r['standard_name'] ?? '?', $r['division_name'] ?? ''),
                'value' => sprintf('%d booked', (int) ($r['students_booked'] ?? 0)),
            ], array_slice($meetings, 0, 8)));
        }

        return self::finish($out, [$m]);
    }

    // ---- Consent ---------------------------------------------------------------------------------------------------

    private static function consent(array $d): array
    {
        $s = $d['summary'] ?? null;
        $out = self::blank();
        $waiting = (int) ($s['awaiting_decision'] ?? 0);

        $out['kpis'][] = self::kpi('Consents asked for', $s === null ? null : (string) ($s['count'] ?? 0));
        $out['kpis'][] = self::kpi('Awaiting a decision', $s === null ? null : (string) $waiting, null, $waiting > 0 ? 'warning' : 'good');
        $out['kpis'][] = self::kpi('Decision recorded', $s === null ? null : (string) ($s['decision_recorded'] ?? 0));

        if ($waiting > 0) {
            $out['attention'][] = self::attn(sprintf('%s still waiting for a decision', self::plural($waiting, 'consent is', 'consents are')), 'Until parents answer, the school cannot go ahead with whatever was asked.', 'Remind the parents who have not answered.', 'warning', (string) $waiting, 'consents awaiting a decision');
        }

        if ($s !== null && ! empty($s['by_decision'])) {
            $out['lists'][] = self::block('By decision', null, array_map(static fn (array $r) => ['title' => (string) ($r['decision'] ?? ''), 'detail' => '', 'value' => (string) ($r['consents'] ?? 0)], (array) $s['by_decision']));
        }

        return self::finish($out, [$s]);
    }

    // ---- Inward Outward --------------------------------------------------------------------------------------------

    private static function inward(array $d): array
    {
        $u = $d['unfiled'] ?? null;
        $out = self::blank();
        $noLocation = (int) ($u['missing_file_location'] ?? 0);
        $noAttachment = (int) ($u['missing_attachment'] ?? 0);

        $out['kpis'][] = self::kpi('Records not filed or incomplete', $u === null ? null : self::count((int) ($u['count'] ?? 0)));
        $out['kpis'][] = self::kpi('No file location', $u === null ? null : self::count($noLocation), null, $noLocation > 0 ? 'warning' : 'good');
        $out['kpis'][] = self::kpi('No attachment', $u === null ? null : self::count($noAttachment), null, $noAttachment > 0 ? 'warning' : 'good');

        if ($noLocation > 0) {
            $out['attention'][] = self::attn(sprintf('%s no file location recorded', self::plural($noLocation, 'record has', 'records have')), 'A letter with no recorded location cannot be found when it is asked for.', 'Record where each is kept, starting with the oldest below.', 'warning', self::count($noLocation), 'records with no location');
        }

        $rows = array_values(array_filter((array) ($u['records'] ?? []), 'is_array'));

        if ($rows !== []) {
            $out['lists'][] = self::block('Not filed', 'Examples, oldest first.', array_map(static fn (array $r) => [
                'title' => (string) ($r['title'] ?? 'Record'),
                'detail' => trim(($r['place'] ?? '').' · received '.self::day((string) ($r['inward_date'] ?? '')), ' ·'),
                'value' => isset($r['days_since_received']) ? self::count((int) $r['days_since_received']).' days' : '',
            ], $rows));
        }

        return self::finish($out, [$u]);
    }

    // ---- Communication ---------------------------------------------------------------------------------------------

    private static function communication(array $d): array
    {
        $c = $d['channels'] ?? null;
        $out = self::blank();
        $channels = array_values(array_filter((array) ($c['channels'] ?? []), 'is_array'));
        $total = array_sum(array_column($channels, 'messages'));
        $live = count(array_filter($channels, static fn (array $r) => $r['available'] ?? false));

        $out['kpis'][] = self::kpi('Messages sent', $c === null ? null : self::count((int) $total));
        $out['kpis'][] = self::kpi('Channels available', $c === null ? null : (string) $live, $c === null ? null : 'of '.count($channels));

        $out['lists'][] = $channels === [] ? null : self::block('By channel', null, array_map(static fn (array $r) => [
            'title' => (string) ($r['label'] ?? $r['channel'] ?? 'Channel'),
            'detail' => ! empty($r['last_sent']) ? 'Last sent '.self::day(substr((string) $r['last_sent'], 0, 10)) : 'Nothing sent yet',
            'value' => self::count((int) ($r['messages'] ?? 0)),
        ], $channels));
        $out['lists'] = array_values(array_filter($out['lists']));

        return self::finish($out, [$c]);
    }

    // ---- Front Desk ------------------------------------------------------------------------------------------------

    private static function frontDesk(array $d): array
    {
        $v = $d['visits'] ?? null;
        $c = $d['circulars'] ?? null;
        $out = self::blank();

        $out['kpis'][] = self::kpi('Front-desk visits', $v === null ? null : self::count((int) ($v['count'] ?? 0)));
        $out['kpis'][] = self::kpi('Circulars sent', $c === null ? null : self::count((int) ($c['distinct_circulars'] ?? $c['count'] ?? 0)));

        $noExit = (int) ($v['no_exit_recorded'] ?? 0);

        if ($noExit > 0) {
            $out['attention'][] = self::attn(sprintf('%s no exit recorded', self::plural($noExit, 'visit has', 'visits have')), 'The register cannot say whether these visitors left.', 'Close them out at the desk.', 'warning', (string) $noExit, 'visits with no exit');
        }

        return self::finish($out, [$v, $c]);
    }

    // ---- Utility, Mobile Apps --------------------------------------------------------------------------------------

    private static function utility(array $d): array
    {
        $m = $d['modules'] ?? null;
        $out = self::blank();
        $rows = array_values(array_filter((array) ($m['custom_modules'] ?? []), 'is_array'));

        $out['kpis'][] = self::kpi('Custom modules', $m === null ? null : (string) ($m['count'] ?? 0));

        if ($rows !== []) {
            $out['lists'][] = self::block('Custom modules', null, array_map(static fn (array $r) => ['title' => (string) ($r['module_name'] ?? 'Module'), 'detail' => 'Shown under '.($r['display_under'] ?? '—'), 'value' => (string) ($r['module_type'] ?? '')], $rows));
        }

        return self::finish($out, [$m]);
    }

    private static function mobileApps(array $d): array
    {
        $a = $d['apps'] ?? null;
        $out = self::blank();
        $apps = array_values(array_filter((array) ($a['apps'] ?? []), 'is_array'));

        $out['kpis'][] = self::kpi('Mobile apps', $a === null ? null : (string) count($apps));
        $out['kpis'][] = self::kpi('Sections shown', $a === null ? null : (string) array_sum(array_column($apps, 'section_count')));

        if ($apps !== []) {
            $out['lists'][] = self::block('Apps', null, array_map(static fn (array $r) => ['title' => (string) ($r['app_label'] ?? $r['app'] ?? 'App'), 'detail' => '', 'value' => self::plural((int) ($r['section_count'] ?? 0), 'section')], $apps));
        }

        return self::finish($out, [$a]);
    }

    // ---- Hostel ----------------------------------------------------------------------------------------------------

    private static function hostel(array $d): array
    {
        $o = $d['occupancy'] ?? null;
        $sp = $d['space'] ?? null;
        $out = self::blank();
        $hostels = array_values(array_filter((array) ($o['hostels'] ?? []), 'is_array'));
        $rooms = array_sum(array_column($hostels, 'rooms'));
        $used = array_sum(array_column($hostels, 'rooms_occupied'));

        $out['kpis'][] = self::kpi('Hostels', $o === null ? null : (string) count($hostels));
        $out['kpis'][] = self::kpi('Rooms in use', $o === null ? null : $used.' of '.$rooms);
        $out['kpis'][] = self::kpi('Residents allocated', $o === null ? null : (string) array_sum(array_column($hostels, 'occupants_allocated')));
        $out['kpis'][] = self::kpi('Rooms with no one', $sp === null ? null : (string) ($sp['count'] ?? 0));

        foreach ($hostels as $h) {
            $total = (int) ($h['rooms'] ?? 0);

            if ($total > 0 && (int) ($h['rooms_occupied'] ?? 0) === 0) {
                $out['attention'][] = self::attn(sprintf('%s has no one allocated', $h['name'] ?? 'A hostel'), sprintf('All %d of its rooms are empty.', $total), 'Check whether it is still in use, and allocate residents or close it.', 'warning', '0', 'rooms in use');
            } elseif ($total > 0 && (int) ($h['rooms_unoccupied'] ?? 0) === 0) {
                $out['attention'][] = self::attn(sprintf('%s has no room left to allocate', $h['name'] ?? 'A hostel'), sprintf('All %d rooms have someone allocated.', $total), 'New hostel admissions here need another hostel or more rooms.', 'warning', (string) $total, 'rooms, all in use');
            }
        }

        if ($hostels !== []) {
            $out['lists'][] = self::block('Hostels', null, array_map(static fn (array $h) => [
                'title' => (string) ($h['name'] ?? 'Hostel'),
                'detail' => sprintf('%d of %d rooms in use', (int) ($h['rooms_occupied'] ?? 0), (int) ($h['rooms'] ?? 0)),
                'value' => self::plural((int) ($h['occupants_allocated'] ?? 0), 'resident'),
            ], $hostels));
        }

        return self::finish($out, [$o, $sp]);
    }

    // ---- Library ---------------------------------------------------------------------------------------------------

    private static function library(array $d): array
    {
        $c = $d['circulation'] ?? null;
        $cat = $d['catalogue'] ?? null;
        $out = self::blank();
        $overdue = (int) ($c['overdue'] ?? 0);
        $loans = array_values(array_filter((array) ($c['loans'] ?? []), static fn ($l) => is_array($l) && ($l['overdue'] ?? false)));
        usort($loans, static fn (array $a, array $b) => ($b['days_past_due'] ?? 0) <=> ($a['days_past_due'] ?? 0));
        $partial = $c !== null && $overdue > count($loans);

        $out['kpis'][] = self::kpi('Titles', $cat === null ? null : self::count((int) ($cat['titles_matched'] ?? $cat['count'] ?? 0)));
        $out['kpis'][] = self::kpi('Copies held', $cat === null ? null : self::count((int) ($cat['copies_held_in_this_institute'] ?? 0)));
        $out['kpis'][] = self::kpi('On loan now', $c === null ? null : (string) ($c['currently_out'] ?? 0));
        $out['kpis'][] = self::kpi('Overdue', $c === null ? null : (string) $overdue, null, $overdue > 0 ? 'danger' : 'good');

        if ($overdue > 0) {
            $longest = $loans === [] ? null : (int) ($loans[0]['days_past_due'] ?? 0);
            $out['attention'][] = self::attn(
                sprintf('%s overdue', self::plural($overdue, 'book is', 'books are')),
                $longest === null ? 'They are past their due date.' : sprintf('%s is %s days past due.', $partial ? 'The longest listed' : 'The longest', self::count($longest)),
                'Chase the longest-overdue books first.',
                $longest !== null && $longest >= 30 ? 'danger' : 'warning',
                (string) $overdue,
                'books overdue'
            );
        }

        if ($loans !== []) {
            $out['lists'][] = self::block('Overdue books, longest first', null, array_map(static fn (array $l) => [
                'title' => (string) ($l['book_title'] ?? 'Book'),
                'detail' => trim(($l['student_name'] ?? '').' · due '.self::day((string) ($l['due_on'] ?? '')), ' ·'),
                'value' => self::count((int) ($l['days_past_due'] ?? 0)).' days late',
            ], array_slice($loans, 0, 8)), true);
        }

        return self::finish($out, [$c, $cat]);
    }

    // ---- Transport -------------------------------------------------------------------------------------------------

    private static function transport(array $d): array
    {
        $v = $d['vehicles'] ?? null;
        $r = $d['routes'] ?? null;
        $a = $d['assignments'] ?? null;
        $out = self::blank();
        $vehicles = array_values(array_filter((array) ($v['vehicles'] ?? []), 'is_array'));
        $over = array_values(array_filter($vehicles, static fn (array $x) => $x['over_capacity'] ?? false));
        $idle = array_values(array_filter($vehicles, static fn (array $x) => (int) ($x['students_assigned_morning'] ?? 0) === 0 && (int) ($x['students_assigned_afternoon'] ?? 0) === 0));

        $out['kpis'][] = self::kpi('Vehicles', $v === null ? null : (string) ($v['count'] ?? count($vehicles)));
        $out['kpis'][] = self::kpi('Routes', $r === null ? null : (string) ($r['count'] ?? 0));
        $out['kpis'][] = self::kpi('Students on transport', $a === null ? null : self::count((int) ($a['count'] ?? 0)));
        $out['kpis'][] = self::kpi('Over capacity', $v === null ? null : (string) count($over), null, $over !== [] ? 'danger' : 'good');

        if ($over !== []) {
            $out['attention'][] = self::attn(
                sprintf('%s more students than seats', self::plural(count($over), 'vehicle carries', 'vehicles carry')),
                implode(', ', array_slice(array_map(static fn (array $x) => (string) ($x['title'] ?? 'A vehicle'), $over), 0, 5)).'.',
                'Move students to a vehicle with free seats, or add a vehicle on that route.',
                'danger',
                (string) count($over),
                'vehicles over capacity'
            );
        }

        if ($idle !== [] && $vehicles !== []) {
            $out['attention'][] = self::attn(
                sprintf('%s no student assigned', self::plural(count($idle), 'vehicle has', 'vehicles have')),
                implode(', ', array_slice(array_map(static fn (array $x) => (string) ($x['title'] ?? 'A vehicle'), $idle), 0, 5)).'.',
                'Check whether each is still needed on a route.',
                'neutral',
                (string) count($idle),
                'idle vehicles'
            );
        }

        if ($vehicles !== []) {
            usort($vehicles, static fn (array $x, array $y) => (($y['students_assigned_morning'] ?? 0) <=> ($x['students_assigned_morning'] ?? 0)));
            $out['lists'][] = self::block('Vehicles, fullest first', 'Morning shift: students against seats.', array_map(static fn (array $x) => [
                'title' => (string) ($x['title'] ?? 'Vehicle'),
                'detail' => trim(($x['vehicle_type'] ?? '').' · '.($x['shift'] ?? ''), ' ·'),
                'value' => sprintf('%d / %d', (int) ($x['students_assigned_morning'] ?? 0), (int) ($x['sitting_capacity'] ?? 0)),
            ], array_slice($vehicles, 0, 8)));
        }

        return self::finish($out, [$v, $r, $a]);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** @return array{kpis: array, attention: array, lists: array} */
    private static function blank(): array
    {
        return ['kpis' => [], 'attention' => [], 'lists' => []];
    }

    /**
     * Ranks the attention items (danger first) and says so when something could not be read, rather than leaving a
     * quiet dashboard to be read as "all fine".
     *
     * @param array{kpis: array, attention: array, lists: array} $out
     * @param array<int, array<string, mixed>|null> $sources
     * @return array{kpis: array, attention: array, lists: array, unreadable: int}
     */
    private static function finish(array $out, array $sources): array
    {
        $rank = ['danger' => 0, 'warning' => 1, 'neutral' => 2];
        usort($out['attention'], static fn (array $a, array $b) => ($rank[$a['tone']] ?? 3) <=> ($rank[$b['tone']] ?? 3));
        $out['attention'] = array_slice($out['attention'], 0, 4);
        $out['unreadable'] = count(array_filter($sources, static fn ($s) => $s === null));

        return $out;
    }

    /** @return array<string, mixed> A figure; a null value means "could not be read", which the page shows as such. */
    private static function kpi(string $label, ?string $value, ?string $hint = null, ?string $tone = null): array
    {
        return ['label' => $label, 'value' => $value, 'hint' => $hint, 'tone' => $tone];
    }

    /** @return array<string, string> */
    private static function attn(string $title, string $detail, string $do, string $tone, string $figure, string $figureLabel): array
    {
        return ['title' => $title, 'detail' => $detail, 'do' => $do, 'tone' => $tone, 'score' => 0, 'figure' => $figure, 'figure_label' => $figureLabel];
    }

    /**
     * @param array<int, array<string, string>> $rows
     * @return array<string, mixed>
     */
    private static function block(string $title, ?string $description, array $rows, bool $people = false): array
    {
        return ['title' => $title, 'description' => $description, 'rows' => array_values($rows), 'people' => $people];
    }

    private static function count(int $n): string
    {
        return number_format($n);
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    }

    private static function plural(int $n, string $one, ?string $many = null): string
    {
        return $n.' '.($n === 1 ? $one : ($many ?? $one.'s'));
    }

    private static function day(string $ymd): string
    {
        $t = strtotime($ymd);

        return $t === false ? $ymd : date('j M Y', $t);
    }
}
