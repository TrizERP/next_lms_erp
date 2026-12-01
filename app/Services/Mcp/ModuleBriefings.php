<?php

namespace App\Services\Mcp;

/**
 * The answer to each question a module page suggests (Exam, Hostel, Time Table), built from what that module's own tools
 * returned. Rules over figures; no model writes any of it, and nothing is said that the figures do not show.
 *
 * Each builder returns the same spec `RoleBriefings` does: a headline and sections of kind records / key_values / text.
 * Pure functions of the tool result and the arguments asked for, so they are tested with invented figures.
 */
class ModuleBriefings
{
    /** An average under this is called weak; above it, the lowest subject is only the lowest. */
    public const WEAK_BELOW = 50;

    /** The topics built in this class: topic => [module, tool, the question it answers]. */
    private const CORE = [
        'exam_results' => ['exam', 'exams.performance', 'Generate the class-wise result report for the current term.'],
        'exam_weak' => ['exam', 'exams.performance', 'Which subjects show the weakest assessment performance this term?'],
        'hostel_occupancy' => ['hostel', 'hostel.occupancy', 'What is the current hostel occupancy?'],
        'hostel_space' => ['hostel', 'hostel.available_rooms', 'Which rooms have space available?'],
        'timetable_clashes' => ['timetable', 'timetable.conflicts', 'Is any teacher booked into two classes in the same period?'],
        'timetable_class' => ['timetable', 'timetable.schedule', 'What is the timetable for this class this week?'],
        'timetable_teacher' => ['timetable', 'timetable.schedule', 'Which periods is this teacher scheduled for?'],
    ];

    /**
     * Every topic: topic => [module, tool, the question it answers, and optionally extra tools by name => [tool, arguments]].
     * The operations modules' topics (Inventory, Library, Transportation) are built in `OperationsBriefings`.
     */
    public const TOPICS = self::CORE + OperationsBriefings::TOPICS + OfficeBriefings::TOPICS + ServiceBriefings::TOPICS + AdminBriefings::TOPICS;

    /**
     * The arguments the primary tool is asked for a topic built in one of the delegate classes.
     *
     * @return array<string, mixed>
     */
    public static function defaultArguments(string $topic, string $question, string $today): array
    {
        return match (true) {
            isset(OperationsBriefings::TOPICS[$topic]) => OperationsBriefings::arguments($topic, $question, $today),
            isset(OfficeBriefings::TOPICS[$topic]) => OfficeBriefings::arguments($topic, $question, $today),
            isset(ServiceBriefings::TOPICS[$topic]) => ServiceBriefings::arguments($topic, $question, $today),
            isset(AdminBriefings::TOPICS[$topic]) => AdminBriefings::arguments($topic, $question, $today),
            default => [],
        };
    }

    /** @return array<int, string> The topics of one module. */
    public static function topicsOf(string $module): array
    {
        return array_keys(array_filter(self::TOPICS, static fn (array $t) => $t[0] === $module));
    }

    /**
     * @param array<string, mixed> $payload   What the tool returned.
     * @param array<string, mixed> $arguments What was asked of it (a class or teacher named in the question).
     * @param array<string, array<string, mixed>|null> $extra The results of any extra tools the topic reads, by name.
     * @return array{headline: string, sections: array<int, array<string, mixed>>}
     */
    public static function build(string $topic, array $payload, array $arguments = [], array $extra = []): array
    {
        if (isset(OperationsBriefings::TOPICS[$topic])) {
            return OperationsBriefings::build($topic, $payload, $arguments, $extra);
        }

        if (isset(OfficeBriefings::TOPICS[$topic])) {
            return OfficeBriefings::build($topic, $payload, $arguments, $extra);
        }

        if (isset(ServiceBriefings::TOPICS[$topic])) {
            return ServiceBriefings::build($topic, $payload, $arguments, $extra);
        }

        if (isset(AdminBriefings::TOPICS[$topic])) {
            return AdminBriefings::build($topic, $payload, $arguments, $extra);
        }

        return match ($topic) {
            'exam_results' => self::examResults($payload),
            'exam_weak' => self::examWeak($payload),
            'hostel_occupancy' => self::hostelOccupancy($payload),
            'hostel_space' => self::hostelSpace($payload),
            'timetable_clashes' => self::timetableClashes($payload),
            'timetable_class' => self::timetableClass($payload, (string) ($arguments['standard'] ?? '')),
            'timetable_teacher' => self::timetableTeacher($payload, (string) ($arguments['teacher'] ?? '')),
            default => ['headline' => 'I do not have an answer for that on this page.', 'sections' => []],
        };
    }

