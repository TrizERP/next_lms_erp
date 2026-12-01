<?php

namespace App\Services\Mcp;

/**
 * The answers to the questions the student-service and staff-work modules suggest (Student Medical, Task Management, Parent
 * Communication, Certificate, Student Request, ID cards, Interactions, Engagement), built from what each module's own read tools
 * returned. Rules over figures; nothing is said that the figures do not show. Pure functions of the tool results.
 *
 * Same contract as `ModuleBriefings`, which delegates to this class for the topics listed here. A question that names someone or a
 * class ("What tasks are assigned to Rahul?") carries what it names in `$args` under a key that is not a tool argument (`person`,
 * `class`); with none named the answer asks for it instead of guessing.
 */
class ServiceBriefings
{
    use BriefingHelpers;

    /** topic => [module, primary tool, the question it answers, optional extra tools by name => [tool, arguments]]. */
    public const TOPICS = [
        'med_open' => ['student_medical', 'student_medical.visits', 'Which infirmary cases are still open?'],
        'med_vacc' => ['student_medical', 'student_medical.vaccinations', 'What vaccinations have been recorded this year?'],
        'med_month' => ['student_medical', 'student_medical.visits', 'How many students were seen in the infirmary this month?'],

        'task_overdue' => ['task_management', 'tasks.overdue', 'Which tasks are overdue?'],
        'task_person' => ['task_management', 'tasks.list', 'What tasks are assigned to this person?'],
        'task_status' => ['task_management', 'tasks.list', 'How many tasks are finished and how many are still open?'],

        'pcm_oldest' => ['parent_communication', 'parent_communication.messages', 'What is the oldest message still waiting for a reply?'],
        'pcm_unanswered' => ['parent_communication', 'parent_communication.messages', 'Which messages from parents have not been answered?'],
        'pcm_month' => ['parent_communication', 'parent_communication.summary', 'How many messages did parents send this month?'],

        'cert_tc' => ['certificate', 'certificate.issued', 'How many transfer certificates were issued this term?'],
        'cert_types' => ['certificate', 'certificate.templates', 'What certificate types can this school issue?'],
        'cert_issued' => ['certificate', 'certificate.issued', 'Which certificates have been issued this year?'],

        'sr_decided' => ['student_request', 'student_requests.list', 'Which requests were approved or rejected this year?'],
        'sr_types' => ['student_request', 'student_requests.types', 'What kinds of student request can families raise here?'],
        'sr_pending' => ['student_request', 'student_requests.list', 'Which student requests are still pending?'],

        'sic_photo' => ['student_icard', 'student_icard.roster', 'Which students are missing a photo for their identity card?'],
        'sic_ready' => ['student_icard', 'student_icard.roster', 'How many cards are ready to print for this class?'],
        'sic_bus' => ['student_icard', 'student_icard.roster', 'Which students have a bus and stop recorded for their card?'],

        'uic_photo' => ['user_icard', 'user_icard.roster', 'Which staff are missing a photograph for their card?'],
        'uic_ready' => ['user_icard', 'user_icard.roster', 'How many staff cards are ready to print?'],
        'uic_empno' => ['user_icard', 'user_icard.roster', 'Which staff have no employee number recorded?'],

        'int_followups' => ['interactions', 'interactions.summary', 'Which follow-ups are still open?'],
        'int_month' => ['interactions', 'interactions.summary', 'Summarise this month\'s interactions by type.'],
        'int_recent' => ['interactions', 'interactions.list', 'Show recent interactions this week.'],

        'eng_class' => ['engagement', 'engagement.students_needing_attention', 'Summarise engagement for this class.'],
        'eng_followup' => ['engagement', 'engagement.students_needing_attention', 'Which students need an engagement follow-up?'],
        'eng_low' => ['engagement', 'engagement.students_needing_attention', 'Which students have low engagement this month?'],
    ];

    /**
     * The arguments the primary tool is asked for this topic. `$class` is a standard id the flow resolved from the question, or null.
     *
     * @return array<string, mixed>
     */
    public static function arguments(string $topic, string $question, string $today, ?int $standardId = null): array
    {
        $monthStart = date('Y-m-01', strtotime($today));
        $class = $standardId === null ? [] : ['standard_id' => $standardId];

        return match ($topic) {
            'med_open' => ['open_only' => true, 'limit' => 20],
            'med_vacc' => ['limit' => 200],
            'med_month' => ['from_date' => $monthStart, 'to_date' => $today, 'limit' => 200],
            'task_overdue' => ['limit' => 20],
            'task_person' => ['limit' => 200],
            'task_status' => ['limit' => 1],
            'pcm_unanswered' => ['state' => 'unanswered', 'limit' => 20],
            'pcm_oldest' => ['state' => 'unanswered', 'limit' => 200],
            'pcm_month' => ['from_date' => $monthStart, 'to_date' => $today],
            'cert_tc', 'cert_issued' => ['limit' => 200],
            'cert_types' => ['limit' => 50],
            'sr_decided' => ['limit' => 200],
            'sr_types' => ['limit' => 50],
            'sr_pending' => ['only_pending' => true, 'limit' => 20],
            'sic_photo', 'sic_ready' => $class + ['limit' => 200],
            'sic_bus' => $class + ['with_transport' => true, 'limit' => 20],
            'uic_photo' => ['missing_photo_only' => true, 'limit' => 20],
            'uic_ready' => ['limit' => 1],
            'uic_empno' => ['limit' => 200],
            'int_followups', 'int_month' => ['days_back' => 30],
            'int_recent' => ['limit' => 50],
            'eng_class', 'eng_followup', 'eng_low' => $class + ['days_back' => 30, 'limit' => 20],
            default => [],
        };
    }

