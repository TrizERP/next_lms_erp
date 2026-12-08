<?php

namespace App\Domain\AI\DevPilot\Work;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Human-readable references (REQ-2026-0001, TSK-2026-0042), numbered per institute and year. Soft-deleted rows still
 * hold their number, so a reference is never reused. Two writers racing for the same number are separated by the
 * tenant+reference unique index: the loser retries with the next number.
 */
final class ReferenceGenerator
{
    public static function next(string $table, string $prefix, int $subInstituteId, ?int $year = null): string
    {
        $stem = sprintf('%s-%d-', $prefix, $year ?? (int) now()->format('Y'));
        $refs = DB::table($table)->where('sub_institute_id', $subInstituteId)->where('reference', 'like', $stem . '%')->pluck('reference');
        $max = 0;
        foreach ($refs as $ref) {
            $max = max($max, (int) substr((string) $ref, strlen($stem)));
        }

        return $stem . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Run `$insert` with a fresh reference, retrying when another writer took the same number first.
     *
     * @template T
     * @param  callable(string): T  $insert
     * @return T
     */
    public static function insertWithReference(string $table, string $prefix, int $subInstituteId, callable $insert, int $tries = 3): mixed
    {
        for ($i = 1; ; $i++) {
            try {
                return $insert(self::next($table, $prefix, $subInstituteId));
            } catch (QueryException $e) {
                if ($i >= $tries || ! self::isUniqueViolation($e)) {
                    throw $e;
                }
            }
        }
    }

    private static function isUniqueViolation(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[0] ?? $e->getCode());

        return $code === '23000' || $code === '23505' || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
