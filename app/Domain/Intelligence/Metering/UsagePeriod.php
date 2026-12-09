<?php

namespace App\Domain\Intelligence\Metering;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The reporting period a command was asked for: a calendar month (`2027-01`) or an explicit `from` (inclusive) and `to` (exclusive)
 * day. Boundaries are midnight in the application's timezone, because that is the timezone `created_at` is stored in; a month is
 * therefore never cut at a different hour from the one the rows were written in.
 */
final class UsagePeriod
{
    /**
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable} from (inclusive), to (exclusive)
     *
     * @throws InvalidArgumentException
     */
    public static function resolve(?string $month, ?string $from, ?string $to, string $timezone, DateTimeImmutable $now): array
    {
        $zone = new DateTimeZone($timezone);

        if ($month !== null && $month !== '') {
            if ($from !== null || $to !== null) {
                throw new InvalidArgumentException('Use either --month or --from/--to, not both.');
            }
            $start = self::day($month . '-01', $zone, 'Y-m-d');
            if ($start === null || $start->format('Y-m') !== $month) {
                throw new InvalidArgumentException('--month must look like 2027-01.');
            }

            return [$start, $start->modify('first day of next month')];
        }

        if (($from === null) !== ($to === null)) {
            throw new InvalidArgumentException('Give both --from and --to, or use --month.');
        }

        if ($from === null) {
            $start = $now->setTimezone($zone)->modify('first day of this month')->setTime(0, 0);

            return [$start, $now->setTimezone($zone)->modify('tomorrow')->setTime(0, 0)];
        }

        $start = self::day($from, $zone, 'Y-m-d');
        $end = self::day((string) $to, $zone, 'Y-m-d');
        if ($start === null || $end === null) {
            throw new InvalidArgumentException('--from and --to must look like 2027-01-31.');
        }
        if ($end <= $start) {
            throw new InvalidArgumentException('--to must be after --from (it is the first day NOT included).');
        }

        return [$start, $end];
    }

    private static function day(string $value, DateTimeZone $zone, string $format): ?DateTimeImmutable
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}(-[0-9]{2})?$/D', $value) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $zone);

        return $date !== false && $date->format($format) === $value ? $date : null;
    }
}
