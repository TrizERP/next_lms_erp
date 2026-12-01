<?php

namespace App\Services\Mcp;

/**
 * The answers to the questions the administration modules suggest (SQAA, Mobile Apps, Class Teacher, Teacher Daily Report,
 * Document Templates), built from what each module's own read tools returned. Rules over figures; where the module records
 * nothing that could answer ("which standards are unmet", "which teachers were absent"), the answer says so and gives the
 * nearest figure that IS recorded. Pure functions of the tool results.
 *
 * Same contract as `ModuleBriefings`, which delegates to this class for the topics listed here.
 */
class AdminBriefings
{
    use BriefingHelpers;

    /** topic => [module, primary tool, the question it answers, optional extra tools by name => [tool, arguments]]. */
    public const TOPICS = [
        'sq_nofile' => ['sqaa', 'sqaa.evidence', 'Which evidence rows are marked available but have no file attached?'],
        'sq_missing' => ['sqaa', 'sqaa.evidence', 'Which evidence documents are missing?'],
        'sq_unmet' => ['sqaa', 'sqaa.evidence', 'Which quality standards are still unmet?', ['criteria' => ['sqaa.criteria', ['limit' => 200]]]],
        'sq_criteria' => ['sqaa', 'sqaa.criteria', 'Which quality assurance criteria are recorded for this school?'],
        'sq_position' => ['sqaa', 'sqaa.evidence', 'Summarise our current compliance position.', ['criteria' => ['sqaa.criteria', ['limit' => 200]]]],
        'sq_slots' => ['sqaa', 'sqaa.evidence', 'How many document slots have evidence uploaded against them?'],

        'ma_off' => ['mobile_apps', 'mobile_apps.homescreen', 'Which tiles are switched off on the parent app home screen?'],
        'ma_diff' => ['mobile_apps', 'mobile_apps.sections', 'What sections does the teacher app have that the parent app does not?'],
        'ma_profile' => ['mobile_apps', 'mobile_apps.homescreen', 'How is the mobile app home screen configured for each user profile?'],

        'ct_none' => ['classteacher', 'academics.class_teacher_allocation', 'Which classes have no class teacher assigned?'],
        'ct_summary' => ['classteacher', 'academics.class_teacher_allocation', 'Summarise class teacher allocation.'],

        'tdr_absent' => ['teacher_daily_report', 'teachers.daily_report', 'Which teachers were absent this week?'],
        'tdr_uncovered' => ['teacher_daily_report', 'teachers.daily_report', 'Which classes went uncovered?'],
        'tdr_today' => ['teacher_daily_report', 'teachers.daily_report', "Summarise today's teacher activity."],

        'dt_drafts' => ['document-templates', 'doc_templates.list', 'Which templates are still drafts?'],
        'dt_fields' => ['document-templates', 'doc_templates.list', 'What merge fields does this template use?'],
        'dt_list' => ['document-templates', 'doc_templates.list', 'Which templates are available here?'],
    ];

