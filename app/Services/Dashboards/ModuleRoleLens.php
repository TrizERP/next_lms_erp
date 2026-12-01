<?php

namespace App\Services\Dashboards;

/**
 * What each role should see on a module's dashboard.
 *
 * The same figures serve everyone, but a dashboard is read by a person with a job, and the job decides what is worth showing:
 *
 *   leadership  (admin, assistant admin, principal, vice principal)  everything, with names, and the step to take
 *   board       (trustee)                                           totals and what to ask: no student, visitor or staff names,
 *                                                                   and "ask the principal", because a trustee asks and decides
 *                                                                   rather than does
 *   desk        (the people who do this module's work: the store
 *                keeper for Inventory, the exam department for Exam,
 *                the front office for visitors and the register)     the work waiting on them, with names
 *   own classes (a teacher, for the modules that are about classes)  only the classes they teach, with their own students' names
 *   overview    (everyone else)                                     totals only; the detail is with whoever owns the module
 *
 * Some modules are not for everyone at all (petty cash, the utility and mobile-app set-up): a role outside the list is told so
 * rather than shown figures it has no reason to see.
 *
 * Pure rules, so every role on every module is tested without a database.
 */
class ModuleRoleLens
{
    public const LEADERS = ['admin', 'assistant_admin', 'principal', 'vice_principal'];

    /** Who does the module's day-to-day work (besides the leaders). */
    public const OWNERS = [
        'fees' => ['clerk', 'assistant_clerk'],
        'library' => ['librarian'],
        'admissions' => ['clerk', 'assistant_clerk', 'counsellor'],
        'students' => ['clerk', 'assistant_clerk'],
        'hostel' => [],
        'transport' => [],
        'attendance' => ['clerk', 'assistant_clerk', 'counsellor'],
        'exam' => ['exam_department'],
        'timetable' => [],
        'inventory' => ['store_keeper'],
        'complaint' => ['counsellor', 'clerk', 'assistant_clerk'],
        'visitor-management' => ['clerk', 'assistant_clerk', 'peon'],
        'petty-cash' => ['clerk'],
        'ptm' => ['counsellor'],
        'consent' => ['clerk', 'assistant_clerk'],
        'inward-outward' => ['clerk', 'assistant_clerk', 'peon'],
        'communication' => ['clerk', 'assistant_clerk'],
        'front-desk' => ['clerk', 'assistant_clerk'],
        'utility' => [],
        'mobile-apps' => [],
    ];

    /** Modules a teacher sees as "my classes" rather than as an overview. */
    public const TEACHER_SCOPED = ['attendance', 'exam', 'timetable', 'ptm'];

    /** Modules only some roles may see at all; any role not listed (and not a leader) is told it is not for them. */
    public const ONLY = [
        'petty-cash' => ['trustee', 'clerk', 'assistant_clerk'],
        'utility' => [],
        'mobile-apps' => [],
    ];

    /** Who to raise a problem with, for a reader who does not do the work. */
    public const WHO = [
        'fees' => 'the accounts desk',
        'library' => 'the librarian',
        'admissions' => 'the admissions desk',
        'students' => 'the school office',
        'hostel' => 'the hostel warden',
        'transport' => 'the transport in-charge',
        'attendance' => 'the principal',
        'exam' => 'the exam department',
        'timetable' => 'the vice principal',
        'inventory' => 'the store keeper',
        'complaint' => 'the principal',
        'visitor-management' => 'the front office',
        'petty-cash' => 'the accounts desk',
        'ptm' => 'the class teachers',
        'consent' => 'the front office',
        'inward-outward' => 'the front office',
        'communication' => 'the front office',
        'front-desk' => 'the front office',
        'utility' => 'the administrator',
        'mobile-apps' => 'the administrator',
    ];

    /**
     * @return array{allowed: bool, view: string, label: string, note: string, mode: string, people: bool, scope: string|null, who: string}
     */
    public static function lens(string $slug, string $role): array
    {
        $who = self::WHO[$slug] ?? 'the person responsible';
        $leader = in_array($role, self::LEADERS, true);

        if (isset(self::ONLY[$slug]) && ! $leader && ! in_array($role, self::ONLY[$slug], true)) {
            return self::make(false, 'overview', 'Not for your role', 'This dashboard is for school leadership'.(self::ONLY[$slug] === [] ? '.' : ' and the people who do this work.'), 'ask', false, null, $who);
        }

        if ($leader) {
            return self::make(true, 'leadership', 'School leadership view', 'Everything in this module, with names and the step to take.', 'act', true, null, $who);
        }

        if ($role === 'trustee') {
            return self::make(true, 'board', 'Board view', 'Totals and what to ask. No student, visitor or staff names.', 'ask', false, null, $who);
        }

        if (in_array($role, self::OWNERS[$slug] ?? [], true)) {
            return self::make(true, 'desk', 'Your desk', 'The work waiting on you, with names.', 'act', true, null, $who);
        }

        if ($role === 'teacher' && in_array($slug, self::TEACHER_SCOPED, true)) {
            return self::make(true, 'own_classes', 'Your classes', 'Only the classes you teach.', 'act', true, 'own_classes', $who);
        }

        return self::make(true, 'overview', 'Overview', 'Totals only. The detail is with '.$who.'.', 'ask', false, null, $who);
    }

    /**
     * Shapes a composed dashboard for the reader: no person-level lists when names are not for them, and the step to take
     * reworded as a thing to raise when they do not do the work.
     *
     * @param array{kpis: array, attention: array, lists: array} $composed
     * @param array<string, mixed> $lens
     * @return array{kpis: array, attention: array, lists: array}
     */
    public static function apply(array $composed, array $lens): array
    {
        if (! $lens['people']) {
            $composed['lists'] = array_values(array_filter($composed['lists'], static fn (array $l) => ! ($l['people'] ?? false)));
        }

        if ($lens['mode'] === 'ask') {
            $composed['attention'] = array_map(static function (array $item) use ($lens): array {
                $item['do'] = $lens['view'] === 'board'
                    ? sprintf('Ask %s what is being done about this, and by when.', $lens['who'])
                    : sprintf('Raise it with %s.', $lens['who']);

                return $item;
            }, $composed['attention']);
        }

        // The marker is for this class; the page has no use for it.
        $composed['lists'] = array_map(static function (array $l): array {
            unset($l['people']);

            return $l;
        }, $composed['lists']);

        return $composed;
    }

    /** @return array{allowed: bool, view: string, label: string, note: string, mode: string, people: bool, scope: string|null, who: string} */
    private static function make(bool $allowed, string $view, string $label, string $note, string $mode, bool $people, ?string $scope, string $who): array
    {
        return compact('allowed', 'view', 'label', 'note', 'mode', 'people', 'scope', 'who');
    }
}
