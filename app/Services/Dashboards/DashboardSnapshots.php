<?php

namespace App\Services\Dashboards;

use App\Services\Fees\FeesDashboardInsights;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a dashboard's figures have moved since the day before.
 *
 * A dashboard's figures are read live and keep no history, so "vs yesterday" needs a record of yesterday. This keeps one row per
 * figure per day (`dashboard_kpi_snapshots`) and compares today's figure with the latest earlier day on file.
 *
 * Two kinds of dashboard feed it. The insights dashboards (Fees, Library, Admissions, Students) send their figures as numbers under
 * fixed keys, listed in TRACKED with how each is shown and which direction is better. The module dashboards send formatted text
 * ("92.4", "₹3.97 cr", "1,240"); a figure is tracked only when that text is a plain number with an optional ₹, % or unit, so
 * "200+" or "All marked" are never turned into a number they do not state.
 *
 * Only a school-wide view is recorded: a teacher's own-classes figures would make tomorrow's comparison for the principal wrong.
 * A missing table or any failure returns null; the dashboard simply shows no comparison.
 */
class DashboardSnapshots
{
    /** The insights dashboards' figures: slug => key => [label, format (count|money|percent), better (up|down|null)]. */
    public const TRACKED = [
        'fees' => [
            'collected' => ['Fees collected', 'money', 'up'],
            'outstanding' => ['Outstanding', 'money', 'down'],
            'overdue' => ['Overdue', 'money', 'down'],
            'collection_rate' => ['Collection rate', 'percent', 'up'],
            'students_owing' => ['Students owing', 'count', 'down'],
            'students_paying' => ['Students paying', 'count', 'up'],
            'receipts' => ['Receipts', 'count', 'up'],
        ],
        'library' => [
            'on_loan' => ['Books on loan', 'count', null],
            'overdue' => ['Books overdue', 'count', 'down'],
            'due_week' => ['Due this week', 'count', null],
            'longest_late' => ['Longest overdue (days)', 'count', 'down'],
            'returned_30' => ['Returned, last 30 days', 'count', null],
        ],
        'admissions' => [
            'enquiries' => ['Enquiries', 'count', 'up'],
            'applications' => ['Applications', 'count', 'up'],
            'registrations' => ['Registrations', 'count', 'up'],
            'conversion' => ['Enquiry to registration', 'percent', 'up'],
            'overdue_followups' => ['Follow-ups overdue', 'count', 'down'],
            'no_followup' => ['Enquiries never followed up', 'count', 'down'],
        ],
        'students' => [
            'students' => ['Students', 'count', null],
            'left' => ['Students who left', 'count', 'down'],
        ],
    ];

    /** A module-dashboard figure whose label says which way is better. */
    private const WORSE_WHEN_UP = '/\b(overdue|open|waiting|pending|below|under|late|not |unmarked|double|conflict|affected|left|lost|missing|unanswered|outstanding|defaulter)/i';

    private const BETTER_WHEN_UP = '/\b(collected|collection|attendance|conversion|registered|registrations|paying|completed|closed|resolved|returned)\b/i';

    /** How many days back the comparison looks for an earlier snapshot, and how many days the trend shows. */
    private const LOOKBACK_DAYS = 8;

    private const TREND_DAYS = 7;

