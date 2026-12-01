<?php

namespace App\Services\Queue;

use Illuminate\Support\Facades\Cache;

/**
 * Why an AI job did not finish and when: the structured record behind the one-line failure note the AI Stack screen already reads
 * (GenerateStudyDocumentJob::failureKey). Kept in the cache for a day; nothing is stored in a table (that is a later phase).
 *
 * `state` is `failed` (final) or `retrying` (a transient failure, run again at `retry_at`).
 */
final class JobOutcome
{
    private const TTL = 86400;

    public static function key(string $jobKey): string
    {
        return 'ai-job:outcome:' . $jobKey;
    }

    /**
     * @param array<string,mixed> $extra
     */
    public static function put(string $jobKey, string $state, string $reason, string $kind, int $attempt, array $extra = []): void
    {
        try {
            Cache::put(self::key($jobKey), [
                'state' => $state,
                'reason' => mb_substr($reason, 0, 400),
                'kind' => $kind,
                'attempt' => $attempt,
                'at' => date('c'),
            ] + $extra, self::TTL);
        } catch (\Throwable) {
        }
    }

    /** @return array<string,mixed>|null */
    public static function get(string $jobKey): ?array
    {
        try {
            $value = Cache::get(self::key($jobKey));
        } catch (\Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    public static function forget(string $jobKey): void
    {
        try {
            Cache::forget(self::key($jobKey));
        } catch (\Throwable) {
        }
    }
}
