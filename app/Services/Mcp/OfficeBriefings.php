<?php

namespace App\Services\Mcp;

use App\Services\Fees\FeesDashboardInsights;

/**
 * The answers to the questions the office modules suggest (Complaint, Circular, Front Desk, Visitor Management, Petty Cash, PTM,
 * Consent, Inward Outward), built from what each module's own read tools returned. Rules over figures; nothing is said that the
 * figures do not show. Pure functions of the tool results, so they are tested with invented figures.
 *
 * Same contract as `ModuleBriefings`, which delegates to this class for the topics listed here. Where a register cannot answer a
 * question (the outward register, front-desk enquiries) the answer says so rather than guessing.
 */
class OfficeBriefings
{
    use BriefingHelpers;

    /** topic => [module, primary tool, the question it answers, optional extra tools by name => [tool, arguments]]. */
    public const TOPICS = [
        'cmp_open' => ['complaint', 'complaints.list', 'Which complaints are still open?'],
        'cmp_group' => ['complaint', 'complaints.summary', 'Which group has the most complaints assigned to it?'],
        'cmp_total' => ['complaint', 'complaints.summary', 'How many complaints were raised this year?'],

        'circ_last' => ['circular', 'circulars.list', 'Which classes was the most recent circular sent to?'],
        'circ_types' => ['circular', 'circulars.list', 'How many circulars went out under each type?'],
        'circ_year' => ['circular', 'circulars.list', 'Which circulars have been published this year?'],

        'fd_noexit' => ['front_desk', 'front_desk.visits', 'Which front desk visits have no exit time recorded?'],
        'fd_meet' => ['front_desk', 'front_desk.visits', 'Which members of staff were visitors here to meet?'],
        'fd_enquiries' => ['front_desk', 'front_desk.visits', 'Which enquiries are still open?'],
        'fd_week' => ['front_desk', 'front_desk.visits', 'Who came to the front desk this week?'],
        'fd_today' => ['front_desk', 'front_desk.visits', "Summarise today's front desk activity."],

        'vis_noexit' => ['visitor_management', 'visitor.without_exit', 'Which visits have no exit time recorded?'],
        'vis_meet' => ['visitor_management', 'visitor.visits', 'Which members of staff were visitors here to meet?'],
        'vis_types' => ['visitor_management', 'visitor.visits', 'Which visitor types come most often?'],
        'vis_today' => ['visitor_management', 'visitor.visits', 'Who visited the school today?'],

        'pc_nobill' => ['petty_cash', 'petty_cash.transactions', 'Which petty cash spends have no bill attached?'],
        'pc_heads' => ['petty_cash', 'petty_cash.summary', 'Which heads account for the most petty cash spending?'],
        'pc_month' => ['petty_cash', 'petty_cash.summary', 'What has petty cash been spent on this month?'],

        'ptm_unmarked' => ['ptm', 'ptm.bookings', 'Which PTM bookings still have no attendance recorded?'],
        'ptm_last' => ['ptm', 'ptm.meetings', 'How many families booked the last PTM, and how many attended?'],
        'ptm_meetings' => ['ptm', 'ptm.meetings', 'Which parent-teacher meetings are scheduled?'],

        'con_waiting' => ['consent', 'consent.records', 'Which consents have no decision recorded yet?'],
        'con_accountable' => ['consent', 'consent.records', 'Which consents are marked accountable?'],
        'con_total' => ['consent', 'consent.summary', 'How many consents were raised this year?'],

        'io_nolocation' => ['inward_outward', 'inward.unfiled', 'Which inward records have no physical file location recorded?'],
        'io_noscan' => ['inward_outward', 'inward.unfiled', 'Which inward records have no scan attached?'],
        'io_dispatch' => ['inward_outward', 'inward.register', 'Which items are awaiting dispatch?'],
        'io_month' => ['inward_outward', 'inward.register', 'What was received in the inward register this month?'],
        'io_week' => ['inward_outward', 'inward.register', "Summarise this week's inward and outward register."],
    ];