    /**
     * The figures of a dashboard payload's `kpis`, as numbers.
     *
     * @param array<int|string, mixed> $kpis Either a list of {label, value} (module dashboards) or key => number (insights).
     * @return array<string, array{label: string, value: float, display: string, format: string, better: string|null}>
     */
    public static function extract(string $slug, array $kpis): array
    {
        $out = [];

        if (array_is_list($kpis)) {
            $labels = array_count_values(array_map(static fn ($k) => is_array($k) ? (string) ($k['label'] ?? '') : '', $kpis));

            foreach ($kpis as $k) {
                $label = is_array($k) ? trim((string) ($k['label'] ?? '')) : '';
                $text = is_array($k) && isset($k['value']) ? (string) $k['value'] : '';

                // A label used twice is two different figures under one name; neither can be followed from day to day.
                if ($label === '' || $text === '' || ($labels[$label] ?? 0) > 1 || ($parsed = self::parse($text)) === null) {
                    continue;
                }

                $better = preg_match(self::WORSE_WHEN_UP, $label) === 1 ? 'down' : (preg_match(self::BETTER_WHEN_UP, $label) === 1 ? 'up' : null);
                $out[$label] = ['label' => $label, 'value' => $parsed[0], 'display' => $text, 'format' => $parsed[1], 'better' => $better];
            }

            return $out;
        }

        foreach (self::TRACKED[$slug] ?? [] as $key => [$label, $format, $better]) {
            if (! isset($kpis[$key]) || ! is_numeric($kpis[$key])) {
                continue;
            }

            $value = (float) $kpis[$key];
            $out[$key] = ['label' => $label, 'value' => $value, 'display' => self::show($value, $format), 'format' => $format, 'better' => $better];
        }

        return $out;
    }

    /** A plain number with an optional ₹, % or unit as [value, format], or null for anything else. */
    public static function parse(string $text): ?array
    {
        if (preg_match('/^\s*(₹)?\s*(-?\d[\d,]*(?:\.\d+)?)\s*(%|cr|crore|lakh|lac|l|k)?\s*$/iu', $text, $m) !== 1) {
            return null;
        }

        $value = (float) str_replace(',', '', $m[2]);
        $unit = strtolower($m[3] ?? '');
        $value *= match ($unit) {
            'cr', 'crore' => 10000000,
            'lakh', 'lac', 'l' => 100000,
            'k' => 1000,
            default => 1,
        };

        return [$value, $m[1] !== '' ? 'money' : ($unit === '%' ? 'percent' : 'count')];
    }

    public static function show(float $value, string $format): string
    {
        return match ($format) {
            'money' => FeesDashboardInsights::rupees($value),
            'percent' => rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').'%',
            default => number_format($value, floor($value) === $value ? 0 : 1),
        };
    }

    private static function showDelta(float $delta, string $format): string
    {
        $sign = $delta > 0 ? '+' : '−';
        $abs = abs($delta);

        return $sign.match ($format) {
            'money' => FeesDashboardInsights::rupees($abs),
            'percent' => rtrim(rtrim(number_format($abs, 1, '.', ''), '0'), '.').' pts',
            default => number_format($abs, floor($abs) === $abs ? 0 : 1),
        };
    }

    /**
     * Today's figures against the latest earlier snapshot, as the dashboard shows them.
     *
     * @param array<string, array{label: string, value: float, display: string, format: string, better: string|null}> $metrics
     * @param array<string, array{value: float, taken_on: string}> $previous The latest snapshot before today, by key.
     * @param array<string, array<string, float>> $history Per key, the recent days' values by date (today included), oldest first.
     * @return array<string, mixed>|null
     */
    public static function compare(array $metrics, array $previous, array $history, string $today): ?array
    {
        if ($metrics === []) {
            return null;
        }

        $items = [];
        $since = null;

        foreach ($metrics as $key => $m) {
            $before = $previous[$key] ?? null;

            if ($before === null) {
                continue;
            }

            $delta = $m['value'] - $before['value'];
            $since = $since === null ? $before['taken_on'] : max($since, $before['taken_on']);
            $moved = abs($delta) >= 0.005;
            $good = ! $moved || $m['better'] === null ? null : (($delta > 0) === ($m['better'] === 'up'));

            $items[] = [
                'label' => $m['label'],
                'now' => $m['display'],
                'before' => self::show((float) $before['value'], $m['format']),
                'change' => $moved ? self::showDelta($delta, $m['format']) : 'No change',
                'direction' => ! $moved ? 'flat' : ($delta > 0 ? 'up' : 'down'),
                'tone' => $good === null ? 'neutral' : ($good ? 'good' : 'bad'),
                'since' => $before['taken_on'],
                'trend' => array_values(array_map('floatval', $history[$key] ?? [])),
                '_rank' => ($good === false ? 2 : ($moved ? 1 : 0)) * 1000000 + ($before['value'] != 0.0 ? abs($delta / $before['value']) * 1000 : abs($delta)),
            ];
        }

        if ($items === []) {
            // Figures are on file from today but nothing earlier: say so rather than show nothing.
            return ['since' => null, 'started' => $today, 'items' => []];
        }

        usort($items, static fn (array $a, array $b) => $b['_rank'] <=> $a['_rank']);
        $items = array_map(static function (array $i) {
            unset($i['_rank']);

            return $i;
        }, array_slice($items, 0, 8));

        return ['since' => $since, 'started' => null, 'items' => $items];
    }

