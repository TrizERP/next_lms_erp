<?php

namespace App\Services\Dashboards;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the Brain's nightly intelligence run found about a module, for that module's dashboard.
 *
 * The dashboards' figures are read live. The Brain's signals are different: they are findings raised by rules ("119 of 306 staff
 * have no joining date"), refreshed by `brain:intelligence` each night from the day before's data. This reads them back so a
 * dashboard can say what is NEW since yesterday, what was RESOLVED since yesterday, and what has got worse or better since a
 * finding was first raised, and how fresh the last run is.
 *
 * Nothing is computed here that the signal does not already say; a module the Brain has no rules for returns null and the
 * dashboard shows nothing, rather than an empty "all clear". Who may see it follows the dashboard's role lens: the findings are
 * school-wide, so a person whose view is limited to their own classes, or who is not meant to see the module, gets nothing.
 */
class IntelligenceFeed
{
    /** Dashboard slug => the Brain's module names for it. A slug not listed has no intelligence rules. */
    public const MODULES = [
        'fees' => ['fees'],
        'attendance' => ['attendance'],
        'exam' => ['result'],
        'timetable' => ['academic'],
        'inventory' => ['inventory'],
        'visitor-management' => ['visitor'],
        'front-desk' => ['visitor'],
        'inward-outward' => ['correspondence'],
        'communication' => ['communication'],
        'hostel' => ['hostel'],
        'library' => ['library'],
        'transport' => ['transport'],
        'admissions' => ['admissions'],
        'students' => ['student'],
    ];

    /** Rules written before findings carried a module name are told apart by the start of their key. */
    private const PREFIX = ['fee' => 'fees', 'attendance' => 'attendance', 'result' => 'result', 'homework' => 'homework', 'student' => 'student'];

    private const SEVERITY = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];

    private const SHOWN = 5;

    /** A run older than this many days is called out as stale. */
    private const STALE_AFTER_DAYS = 2;

    /**
     * @param array{view?: string, people?: bool, allowed?: bool} $lens The caller's lens for this dashboard.
     * @return array<string, mixed>|null Null when there is nothing to say or it is not for this reader.
     */
    public static function for(string $slug, int $tenant, ?int $year, array $lens, ?string $now = null): ?array
    {
        $brain = self::MODULES[$slug] ?? null;

        if ($brain === null || ($lens['allowed'] ?? true) === false || ! in_array($lens['view'] ?? '', ['leadership', 'board', 'desk'], true)) {
            return null;
        }

        try {
            if (! Schema::hasTable('hpbrain_signals')) {
                return null;
            }

            $rows = DB::table('hpbrain_signals')
                ->where('tenant_id', (string) $tenant)
                ->when($year !== null, static fn ($q) => $q->where('syear', $year))
                ->get(['rule_key', 'severity', 'status', 'created_date', 'updated_date', 'metadata'])
                ->all();
        } catch (\Throwable) {
            return null;
        }

        return self::compose($rows, $brain, (bool) ($lens['people'] ?? false), $now ?? now()->toDateTimeString());
    }

    /**
     * @param array<int, object> $rows Signals of one school and year.
     * @param array<int, string> $brain The Brain module names this dashboard shows.
     * @return array<string, mixed>|null
     */
    public static function compose(array $rows, array $brain, bool $detail, string $now): ?array
    {
        if ($rows === []) {
            return null;
        }

        // The last run is read from every signal of the school, not just this module's: a run that found nothing for this module
        // still ran.
        $lastRun = max(array_map(static fn ($r) => (string) ($r->updated_date ?? ''), $rows));
        $sinceYesterday = date('Y-m-d 00:00:00', strtotime($now.' -1 day'));

        $mine = [];

        foreach ($rows as $r) {
            $meta = json_decode((string) ($r->metadata ?? ''), true);
            $meta = is_array($meta) ? $meta : [];
            $module = (string) ($meta['module'] ?? self::PREFIX[preg_replace('/_.*/', '', (string) $r->rule_key)] ?? '');

            if (in_array($module, $brain, true)) {
                $mine[] = [$r, $meta];
            }
        }

        if ($mine === []) {
            return null;
        }

        $open = [];
        $resolved = 0;

        foreach ($mine as [$r, $meta]) {
            if (in_array((string) $r->status, ['resolved', 'dismissed'], true)) {
                $resolved += (string) ($r->updated_date ?? '') >= $sinceYesterday ? 1 : 0;

                continue;
            }

            $affected = isset($meta['affectedCount']) ? (int) $meta['affectedCount'] : null;
            $first = isset($meta['firstCount']) ? (int) $meta['firstCount'] : null;

            $open[] = array_filter([
                'title' => (string) ($meta['title'] ?? $r->rule_key),
                'severity' => (string) $r->severity,
                'is_new' => (string) ($r->created_date ?? '') >= $sinceYesterday,
                'affected' => $affected,
                'total' => isset($meta['totalCount']) ? (int) $meta['totalCount'] : null,
                'unit' => $meta['affectedUnit'] ?? null,
                // How the finding has moved since it was first raised: positive means more affected than when first seen.
                'change_since_first_seen' => $affected !== null && $first !== null && $first !== $affected ? $affected - $first : null,
                'first_seen' => isset($meta['firstSeenAt']) ? substr((string) $meta['firstSeenAt'], 0, 10) : substr((string) ($r->created_date ?? ''), 0, 10),
                // Names are not for everyone; the wording of a finding and the step it asks for are for those who act on it.
                'what' => $detail ? ($meta['whatHappened'] ?? null) : null,
                'action' => $detail ? ($meta['recommendedAction'] ?? null) : null,
                'owner' => $meta['owner'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        usort($open, static fn (array $a, array $b) => [(int) ($b['is_new'] ?? false), self::SEVERITY[$b['severity']] ?? 0, $b['affected'] ?? 0] <=> [(int) ($a['is_new'] ?? false), self::SEVERITY[$a['severity']] ?? 0, $a['affected'] ?? 0]);

        $ageDays = max((int) floor((strtotime($now) - strtotime($lastRun)) / 86400), 0);

        return [
            'as_of' => substr($lastRun, 0, 10),
            'age_days' => $ageDays,
            'stale' => $ageDays > self::STALE_AFTER_DAYS,
            'open' => count($open),
            'new_since_yesterday' => count(array_filter($open, static fn (array $o) => $o['is_new'] ?? false)),
            'resolved_since_yesterday' => $resolved,
            'worse' => count(array_filter($open, static fn (array $o) => ($o['change_since_first_seen'] ?? 0) > 0)),
            'better' => count(array_filter($open, static fn (array $o) => ($o['change_since_first_seen'] ?? 0) < 0)),
            'items' => array_slice($open, 0, self::SHOWN),
            'more' => max(count($open) - self::SHOWN, 0),
        ];
    }
}
