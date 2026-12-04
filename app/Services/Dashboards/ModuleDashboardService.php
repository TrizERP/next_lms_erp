<?php

namespace App\Services\Dashboards;

use App\Mcp\ToolRegistry;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Runs a module's own read tools as the signed-in person, shapes the result for their role, and hands back the dashboard.
 *
 * Going through the tool registry is the point: the same role checks, school and year scoping the assistant uses apply here,
 * so a dashboard can never show a person more than the module's tools would tell them. A tool the person may not use, or one
 * that fails, comes back as null and is reported as "could not be read", never as zero.
 *
 * What each role then sees is `ModuleRoleLens`: leadership everything, the board totals and what to ask, a module's own desk
 * the work waiting on it, a teacher only the classes they teach, everyone else totals.
 */
class ModuleDashboardService
{
    /** A teacher teaching in more classes than this is read for the first of them, rather than making dozens of calls. */
    private const MAX_CLASSES = 12;

    /** Tools this person's role may not use, found while building the page. Their figures are left out, not shown as blank. */
    private array $refused = [];

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly TeachingScope $teaching,
    ) {
    }

    /** True when this slug has a dashboard built here. */
    public function has(string $slug): bool
    {
        return isset(ModuleDashboards::MODULES[$slug]);
    }

    /** @return array<string, mixed>|null Null for a module with no dashboard here. */
    public function summary(McpRequestContext $context, string $slug, string $role = 'workspace'): ?array
    {
        if (! $this->has($slug)) {
            return null;
        }

        [$label, $description] = ModuleDashboards::MODULES[$slug];
        $lens = ModuleRoleLens::lens($slug, $role);

        $base = [
            'module' => ['slug' => $slug, 'label' => $label, 'description' => $description],
            'audience' => ['role' => $role, 'view' => $lens['view'], 'label' => $lens['label'], 'note' => $lens['note'], 'people' => $lens['people']],
            'generated_at' => now()->toIso8601String(),
        ];

        if (! $lens['allowed']) {
            return $base + ['restricted' => true, 'kpis' => [], 'attention' => [], 'lists' => [], 'unreadable' => 0];
        }

        $data = $lens['scope'] === 'own_classes' ? $this->ownClasses($context, $slug) : $this->read($context, $slug);

        if ($data === null) {
            // A teacher with no class to show: say so, rather than showing the whole school or a wall of zeros.
            return $base + ['restricted' => false, 'no_classes' => true, 'kpis' => [], 'attention' => [], 'lists' => [], 'unreadable' => 0];
        }

        $composed = ModuleRoleLens::apply(ModuleDashboards::compose($slug, $data), $lens);

        return $base + [
            'restricted' => false,
            'kpis' => $composed['kpis'],
            'attention' => $composed['attention'],
            'lists' => $composed['lists'],
            'unreadable' => $composed['unreadable'],
        ];
    }

    /**
     * Every source the module's dashboard reads, run for the whole school.
     *
     * @return array<string, array<string, mixed>|null>
     */
    private function read(McpRequestContext $context, string $slug): array
    {
        $data = [];

        foreach (ModuleDashboards::MODULES[$slug][2] as $name => [$tool, $arguments]) {
            $result = $this->call($context, $tool, $arguments);

            // A source this role is not allowed to use is simply not part of its dashboard. "Could not be read" is for a
            // source that should have been readable and was not.
            if ($result === null && isset($this->refused[$tool])) {
                continue;
            }

            $data[$name] = $result;
        }

        return $data;
    }

    /**
     * The same sources, for the classes this teacher teaches and nothing else. Null when they teach none.
     *
     * Only the modules a teacher sees as "my classes" get here (ModuleRoleLens::TEACHER_SCOPED), and each is scoped the way
     * its own tool allows: by class for attendance, by the class column for exams and meetings, by teacher for the timetable.
     *
     * @return array<string, mixed>|null
     */
    private function ownClasses(McpRequestContext $context, string $slug): ?array
    {
        $pairs = $this->teaching->pairs($context->selectedInstituteId, (int) $context->academicYear, $context->userId);

        if ($pairs === [] && $slug !== 'timetable') {
            return null;
        }

        $pairs = array_slice($pairs, 0, self::MAX_CLASSES);
        $standards = array_values(array_unique(array_column($pairs, 0)));

        return match ($slug) {
            'attendance' => $this->ownAttendance($context, $pairs),
            'exam' => [
                'classes' => $this->filterGroups($this->call($context, 'exams.performance', ['group_by' => 'class']), $standards),
                '_scope' => 'own_classes',
            ],
            'timetable' => [
                'conflicts' => $this->call($context, 'timetable.conflicts', ['teacher_id' => $context->userId, 'limit' => 100]),
                'schedule' => $this->call($context, 'timetable.schedule', ['teacher_id' => $context->userId, 'limit' => 1]),
                '_scope' => 'own_classes',
            ],
            'ptm' => [
                'meetings' => $this->filterMeetings($this->call($context, 'ptm.meetings', ['limit' => 100]), $pairs),
                '_scope' => 'own_classes',
            ],
            default => null,
        };
    }

    /**
     * Attendance over the teacher's classes: one call per class, put together into the figures the page expects. The rate is
     * weighted by how many students each class has, so a big class counts for more than a small one.
     *
     * @param array<int, array{0: int, 1: int}> $pairs
     * @return array<string, mixed>
     */
    private function ownAttendance(McpRequestContext $context, array $pairs): array
    {
        $students = [];
        $weighted = 0.0;
        $judged = 0;
        $unreadable = false;
        $unmarked = [];
        $today = null;

        foreach ($pairs as [$standardId, $divisionId]) {
            $overview = $this->call($context, 'attendance.overview', ['standard_id' => $standardId, 'division_id' => $divisionId, 'days' => 30, 'limit' => 200]);
            $daily = $this->call($context, 'attendance.daily', ['standard_id' => $standardId, 'division_id' => $divisionId, 'limit' => 1]);

            if ($overview === null) {
                $unreadable = true;
            } else {
                $count = (int) ($overview['students_judged'] ?? 0);
                $weighted += (float) ($overview['cohort_attendance_rate'] ?? 0) * $count;
                $judged += $count;
                array_push($students, ...array_values((array) ($overview['students'] ?? [])));
            }

            if ($daily === null) {
                $unreadable = true;
            } else {
                $today ??= $daily;

                if (! ($daily['recorded'] ?? false)) {
                    $first = (array) (($overview['students'][0] ?? null) ?: []);
                    $unmarked[] = trim(($first['standard_name'] ?? (string) $standardId).' '.($first['division_name'] ?? (string) $divisionId));
                }
            }
        }

        usort($students, static fn (array $a, array $b) => ($a['attendance_rate'] ?? 1) <=> ($b['attendance_rate'] ?? 1));
        $rate = $judged > 0 ? $weighted / $judged : null;

        return [
            'overview' => $unreadable && $judged === 0 ? null : [
                'cohort_attendance_rate' => $rate,
                'cohort_attendance_percent' => $rate === null ? '—' : rtrim(rtrim(number_format($rate * 100, 1, '.', ''), '0'), '.').'%',
                'students_judged' => $judged,
                'students' => array_slice($students, 0, 200),
            ],
            'today' => $today === null ? null : ['recorded' => $unmarked === [], 'latest_recorded_date' => $today['latest_recorded_date'] ?? null, 'unmarked_classes' => $unmarked],
            '_scope' => 'own_classes',
        ];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param array<int, int> $standards
     * @return array<string, mixed>|null
     */
    private function filterGroups(?array $payload, array $standards): ?array
    {
        if ($payload === null) {
            return null;
        }

        $payload['groups'] = array_values(array_filter((array) ($payload['groups'] ?? []), static fn (array $g) => in_array((int) ($g['id'] ?? 0), $standards, true)));

        return $payload;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param array<int, array{0: int, 1: int}> $pairs
     * @return array<string, mixed>|null
     */
    private function filterMeetings(?array $payload, array $pairs): ?array
    {
        if ($payload === null) {
            return null;
        }

        $mine = array_map(static fn (array $p) => $p[0].'-'.$p[1], $pairs);
        $payload['meetings'] = array_values(array_filter((array) ($payload['meetings'] ?? []), static fn (array $m) => in_array(($m['standard_id'] ?? 0).'-'.($m['division_id'] ?? 0), $mine, true)));
        $payload['count'] = count($payload['meetings']);

        return $payload;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    private function call(McpRequestContext $context, string $tool, array $arguments): ?array
    {
        try {
            $result = $this->tools->execute($tool, $arguments, $context);
        } catch (AuthorizationException) {
            $this->refused[$tool] = true;

            return null;
        } catch (Throwable) {
            return null;
        }

        $payload = $result['result'] ?? null;

        return is_array($payload) ? $payload : null;
    }
}