    /**
     * Records today's figures and returns how they compare with the latest earlier day. Null when there is nothing to track,
     * the table is missing, or this view is not school-wide.
     *
     * @param array<int|string, mixed> $kpis
     * @param array{view?: string} $lens
     * @return array<string, mixed>|null
     */
    public static function changesFor(string $slug, int $tenant, ?int $year, array $kpis, array $lens, ?string $today = null): ?array
    {
        if (! in_array($lens['view'] ?? '', ['leadership', 'board', 'desk'], true)) {
            return null;
        }

        $today ??= date('Y-m-d');
        $metrics = self::extract($slug, $kpis);

        if ($metrics === []) {
            return null;
        }

        try {
            if (! Schema::hasTable('dashboard_kpi_snapshots')) {
                return null;
            }

            self::record($slug, $tenant, $year, $metrics, $today);

            return self::compare($metrics, self::previous($slug, $tenant, $year, $today), self::history($slug, $tenant, $year, $today), $today);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, array{label: string, value: float, display: string, format: string, better: string|null}> $metrics */
    public static function record(string $slug, int $tenant, ?int $year, array $metrics, string $day): void
    {
        $now = now();
        $rows = [];

        foreach ($metrics as $key => $m) {
            $rows[] = [
                'sub_institute_id' => $tenant, 'syear' => $year ?? 0, 'slug' => $slug, 'kpi_key' => mb_substr($key, 0, 120),
                'label' => mb_substr($m['label'], 0, 160), 'value' => round($m['value'], 2), 'display' => mb_substr($m['display'], 0, 60),
                'format' => $m['format'], 'taken_on' => $day, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        DB::table('dashboard_kpi_snapshots')->upsert($rows, ['sub_institute_id', 'syear', 'slug', 'kpi_key', 'taken_on'], ['label', 'value', 'display', 'format', 'updated_at']);
    }

    /** @return array<string, array{value: float, taken_on: string}> */
    private static function previous(string $slug, int $tenant, ?int $year, string $today): array
    {
        $rows = DB::table('dashboard_kpi_snapshots')
            ->where('sub_institute_id', $tenant)->where('syear', $year ?? 0)->where('slug', $slug)
            ->where('taken_on', '<', $today)->where('taken_on', '>=', date('Y-m-d', strtotime($today.' -'.self::LOOKBACK_DAYS.' days')))
            ->orderByDesc('taken_on')->get(['kpi_key', 'value', 'taken_on']);

        $out = [];

        foreach ($rows as $r) {
            $out[$r->kpi_key] ??= ['value' => (float) $r->value, 'taken_on' => (string) $r->taken_on];
        }

        return $out;
    }

    /** @return array<string, array<string, float>> */
    private static function history(string $slug, int $tenant, ?int $year, string $today): array
    {
        $rows = DB::table('dashboard_kpi_snapshots')
            ->where('sub_institute_id', $tenant)->where('syear', $year ?? 0)->where('slug', $slug)
            ->where('taken_on', '<=', $today)->where('taken_on', '>', date('Y-m-d', strtotime($today.' -'.self::TREND_DAYS.' days')))
            ->orderBy('taken_on')->get(['kpi_key', 'value', 'taken_on']);

        $out = [];

        foreach ($rows as $r) {
            $out[$r->kpi_key][(string) $r->taken_on] = (float) $r->value;
        }

        return $out;
    }
}
