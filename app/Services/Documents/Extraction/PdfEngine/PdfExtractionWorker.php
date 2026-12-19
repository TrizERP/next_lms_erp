<?php

namespace App\Services\Documents\Extraction\PdfEngine;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Heartbeat, status, and safe detached launcher for the dedicated `pdf_extraction` queue worker.
 *
 * Mirrors QuestionPaperWorkerHeartbeat (scoped strictly to the `pdf_extraction` connection so a
 * `default` or `ai_docs` worker never makes curriculum/textbook extraction look healthy) and
 * BackgroundTick (idempotent detached spawn on Windows/POSIX with a short launch lock).
 */
class PdfExtractionWorker
{
    public const HEARTBEAT_KEY = 'pdf-extraction:queue-worker';
    public const LAUNCH_KEY = 'pdf-extraction:queue-worker:launch';
    public const IDLE_FRESH_SECONDS = 60;
    public const BUSY_FRESH_SECONDS = 2400;

    public static function connection(): string
    {
        return (string) config('pdf_engine.queue_connection', 'pdf_extraction');
    }

    public static function queue(): string
    {
        return (string) config('pdf_engine.queue', 'pdf-extraction');
    }

    public static function timeout(): int
    {
        return max(300, (int) config('pdf_engine.job_timeout_seconds', 2280));
    }

    public static function beat(bool $busy = false): void
    {
        try {
            $ttl = max(self::BUSY_FRESH_SECONDS, self::timeout() + 120);
            Cache::put(self::HEARTBEAT_KEY, ['at' => time(), 'busy' => $busy], $ttl);
        } catch (Throwable) {
            // A cache write issue only affects status display; it must never interrupt a job.
        }
    }

    /**
     * @return array{
     *     state: 'active'|'busy'|'starting'|'not_detected'|'inline',
     *     running: bool,
     *     waiting: int,
     *     reserved: int,
     *     queue: string,
     *     connection: string,
     *     last_beat_at: int|null,
     *     can_start: bool
     * }
     */
    public static function status(?int $now = null): array
    {
        $now = $now ?? time();
        $connection = self::connection();
        $queue = self::queue();
        $waiting = 0;
        $reserved = 0;
        $lastBeatAt = null;

        if (config('queue.default') === 'sync' && $connection === 'sync') {
            return [
                'state' => 'inline',
                'running' => true,
                'waiting' => 0,
                'reserved' => 0,
                'queue' => $queue,
                'connection' => $connection,
                'last_beat_at' => null,
                'can_start' => false,
            ];
        }

        try {
            if (Schema::hasTable('jobs')) {
                $retryAfter = (int) config("queue.connections.{$connection}.retry_after", self::timeout() + 300);
                $staleBefore = $now - max(300, $retryAfter);

                $waiting = (int) DB::table('jobs')
                    ->where('queue', $queue)
                    ->whereNull('reserved_at')
                    ->count();

                $reserved = (int) DB::table('jobs')
                    ->where('queue', $queue)
                    ->whereNotNull('reserved_at')
                    ->where('reserved_at', '>=', $staleBefore)
                    ->count();
            }
        } catch (Throwable) {
            // Keep counts at 0 if the jobs table cannot be read.
        }

        $state = 'not_detected';

        try {
            $beat = Cache::get(self::HEARTBEAT_KEY);
            if (is_array($beat) && isset($beat['at'])) {
                $lastBeatAt = (int) $beat['at'];
                $age = $now - $lastBeatAt;
                $busyLimit = max(self::BUSY_FRESH_SECONDS, self::timeout() + 120);

                if (! empty($beat['busy']) && $age <= $busyLimit) {
                    $state = 'busy';
                } elseif (empty($beat['busy']) && $age <= self::IDLE_FRESH_SECONDS) {
                    $state = 'active';
                }
            }
        } catch (Throwable) {
            // Fall through to DB-based / launch-lock detection.
        }

        // A worker running on another host sharing the same database will hold a fresh reservation.
        if ($state === 'not_detected' && $reserved > 0) {
            $state = 'busy';
        }

        if ($state === 'not_detected') {
            try {
                if (Cache::has(self::LAUNCH_KEY)) {
                    $state = 'starting';
                }
            } catch (Throwable) {
                // Ignore cache errors.
            }
        }

        return [
            'state' => $state,
            'running' => in_array($state, ['active', 'busy', 'inline'], true),
            'waiting' => $waiting,
            'reserved' => $reserved,
            'queue' => $queue,
            'connection' => $connection,
            'last_beat_at' => $lastBeatAt,
            'can_start' => $state === 'not_detected',
        ];
    }

    /**
     * Spawn a detached `php artisan queue:work` for `pdf_extraction` unless one is already running or starting.
     *
     * @return array<string, mixed>
     */
    public static function start(): array
    {
        $current = self::status();
        if ($current['running']) {
            return $current + ['started' => false, 'already_running' => true];
        }

        try {
            if (! Cache::add(self::LAUNCH_KEY, 1, 15)) {
                return self::status() + ['started' => false, 'already_running' => true];
            }

            $php = preg_match('/php(\.exe)?$/i', PHP_BINARY) ? PHP_BINARY : 'php';
            $artisan = base_path('artisan');
            $connection = self::connection();
            $queue = self::queue();
            $timeout = self::timeout();

            $cmdArgs = sprintf(
                'queue:work %s --queue=%s --sleep=3 --tries=1 --timeout=%d --max-time=3600',
                escapeshellarg($connection),
                escapeshellarg($queue),
                $timeout
            );

            if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
                pclose(popen('start /B "" "' . $php . '" "' . $artisan . '" ' . $cmdArgs . ' > NUL 2>&1', 'r'));
            } else {
                exec('"' . $php . '" "' . $artisan . '" ' . $cmdArgs . ' > /dev/null 2>&1 &');
            }

            $next = self::status();
            $next['state'] = $next['running'] ? $next['state'] : 'starting';
            $next['can_start'] = false;

            return $next + ['started' => true, 'already_running' => false];
        } catch (Throwable $e) {
            Cache::forget(self::LAUNCH_KEY);
            Log::warning('Could not start PDF extraction queue worker: ' . $e->getMessage());

            return self::status() + [
                'started' => false,
                'already_running' => false,
                'error' => 'Could not start the PDF extraction worker on this server.',
            ];
        }
    }
}
