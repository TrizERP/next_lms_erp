<?php

namespace App\Services\Evaluation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Heartbeat, status, and safe detached launcher for the dedicated `exam_evaluation` queue worker.
 *
 * Mirrors PdfExtractionWorker: scoped strictly to the `exam_evaluation` connection so a
 * `default` or `pdf_extraction` worker never makes answer-sheet evaluation look healthy, and
 * uses a short launch lock so concurrent uploads or button clicks never spawn duplicate workers.
 */
class ExamEvaluationWorker
{
    public const CONNECTION = 'exam_evaluation';
    public const QUEUE = 'exam-evaluation';
    public const HEARTBEAT_KEY = 'exam-evaluation:queue-worker';
    public const LAUNCH_KEY = 'exam-evaluation:queue-worker:launch';
    public const IDLE_FRESH_SECONDS = 60;
    public const BUSY_FRESH_SECONDS = 780;
    public const JOB_TIMEOUT_SECONDS = 600;
    public const JOB_TRIES = 4;

    public static function connection(): string
    {
        if (config('queue.default') === 'sync') {
            return 'sync';
        }

        return self::CONNECTION;
    }

    public static function queue(): string
    {
        return (string) config('queue.connections.' . self::CONNECTION . '.queue', self::QUEUE);
    }

    public static function timeout(): int
    {
        return self::JOB_TIMEOUT_SECONDS;
    }

    public static function beat(bool $busy = false): void
    {
        try {
            $ttl = max(self::BUSY_FRESH_SECONDS, self::timeout() + 180);
            Cache::put(self::HEARTBEAT_KEY, ['at' => time(), 'busy' => $busy], $ttl);
        } catch (Throwable) {
            // Status display only; never interrupt a running evaluation job.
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

        if ($connection === 'sync') {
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
                $retryAfter = (int) config("queue.connections.{$connection}.retry_after", self::timeout() + 60);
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
                $busyLimit = max(self::BUSY_FRESH_SECONDS, self::timeout() + 180);

                if (! empty($beat['busy']) && $age <= $busyLimit) {
                    $state = 'busy';
                } elseif (empty($beat['busy']) && $age <= self::IDLE_FRESH_SECONDS) {
                    $state = 'active';
                }
            }
        } catch (Throwable) {
            // Fall through to DB-based / launch-lock detection.
        }

        // Another host sharing the same DB will hold a fresh reservation on this queue.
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
     * Automatically ensure a dedicated worker is running when an evaluation job is dispatched.
     * Safe no-op in inline/sync mode, unit tests, or when a worker is already active/starting.
     *
     * @return array<string, mixed>|null
     */
    public static function ensureRunning(): ?array
    {
        if (app()->runningUnitTests() || self::connection() === 'sync') {
            return null;
        }

        $current = self::status();
        if ($current['running'] || $current['state'] === 'starting') {
            return $current + ['started' => false, 'already_running' => true];
        }

        return self::start();
    }

    /**
     * Spawn a detached `php artisan queue:work` for `exam_evaluation` unless one is already running or starting.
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
                'queue:work %s --queue=%s --sleep=3 --tries=%d --timeout=%d --max-time=3600',
                escapeshellarg($connection),
                escapeshellarg($queue),
                self::JOB_TRIES,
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
            Log::warning('Could not start exam evaluation queue worker: ' . $e->getMessage());

            return self::status() + [
                'started' => false,
                'already_running' => false,
                'error' => 'Could not start the exam evaluation worker on this server.',
            ];
        }
    }
}