    /** Who a sentence names after "assigned to" / "tasks for" ("What tasks are assigned to Rahul?"), or null for "this person". */
    public static function personIn(string $question): ?string
    {
        if (preg_match('/\b(?:assigned to|belonging to|tasks? for|allocated to)\s+(?:the\s+)?(?:person\s+)?["“\']?([^"”\'?]+?)["”\']?\s*\??$/iu', trim($question), $m) !== 1) {
            return null;
        }

        $name = trim($m[1]);

        return $name === '' || preg_match('/^(this|that|a|an|the|each|every|any|one|me|him|her|them)(\s+(person|one|user))?$/i', $name) === 1 ? null : $name;
    }

    /**
     * @param array<string, mixed> $p The primary tool's result.
     * @param array<string, mixed> $args The tool's arguments plus what the question named (`person`, `class`).
     * @return array{headline: string, sections: array<int, array<string, mixed>>}
     */
    public static function build(string $topic, array $p, array $args = [], array $extra = [], ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        // A standard called just "6" reads as "Class 6"; one with a fuller name ("CBSE-8") is left as it is.
        if (isset($args['class']) && preg_match('/^\d+$/', trim((string) $args['class'])) === 1) {
            $args['class'] = 'Class '.trim((string) $args['class']);
        }

        return match ($topic) {
            'med_open' => self::medOpen($p, $today),
            'med_vacc' => self::medVacc($p),
            'med_month' => self::medMonth($p, $today),
            'task_overdue' => self::taskOverdue($p),
            'task_person' => self::taskPerson($p, (string) ($args['person'] ?? '')),
            'task_status' => self::taskStatus($p),
            'pcm_unanswered' => self::pcmUnanswered($p),
            'pcm_oldest' => self::pcmOldest($p, $today),
            'pcm_month' => self::pcmMonth($p, $today),
            'cert_tc' => self::certTc($p),
            'cert_types' => self::certTypes($p),
            'cert_issued' => self::certIssued($p),
            'sr_decided' => self::srDecided($p),
            'sr_types' => self::srTypes($p),
            'sr_pending' => self::srPending($p, $today),
            'sic_photo' => self::sicPhoto($p, (string) ($args['class'] ?? '')),
            'sic_ready' => self::sicReady($p, (string) ($args['class'] ?? '')),
            'sic_bus' => self::sicBus($p),
            'uic_photo' => self::uicPhoto($p),
            'uic_ready' => self::uicReady($p),
            'uic_empno' => self::uicEmpNo($p),
            'int_followups' => self::intFollowups($p),
            'int_month' => self::intMonth($p),
            'int_recent' => self::intRecent($p, $today),
            'eng_class' => self::engClass($p, (string) ($args['class'] ?? '')),
            'eng_followup', 'eng_low' => self::engLow($p),
            default => ['headline' => 'I do not have an answer for that on this page.', 'sections' => []],
        };
    }