    /** @return array<string, mixed> */
    public static function arguments(string $topic, string $question, string $today): array
    {
        return match ($topic) {
            'sq_nofile', 'sq_missing', 'sq_unmet', 'sq_position', 'sq_slots' => ['limit' => 200],
            'sq_criteria' => ['limit' => 200],
            'ma_off' => ['app' => 'parent', 'status' => 'off', 'limit' => 200],
            'ma_diff' => ['limit' => 10],
            'ma_profile' => ['app' => 'parent', 'limit' => 200],
            'ct_none', 'ct_summary' => ['limit' => 300],
            'tdr_absent', 'tdr_uncovered', 'tdr_today' => ['date' => $today, 'limit' => 300],
            'dt_drafts' => ['status' => 'draft', 'limit' => 200],
            'dt_fields', 'dt_list' => ['limit' => 200],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $p The primary tool's result.
     * @param array<string, mixed> $args What the question named (`template`) beside the tool's arguments.
     * @param array<string, array<string, mixed>|null> $extra
     * @return array{headline: string, sections: array<int, array<string, mixed>>}
     */
    public static function build(string $topic, array $p, array $args = [], array $extra = [], ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        return match ($topic) {
            'sq_nofile' => self::sqNoFile($p),
            'sq_missing' => self::sqMissing($p),
            'sq_unmet' => self::sqUnmet($p, $extra['criteria'] ?? null),
            'sq_criteria' => self::sqCriteria($p),
            'sq_position' => self::sqPosition($p, $extra['criteria'] ?? null),
            'sq_slots' => self::sqSlots($p),
            'ma_off' => self::maOff($p),
            'ma_diff' => self::maDiff($p),
            'ma_profile' => self::maProfile($p),
            'ct_none' => self::ctNone($p),
            'ct_summary' => self::ctSummary($p),
            'tdr_absent' => self::tdrAbsent($p),
            'tdr_uncovered' => self::tdrUncovered($p),
            'tdr_today' => self::tdrToday($p, $today),
            'dt_drafts' => self::dtDrafts($p),
            'dt_fields' => self::dtFields($p, (string) ($args['template'] ?? '')),
            'dt_list' => self::dtList($p),
            default => ['headline' => 'I do not have an answer for that on this page.', 'sections' => []],
        };
    }

    // ---- SQAA ------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function slots(array $p): array
    {
        $defined = (int) ($p['document_slots_defined'] ?? 0);
        $recorded = (int) ($p['evidence_rows_recorded'] ?? $p['count'] ?? 0);
        $withFile = (int) ($p['evidence_with_a_file'] ?? 0);

        return [$defined, $recorded, $withFile];
    }

    /** @param array<string, mixed> $p */
    private static function sqSlots(array $p): array
    {
        [$defined, $recorded, $withFile] = self::slots($p);

        if ($defined === 0 && $recorded === 0) {
            return self::none('No document slot or evidence is recorded for SQAA yet.');
        }

        return [
            'headline' => sprintf('Evidence is recorded for %s of the %s document slots, and %s of those %s a file attached.', number_format($recorded), number_format($defined), number_format($withFile), $withFile === 1 ? 'has' : 'have'),
            'sections' => [['kind' => 'key_values', 'title' => 'Document slots', 'pairs' => [
                'Slots defined' => number_format($defined),
                'Evidence recorded' => number_format($recorded),
                'With a file attached' => number_format($withFile),
                'Marked available, no file' => number_format(max($recorded - $withFile, 0)),
            ]]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function sqNoFile(array $p): array
    {
        $rows = array_values(array_filter(self::rows($p, 'evidence'), static fn (array $e) => ($e['marked_available'] ?? false) && ! ($e['file_attached'] ?? false)));

        if ($rows === []) {
            return self::none('No evidence row is marked available without a file.', 'Every row marked available has its file attached.');
        }

        return [
            'headline' => sprintf('%s marked available but %s no file attached.', self::plural(count($rows), 'evidence row is', 'evidence rows are'), count($rows) === 1 ? 'has' : 'have'),
            'sections' => [
                ['kind' => 'records', 'title' => 'Marked available, no file', 'items' => array_map(static fn (array $e) => self::item(
                    (string) ($e['title'] ?? $e['document_slot'] ?? 'Evidence'),
                    null,
                    'warning',
                    [trim((string) ($e['document_slot'] ?? '').(! empty($e['uploaded_on']) ? ' · recorded '.self::day((string) $e['uploaded_on']) : ''), ' ·')]
                ), array_slice($rows, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Upload the file for each, or clear the "available" mark so the register does not overstate what is ready for the inspection.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function sqMissing(array $p): array
    {
        [$defined, $recorded, $withFile] = self::slots($p);

        if ($defined === 0) {
            return self::none('No document slots are defined, so there is nothing to compare evidence against.');
        }

        $without = max($defined - $recorded, 0);

        return [
            'headline' => sprintf('%s of the %s document slots have no evidence recorded, and %s more have a row but no file.', number_format($without), number_format($defined), number_format(max($recorded - $withFile, 0))),
            'sections' => [
                ['kind' => 'key_values', 'title' => 'Evidence against slots', 'pairs' => ['Slots defined' => number_format($defined), 'No evidence recorded' => number_format($without), 'Recorded, no file' => number_format(max($recorded - $withFile, 0)), 'Recorded with a file' => number_format($withFile)]],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'These are counts. The register lists the evidence that exists, not each slot that has none, so I cannot name the missing documents one by one.'],
            ],
        ];
    }

    /** @param array<string, mixed>|null $criteria */
    private static function sqUnmet(array $p, ?array $criteria): array
    {
        [$defined, $recorded, $withFile] = self::slots($p);
        $n = (int) ($criteria['count'] ?? 0);

        return [
            'headline' => 'This module does not record whether a quality standard is met, so I cannot say which are unmet.',
            'sections' => [['kind' => 'key_values', 'title' => 'What is recorded', 'pairs' => array_filter([
                'Criteria recorded' => $criteria === null ? null : number_format($n),
                'Document slots' => number_format($defined),
                'Slots with evidence' => number_format($recorded),
                'Slots with a file' => number_format($withFile),
            ], static fn ($v) => $v !== null)]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function sqCriteria(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No quality assurance criteria are recorded for this school yet.');
        }

        $by = (array) ($p['by_level'] ?? []);
        $rows = self::rows($p, 'criteria');

        return [
            'headline' => sprintf('%s recorded for this school.', self::plural($n, 'quality assurance criterion is', 'quality assurance criteria are')),
            'sections' => array_values(array_filter([
                $by === [] || array_filter($by, 'is_array') !== [] ? null : ['kind' => 'key_values', 'title' => 'By level', 'pairs' => array_map(static fn ($c) => (string) $c, $by)],
                $rows === [] ? null : ['kind' => 'records', 'title' => 'Criteria', 'items' => array_map(static fn (array $c) => self::item((string) ($c['title'] ?? $c['name'] ?? $c['criterion'] ?? 'Criterion'), null, 'neutral', [(string) ($c['description'] ?? '')]), array_slice($rows, 0, 10))],
            ])),
        ];
    }

    /** @param array<string, mixed>|null $criteria */
    private static function sqPosition(array $p, ?array $criteria): array
    {
        [$defined, $recorded, $withFile] = self::slots($p);
        $n = $criteria === null ? null : (int) ($criteria['count'] ?? 0);

        if ($defined === 0 && $recorded === 0) {
            return self::none('Nothing is recorded for SQAA yet, so there is no compliance position to state.');
        }

        $pct = $defined > 0 ? round($withFile / $defined * 100, 1) : 0;

        return [
            'headline' => sprintf('%s of %s document slots (%s%%) have a file attached as evidence.', number_format($withFile), number_format($defined), self::num($pct)),
            'sections' => [
                ['kind' => 'key_values', 'title' => 'Compliance position', 'pairs' => array_filter([
                    'Document slots' => number_format($defined),
                    'Evidence recorded' => number_format($recorded),
                    'Evidence with a file' => number_format($withFile),
                    'Criteria recorded' => $n === null ? null : number_format($n),
                ], static fn ($v) => $v !== null)],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'This is how much evidence is on file, not whether each standard is met; the module does not record that judgement.'],
            ],
        ];
    }

    // ---- Mobile apps -----------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function maOff(array $p): array
    {
        $off = (int) ($p['tiles_disabled'] ?? 0);
        $on = (int) ($p['tiles_enabled'] ?? 0);
        $label = (string) ($p['app_label'] ?? 'parent and student app');

        if ($off === 0) {
            return self::none(sprintf('No tile is switched off on the %s home screen.', $label));
        }

        $by = [];

        foreach (self::rows($p, 'tiles') as $t) {
            if (! ($t['enabled'] ?? false)) {
                $by[(string) ($t['section'] ?? 'Section not set')][] = (string) ($t['label'] ?? 'Tile');
            }
        }

        return [
            'headline' => $on === 0
                ? sprintf('All %d tiles on the %s home screen are switched off.', $off, $label)
                : sprintf('%d of %d tiles on the %s home screen are switched off.', $off, $off + $on, $label),
            'sections' => [['kind' => 'records', 'title' => 'Switched off, by section', 'items' => array_map(static fn (string $s, array $tiles) => self::item($s, self::plural(count($tiles), 'tile'), 'warning', [implode(', ', array_slice(array_unique($tiles), 0, 8))]), array_keys($by), array_values($by))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function maDiff(array $p): array
    {
        $sets = [];

        foreach (self::rows($p, 'apps') as $a) {
            $names = [];

            foreach ((array) ($a['sections'] ?? []) as $s) {
                if (is_array($s) && trim((string) ($s['section'] ?? '')) !== '') {
                    $names[mb_strtolower(trim((string) $s['section']))] = trim((string) $s['section']);
                }
            }

            $sets[(string) ($a['app'] ?? '')] = $names;
        }

        if (! isset($sets['teacher'], $sets['parent'])) {
            return self::none('Both the teacher app and the parent app are needed to compare their sections, and one of them is not configured here.');
        }

        $only = array_values(array_diff_key($sets['teacher'], $sets['parent']));
        $parentOnly = array_values(array_diff_key($sets['parent'], $sets['teacher']));

        return [
            'headline' => $only === []
                ? 'Every section the teacher app has, the parent app has as well.'
                : sprintf('The teacher app has %s the parent app does not: %s.', self::plural(count($only), 'section'), implode(', ', array_slice($only, 0, 8))),
            'sections' => [['kind' => 'key_values', 'title' => 'Sections', 'pairs' => [
                'Teacher app' => (string) count($sets['teacher']),
                'Parent app' => (string) count($sets['parent']),
                'Only in the teacher app' => $only === [] ? 'none' : implode(', ', $only),
                'Only in the parent app' => $parentOnly === [] ? 'none' : implode(', ', $parentOnly),
            ]]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function maProfile(array $p): array
    {
        $by = [];

        foreach (self::rows($p, 'tiles') as $t) {
            $profile = trim((string) ($t['user_profile'] ?? '')) ?: 'Profile not set';
            $by[$profile] ??= ['on' => 0, 'off' => 0, 'sections' => []];
            $by[$profile][($t['enabled'] ?? false) ? 'on' : 'off']++;
            $by[$profile]['sections'][(string) ($t['section'] ?? '')] = true;
        }

        if ($by === []) {
            return self::none('No home screen tiles are configured for the parent and student app.');
        }

        ksort($by);

        return [
            'headline' => sprintf('The home screen is configured for %s; %d of its %d tiles are switched on.', self::plural(count($by), 'user profile'), array_sum(array_column($by, 'on')), array_sum(array_column($by, 'on')) + array_sum(array_column($by, 'off'))),
            'sections' => [['kind' => 'records', 'title' => 'By user profile', 'items' => array_map(static fn (string $name, array $v) => self::item(
                $name,
                $v['on'].' on · '.$v['off'].' off',
                $v['on'] === 0 ? 'warning' : 'neutral',
                [self::plural(count(array_filter(array_keys($v['sections']))), 'section')]
            ), array_keys($by), array_values($by))]],
        ];
    }

    // ---- Class teachers --------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function className(array $c): string
    {
        return trim((string) ($c['standard_name'] ?? '?').' '.(string) ($c['division_name'] ?? ''));
    }

    /** @param array<string, mixed> $p */
    private static function ctNone(array $p): array
    {
        $rows = array_values(array_filter(self::rows($p, 'classes'), static fn (array $c) => ($c['class_teachers'] ?? []) === []));

        if ((int) ($p['count'] ?? 0) === 0) {
            return self::none('No class has students this academic year, so there is nothing to assign a class teacher to.');
        }

        if ($rows === []) {
            return self::none(sprintf('Every one of the %d classes has a class teacher assigned.', (int) $p['count']));
        }

        usort($rows, static fn (array $a, array $b) => ($b['students'] ?? 0) <=> ($a['students'] ?? 0));

        return [
            'headline' => sprintf('%d of %d classes have no class teacher assigned, covering %s.', count($rows), (int) $p['count'], self::plural(array_sum(array_column($rows, 'students')), 'student')),
            'sections' => [
                ['kind' => 'records', 'title' => 'No class teacher, biggest first', 'items' => array_map(static fn (array $c) => self::item(self::className($c), self::plural((int) ($c['students'] ?? 0), 'student'), 'warning'), array_slice($rows, 0, 12))],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'A class teacher is the one recorded in the class teacher register. A class can still be taught by several teachers on the timetable.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function ctSummary(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No class has students this academic year, so there is no class teacher allocation to summarise.');
        }

        $with = (int) ($p['with_class_teacher'] ?? 0);
        $rows = self::rows($p, 'classes');
        $shared = array_values(array_filter($rows, static fn (array $c) => count((array) ($c['class_teachers'] ?? [])) > 1));

        $load = [];

        foreach ($rows as $c) {
            foreach ((array) ($c['class_teachers'] ?? []) as $t) {
                $load[(string) $t] = ($load[(string) $t] ?? 0) + 1;
            }
        }

        arsort($load);
        $many = array_filter($load, static fn (int $c) => $c > 1);

        return [
            'headline' => sprintf('%d of %d classes have a class teacher; %d %s none.', $with, $n, $n - $with, $n - $with === 1 ? 'has' : 'have'),
            'sections' => array_values(array_filter([
                ['kind' => 'key_values', 'title' => 'Allocation', 'pairs' => ['Classes with students' => (string) $n, 'With a class teacher' => (string) $with, 'Without' => (string) ($n - $with), 'With more than one' => (string) count($shared)]],
                $many === [] ? null : ['kind' => 'records', 'title' => 'Class teachers of more than one class', 'items' => array_map(static fn (string $t, int $c) => self::item($t, self::plural($c, 'class', 'classes')), array_keys(array_slice($many, 0, 8, true)), array_values(array_slice($many, 0, 8, true)))],
            ])),
        ];
    }

    // ---- Teacher daily report --------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function tdrToday(array $p, string $today): array
    {
        $n = (int) ($p['count'] ?? 0);

        if ($n === 0) {
            return self::none('No teacher is on the list for '.self::day($today).'.');
        }

        $with = (int) ($p['with_activity'] ?? 0);
        $rows = self::rows($p, 'teachers');
        $tasks = array_sum(array_map(static fn (array $t) => (int) ($t['tasks'] ?? 0), $rows));
        $done = array_sum(array_map(static fn (array $t) => (int) ($t['tasks_done'] ?? 0), $rows));
        $quiet = array_values(array_filter($rows, static fn (array $t) => ! ($t['any_activity'] ?? false)));

        return [
            'headline' => sprintf('%d of %d teachers recorded any activity on %s; %d recorded none.', $with, $n, self::day((string) ($p['date'] ?? $today)), (int) ($p['without_activity'] ?? $n - $with)),
            'sections' => array_values(array_filter([
                ['kind' => 'key_values', 'title' => self::day((string) ($p['date'] ?? $today)), 'pairs' => ['Teachers' => (string) $n, 'With activity' => (string) $with, 'Without activity' => (string) ($n - $with), 'Tasks logged' => (string) $tasks, 'Tasks done' => (string) $done]],
                $quiet === [] ? null : ['kind' => 'records', 'title' => 'No activity recorded', 'items' => array_map(static fn (array $t) => self::item((string) ($t['teacher_name'] ?? 'Teacher'), null, 'warning'), array_slice($quiet, 0, 10))],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'Activity is the tasks, homework and attendance a teacher recorded that day. Having none is not the same as being absent.'],
            ])),
        ];
    }

    /** @param array<string, mixed> $p */
    private static function tdrAbsent(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        return [
            'headline' => 'Teacher attendance is not recorded in this report, so I cannot say who was absent this week.',
            'sections' => [['kind' => 'text', 'title' => 'What I can say', 'body' => $n === 0
                ? 'No teacher is on today\'s list.'
                : sprintf('Today %d of %d teachers recorded any activity and %d recorded none. Recording none is not proof of absence; check the staff attendance register for that.', (int) ($p['with_activity'] ?? 0), $n, (int) ($p['without_activity'] ?? 0)),
            ]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function tdrUncovered(array $p): array
    {
        return [
            'headline' => 'This report records what each teacher did, not which classes were left without a teacher, so I cannot say which went uncovered.',
            'sections' => [['kind' => 'text', 'title' => 'What I can say', 'body' => sprintf('Today %d of %d teachers recorded no activity. Whether their classes were covered is not recorded here.', (int) ($p['without_activity'] ?? 0), (int) ($p['count'] ?? 0))]],
        ];
    }

    // ---- Document templates ----------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function dtList(array $p): array
    {
        $rows = self::rows($p, 'templates');

        if ($rows === []) {
            return self::none('No document template is set up for this school.');
        }

        $by = array_map(static fn ($s) => is_array($s) ? ($s['status'] ?? '').': '.($s['templates'] ?? '') : (string) $s, array_values((array) ($p['by_status'] ?? [])));

        return [
            'headline' => sprintf('%s available%s.', self::plural((int) ($p['count'] ?? count($rows)), 'document template is', 'document templates are'), $by === [] ? '' : ' ('.implode(', ', $by).')'),
            'sections' => [['kind' => 'records', 'title' => 'Templates', 'items' => array_map(static fn (array $t) => self::item(
                (string) ($t['name'] ?? 'Template'),
                ucfirst((string) ($t['status'] ?? '')) ?: null,
                strtolower((string) ($t['status'] ?? '')) === 'draft' ? 'warning' : 'neutral',
                [trim((string) ($t['category'] ?? '').(! empty($t['version']) ? ' · version '.$t['version'] : '').' · '.self::plural(count((array) ($t['merge_fields'] ?? [])), 'merge field'), ' ·')]
            ), array_slice($rows, 0, 12))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function dtDrafts(array $p): array
    {
        $rows = array_values(array_filter(self::rows($p, 'templates'), static fn (array $t) => strtolower((string) ($t['status'] ?? '')) === 'draft'));

        if ($rows === []) {
            return self::none('No template is still a draft.', 'Every template here is published.');
        }

        return [
            'headline' => sprintf('%s still a draft.', self::plural(count($rows), 'template is', 'templates are')),
            'sections' => [['kind' => 'records', 'title' => 'Drafts', 'items' => array_map(static fn (array $t) => self::item((string) ($t['name'] ?? 'Template'), 'Draft', 'warning', [trim((string) ($t['category'] ?? '').(! empty($t['last_changed_on']) ? ' · last changed '.self::day((string) $t['last_changed_on']) : ''), ' ·')]), array_slice($rows, 0, 12))]],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function dtFields(array $p, string $template): array
    {
        $rows = self::rows($p, 'templates');

        if ($rows === []) {
            return self::none('No document template is set up for this school.');
        }

        $named = $template === '' ? [] : array_values(array_filter($rows, static fn (array $t) => stripos((string) ($t['name'] ?? ''), $template) !== false));

        if ($template !== '' && $named === []) {
            return self::none(sprintf('No template named "%s" was found.', $template), 'Available: '.implode(', ', array_slice(array_map(static fn (array $t) => (string) ($t['name'] ?? ''), $rows), 0, 8)).'.');
        }

        $use = $named === [] ? $rows : $named;

        return [
            'headline' => $named === [] ? 'Name a template to see the merge fields it uses. Here is what each one pulls in.' : sprintf('"%s" pulls in %s.', (string) ($named[0]['name'] ?? $template), self::plural(count((array) ($named[0]['merge_fields'] ?? [])), 'merge field')),
            'sections' => [['kind' => 'records', 'title' => 'Merge fields', 'items' => array_map(static fn (array $t) => self::item(
                (string) ($t['name'] ?? 'Template'),
                self::plural(count((array) ($t['merge_fields'] ?? [])), 'field'),
                'neutral',
                [implode(', ', array_slice(array_map('strval', (array) ($t['merge_fields'] ?? [])), 0, 12))]
            ), array_slice($use, 0, 10))]],
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array<int, array<string, mixed>>
     */
    private static function rows(array $p, string $key): array
    {
        return array_values(array_filter((array) ($p[$key] ?? []), 'is_array'));
    }
}