    /**
     * The arguments the primary tool is asked for this topic.
     *
     * @return array<string, mixed>
     */
    public static function arguments(string $topic, string $question, string $today): array
    {
        $monthStart = date('Y-m-01', strtotime($today));
        $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($today)));

        return match ($topic) {
            'cmp_open' => ['state' => 'open', 'limit' => 50],
            'cmp_total', 'cmp_group' => [],
            'circ_year', 'circ_last' => ['limit' => 100],
            'circ_types' => ['limit' => 200],
            'fd_today' => ['from_date' => $today, 'to_date' => $today, 'limit' => 50],
            'fd_week' => ['from_date' => $weekStart, 'to_date' => $today, 'limit' => 100],
            'fd_enquiries' => ['limit' => 1],
            'fd_noexit', 'fd_meet' => ['limit' => 200],
            'vis_today' => ['from_date' => $today, 'to_date' => $today, 'limit' => 50],
            'vis_noexit' => ['limit' => 20],
            'vis_types', 'vis_meet' => ['limit' => 200],
            'pc_month' => ['from_date' => $monthStart, 'to_date' => $today],
            'pc_heads' => [],
            'pc_nobill' => ['without_bill_only' => true, 'limit' => 20],
            'ptm_meetings', 'ptm_last' => ['limit' => 50],
            'ptm_unmarked' => ['attended' => 'not_recorded', 'limit' => 30],
            'con_waiting' => ['decision' => 'awaiting', 'limit' => 30],
            'con_total' => [],
            'con_accountable' => ['limit' => 100],
            'io_week' => ['from_date' => $weekStart, 'to_date' => $today, 'limit' => 30],
            'io_month' => ['from_date' => $monthStart, 'to_date' => $today, 'limit' => 30],
            'io_dispatch' => ['limit' => 1],
            'io_nolocation' => ['gap' => 'file_location', 'limit' => 15],
            'io_noscan' => ['gap' => 'attachment', 'limit' => 15],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $p The primary tool's result.
     * @return array{headline: string, sections: array<int, array<string, mixed>>}
     */
    public static function build(string $topic, array $p, array $args = [], array $extra = [], ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        return match ($topic) {
            'cmp_open' => self::cmpOpen($p),
            'cmp_total' => self::cmpTotal($p),
            'cmp_group' => self::cmpGroup($p),
            'circ_year' => self::circYear($p),
            'circ_last' => self::circLast($p),
            'circ_types' => self::circTypes($p),
            'fd_today' => self::fdPeriod($p, 'today'),
            'fd_week' => self::fdPeriod($p, 'this week'),
            'fd_enquiries' => self::fdEnquiries(),
            'fd_noexit' => self::fdNoExit($p),
            'fd_meet' => self::fdMeet($p),
            'vis_today' => self::visToday($p),
            'vis_noexit' => self::visNoExit($p),
            'vis_types' => self::visTypes($p),
            'vis_meet' => self::fdMeet($p),
            'pc_month' => self::pcMonth($p, $today),
            'pc_heads' => self::pcHeads($p),
            'pc_nobill' => self::pcNoBill($p),
            'ptm_meetings' => self::ptmMeetings($p, $today),
            'ptm_last' => self::ptmLast($p, $today),
            'ptm_unmarked' => self::ptmUnmarked($p),
            'con_waiting' => self::conWaiting($p),
            'con_total' => self::conTotal($p),
            'con_accountable' => self::conAccountable($p),
            'io_week' => self::ioReceived($p, 'this week', true),
            'io_month' => self::ioReceived($p, 'this month', false),
            'io_dispatch' => self::ioDispatch(),
            'io_nolocation' => self::ioGap($p, 'file location', (int) ($p['missing_file_location'] ?? 0)),
            'io_noscan' => self::ioGap($p, 'scan or attachment', (int) ($p['missing_attachment'] ?? 0)),
            default => ['headline' => 'I do not have an answer for that on this page.', 'sections' => []],
        };
    }

    // ---- Complaint -------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function cmpOpen(array $p): array
    {
        $rows = array_values(array_filter((array) ($p['complaints'] ?? []), 'is_array'));
        $open = (int) ($p['open'] ?? count($rows));

        if ($open === 0) {
            return self::none('No complaint is open.');
        }

        usort($rows, static fn (array $a, array $b) => ($b['days_since_raised'] ?? 0) <=> ($a['days_since_raised'] ?? 0));
        $oldest = $rows === [] ? null : (int) ($rows[0]['days_since_raised'] ?? 0);

        return [
            'headline' => sprintf('%s still open%s.', self::plural($open, 'complaint is', 'complaints are'), $oldest === null ? '' : ", the oldest raised {$oldest} days ago"),
            'sections' => [
                ['kind' => 'records', 'title' => 'Open complaints, oldest first', 'items' => array_map(static fn (array $c) => self::item(
                    (string) ($c['title'] ?? 'Complaint'),
                    (int) ($c['days_since_raised'] ?? 0).' days',
                    ($c['days_since_raised'] ?? 0) >= 30 ? 'danger' : 'warning',
                    [trim('Raised by '.($c['raised_by'] ?? 'someone').' · '.self::day((string) ($c['complaint_date'] ?? '')), ' ·'), ! empty($c['status']) ? 'Status: '.$c['status'] : null]
                ), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Answer or close each one, oldest first. A complaint stays open until someone records it as closed.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function cmpTotal(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No complaint has been raised this academic year.');
        }

        return [
            'headline' => sprintf('%s raised this academic year: %d still open and %d closed.', self::plural($n, 'complaint was', 'complaints were'), (int) ($p['open'] ?? 0), (int) ($p['closed'] ?? 0)),
            'sections' => [['kind' => 'key_values', 'title' => 'Complaints this year', 'pairs' => ['Raised' => (string) $n, 'Still open' => (string) ((int) ($p['open'] ?? 0)), 'Closed' => (string) ((int) ($p['closed'] ?? 0))]]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function cmpGroup(array $p): array
    {
        $groups = array_values(array_filter((array) ($p['by_assigned_group'] ?? []), 'is_array'));
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No complaint has been raised this academic year, so none is assigned to a group.');
        }

        $assigned = array_values(array_filter($groups, static fn (array $g) => ! empty($g['user_group_id'])));

        if ($assigned === []) {
            return [
                'headline' => sprintf('No complaint is assigned to a group: all %d are unassigned.', $n),
                'sections' => [['kind' => 'text', 'title' => 'What to do', 'body' => 'Assign each complaint to the group that will answer it, so it has an owner.']],
            ];
        }

        usort($assigned, static fn (array $a, array $b) => ($b['complaints'] ?? 0) <=> ($a['complaints'] ?? 0));
        $unassigned = $n - array_sum(array_column($assigned, 'complaints'));

        return [
            'headline' => sprintf('Group %s has the most complaints assigned to it: %s.', $assigned[0]['user_group_id'], self::plural((int) $assigned[0]['complaints'], 'complaint')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Complaints by group', 'items' => array_map(static fn (array $g) => self::item('Group '.$g['user_group_id'], self::plural((int) $g['complaints'], 'complaint')), array_slice($assigned, 0, 8))],
                ...($unassigned > 0 ? [['kind' => 'text', 'title' => 'Not assigned', 'body' => self::plural($unassigned, 'complaint is', 'complaints are').' not assigned to any group.']] : []),
            ],
        ];
    }

    // ---- Circular --------------------------------------------------------------------------------------------------

    /** One circular per id, however many classes it went to. @return array<int, array<string, mixed>> */
    private static function circulars(array $p): array
    {
        $by = [];

        foreach ((array) ($p['circulars'] ?? []) as $r) {
            if (! is_array($r)) {
                continue;
            }

            // `circular_id` is one per class section the circular went to, so a circular is told apart by what it is.
            $id = ($r['title'] ?? '?').'|'.($r['circular_date'] ?? '').'|'.($r['circular_type'] ?? '');
            $by[$id] ??= ['id' => $id, 'title' => (string) ($r['title'] ?? 'Circular'), 'date' => (string) ($r['circular_date'] ?? ''), 'type' => (string) ($r['circular_type'] ?? ''), 'classes' => []];
            $label = trim(($r['standard_name'] ?? '').' '.($r['division_name'] ?? ''));

            if ($label !== '') {
                $by[$id]['classes'][$label] = true;
            }
        }

        usort($by, static fn (array $a, array $b) => strcmp($b['date'], $a['date']) ?: strcmp($b['id'], $a['id']));

        return $by;
    }

    /** @param array<string, mixed> $p */
    private static function circYear(array $p): array
    {
        $list = self::circulars($p);
        $n = (int) ($p['distinct_circulars'] ?? count($list));

        if ($n === 0) {
            return self::none('No circular has been published this academic year.');
        }

        return [
            'headline' => sprintf('%s published this academic year%s.', self::plural($n, 'circular was', 'circulars were'), $list === [] ? '' : ', the latest on '.self::day($list[0]['date'])),
            'sections' => [['kind' => 'records', 'title' => 'Circulars, latest first', 'items' => array_map(static fn (array $c) => self::item($c['title'], $c['type'] !== '' ? $c['type'] : null, 'neutral', [self::day($c['date']).' · sent to '.self::plural(count($c['classes']), 'class section')]), array_slice($list, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function circLast(array $p): array
    {
        $list = self::circulars($p);

        if ($list === []) {
            return self::none('No circular has been published this academic year, so there is no most recent one.');
        }

        $c = $list[0];
        $classes = array_keys($c['classes']);

        return [
            'headline' => sprintf('"%s" (%s) went to %s.', $c['title'], self::day($c['date']), $classes === [] ? 'no class recorded' : self::plural(count($classes), 'class section')),
            'sections' => $classes === [] ? [] : [['kind' => 'text', 'title' => 'Sent to', 'body' => implode(', ', array_slice($classes, 0, 30)).(count($classes) > 30 ? ', …' : '')]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function circTypes(array $p): array
    {
        $list = self::circulars($p);

        if ($list === []) {
            return self::none('No circular has been published this academic year.');
        }

        // One circular is one row per class section it went to, so each circular is counted once, under its type.
        $by = [];

        foreach ($list as $c) {
            $type = $c['type'] !== '' ? $c['type'] : 'Type not recorded';
            $by[$type] = ($by[$type] ?? 0) + 1;
        }

        arsort($by);
        $partial = (int) ($p['count'] ?? 0) > count((array) ($p['circulars'] ?? []));

        return [
            'headline' => sprintf('%s published across %s%s.', self::plural(count($list), 'circular was', 'circulars were'), self::plural(count($by), 'type'), $partial ? ' (among the most recent)' : ''),
            'sections' => [['kind' => 'records', 'title' => 'By type', 'items' => array_map(static fn (string $t, int $n) => self::item($t, self::plural($n, 'circular')), array_keys($by), array_values($by))]],
        ];
    }

    // ---- Front desk and visitors -----------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function fdPeriod(array $p, string $when): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none(sprintf('Nobody was recorded at the front desk %s.', $when));
        }

        $visits = array_values(array_filter((array) ($p['visits'] ?? []), 'is_array'));

        return [
            'headline' => sprintf('%s at the front desk %s; %d have no exit recorded.', self::plural($n, 'visit was recorded', 'visits were recorded'), $when, (int) ($p['no_exit_recorded'] ?? 0)),
            'sections' => [
                ['kind' => 'records', 'title' => 'Visits', 'items' => array_map(static fn (array $v) => self::item(
                    trim((string) ($v['student_name'] ?? '')) !== '' ? (string) $v['student_name'] : (string) ($v['visitor_type'] ?? 'Visitor'),
                    ($v['exit_recorded'] ?? false) ? null : 'No exit',
                    'warning',
                    [trim(($v['visitor_type'] ?? '').' · '.($v['title'] ?? '').' · '.self::day((string) ($v['date'] ?? '')), ' ·'), ! empty($v['in_time']) ? 'In '.substr((string) $v['in_time'], 0, 5).(! empty($v['out_time']) ? ', out '.substr((string) $v['out_time'], 0, 5) : '') : null]
                ), array_slice($visits, 0, 10))],
            ],
        ];
    }

    private static function fdEnquiries(): array
    {
        return [
            'headline' => 'The front desk register holds visits, not enquiries, so there is no list of open enquiries to give here.',
            'sections' => [['kind' => 'text', 'title' => 'Where enquiries are', 'body' => 'Admission enquiries are kept in the Admissions module, with their follow-up dates. Open that module, or ask "Which admission enquiries are still pending?" there.']],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function fdNoExit(array $p): array
    {
        $n = (int) ($p['no_exit_recorded'] ?? 0);

        if ($n === 0) {
            return self::none('Every front desk visit has an exit time recorded.');
        }

        $rows = array_values(array_filter((array) ($p['visits'] ?? []), static fn ($v) => is_array($v) && ! ($v['exit_recorded'] ?? false)));
        usort($rows, static fn (array $a, array $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

        return [
            'headline' => sprintf('%s no exit time recorded.', self::plural($n, 'front desk visit has', 'front desk visits have')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Visits with no exit, most recent first', 'items' => array_map(static fn (array $v) => self::item(
                    trim((string) ($v['student_name'] ?? '')) !== '' ? (string) $v['student_name'] : (string) ($v['visitor_type'] ?? 'Visitor'),
                    'No exit',
                    'warning',
                    [trim(($v['visitor_type'] ?? '').' · '.($v['title'] ?? '').' · '.self::day((string) ($v['date'] ?? '')), ' ·')]
                ), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Close these visits in the register, and record the exit time at the desk from now on.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function fdMeet(array $p): array
    {
        $visits = array_values(array_filter((array) ($p['visits'] ?? []), 'is_array'));
        $by = [];

        foreach ($visits as $v) {
            $who = trim((string) ($v['to_meet'] ?? ''));

            if ($who === '' && ! empty($v['staff_id'])) {
                $who = $v['staff_id'];
            }

            // The register stores who was asked for by id; an id with no name is said as exactly that.
            $who = $who !== '' && ctype_digit((string) $who) ? 'Staff member '.$who : (string) $who;

            if ($who !== '') {
                $by[$who] = ($by[$who] ?? 0) + 1;
            }
        }

        if ($by === []) {
            return self::none('No front desk visit records which staff member the visitor came to meet.');
        }

        arsort($by);
        $partial = (int) ($p['count'] ?? count($visits)) > count($visits);

        return [
            'headline' => sprintf('Visitors came to meet %s; "%s" most often (%s).', self::plural(count($by), 'staff member'), array_key_first($by), self::plural((int) reset($by), 'visit')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Staff visited', 'items' => array_map(static fn (string $w, int $n) => self::item($w, self::plural($n, 'visit')), array_keys(array_slice($by, 0, 8, true)), array_values(array_slice($by, 0, 8, true)))],
                ['kind' => 'text', 'title' => 'How this was worked out', 'body' => $partial ? sprintf('Counted over the %d most recent visits, not every visit.', count($visits)) : 'Counted over every visit recorded.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function visToday(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No visitor was recorded at the school today.');
        }

        $visits = array_values(array_filter((array) ($p['visits'] ?? []), 'is_array'));

        return [
            'headline' => sprintf('%s recorded today; %d have no exit yet.', self::plural($n, 'visitor was', 'visitors were'), (int) ($p['no_exit_recorded'] ?? 0)),
            'sections' => [['kind' => 'records', 'title' => 'Visitors today', 'items' => array_map(static fn (array $v) => self::item(
                (string) ($v['visitor_name'] ?? 'Visitor'),
                ($v['exit_recorded'] ?? false) ? null : 'Still in',
                'warning',
                [trim(($v['visitor_type'] ?? '').' · '.($v['purpose'] ?? ''), ' ·'), ! empty($v['in_time']) ? 'In '.substr((string) $v['in_time'], 0, 5).(! empty($v['out_time']) ? ', out '.substr((string) $v['out_time'], 0, 5) : '') : null]
            ), array_slice($visits, 0, 12))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function visNoExit(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('Every visit has an exit time recorded.');
        }

        $visits = array_values(array_filter((array) ($p['visits'] ?? []), 'is_array'));

        return [
            'headline' => sprintf('%s no exit time recorded.', self::plural($n, 'visit has', 'visits have')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Visits with no exit', 'items' => array_map(static fn (array $v) => self::item(
                    (string) ($v['visitor_name'] ?? 'Visitor'),
                    'No exit',
                    'warning',
                    [trim(($v['visitor_type'] ?? '').' · '.($v['purpose'] ?? ''), ' ·'), ! empty($v['meet_date']) && $v['meet_date'] !== '0000-00-00' ? 'Visited '.self::day((string) $v['meet_date']) : 'Visit date not recorded']
                ), array_slice($visits, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Close them out in the visitor register, and make recording the exit part of the gate routine.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function visTypes(array $p): array
    {
        $visits = array_values(array_filter((array) ($p['visits'] ?? []), 'is_array'));

        if ($visits === []) {
            return self::none('No visit has been recorded, so no visitor type stands out.');
        }

        $by = [];
        $unrecorded = 0;

        foreach ($visits as $v) {
            $type = trim((string) ($v['visitor_type'] ?? ''));

            if ($type === '') {
                $unrecorded++;

                continue;
            }

            $by[$type] = ($by[$type] ?? 0) + 1;
        }

        if ($by === []) {
            return self::none('No visit records a visitor type, so no type can be ranked.', 'Record the visitor type at the gate and this will show which come most often.');
        }

        arsort($by);
        $partial = (int) ($p['count'] ?? count($visits)) > count($visits);

        return [
            'headline' => sprintf('"%s" visitors come most often, %s%s%s.', array_key_first($by), self::plural((int) reset($by), 'visit'), $partial ? ' among the most recent' : '', $unrecorded > 0 ? sprintf('; %d visits have no type recorded', $unrecorded) : ''),
            'sections' => [
                ['kind' => 'records', 'title' => 'Visits by visitor type', 'items' => array_map(static fn (string $t, int $n) => self::item($t, self::plural($n, 'visit')), array_keys($by), array_values($by))],
                ['kind' => 'text', 'title' => 'How this was worked out', 'body' => $partial ? sprintf('Counted over the %d most recent visits, not every visit.', count($visits)) : 'Counted over every visit recorded.'],
            ],
        ];
    }

    // ---- Petty cash ------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function pcMonth(array $p, string $today): array
    {
        $month = date('F Y', strtotime($today));
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none(sprintf('No petty cash has been spent in %s so far.', $month));
        }

        $heads = self::heads($p);

        return [
            'headline' => sprintf('%s spent on %s in %s, %s.', FeesDashboardInsights::rupees((float) ($p['total_amount'] ?? 0)), self::plural($n, 'transaction'), $month, $heads === [] ? 'no head recorded' : 'most of it on '.$heads[0]['head']),
            'sections' => [
                ['kind' => 'records', 'title' => 'Spent on', 'items' => array_map(static fn (array $h) => self::item($h['head'], FeesDashboardInsights::rupees($h['amount']), 'neutral', [self::plural($h['transactions'], 'transaction')]), array_slice($heads, 0, 8))],
                ['kind' => 'key_values', 'title' => 'This month', 'pairs' => ['Total spent' => FeesDashboardInsights::rupees((float) ($p['total_amount'] ?? 0)), 'Transactions' => (string) $n, 'Without a bill' => (string) ((int) ($p['without_bill'] ?? 0))]],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function pcHeads(array $p): array
    {
        $heads = self::heads($p);
        $total = (float) ($p['total_amount'] ?? 0);

        if ($heads === []) {
            return self::none('No petty cash has been spent this academic year.');
        }

        return [
            'headline' => sprintf('%s accounts for the most petty cash: %s of %s%s.', $heads[0]['head'], FeesDashboardInsights::rupees($heads[0]['amount']), FeesDashboardInsights::rupees($total), $total > 0 ? ' ('.self::num($heads[0]['amount'] / $total * 100).'%)' : ''),
            'sections' => [['kind' => 'records', 'title' => 'Spending by head, largest first', 'items' => array_map(static fn (array $h) => self::item($h['head'], FeesDashboardInsights::rupees($h['amount']), 'neutral', [self::plural($h['transactions'], 'transaction').($total > 0 ? ' · '.self::num($h['amount'] / $total * 100).'% of the total' : '')]), array_slice($heads, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function pcNoBill(array $p): array
    {
        $n = (int) ($p['without_bill'] ?? 0);

        if ($n === 0) {
            return self::none('Every petty cash spend has a bill attached.');
        }

        $rows = array_values(array_filter((array) ($p['transactions'] ?? []), static fn ($t) => is_array($t) && ! ($t['bill_attached'] ?? false)));

        return [
            'headline' => sprintf('%s no bill attached.', self::plural($n, 'spend has', 'spends have')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Spends with no bill', 'items' => array_map(static fn (array $t) => self::item((string) ($t['head'] ?? 'Head'), FeesDashboardInsights::rupees((float) ($t['amount'] ?? 0)), 'warning', [trim(self::day((string) ($t['recorded_on'] ?? '')).' · entered by '.($t['entered_by'] ?? 'someone'), ' ·'), (string) ($t['description'] ?? '')]), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Ask for the missing bills, and require one for each new entry; spending with no bill cannot be checked at audit.'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array<int, array{head: string, amount: float, transactions: int}>
     */
    private static function heads(array $p): array
    {
        $heads = array_map(static fn (array $h) => ['head' => (string) ($h['head'] ?? 'Head'), 'amount' => (float) ($h['amount'] ?? 0), 'transactions' => (int) ($h['transactions'] ?? 0)], array_values(array_filter((array) ($p['by_head'] ?? []), 'is_array')));
        usort($heads, static fn (array $a, array $b) => $b['amount'] <=> $a['amount']);

        return $heads;
    }

    // ---- PTM -------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function ptmMeetings(array $p, string $today): array
    {
        $meetings = array_values(array_filter((array) ($p['meetings'] ?? []), 'is_array'));

        if ($meetings === []) {
            return self::none('No parent-teacher meeting is set up for this academic year.');
        }

        $upcoming = array_values(array_filter($meetings, static fn (array $m) => (string) ($m['ptm_date'] ?? '') >= $today));
        usort($meetings, static fn (array $a, array $b) => strcmp((string) ($b['ptm_date'] ?? ''), (string) ($a['ptm_date'] ?? '')));

        return [
            'headline' => $upcoming === []
                ? sprintf('%s set up this year, none still to come.', self::plural(count($meetings), 'meeting is', 'meetings are'))
                : sprintf('%s still to come, of %d set up this year.', self::plural(count($upcoming), 'meeting is', 'meetings are'), count($meetings)),
            'sections' => [['kind' => 'records', 'title' => 'Meetings, latest first', 'items' => array_map(static fn (array $m) => self::item(
                (string) ($m['title'] ?? 'Meeting'),
                (string) ($m['ptm_date'] ?? '') >= $today ? 'Upcoming' : 'Held',
                'neutral',
                [self::day((string) ($m['ptm_date'] ?? '')).(! empty($m['from_time']) ? ' · '.substr((string) $m['from_time'], 0, 5).'–'.substr((string) ($m['to_time'] ?? ''), 0, 5) : '').' · Class '.($m['standard_name'] ?? '?').' '.($m['division_name'] ?? ''), (int) ($m['students_booked'] ?? 0).' booked']
            ), array_slice($meetings, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function ptmLast(array $p, string $today): array
    {
        $meetings = array_values(array_filter((array) ($p['meetings'] ?? []), 'is_array'));

        if ($meetings === []) {
            return self::none('No parent-teacher meeting is set up for this academic year.');
        }

        $held = array_values(array_filter($meetings, static fn (array $m) => (string) ($m['ptm_date'] ?? '') <= $today));
        $pool = $held !== [] ? $held : $meetings;
        usort($pool, static fn (array $a, array $b) => strcmp((string) ($b['ptm_date'] ?? ''), (string) ($a['ptm_date'] ?? '')));
        $m = $pool[0];
        $booked = (int) ($m['students_booked'] ?? 0);
        $came = (int) ($m['attended'] ?? 0);

        return [
            'headline' => sprintf('"%s" (%s): %s booked, %d attended%s.', $m['title'] ?? 'Meeting', self::day((string) ($m['ptm_date'] ?? '')), self::plural($booked, 'family', 'families'), $came, (int) ($m['attendance_not_recorded'] ?? 0) > 0 ? sprintf(', and attendance is not recorded for %d', (int) $m['attendance_not_recorded']) : ''),
            'sections' => [['kind' => 'key_values', 'title' => 'The last meeting', 'pairs' => [
                'Booked' => (string) $booked, 'Attended' => (string) $came, 'Did not attend' => (string) ((int) ($m['did_not_attend'] ?? 0)), 'Attendance not recorded' => (string) ((int) ($m['attendance_not_recorded'] ?? 0)),
            ]]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function ptmUnmarked(array $p): array
    {
        $n = (int) ($p['attendance_not_recorded'] ?? $p['count'] ?? 0);

        if ($n === 0) {
            return self::none('Every PTM booking has its attendance recorded.');
        }

        $rows = array_values(array_filter((array) ($p['bookings'] ?? []), 'is_array'));

        return [
            'headline' => sprintf('%s still no attendance recorded.', self::plural($n, 'PTM booking has', 'PTM bookings have')),
            'sections' => $rows === [] ? [] : [['kind' => 'records', 'title' => 'Bookings to mark', 'items' => array_map(static fn (array $b) => self::item(
                (string) ($b['student_name'] ?? $b['title'] ?? 'Booking'),
                'Not marked',
                'warning',
                [trim(($b['meeting_title'] ?? $b['title'] ?? '').' · '.self::day((string) ($b['ptm_date'] ?? '')), ' ·')]
            ), array_slice($rows, 0, 10))]],
        ];
    }

    // ---- Consent ---------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function conWaiting(array $p): array
    {
        $n = (int) ($p['awaiting_decision'] ?? 0);

        if ($n === 0) {
            return self::none('Every consent has a decision recorded.');
        }

        $rows = array_values(array_filter((array) ($p['consents'] ?? []), static fn ($c) => is_array($c) && ! ($c['decision_recorded'] ?? false)));

        return [
            'headline' => sprintf('%s no decision recorded yet.', self::plural($n, 'consent has', 'consents have')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Waiting for a decision', 'items' => array_map(static fn (array $c) => self::item((string) ($c['title'] ?? 'Consent'), 'No decision', 'warning', [trim((string) ($c['student_name'] ?? '').' · Class '.($c['standard_name'] ?? '?').' '.($c['division_name'] ?? '').' · asked '.self::day((string) ($c['consent_date'] ?? '')), ' ·')]), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Remind the families who have not answered. Until they do, the school cannot go ahead with whatever was asked.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function conTotal(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No consent has been raised this academic year.');
        }

        return [
            'headline' => sprintf('%s raised this academic year: %d awaiting a decision and %d decided.', self::plural($n, 'consent was', 'consents were'), (int) ($p['awaiting_decision'] ?? 0), (int) ($p['decision_recorded'] ?? 0)),
            'sections' => [['kind' => 'key_values', 'title' => 'Consents this year', 'pairs' => ['Raised' => (string) $n, 'Awaiting a decision' => (string) ((int) ($p['awaiting_decision'] ?? 0)), 'Decision recorded' => (string) ((int) ($p['decision_recorded'] ?? 0))]]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function conAccountable(array $p): array
    {
        $rows = array_values(array_filter((array) ($p['consents'] ?? []), static fn ($c) => is_array($c) && stripos((string) ($c['accountable_status'] ?? ''), 'accountable') !== false && stripos((string) ($c['accountable_status'] ?? ''), 'not') === false));

        if ($rows === []) {
            return self::none('No consent is marked accountable.');
        }

        $partial = (int) ($p['count'] ?? count($rows)) > count((array) ($p['consents'] ?? []));

        return [
            'headline' => sprintf('%s marked accountable%s.', self::plural(count($rows), 'consent is', 'consents are'), $partial ? ' among those listed' : ''),
            'sections' => [['kind' => 'records', 'title' => 'Accountable consents', 'items' => array_map(static fn (array $c) => self::item((string) ($c['title'] ?? 'Consent'), 'Accountable', 'neutral', [trim((string) ($c['student_name'] ?? '').' · '.($c['decision_state'] ?? ''), ' ·'), isset($c['amount']) && $c['amount'] !== null ? 'Amount '.FeesDashboardInsights::rupees((float) $c['amount']) : null]), array_slice($rows, 0, 10))]],
        ];
    }

    // ---- Inward register -------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function ioReceived(array $p, string $when, bool $withOutwardNote): array
    {
        $n = (int) ($p['count'] ?? 0);
        $rows = array_values(array_filter((array) ($p['records'] ?? []), 'is_array'));
        $note = ['kind' => 'text', 'title' => 'Outward register', 'body' => 'Only the inward register is available to the assistant, so what was sent out is not counted here.'];

        if ($n === 0) {
            return ['headline' => sprintf('Nothing was received in the inward register %s.', $when), 'sections' => $withOutwardNote ? [$note] : []];
        }

        return [
            'headline' => sprintf('%s received in the inward register %s.', self::plural($n, 'document was', 'documents were'), $when),
            'sections' => array_values(array_filter([
                ['kind' => 'records', 'title' => 'Received', 'items' => array_map(static fn (array $r) => self::item((string) ($r['title'] ?? 'Document'), null, 'neutral', [trim(($r['place'] ?? '').' · '.self::day((string) ($r['inward_date'] ?? '')), ' ·'), ! empty($r['file_location']) ? 'Filed at '.$r['file_location'] : 'No file location recorded']), array_slice($rows, 0, 10))],
                $withOutwardNote ? $note : null,
            ])),
        ];
    }

    private static function ioDispatch(): array
    {
        return [
            'headline' => 'The outward (dispatch) register is not available to the assistant, so there is no list of items awaiting dispatch to give here.',
            'sections' => [['kind' => 'text', 'title' => 'What is available', 'body' => 'The inward register can be read: what was received, which records have no file location, and which have no scan.']],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function ioGap(array $p, string $what, int $n): array
    {
        if ($n === 0) {
            return self::none(sprintf('Every inward record has a %s recorded.', $what));
        }

        $rows = array_values(array_filter((array) ($p['records'] ?? []), 'is_array'));
        usort($rows, static fn (array $a, array $b) => ($b['days_since_received'] ?? 0) <=> ($a['days_since_received'] ?? 0));

        return [
            'headline' => sprintf('%s no %s recorded.', self::plural($n, 'inward record has', 'inward records have'), $what),
            'sections' => [
                ['kind' => 'records', 'title' => 'Oldest first', 'items' => array_map(static fn (array $r) => self::item((string) ($r['title'] ?? 'Document'), isset($r['days_since_received']) ? number_format((int) $r['days_since_received']).' days' : null, 'warning', [trim(($r['place'] ?? '').' · received '.self::day((string) ($r['inward_date'] ?? '')), ' ·')]), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => sprintf('Record the %s for each, starting with the oldest, so the document can be found when it is asked for.', $what)],
            ],
        ];
    }
}