    // ---- Student medical -------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function medOpen(array $p, string $today): array
    {
        $open = (int) ($p['open_cases'] ?? 0);

        if ($open === 0) {
            return self::none('No infirmary case is open.');
        }

        $rows = self::rows($p, 'visits');
        usort($rows, static fn (array $a, array $b) => strcmp((string) ($a['visit_date'] ?? ''), (string) ($b['visit_date'] ?? '')));

        return [
            'headline' => sprintf('%s still open.', self::plural($open, 'infirmary case is', 'infirmary cases are')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Open cases, oldest first', 'items' => array_map(static fn (array $v) => self::item(
                    (string) ($v['student_name'] ?? 'Student'),
                    ! empty($v['visit_date']) ? self::days((string) $v['visit_date'], $today).' open' : null,
                    'warning',
                    [trim('Class '.($v['standard_name'] ?? '?').' '.($v['division_name'] ?? '').' · case '.($v['case_no'] ?? '').' · seen '.self::day((string) ($v['visit_date'] ?? '')), ' ·')]
                ), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => ($p['clinical_detail_included'] ?? true) ? 'Open means no closing date is recorded.' : 'Open means no closing date is recorded. Symptoms and treatment are clinical detail and are not shown in this answer.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function medVacc(array $p): array
    {
        $rows = self::rows($p, 'vaccinations');
        $n = (int) ($p['count'] ?? count($rows));

        if ($n === 0) {
            return self::none('No vaccination has been recorded this academic year.');
        }

        $by = [];

        foreach ($rows as $r) {
            $type = trim((string) ($r['vaccination_type'] ?? '')) ?: 'Type not recorded';
            $by[$type] = ($by[$type] ?? 0) + 1;
        }

        arsort($by);
        $partial = $n > count($rows);

        return [
            'headline' => sprintf('%s recorded this academic year%s.', self::plural($n, 'vaccination was', 'vaccinations were'), $partial ? '' : sprintf(', across %s', self::plural(count($by), 'vaccine type'))),
            'sections' => [
                ['kind' => 'records', 'title' => 'By vaccine', 'items' => array_map(static fn (string $t, int $c) => self::item($t, self::plural($c, 'dose')), array_keys($by), array_values($by))],
                ...($partial ? [['kind' => 'text', 'title' => 'How this was worked out', 'body' => sprintf('Counted over the %d most recent records, not every one.', count($rows))]] : []),
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function medMonth(array $p, string $today): array
    {
        $month = date('F Y', strtotime($today));
        $visits = (int) ($p['count'] ?? 0);

        if ($visits === 0) {
            return self::none(sprintf('No student was seen in the infirmary in %s so far.', $month));
        }

        $rows = self::rows($p, 'visits');
        $students = count(array_unique(array_filter(array_map(static fn (array $r) => $r['student_id'] ?? null, $rows))));
        $partial = $visits > count($rows);

        return [
            'headline' => $partial
                ? sprintf('%s recorded in the infirmary in %s.', self::plural($visits, 'visit was', 'visits were'), $month)
                : sprintf('%s seen in the infirmary in %s, in %s.', self::plural($students, 'student was', 'students were'), $month, self::plural($visits, 'visit')),
            'sections' => [['kind' => 'key_values', 'title' => $month, 'pairs' => array_filter([
                'Visits' => (string) $visits,
                'Students seen' => $partial ? null : (string) $students,
                'Cases still open' => (string) ((int) ($p['open_cases'] ?? 0)),
            ], static fn ($v) => $v !== null)]],
        ];
    }

    // ---- Task management -------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function taskOverdue(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No task is overdue.');
        }

        $rows = self::rows($p, 'tasks');
        usort($rows, static fn (array $a, array $b) => ($b['days_past_date'] ?? 0) <=> ($a['days_past_date'] ?? 0));
        $longest = $rows === [] ? null : (int) ($rows[0]['days_past_date'] ?? 0);

        return [
            'headline' => sprintf('%s overdue%s.', self::plural($n, 'task is', 'tasks are'), $longest === null ? '' : sprintf(', the %s %s days past its date', $n > count($rows) ? 'longest listed is' : 'longest is', number_format($longest))),
            'sections' => [
                ['kind' => 'records', 'title' => 'Overdue tasks, longest first', 'items' => array_map(static fn (array $t) => self::item(
                    (string) ($t['title'] ?? 'Task'),
                    number_format((int) ($t['days_past_date'] ?? 0)).' days',
                    ($t['days_past_date'] ?? 0) >= 30 ? 'danger' : 'warning',
                    [trim('Assigned to '.($t['assigned_to'] ?? 'no one').' · due '.self::day((string) ($t['task_date'] ?? '')), ' ·')]
                ), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Ask each owner for a new date or close the task, longest overdue first.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function taskPerson(array $p, string $person): array
    {
        if ($person === '') {
            // No one named: who holds the open tasks, most first, with a hint for asking about one of them.
            $open = array_values(array_filter(self::rows($p, 'tasks'), static fn (array $t) => ($t['status_normalised'] ?? '') !== 'complete'));
            $by = [];

            foreach ($open as $t) {
                $who = trim((string) ($t['assigned_to'] ?? '')) ?: 'No one assigned';
                $by[$who]['open'] = ($by[$who]['open'] ?? 0) + 1;
                $by[$who]['late'] = ($by[$who]['late'] ?? 0) + (($t['overdue'] ?? false) ? 1 : 0);
            }

            if ($by === []) {
                return self::none('No open task is assigned to anyone.');
            }

            uasort($by, static fn (array $a, array $b) => $b['open'] <=> $a['open']);

            return [
                'headline' => sprintf('%s open across %s. Name one, for example "What tasks are assigned to %s?", to see theirs.', self::plural(count($open), 'task is', 'tasks are'), self::plural(count($by), 'person', 'people'), (string) (array_key_first(array_filter($by, static fn ($v, $k) => $k !== 'No one assigned', ARRAY_FILTER_USE_BOTH)) ?? array_key_first($by))),
                'sections' => [['kind' => 'records', 'title' => 'Open tasks by person, most first', 'items' => array_map(static fn (string $who, array $v) => self::item($who, self::plural($v['open'], 'open task'), $v['late'] > 0 ? 'warning' : 'neutral', [$v['late'] > 0 ? $v['late'].' overdue' : 'None overdue']), array_slice(array_keys($by), 0, 10), array_slice(array_values($by), 0, 10))]],
            ];
        }

        $mine = array_values(array_filter(self::rows($p, 'tasks'), static fn (array $t) => stripos((string) ($t['assigned_to'] ?? ''), $person) !== false));
        $partial = (int) ($p['count'] ?? 0) > count(self::rows($p, 'tasks'));

        if ($mine === []) {
            return self::none(sprintf('No task assigned to anyone matching "%s" was found%s.', $person, $partial ? ' among the tasks listed' : ''));
        }

        $open = array_values(array_filter($mine, static fn (array $t) => ! ($t['status_normalised'] ?? '') || ($t['status_normalised'] ?? '') !== 'complete'));
        $late = count(array_filter($open, static fn (array $t) => $t['overdue'] ?? false));

        return [
            'headline' => sprintf('%s has %s: %d open (%d overdue) and %d complete%s.', $person, self::plural(count($mine), 'task'), count($open), $late, count($mine) - count($open), $partial ? ', among the tasks listed' : ''),
            'sections' => [['kind' => 'records', 'title' => 'Open tasks', 'items' => array_map(static fn (array $t) => self::item(
                (string) ($t['title'] ?? 'Task'),
                ($t['overdue'] ?? false) ? number_format((int) ($t['days_past_date'] ?? 0)).' days late' : null,
                'warning',
                ['Due '.self::day((string) ($t['task_date'] ?? ''))]
            ), array_slice($open, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function taskStatus(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No task has been recorded this academic year.');
        }

        $open = (int) ($p['open'] ?? 0);
        $late = (int) ($p['overdue'] ?? 0);

        return [
            'headline' => sprintf('%d tasks are complete and %d are still open%s.', (int) ($p['complete'] ?? 0), $open, $late > 0 ? sprintf(' (%d of them overdue)', $late) : ''),
            'sections' => [['kind' => 'key_values', 'title' => 'Tasks this year', 'pairs' => ['Recorded' => (string) $n, 'Complete' => (string) ((int) ($p['complete'] ?? 0)), 'Still open' => (string) $open, 'Overdue' => (string) $late]]],
        ];
    }

    // ---- Parent communication --------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function pcmUnanswered(array $p): array
    {
        $n = (int) ($p['unanswered'] ?? $p['count'] ?? 0);

        if ($n === 0) {
            return self::none('Every message from a parent has been answered.');
        }

        $rows = self::rows($p, 'messages');
        usort($rows, static fn (array $a, array $b) => ($b['days_since_received'] ?? 0) <=> ($a['days_since_received'] ?? 0));
        $oldest = $rows === [] ? null : (int) ($rows[0]['days_since_received'] ?? 0);

        return [
            'headline' => sprintf('%s not been answered%s.', self::plural($n, 'message from a parent has', 'messages from parents have'), $oldest === null ? '' : ', the oldest waiting '.number_format($oldest).' days'),
            'sections' => [
                ['kind' => 'records', 'title' => 'Waiting for a reply, oldest first', 'items' => array_map(static fn (array $m) => self::item(
                    (string) ($m['student_name'] ?? 'A parent'),
                    isset($m['days_since_received']) ? number_format((int) $m['days_since_received']).' days' : null,
                    ($m['days_since_received'] ?? 0) >= 7 ? 'danger' : 'warning',
                    [trim((string) ($m['title'] ?? '').' · received '.self::day((string) ($m['received_on'] ?? '')), ' ·')]
                ), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Reply to the oldest first. The text of each message is not repeated here.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function pcmOldest(array $p, string $today): array
    {
        $rows = self::rows($p, 'messages');

        if ($rows === [] || (int) ($p['unanswered'] ?? count($rows)) === 0) {
            return self::none('No message is waiting for a reply.');
        }

        usort($rows, static fn (array $a, array $b) => strcmp((string) ($a['received_on'] ?? ''), (string) ($b['received_on'] ?? '')));
        $m = $rows[0];
        $partial = (int) ($p['unanswered'] ?? count($rows)) > count($rows);

        return [
            'headline' => sprintf('The oldest message%s waiting for a reply is from the parent of %s, received %s (%s ago).', $partial ? ' listed' : '', $m['student_name'] ?? 'a student', self::day((string) ($m['received_on'] ?? '')), self::days((string) ($m['received_on'] ?? ''), $today)),
            'sections' => [['kind' => 'key_values', 'title' => 'The message', 'pairs' => array_filter(['About' => (string) ($m['title'] ?? ''), 'Received' => self::day((string) ($m['received_on'] ?? '')), 'Waiting' => self::days((string) ($m['received_on'] ?? ''), $today)], static fn ($v) => $v !== '')]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function pcmMonth(array $p, string $today): array
    {
        $month = date('F Y', strtotime($today));
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none(sprintf('No message from a parent has arrived in %s so far.', $month));
        }

        return [
            'headline' => sprintf('%s from parents in %s: %d answered and %d not yet.', self::plural($n, 'message'), $month, (int) ($p['answered'] ?? 0), (int) ($p['unanswered'] ?? 0)),
            'sections' => [['kind' => 'key_values', 'title' => $month, 'pairs' => ['Messages' => (string) $n, 'Answered' => (string) ((int) ($p['answered'] ?? 0)), 'Not answered' => (string) ((int) ($p['unanswered'] ?? 0))]]],
        ];
    }

    // ---- Certificates ----------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function certIssued(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No certificate has been issued this academic year.');
        }

        $by = (array) ($p['by_type'] ?? []);
        $rows = self::rows($p, 'certificates');
        usort($rows, static fn (array $a, array $b) => strcmp((string) ($b['issued_on'] ?? ''), (string) ($a['issued_on'] ?? '')));

        return [
            'headline' => sprintf('%s issued this academic year%s.', self::plural($n, 'certificate was', 'certificates were'), $by === [] ? '' : ': '.implode(', ', array_map(static fn ($t, $c) => $c.' '.$t, array_keys($by), array_values($by)))),
            'sections' => [['kind' => 'records', 'title' => 'Most recent', 'items' => array_map(static fn (array $c) => self::item(
                (string) ($c['certificate_type'] ?? 'Certificate'),
                null,
                'neutral',
                [trim((string) ($c['student_name'] ?? '').' · no. '.($c['certificate_number'] ?? '').' · '.self::day((string) ($c['issued_on'] ?? '')), ' ·')]
            ), array_slice($rows, 0, 8))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function certTypes(array $p): array
    {
        $rows = self::rows($p, 'templates');

        if ($rows === []) {
            return self::none('No certificate template is set up, so this school cannot issue any certificate from here.');
        }

        $types = [];

        foreach ($rows as $t) {
            $type = (string) ($t['certificate_type'] ?? 'Certificate');
            $types[$type] = ($types[$type] ?? false) || (bool) ($t['active'] ?? false);
        }

        return [
            'headline' => sprintf('%s can be issued: %s.', self::plural(count($types), 'type of certificate', 'types of certificate'), implode(', ', array_keys($types))),
            'sections' => [['kind' => 'records', 'title' => 'Certificate templates', 'items' => array_map(static fn (array $t) => self::item(
                (string) ($t['title'] ?? $t['certificate_type'] ?? 'Template'),
                ($t['active'] ?? false) ? 'Active' : 'Inactive',
                ($t['active'] ?? false) ? 'neutral' : 'warning',
                [(string) ($t['certificate_type'] ?? '')]
            ), array_slice($rows, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function certTc(array $p): array
    {
        $rows = array_values(array_filter(self::rows($p, 'certificates'), static fn (array $c) => preg_match('/transfer|leaving|\btc\b|\blc\b/i', (string) ($c['certificate_type'] ?? '')) === 1));
        $partial = (int) ($p['count'] ?? 0) > count(self::rows($p, 'certificates'));

        return [
            'headline' => $rows === []
                ? sprintf('No transfer certificate has been issued this academic year%s.', $partial ? ' among those listed' : '')
                : sprintf('%s issued this academic year%s.', self::plural(count($rows), 'transfer certificate was', 'transfer certificates were'), $partial ? ' (among those listed)' : ''),
            'sections' => [['kind' => 'text', 'title' => 'This term', 'body' => 'A certificate is recorded against the academic year, not the term, so this is counted for the whole year.']],
        ];
    }

    // ---- Student requests ------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function srPending(array $p, string $today): array
    {
        $by = (array) ($p['by_status'] ?? []);
        $n = (int) ($by['Pending'] ?? $p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No student request is pending.');
        }

        $rows = self::rows($p, 'requests');
        usort($rows, static fn (array $a, array $b) => strcmp((string) ($a['raised_on'] ?? ''), (string) ($b['raised_on'] ?? '')));

        return [
            'headline' => sprintf('%s still pending%s.', self::plural($n, 'student request is', 'student requests are'), $rows !== [] && ! empty($rows[0]['raised_on']) ? ', the oldest raised '.self::days((string) $rows[0]['raised_on'], $today).' ago' : ''),
            'sections' => [['kind' => 'records', 'title' => 'Pending, oldest first', 'items' => array_map(static fn (array $r) => self::item(
                (string) ($r['request_title'] ?? 'Request'),
                ! empty($r['raised_on']) ? self::days((string) $r['raised_on'], $today) : null,
                'warning',
                [trim((string) ($r['student_name'] ?? '').' · Class '.($r['standard_name'] ?? '?').' '.($r['division_name'] ?? ''), ' ·'), ! empty($r['reason']) ? (string) $r['reason'] : null]
            ), array_slice($rows, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function srTypes(array $p): array
    {
        $rows = self::rows($p, 'request_types');

        if ($rows === []) {
            return self::none('No kind of student request is set up, so families cannot raise any here yet.');
        }

        return [
            'headline' => sprintf('Families can raise %s.', self::plural(count($rows), 'kind of request', 'kinds of request')),
            'sections' => [['kind' => 'records', 'title' => 'Request types', 'items' => array_map(static fn (array $t) => self::item((string) ($t['title'] ?? $t['request_title'] ?? $t['name'] ?? $t['request_type'] ?? 'Request'), ! empty($t['proof_required']) ? 'Proof needed' : null, 'neutral', [(string) ($t['description'] ?? '')]), array_slice($rows, 0, 12))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function srDecided(array $p): array
    {
        $by = (array) ($p['by_status'] ?? []);
        $approved = (int) ($by['Approved'] ?? 0);
        $rejected = (int) ($by['Rejected'] ?? 0);

        if ($approved + $rejected === 0) {
            return self::none('No student request has been approved or rejected this academic year.');
        }

        $rows = array_values(array_filter(self::rows($p, 'requests'), static fn (array $r) => in_array($r['status'] ?? '', ['Approved', 'Rejected'], true)));
        usort($rows, static fn (array $a, array $b) => strcmp((string) ($b['decided_on'] ?? ''), (string) ($a['decided_on'] ?? '')));

        return [
            'headline' => sprintf('%d student requests were approved and %d rejected this academic year.', $approved, $rejected),
            'sections' => [
                ['kind' => 'key_values', 'title' => 'Decisions', 'pairs' => ['Approved' => (string) $approved, 'Rejected' => (string) $rejected, 'Still pending' => (string) ((int) ($by['Pending'] ?? 0))]],
                ['kind' => 'records', 'title' => 'Most recent decisions', 'items' => array_map(static fn (array $r) => self::item((string) ($r['request_title'] ?? 'Request'), (string) ($r['status'] ?? ''), ($r['status'] ?? '') === 'Rejected' ? 'danger' : 'neutral', [trim((string) ($r['student_name'] ?? '').' · decided '.self::day((string) ($r['decided_on'] ?? '')), ' ·')]), array_slice($rows, 0, 8))],
            ],
        ];
    }

    // ---- ID cards --------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p @return array<int, array<string, mixed>> */
    private static function missing(array $p, string $field): array
    {
        return array_values(array_filter(self::rows($p, 'students'), static fn (array $s) => in_array($field, array_map('strtolower', (array) ($s['missing_fields'] ?? [])), true)));
    }

    /** @param array<string, mixed> $p */
    private static function sicPhoto(array $p, string $class): array
    {
        $listed = count(self::rows($p, 'students'));
        $total = (int) ($p['count'] ?? $listed);
        $noPhoto = self::missing($p, 'photo');
        $where = $class === '' ? '' : ' in '.$class;
        $partial = $total > $listed;

        if ($noPhoto === []) {
            return self::none(sprintf('No student%s is missing a photo%s.', $where, $partial ? sprintf(' among the first %d listed', $listed) : ''));
        }

        return [
            'headline' => sprintf('%d of the %d students%s%s have no photo for their identity card.', count($noPhoto), $listed, $where, $partial ? sprintf(' listed (of %s in all)', number_format($total)) : ''),
            'sections' => [
                ['kind' => 'records', 'title' => 'Missing a photo', 'items' => array_map(static fn (array $s) => self::item((string) ($s['student_name'] ?? 'Student'), null, 'warning', [trim('Class '.($s['standard_name'] ?? '?').' '.($s['division_name'] ?? '').' · '.($s['enrollment_no'] ?? ''), ' ·')]), array_slice($noPhoto, 0, 10))],
                ...($partial ? [['kind' => 'text', 'title' => 'How this was worked out', 'body' => sprintf('Counted over the first %d students listed, not all %s. Name a class to count that class completely.', $listed, number_format($total))]] : []),
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function sicReady(array $p, string $class): array
    {
        $listed = count(self::rows($p, 'students'));
        $total = (int) ($p['count'] ?? $listed);
        $ready = (int) ($p['card_ready'] ?? 0);
        $partial = $total > $listed;

        $by = [];

        foreach (self::rows($p, 'students') as $s) {
            foreach ((array) ($s['missing_fields'] ?? []) as $f) {
                $by[(string) $f] = ($by[(string) $f] ?? 0) + 1;
            }
        }

        arsort($by);

        return [
            'headline' => sprintf('%d of the %d students %s have a card ready to print%s.', $ready, $listed, $class === '' ? 'listed' : 'in '.$class, $partial ? sprintf(' (of %s in all)', number_format($total)) : ''),
            'sections' => array_values(array_filter([
                $by === [] ? null : ['kind' => 'records', 'title' => 'What is missing', 'items' => array_map(static fn (string $f, int $n) => self::item(ucfirst($f), self::plural($n, 'student')), array_keys(array_slice($by, 0, 6, true)), array_values(array_slice($by, 0, 6, true)))],
                $partial ? ['kind' => 'text', 'title' => 'How this was worked out', 'body' => 'Counted over the students listed, not the whole school. Name a class, for example "How many cards are ready to print for class 6?", to count it completely.'] : null,
            ])),
        ];
    }

    /** @param array<string, mixed> $p */
    private static function sicBus(array $p): array
    {
        $rows = self::rows($p, 'students');
        $n = (int) ($p['count'] ?? count($rows));

        if ($n === 0) {
            return self::none('No student has a bus and stop recorded for their card.');
        }

        return [
            'headline' => sprintf('%s a bus recorded for their card.', self::plural($n, 'student has', 'students have')),
            'sections' => [['kind' => 'records', 'title' => 'Students on a bus', 'items' => array_map(static fn (array $s) => self::item(
                (string) ($s['student_name'] ?? 'Student'),
                (string) ($s['bus'] ?? ''),
                'neutral',
                [trim('Pickup '.($s['pickup_stop'] ?? '—').' · drop '.($s['drop_stop'] ?? '—'), ' ·')]
            ), array_slice($rows, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function uicPhoto(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('Every staff member has a photograph for their card.');
        }

        return [
            'headline' => sprintf('%s missing a photograph for their card.', self::plural($n, 'staff member is', 'staff members are')),
            'sections' => [['kind' => 'records', 'title' => 'Missing a photograph', 'items' => array_map(static fn (array $u) => self::item((string) ($u['user_name'] ?? 'Staff member'), null, 'warning', [trim(($u['user_profile'] ?? '').' · '.($u['department'] ?? ''), ' ·')]), array_slice(self::rows($p, 'users'), 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function uicReady(array $p): array
    {
        $total = (int) ($p['count'] ?? 0);

        if ($total === 0) {
            return self::none('No staff member is on the staff card register.');
        }

        return [
            'headline' => sprintf('%d of %d staff cards are ready to print; %d are missing something.', (int) ($p['card_ready'] ?? 0), $total, (int) ($p['missing_something'] ?? 0)),
            'sections' => [['kind' => 'key_values', 'title' => 'Staff cards', 'pairs' => ['Staff' => (string) $total, 'Ready to print' => (string) ((int) ($p['card_ready'] ?? 0)), 'Missing something' => (string) ((int) ($p['missing_something'] ?? 0)), 'Account expired' => (string) ((int) ($p['account_expired'] ?? 0))]]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function uicEmpNo(array $p): array
    {
        $rows = self::rows($p, 'users');
        $none = array_values(array_filter($rows, static fn (array $u) => trim((string) ($u['employee_no'] ?? '')) === ''));
        $partial = (int) ($p['count'] ?? count($rows)) > count($rows);

        if ($none === []) {
            return self::none(sprintf('Every staff member%s has an employee number recorded.', $partial ? ' listed' : ''));
        }

        return [
            'headline' => sprintf('%s no employee number recorded%s.', self::plural(count($none), 'staff member has', 'staff members have'), $partial ? sprintf(' among the first %d listed', count($rows)) : ''),
            'sections' => [['kind' => 'records', 'title' => 'No employee number', 'items' => array_map(static fn (array $u) => self::item((string) ($u['user_name'] ?? 'Staff member'), null, 'warning', [trim(($u['user_profile'] ?? '').' · '.($u['department'] ?? ''), ' ·')]), array_slice($none, 0, 10))]],
        ];
    }

    // ---- Interactions ----------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function intFollowups(array $p): array
    {
        $n = (int) ($p['open_follow_up_count'] ?? 0);

        if ($n === 0) {
            return self::none('No follow-up is open.', 'A follow-up is an interaction left open with a follow-up date. None is recorded yet.');
        }

        $rows = self::rows($p, 'open_follow_ups');
        usort($rows, static fn (array $a, array $b) => strcmp((string) ($a['follow_up_date'] ?? ''), (string) ($b['follow_up_date'] ?? '')));
        $first = $rows === [] ? '' : self::day((string) ($rows[0]['follow_up_date'] ?? ''));

        return [
            'headline' => sprintf('%s still open%s.', self::plural($n, 'follow-up is', 'follow-ups are'), $first === '' ? '' : ', the earliest due '.$first),
            'sections' => [['kind' => 'records', 'title' => 'Open follow-ups, earliest first', 'items' => array_map(static fn (array $f) => self::item((string) ($f['subject'] ?? 'Follow-up'), ! empty($f['follow_up_date']) ? 'Due '.self::day((string) $f['follow_up_date']) : null, 'warning', [ucfirst((string) ($f['related_type'] ?? ''))]), array_slice($rows, 0, 10))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function intMonth(array $p): array
    {
        $n = (int) ($p['total'] ?? 0);

        if ($n === 0) {
            return self::none('No interaction was logged in the last 30 days.', 'Interactions are logged by staff as calls, meetings and notes happen; none has been recorded in this period.');
        }

        $by = (array) ($p['by_type'] ?? []);
        arsort($by);

        return [
            'headline' => sprintf('%s logged in the last 30 days.', self::plural($n, 'interaction was', 'interactions were')),
            'sections' => [['kind' => 'records', 'title' => 'By type', 'items' => array_map(static fn ($t, $c) => self::item(ucfirst((string) $t), self::plural((int) $c, 'interaction')), array_keys($by), array_values($by))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function intRecent(array $p, string $today): array
    {
        $from = date('Y-m-d', strtotime('monday this week', strtotime($today)));
        $rows = array_values(array_filter(self::rows($p, 'interactions'), static fn (array $r) => substr((string) ($r['occurred_at'] ?? ''), 0, 10) >= $from));

        if ($rows === []) {
            return self::none('No interaction was logged this week.', 'Interactions are logged by staff as calls, meetings and notes happen.');
        }

        return [
            'headline' => sprintf('%s logged this week.', self::plural(count($rows), 'interaction was', 'interactions were')),
            'sections' => [['kind' => 'records', 'title' => 'This week', 'items' => array_map(static fn (array $r) => self::item((string) ($r['subject'] ?? 'Interaction'), ucfirst((string) ($r['interaction_type'] ?? '')) ?: null, 'neutral', [self::day((string) ($r['occurred_at'] ?? '')).' · '.ucfirst((string) ($r['related_type'] ?? ''))]), array_slice($rows, 0, 10))]],
        ];
    }

    // ---- Engagement ------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function engLow(array $p): array
    {
        $n = (int) ($p['total_flagged'] ?? 0);

        if ($n === 0) {
            return self::none(sprintf('No student is below the %d%% engagement line over the last %d days.', (int) ($p['threshold_percent'] ?? 60), (int) ($p['window_days'] ?? 30)));
        }

        return [
            'headline' => sprintf('%s below the %d%% engagement line over the last %d days.', self::plural($n, 'student is', 'students are'), (int) ($p['threshold_percent'] ?? 60), (int) ($p['window_days'] ?? 30)),
            'sections' => [
                ['kind' => 'records', 'title' => 'Lowest first', 'items' => array_map(static fn (array $s) => self::item(
                    (string) ($s['student_name'] ?? 'Student'),
                    null,
                    'warning',
                    [sprintf('Attendance %s%% · homework %s%%', self::num((float) ($s['attendance'] ?? 0)), self::num((float) ($s['homework'] ?? 0)))]
                ), array_slice(self::rows($p, 'students'), 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Speak to these students and their families, starting with the lowest. Engagement here is attendance, homework and assignments over the window.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function engClass(array $p, string $class): array
    {
        $n = (int) ($p['total_flagged'] ?? 0);

        if ($class === '') {
            $base = self::engLow($p);
            $base['headline'] .= ' Name a class, for example "Summarise engagement for class 6.", to see one class.';

            return $base;
        }


        return [
            'headline' => $n === 0
                ? sprintf('No student in %s is below the %d%% engagement line over the last %d days.', $class, (int) ($p['threshold_percent'] ?? 60), (int) ($p['window_days'] ?? 30))
                : sprintf('%s in %s below the %d%% engagement line over the last %d days.', self::plural($n, 'student is', 'students are'), $class, (int) ($p['threshold_percent'] ?? 60), (int) ($p['window_days'] ?? 30)),
            'sections' => $n === 0 ? [] : [['kind' => 'records', 'title' => 'Lowest first', 'items' => array_map(static fn (array $s) => self::item((string) ($s['student_name'] ?? 'Student'), null, 'warning', [sprintf('Attendance %s%% · homework %s%%', self::num((float) ($s['attendance'] ?? 0)), self::num((float) ($s['homework'] ?? 0)))]), array_slice(self::rows($p, 'students'), 0, 10))]],
        ];
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $p
     * @return array<int, array<string, mixed>>
     */
    private static function rows(array $p, string $key): array
    {
        return array_values(array_filter((array) ($p[$key] ?? []), 'is_array'));
    }
}
