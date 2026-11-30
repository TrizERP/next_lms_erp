<?php

namespace App\Services\AI\Pipeline;

use Carbon\Carbon;

/**
 * `timetable.week_day` is a one-letter code, not a number: M T W H F S (U for Sunday).
 * Anything that compares a calendar date with the timetable has to go through this.
 */
final class Weekday
{
    public const NAMES = ['M' => 'Monday', 'T' => 'Tuesday', 'W' => 'Wednesday', 'H' => 'Thursday', 'F' => 'Friday', 'S' => 'Saturday', 'U' => 'Sunday'];

    public const ORDER = ['M' => 1, 'T' => 2, 'W' => 3, 'H' => 4, 'F' => 5, 'S' => 6, 'U' => 7];

    /** The stored value as a one-letter code; accepts legacy numbers 1-7 and full names. Empty when unrecognised. */
    public static function code(mixed $raw): string
    {
        $v = strtoupper(trim((string) $raw));
        if ($v === '') {
            return '';
        }
        if (ctype_digit($v)) {
            return (string) (array_search((int) $v, self::ORDER, true) ?: '');
        }
        if (strlen($v) > 1) {
            foreach (self::NAMES as $code => $name) {
                if (strcasecmp($name, $v) === 0) {
                    return $code;
                }
            }

            return '';
        }

        return isset(self::NAMES[$v]) ? $v : '';
    }

    public static function fromDate(string $date): string
    {
        try {
            return (string) array_search(Carbon::parse($date)->dayOfWeekIso, self::ORDER, true);
        } catch (\Throwable) {
            return '';
        }
    }

    public static function name(string $code): string
    {
        return self::NAMES[$code] ?? 'Unrecognised day';
    }
}
