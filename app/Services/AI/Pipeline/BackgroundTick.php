<?php

namespace App\Services\AI\Pipeline;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Keeps one detached `php artisan ai:pipeline-worker` alive while any Users, Attendance or Fees
 * automation is active.
 *
 * Laravel's scheduler only runs when `schedule:run` / `schedule:work` is running, and a host with
 * neither would leave a "continuous" automation idle as soon as the browser tab that pressed Start
 * is closed or throttled. The worker is what makes Start a one-time action: it ticks every few
 * seconds, runs each due cycle, and retires on its own once nothing is active.
 *
 * Starting it is idempotent (a heartbeat in the cache says whether one is already alive), and every
 * runner takes the same cycle lease, so a second runner can only ever be harmless.
 */
class BackgroundTick
{
    /** A screen that is open gets this long to run a due cycle itself before the worker takes it. */
    public const GRACE_SECONDS = 20;

    public const HEARTBEAT_KEY = 'pipeline_worker:alive';

    public const HEARTBEAT_TTL = 300;

    /** Start the worker unless one is already alive. Returns true when one was started. */
    public static function ensureWorker(): bool
    {
        try {
            $beat = Cache::get(self::HEARTBEAT_KEY);
            if ($beat !== null) {
                // A heartbeat only proves a worker was alive up to 5 minutes ago. If the process behind it is gone (killed, host
                // restarted, fatal error) nothing would start another until the heartbeat expired, and a "continuous" automation
                // would sit idle with every browser closed. So the process itself is checked, and a dead one is replaced now.
                if (self::pidAlive((int) $beat)) {
                    return false;
                }
                Cache::forget(self::HEARTBEAT_KEY);
                Log::warning('The automation worker (pid ' . (int) $beat . ') was no longer running; starting a new one.');
            }
            // Two requests arriving together must not both launch one.
            if (! Cache::add('pipeline_worker:launch', 1, 20)) {
                return false;
            }

            $php = preg_match('/php(\.exe)?$/i', PHP_BINARY) ? PHP_BINARY : 'php';
            $artisan = base_path('artisan');
            if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
                pclose(popen('start /B "" "' . $php . '" "' . $artisan . '" ai:pipeline-worker > NUL 2>&1', 'r'));
            } else {
                exec('"' . $php . '" "' . $artisan . '" ai:pipeline-worker > /dev/null 2>&1 &');
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Could not start the automation worker: ' . $e->getMessage());

            return false;
        }
    }

    /** Is a process with this id running? (A heartbeat can outlive the worker that wrote it.) */
    public static function pidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        // The answer is cached briefly: state polls call this often, and on Windows the check starts a process.
        return (bool) Cache::remember('pipeline_worker:pid_alive:' . $pid, 10, static function () use ($pid): bool {
            if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
                $out = [];
                @exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>NUL', $out);

                return stripos(implode(' ', $out), (string) $pid) !== false && stripos(implode(' ', $out), 'No tasks') === false;
            }
            if (function_exists('posix_kill')) {
                return @posix_kill($pid, 0);
            }

            return is_dir('/proc/' . $pid);
        });
    }

    /**
     * Whether AI study-document / presentation / assessment jobs can be placed on the database pool (`ai_docs` / `ai_decks`)
     * instead of running inline via `afterResponse()` / `terminating()` inside the web request.
     *
     * Even when `QUEUE_CONNECTION=sync`, HTTP web requests with a `jobs` table must NOT run 10+ minute generations
     * inside the request lifecycle, because proxies / serverless gateways (Vercel) time out with HTTP 504.
     */
    public static function usesAsyncAiQueue(): bool
    {
        if (config('queue.default') !== 'sync') {
            return true;
        }

        if (app()->runningInConsole() || app()->runningUnitTests()) {
            return false;
        }

        static $hasJobsTable = null;
        if ($hasJobsTable === null) {
            try {
                $hasJobsTable = Schema::hasTable('jobs');
            } catch (Throwable) {
                $hasJobsTable = false;
            }
        }

        return $hasJobsTable;
    }

    /**
     * Dispatch an AI background job (`ai_docs` or `ai_decks`) and ensure a detached `--stop-when-empty`
     * queue worker is spawned when the host relies on `QUEUE_CONNECTION=sync` without Supervisor.
     */
    public static function dispatchAiJob(object $job, string $connection, int $timeout = 3600): void
    {
        $queueCfg = (string) config("queue.connections.{$connection}.queue", $connection === 'ai_decks' ? 'ai-decks' : 'ai-docs');
        if (method_exists($job, 'onConnection')) {
            $job->onConnection($connection)->onQueue($queueCfg);
        }

        dispatch($job);

        if (config('queue.default') === 'sync') {
            $listenQueues = $connection === 'ai_decks' ? $queueCfg . ',course-presentation' : $queueCfg;
            self::ensureAiQueueWorker($connection, $listenQueues, $timeout);
        }
    }

    /**
     * Spawn a detached one-shot `queue:work --stop-when-empty` process for an AI pool when needed.
     */
    public static function ensureAiQueueWorker(string $connection, string $queues, int $timeout = 3600): bool
    {
        try {
            $firstQueue = trim(explode(',', $queues)[0] ?? 'ai-docs');
            if (Schema::hasTable('jobs')) {
                $alreadyReserved = DB::table('jobs')
                    ->where('queue', $firstQueue)
                    ->whereNotNull('reserved_at')
                    ->exists();
                if ($alreadyReserved) {
                    return false;
                }
            }

            if (! Cache::add("ai_queue_worker:launch:{$connection}", 1, 15)) {
                return false;
            }

            $php = preg_match('/php(\.exe)?$/i', PHP_BINARY) ? PHP_BINARY : 'php';
            $artisan = base_path('artisan');
            $cmdArgs = sprintf(
                'queue:work %s --queue=%s --sleep=2 --tries=3 --timeout=%d --stop-when-empty',
                escapeshellarg($connection),
                escapeshellarg($queues),
                max(60, $timeout)
            );

            if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
                pclose(popen('start /B "" "' . $php . '" "' . $artisan . '" ' . $cmdArgs . ' > NUL 2>&1', 'r'));
            } else {
                exec('"' . $php . '" "' . $artisan . '" ' . $cmdArgs . ' > /dev/null 2>&1 &');
            }

            return true;
        } catch (Throwable $e) {
            Log::warning("Could not start AI queue worker for {$connection}: " . $e->getMessage());

            return false;
        }
    }
}