    // ---- Exam ------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function examResults(array $p): array
    {
        $groups = self::groups($p);

        if ($groups === []) {
            return self::none('No exam marks are entered for this academic year yet, so there is no class-wise result to report.');
        }

        $term = self::term($p);
        $withAverage = array_values(array_filter($groups, static fn (array $g) => $g['average'] !== null));
        usort($withAverage, static fn (array $a, array $b) => $a['average'] <=> $b['average']);

        $headline = sprintf('Class-wise results%s: %s.', $term, self::plural(count($groups), 'class', 'classes').' with marks entered');

        if (count($withAverage) === 1) {
            $headline .= sprintf(' %s averages %s%%.', ucfirst(self::classNamed($withAverage[0])), self::num($withAverage[0]['average']));
        } elseif ($withAverage !== []) {
            $lowest = $withAverage[0];
            $top = $withAverage[count($withAverage) - 1];
            $headline .= sprintf(
                ' The lowest average is %s at %s%% and the highest is %s at %s%%.',
                self::classNamed($lowest),
                self::num($lowest['average']),
                self::classNamed($top),
                self::num($top['average'])
            );
        }

        return [
            'headline' => $headline,
            'sections' => [
                ['kind' => 'records', 'title' => 'Classes, lowest average first', 'items' => array_map(static fn (array $g) => self::groupItem($g, (int) ($p['low_mark'] ?? 40), 'Class '), self::lowestFirst($groups))],
                ['kind' => 'text', 'title' => 'How this was worked out', 'body' => self::rule($p, 'class')],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function examWeak(array $p): array
    {
        $groups = array_values(array_filter(self::groups($p), static fn (array $g) => $g['average'] !== null));

        if ($groups === []) {
            return self::none('No exam marks are entered for this academic year yet, so no subject can be called weak.');
        }

        $groups = self::lowestFirst($groups);
        $weak = $groups[0];
        $headline = $weak['average'] < self::WEAK_BELOW
            ? sprintf('%s is the weakest subject%s, at an average of %s%%.', self::name($weak, 'One subject'), self::term($p), self::num($weak['average']))
            : sprintf('No subject averages below %d%%%s. The lowest is %s at %s%%.', self::WEAK_BELOW, self::term($p), self::name($weak, 'one subject'), self::num($weak['average']));

        if ($weak['low'] > 0 && $weak['scored'] > 0) {
            $headline .= sprintf(' %s of its %s scored entries are under %d%%.', $weak['low'], $weak['scored'], (int) ($p['low_mark'] ?? 40));
        }

        return [
            'headline' => $headline,
            'sections' => [
                ['kind' => 'records', 'title' => 'Subjects, weakest first', 'items' => array_map(static fn (array $g) => self::groupItem($g, (int) ($p['low_mark'] ?? 40)), $groups)],
                ['kind' => 'text', 'title' => 'How this was worked out', 'body' => self::rule($p, 'subject')],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $g
     * @return array<string, mixed>
     */
    private static function groupItem(array $g, int $low, string $prefix = ''): array
    {
        $lines = [];

        if ($g['average'] !== null) {
            $lines[] = sprintf('Average %s%% across %s', self::num($g['average']), self::plural($g['scored'], 'scored entry', 'scored entries'));
        } else {
            $lines[] = 'No scored entry yet';
        }

        if ($g['scored'] > 0) {
            $lines[] = sprintf('%s of %s scored under %d%%', $g['low'], $g['scored'], $low);
        }

        if ($g['absent'] > 0) {
            $lines[] = self::plural($g['absent'], 'absence').' (not counted as zero)';
        }

        return [
            'title' => ($g['label'] ?? null) !== null && $g['label'] !== '' ? $prefix.$g['label'] : 'Not named',
            'badge' => $g['average'] === null ? 'No marks' : ($g['average'] < self::WEAK_BELOW ? 'Low' : null),
            'tone' => $g['average'] !== null && $g['average'] < self::WEAK_BELOW ? 'danger' : 'neutral',
            'lines' => $lines,
            'meta' => ['Students' => (string) $g['students']],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function rule(array $p, string $what): string
    {
        return sprintf(
            'From the marks entered for the latest exam term of this school year, grouped by %s. Averages are over scored entries only; an absence is counted separately, never as a zero. "Under %d%%" is a reporting line, not the school\'s pass mark.',
            $what,
            (int) ($p['low_mark'] ?? 40)
        );
    }

    // ---- Hostel ----------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function hostelOccupancy(array $p): array
    {
        $hostels = array_values(array_filter((array) ($p['hostels'] ?? []), 'is_array'));

        if ($hostels === []) {
            return self::none('No hostel is set up for this school, so there is no occupancy to report.');
        }

        $rooms = array_sum(array_map(static fn (array $h) => (int) ($h['rooms'] ?? 0), $hostels));
        $occupied = array_sum(array_map(static fn (array $h) => (int) ($h['rooms_occupied'] ?? 0), $hostels));
        $residents = array_sum(array_map(static fn (array $h) => (int) ($h['occupants_allocated'] ?? 0), $hostels));

        return [
            'headline' => sprintf(
                '%s: %s of %s are in use, with %s allocated.',
                self::plural(count($hostels), 'hostel'),
                $occupied,
                self::plural($rooms, 'room'),
                self::plural($residents, 'resident')
            ),
            'sections' => [
                ['kind' => 'records', 'title' => 'Hostels', 'items' => array_map(static function (array $h): array {
                    $total = (int) ($h['rooms'] ?? 0);
                    $used = (int) ($h['rooms_occupied'] ?? 0);

                    return array_filter([
                        'title' => (string) ($h['name'] ?? 'Hostel'),
                        'badge' => $total > 0 && $used === $total ? 'Every room in use' : null,
                        'tone' => 'neutral',
                        'lines' => [
                            sprintf('%s of %s in use, %s with no one allocated', $used, self::plural($total, 'room'), (int) ($h['rooms_unoccupied'] ?? max($total - $used, 0))),
                            self::plural((int) ($h['occupants_allocated'] ?? 0), 'resident').' allocated',
                        ],
                        'meta' => array_filter(['Type' => $h['hostel_type'] ?? null, 'Warden' => $h['warden'] ?? null]),
                    ], static fn ($v) => $v !== null && $v !== []);
                }, $hostels)],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'Rooms carry no bed capacity in this school\'s records, so this counts rooms in use and residents allocated, not beds. It cannot tell you that a hostel is full.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function hostelSpace(array $p): array
    {
        $rooms = array_values(array_filter((array) ($p['rooms'] ?? []), 'is_array'));

        if ($rooms === []) {
            return self::none('Every hostel room has someone allocated, so no room is free.');
        }

        $byHostel = [];

        foreach ($rooms as $room) {
            $byHostel[(string) ($room['hostel_name'] ?? 'Hostel')][] = $room;
        }

        $headline = sprintf('%s no one allocated, across %s.', self::plural(count($rooms), 'room has', 'rooms have'), self::plural(count($byHostel), 'hostel'));

        return [
            'headline' => $headline,
            'sections' => [
                ['kind' => 'records', 'title' => 'Rooms with no one allocated', 'items' => array_map(static function (string $hostel, array $list): array {
                    $names = array_map(static fn (array $r) => trim((string) ($r['room_name'] ?? '')).(isset($r['floor_name']) && $r['floor_name'] !== '' ? ' ('.$r['floor_name'].')' : ''), array_slice($list, 0, 12));

                    return array_filter([
                        'title' => $hostel,
                        'badge' => self::plural(count($list), 'room'),
                        'tone' => 'neutral',
                        'lines' => [implode(', ', $names).(count($list) > 12 ? sprintf(' and %d more', count($list) - 12) : '')],
                        'meta' => array_filter(['Type' => $list[0]['hostel_type'] ?? null, 'Warden' => $list[0]['warden'] ?? null]),
                    ], static fn ($v) => $v !== null && $v !== []);
                }, array_keys($byHostel), array_values($byHostel))],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'These are rooms with nobody allocated. Rooms carry no bed capacity in this school\'s records, so a room that is in use may still have a free bed, and that cannot be told from here.'],
            ],
        ];
    }

    // ---- Time Table ------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function timetableClashes(array $p): array
    {
        $clashes = array_values(array_filter((array) ($p['conflicts'] ?? []), 'is_array'));

        if ($clashes === []) {
            return self::none('No teacher is booked into two classes in the same period in the published timetable.');
        }

        $teachers = array_unique(array_map(static fn (array $c) => (string) ($c['teacher_name'] ?? 'A teacher'), $clashes));

        return [
            'headline' => sprintf(
                'Yes: %s in the published timetable, %s.',
                self::plural(count($clashes), 'period has a teacher booked into two classes at once', 'periods have a teacher booked into two classes at once'),
                count($teachers) === 1 ? 'all for '.reset($teachers) : 'across '.self::plural(count($teachers), 'teacher')
            ),
            'sections' => [
                ['kind' => 'records', 'title' => 'Double-bookings', 'items' => array_map(static function (array $c): array {
                    $day = $c['week_day_name'] ?? null;

                    return array_filter([
                        'title' => sprintf('%s · %s%s', $c['teacher_name'] ?? 'A teacher', $day !== null ? $day.' ' : '', $c['period'] ?? 'a period'),
                        'badge' => (int) ($c['classes_at_once'] ?? 2).' classes at once',
                        'tone' => 'danger',
                        'lines' => array_values(array_filter([
                            isset($c['classes']) ? 'Booked into '.str_replace(' | ', ' and ', (string) $c['classes']) : null,
                            ! empty($c['subjects']) ? 'Subject: '.$c['subjects'] : null,
                            $day === null ? 'The weekday is not recorded on this booking.' : null,
                        ])),
                        'meta' => array_filter(['Time' => isset($c['start_time'], $c['end_time']) ? substr((string) $c['start_time'], 0, 5).'–'.substr((string) $c['end_time'], 0, 5) : null]),
                    ], static fn ($v) => $v !== null && $v !== []);
                }, array_slice($clashes, 0, 12))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Move one of the two classes to another period or another teacher in the timetable. Only the published timetable is checked; drafts are not.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function timetableClass(array $p, string $standard): array
    {
        $rows = self::periods($p);

        if ($standard === '') {
            $classes = array_values(array_unique(array_filter(array_map(static fn (array $r) => trim((string) ($r['standard_name'] ?? '')), $rows))));

            return [
                'headline' => 'Tell me which class and I will show its week, for example "What is the timetable for class 6 this week?"',
                'sections' => $classes === [] ? [] : [
                    ['kind' => 'text', 'title' => 'Some classes with a published timetable', 'body' => implode(', ', array_slice($classes, 0, 20)).(count($classes) > 20 ? ', …' : '')],
                ],
            ];
        }

        if ($rows === []) {
            return self::none(sprintf('No published timetable was found for class %s.', $standard));
        }

        $days = [];

        foreach ($rows as $r) {
            $days[(int) ($r['week_day'] ?? 0)][] = $r;
        }

        ksort($days);

        return [
            'headline' => sprintf('Class %s has %s on its published timetable, across %s.', $standard, self::plural(count($rows), 'period'), self::plural(count($days), 'weekday')),
            'sections' => [
                ['kind' => 'records', 'title' => 'The week', 'items' => array_map(static function (int $day, array $list): array {
                    usort($list, static fn (array $a, array $b) => strcmp((string) ($a['start_time'] ?? ''), (string) ($b['start_time'] ?? '')));

                    return [
                        'title' => $list[0]['week_day_name'] ?? ('Weekday '.$day.' (name not recorded)'),
                        'badge' => self::plural(count($list), 'period'),
                        'tone' => 'neutral',
                        'lines' => array_map(static fn (array $r) => sprintf(
                            '%s %s: %s%s%s',
                            $r['period'] ?? 'Period',
                            isset($r['start_time']) ? '('.substr((string) $r['start_time'], 0, 5).')' : '',
                            $r['subject_name'] ?? 'no subject',
                            isset($r['division_name']) && $r['division_name'] !== '' ? ', division '.$r['division_name'] : '',
                            ! empty($r['teacher_name']) ? ' · '.$r['teacher_name'] : ''
                        ), $list),
                    ];
                }, array_keys($days), array_values($days))],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function timetableTeacher(array $p, string $teacher): array
    {
        $rows = self::periods($p);

        if ($teacher === '') {
            $names = array_values(array_unique(array_filter(array_map(static fn (array $r) => trim((string) ($r['teacher_name'] ?? '')), $rows))));

            return [
                'headline' => 'Tell me which teacher and I will list their periods, for example "Which periods is Mr Shah scheduled for?"',
                'sections' => $names === [] ? [] : [
                    ['kind' => 'text', 'title' => 'Some teachers on the published timetable', 'body' => implode(', ', array_slice($names, 0, 15)).(count($names) > 15 ? ', …' : '')],
                ],
            ];
        }

        if ($rows === []) {
            return self::none(sprintf('No periods were found for a teacher matching "%s" on the published timetable.', $teacher));
        }

        $days = [];

        foreach ($rows as $r) {
            $days[(int) ($r['week_day'] ?? 0)][] = $r;
        }

        ksort($days);

        return [
            'headline' => sprintf('%s is scheduled for %s a week.', $teacher, self::plural(count($rows), 'period')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Their week', 'items' => array_map(static function (int $day, array $list): array {
                    usort($list, static fn (array $a, array $b) => strcmp((string) ($a['start_time'] ?? ''), (string) ($b['start_time'] ?? '')));

                    return [
                        'title' => $list[0]['week_day_name'] ?? ('Weekday '.$day.' (name not recorded)'),
                        'badge' => self::plural(count($list), 'period'),
                        'tone' => 'neutral',
                        'lines' => array_map(static fn (array $r) => sprintf(
                            '%s %s: %s, class %s%s',
                            $r['period'] ?? 'Period',
                            isset($r['start_time']) ? '('.substr((string) $r['start_time'], 0, 5).')' : '',
                            $r['subject_name'] ?? 'no subject',
                            $r['standard_name'] ?? '?',
                            ! empty($r['division_name']) ? ' '.$r['division_name'] : ''
                        ), $list),
                    ];
                }, array_keys($days), array_values($days))],
            ],
        ];
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $p
     * @return array<int, array<string, mixed>>
     */
    private static function groups(array $p): array
    {
        return array_values(array_filter((array) ($p['groups'] ?? []), 'is_array'));
    }

    /**
     * @param array<int, array<string, mixed>> $groups
     * @return array<int, array<string, mixed>>
     */
    private static function lowestFirst(array $groups): array
    {
        usort($groups, static fn (array $a, array $b) => ($a['average'] ?? INF) <=> ($b['average'] ?? INF));

        return $groups;
    }

    /** @param array<string, mixed> $p */
    private static function term(array $p): string
    {
        return isset($p['term_id']) && $p['term_id'] !== null ? sprintf(' for term %s', $p['term_id']) : '';
    }

    /**
     * @param array<string, mixed> $p
     * @return array<int, array<string, mixed>>
     */
    private static function periods(array $p): array
    {
        return array_values(array_filter((array) ($p['periods'] ?? []), 'is_array'));
    }

    /** @param array<string, mixed> $g */
    private static function classNamed(array $g): string
    {
        return ($g['label'] ?? null) !== null && $g['label'] !== '' ? 'class '.$g['label'] : 'a class';
    }

    /** @param array<string, mixed> $g */
    private static function name(array $g, string $fallback): string
    {
        return ($g['label'] ?? null) !== null && $g['label'] !== '' ? (string) $g['label'] : $fallback;
    }

    /** @return array{headline: string, sections: array<int, array<string, mixed>>} */
    private static function none(string $headline): array
    {
        return ['headline' => $headline, 'sections' => []];
    }

    private static function num(float|int|null $n): string
    {
        return rtrim(rtrim(number_format((float) $n, 1), '0'), '.');
    }

    private static function plural(int $n, string $one, ?string $many = null): string
    {
        return $n.' '.($n === 1 ? $one : ($many ?? $one.'s'));
    }
}
