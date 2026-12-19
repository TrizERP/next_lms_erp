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

        $connDriver = (string) config("queue.connections.{$connection}.driver", config('queue.default'));
        if ($connDriver === 'database') {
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
            if (config('ai_queue.disable_auto_spawn', false)) {
                return false;
            }

            try {
                (new \App\Services\Queue\AiJobRecovery())->sweep();
            } catch (Throwable) {
                // Recovery sweep must never block spawning a needed worker.
            }

            $queueList = array_values(array_unique(array_filter(array_map('trim', explode(',', $queues)))));
            if (self::hasLiveReservedWorker($queueList === [] ? ['ai-docs'] : $queueList)) {
                return false;
            }

            if (! Cache::add("ai_queue_worker:launch:{$connection}", 1, 10)) {
                return false;
            }

            $cmdArgs = sprintf(
                'queue:work %s --queue=%s --sleep=2 --tries=3 --timeout=%d --stop-when-empty',
                escapeshellarg($connection),
                escapeshellarg($queues),
                max(60, $timeout)
            );

            return self::spawnArtisan($cmdArgs);
        } catch (Throwable $e) {
            self::safeLogWarning("Could not start AI queue worker for {$connection}: " . $e->getMessage());

            return false;
        }
    }

    /** Cache key storing chapter IDs prioritized for immediate frontend execution. */
    public static function priorityChaptersCacheKey(int $tenant): string
    {
        return "ai_priority_chapters:{$tenant}";
    }

    /**
     * Register chapter IDs as active priority chapters for a tenant so workers and UI treat them ahead of backlog.
     *
     * @param array<int,int|string> $chapterIds
     * @return list<int>
     */
    public static function markPriorityChapters(int $tenant, array $chapterIds, int $ttlSeconds = 7200): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $chapterIds), fn ($id) => $id > 0)));
        if ($tenant <= 0 || $ids === []) {
            return [];
        }

        $now = time();
        $expiresAt = $now + max(60, $ttlSeconds);
        $key = self::priorityChaptersCacheKey($tenant);
        $existing = SharedPipelineStore::get($key, []);
        $map = is_array($existing) ? array_filter($existing, fn ($exp) => is_numeric($exp) && (int) $exp > $now) : [];
        foreach ($ids as $id) {
            $map[$id] = $expiresAt;
        }
        SharedPipelineStore::put($key, $map, $ttlSeconds);

        return array_values(array_map('intval', array_keys($map)));
    }

    /**
     * Return non-expired priority chapter IDs for a tenant.
     *
     * @return list<int>
     */
    public static function activePriorityChapterIds(int $tenant): array
    {
        if ($tenant <= 0) {
            return [];
        }

        $now = time();
        $existing = SharedPipelineStore::get(self::priorityChaptersCacheKey($tenant), []);
        if (! is_array($existing) || $existing === []) {
            return [];
        }

        $active = [];
        foreach ($existing as $chapterId => $exp) {
            if ((int) $chapterId > 0 && is_numeric($exp) && (int) $exp > $now) {
                $active[] = (int) $chapterId;
            }
        }

        return array_values(array_unique($active));
    }

    /** Whether a chapter is currently marked for immediate priority execution. */
    public static function isPriorityChapter(int $tenant, int $chapterId): bool
    {
        return $chapterId > 0 && in_array($chapterId, self::activePriorityChapterIds($tenant), true);
    }

    /**
     * Launch priority queue runners for the selected chapter(s) so they execute immediately ahead of queued backlog.
     *
     * @param array<int,int|string> $chapterIds
     */
    public static function dispatchPriorityScope(int $tenant, array $chapterIds, string $pool = 'all'): bool
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $chapterIds), fn ($id) => $id > 0)));
        if ($tenant <= 0 || $ids === []) {
            return false;
        }

        self::markPriorityChapters($tenant, $ids);
        if (config('ai_queue.disable_auto_spawn', false)) {
            return false;
        }

        $pools = $pool === 'all' ? ['decks', 'docs'] : [in_array($pool, ['docs', 'decks'], true) ? $pool : 'docs'];
        $chapterCsv = implode(',', $ids);
        $dispatched = false;

        foreach ($pools as $p) {
            $launchKey = "ai_priority_scope:launch:{$tenant}:{$p}:" . md5($chapterCsv);
            if (! Cache::add($launchKey, 1, 4)) {
                continue;
            }

            $cmdArgs = sprintf(
                'ai:run-priority-scope %d --chapters=%s --pool=%s',
                $tenant,
                escapeshellarg($chapterCsv),
                escapeshellarg($p)
            );
            if (self::spawnArtisan($cmdArgs)) {
                $dispatched = true;
            }
        }

        return $dispatched;
    }

    /**
     * Launch a dedicated detached Exam & Assessment queue runner so prioritized or newly started chapters do not wait on multi-module loops.
     */
    public static function dispatchExamQueue(int $tenant): bool
    {
        if ($tenant <= 0 || config('ai_queue.disable_auto_spawn', false)) {
            return false;
        }

        if (! Cache::add("ai_exam_queue:launch:{$tenant}", 1, 4)) {
            return false;
        }

        try {
            return self::spawnArtisan(sprintf('ai:exam-queue-run %d', $tenant));
        } catch (Throwable $e) {
            self::safeLogWarning("Could not start Exam queue runner for tenant {$tenant}: " . $e->getMessage());

            return false;
        }
    }

    /** Check whether any reserved row on the target queues belongs to a genuinely live worker rather than a crashed process. */
    private static function hasLiveReservedWorker(array $queues): bool
    {
        if (! Schema::hasTable('jobs')) {
            return false;
        }

        $reservedRows = DB::table('jobs')
            ->whereIn('queue', $queues)
            ->whereNotNull('reserved_at')
            ->orderByDesc('reserved_at')
            ->limit(25)
            ->get(['id', 'queue', 'payload', 'reserved_at']);

        if ($reservedRows->isEmpty()) {
            return false;
        }

        $now = time();
        $staleSeconds = max(300, (int) config('ai_queue.docs.heartbeat_stale_seconds', 900));
        $heartbeats = new \App\Services\Queue\JobHeartbeat();

        foreach ($reservedRows as $row) {
            $parsed = \App\Services\Queue\AiJobRecovery::parseScope((string) $row->payload);
            if ($parsed !== null) {
                $hb = $heartbeats->read($parsed['key']);
                if (is_array($hb)) {
                    $ownerAlive = $heartbeats->ownerAlive($hb);
                    if ($ownerAlive === true && ($now - (int) ($hb['beat_at'] ?? 0)) <= $staleSeconds) {
                        return true;
                    }
                    if ($ownerAlive === false) {
                        continue;
                    }
                }
            }

            if ($now - (int) $row->reserved_at <= 600) {
                return true;
            }
        }

        return false;
    }

    /** Spawn a detached `php artisan <args>` background process across Windows and Unix. */
    private static function spawnArtisan(string $cmdArgs): bool
    {
        if ((config('ai_queue.disable_auto_spawn', false) || class_exists(\PHPUnit\Framework\Assert::class, false))
            && ! config('ai_queue.force_spawn_in_tests', false)) {
            return false;
        }

        $php = preg_match('/php(\.exe)?$/i', PHP_BINARY) ? PHP_BINARY : 'php';
        $artisan = method_exists(app(), 'basePath')
            ? base_path('artisan')
            : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'artisan';

        if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
            pclose(popen('start /B "" "' . $php . '" "' . $artisan . '" ' . $cmdArgs . ' > NUL 2>&1', 'r'));
        } else {
            exec('"' . $php . '" "' . $artisan . '" ' . $cmdArgs . ' > /dev/null 2>&1 &');
        }

        return true;
    }

    /** Guard warning logs so minimal unit-test containers without a `log` binding never throw. */
    private static function safeLogWarning(string $message): void
    {
        try {
            if (app()->bound('log')) {
                Log::warning($message);
            }
        } catch (Throwable) {
        }
    }
}
