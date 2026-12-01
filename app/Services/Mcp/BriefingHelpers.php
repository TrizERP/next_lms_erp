<?php

namespace App\Services\Mcp;

/**
 * The small wording helpers the briefing builders share: a count with the right singular or plural, a number without a trailing
 * ".0", a date as people write it, how many days ago, the empty answer, and the latest date in a column.
 */
trait BriefingHelpers
{
    /** @return array{headline: string, sections: array<int, array<string, mixed>>} */
    private static function none(string $headline, ?string $note = null): array
    {
        return ['headline' => $headline, 'sections' => $note === null ? [] : [['kind' => 'text', 'title' => 'What this does not say', 'body' => $note]]];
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
        $t = strtotime(substr($ymd, 0, 10));

        return $t === false || $ymd === '' ? $ymd : date('j M Y', $t);
    }

    private static function days(string $from, string $today): string
    {
        $a = strtotime(substr($from, 0, 10));
        $b = strtotime($today);

        return $a === false || $b === false ? '' : self::plural(max((int) round(($b - $a) / 86400), 0), 'day');
    }

    /**
     * The latest value of a date column among rows, or null.
     *
     * @param array<int, mixed> $rows
     */
    private static function latest(array $rows, string $column): ?string
    {
        $dates = array_filter(array_map(static fn ($r) => is_array($r) ? (string) ($r[$column] ?? '') : '', $rows), static fn (string $d) => $d !== '');

        return $dates === [] ? null : max($dates);
    }

    /** A records item without the empty parts. */
    private static function item(string $title, ?string $badge = null, string $tone = 'neutral', array $lines = []): array
    {
        return array_filter(['title' => $title, 'badge' => $badge, 'tone' => $tone, 'lines' => array_values(array_filter($lines, static fn ($l) => $l !== null && $l !== ''))], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
