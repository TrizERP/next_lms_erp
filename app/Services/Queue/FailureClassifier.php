<?php

namespace App\Services\Queue;

/**
 * Transient or permanent? The only question that decides whether an AI job is asked to run again.
 *
 * Transient: the provider (or the network to it) was busy, rate limiting, down or slow; the same request can succeed a little later.
 * Permanent: anything else. A document that failed validation, a missing chapter or textbook, a refused or missing API key, no balance,
 * a malformed request or an unknown error is NOT retried: asking the model again costs money and gets the same answer. The default is
 * permanent on purpose.
 *
 * It reads the (http status, message) a generator returns, because the study-document generator catches provider exceptions and returns
 * them as such (ContentGenerationService::readableApiError and "could not be written: ...").
 */
final class FailureClassifier
{
    public const TRANSIENT = 'transient';
    public const PERMANENT = 'permanent';

    /** Messages that mean "fix the account or the settings first", whatever the status code. */
    private const PERMANENT_HINTS = '/insufficient balance|returned 40[0-4]|HTTP 40[0-4]|api key|billing limit|quota or billing|not configured|no usable|not permitted|not found|rejected its api|failed validation|no extracted textbook|chapter was not found/i';

    private const TRANSIENT_HINTS = '/timed? ?out|timeout|connection|could not resolve|temporar|busy|overload|rate.?limit|try again|unavailable|high demand|returned (408|425|429|5\d\d)|HTTP (408|425|429|5\d\d)/i';

    public static function classify(?int $http, ?string $message = null): string
    {
        $message = (string) $message;

        // The provider governor paused every provider (circuit open / at its limit) and made no request: temporary by definition, and the
        // message says when to come back. Checked first because it names the reasons ("credit", "rate limited") that mean "permanent" elsewhere.
        if (preg_match('/AI providers are temporarily paused/i', $message) === 1) {
            return self::TRANSIENT;
        }

        if ($http !== null && in_array($http, [400, 401, 402, 403, 404, 409, 410, 413, 415, 422], true)) {
            return self::PERMANENT;
        }

        if (preg_match(self::PERMANENT_HINTS, $message) === 1) {
            return self::PERMANENT;
        }

        if ($http !== null && in_array($http, [408, 425, 429, 502, 503, 504], true)) {
            return self::TRANSIENT;
        }

        if (preg_match(self::TRANSIENT_HINTS, $message) === 1) {
            return self::TRANSIENT;
        }

        return self::PERMANENT;
    }

    public static function isTransient(?int $http, ?string $message = null): bool
    {
        return self::classify($http, $message) === self::TRANSIENT;
    }

    /** "Try again in about N seconds": the wait a paused provider (circuit breaker) asked for, when the message carries one. */
    public static function retryAfterSeconds(?string $message): ?int
    {
        return preg_match('/try again in about (\d+) seconds/i', (string) $message, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Seconds to wait before attempt number $attempt + 1: base x 2^(attempt-1), capped, then +/- jitter.
     * $random is a 0..1 number (injectable so a test is exact).
     */
    public static function backoffSeconds(string $pool, int $attempt, ?float $random = null): int
    {
        $base = max(1, (int) config("ai_queue.{$pool}.backoff_base_seconds", 60));
        $cap = max($base, (int) config("ai_queue.{$pool}.backoff_cap_seconds", 900));
        $jitter = max(0.0, min(0.9, (float) config("ai_queue.{$pool}.backoff_jitter", 0.2)));

        $delay = min($cap, $base * (2 ** max(0, $attempt - 1)));
        $random ??= mt_rand() / mt_getrandmax();

        return max(1, (int) round($delay * (1 + $jitter * (2 * $random - 1))));
    }
}
