<?php

namespace App\Services\Queue;

use App\Domain\AI\Governor\ProviderGovernor;
use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Throwable;

/**
 * An operational picture of the AI generation queues, runs, workers and providers, for `php artisan ai:queue-status`.
 *
 * READ-ONLY, and built to stay that way: it only SELECTs and reads cache entries. It never dispatches, releases, deletes or moves a
 * job; never calls a provider; never takes a cache lock; never changes a circuit or a concurrency slot. In particular it does NOT use
 * AiJobRecovery::inspect() or GenerationRun::read() for drafts, because the latter fails a stale draft as a side effect; worker
 * activity is derived from the heartbeat cache alone. Each section is built on its own: a section that cannot be read says so
 * (status UNKNOWN, `available` false) and the others still report.
 *
 * The array it returns has the same keys every time (the JSON contract); only values change. Nothing in it is a key, a token, a prompt,
 * a payload or generated content: error texts pass through ErrorSummary again on the way out.
 */
class AiQueueStatusReport
{
    public const OK = 'OK';
    public const WARNING = 'WARNING';
    public const ERROR = 'ERROR';
    public const UNKNOWN = 'UNKNOWN';

    private const RUN_STATUSES = ['queued', 'running', 'retrying', 'completed', 'failed', 'abandoned'];
    private const RUN_TYPES = ['document', 'presentation'];
    private const MAX_RESERVED_SCANNED = 100;
    private const MAX_RUNNING_SCANNED = 200;

    public function __construct(private ?ProviderGovernor $governor = null, private ?JobHeartbeat $heartbeat = null)
    {
        $this->governor ??= new ProviderGovernor();
        $this->heartbeat ??= new JobHeartbeat();
    }

    /** @return array<string,mixed> */
    public function build(int $failureLimit = 5): array
    {
        $sections = [
            'queues' => $this->section('queues', fn () => $this->queues()),
            'runs' => $this->section('runs', fn () => $this->runs(max(0, min(50, $failureLimit)))),
            'providers' => $this->section('providers', fn () => $this->providers()),
            'infrastructure' => $this->section('infrastructure', fn () => $this->infrastructure()),
        ];

        $statuses = array_column($sections, 'status');
        // The scheduler's own heartbeat and the worker's --timeout cannot be seen from here: those are UNKNOWN by nature and must not
        // keep the overall answer from ever being OK, so UNKNOWN only wins when there is nothing else to say.
        $overall = in_array(self::ERROR, $statuses, true) ? self::ERROR
            : (in_array(self::WARNING, $statuses, true) ? self::WARNING
            : (in_array(self::OK, $statuses, true) ? self::OK : self::UNKNOWN));

        return ['generated_at' => Carbon::now()->toIso8601String(), 'overall' => $overall, 'read_only' => true] + $sections;
    }

    // ---------------------------------------------------------------------
    // Queues
    // ---------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function queues(): array
    {
        $now = Carbon::now()->getTimestamp();
        $pools = [
            ['pool' => 'ai-docs', 'connection' => GenerateStudyDocumentJob::CONNECTION, 'legacy' => false, 'job' => GenerateStudyDocumentJob::class, 'config' => 'docs'],
            ['pool' => 'ai-decks', 'connection' => GenerateCoursePresentationJob::CONNECTION, 'legacy' => false, 'job' => GenerateCoursePresentationJob::class, 'config' => 'decks'],
            ['pool' => 'course-presentation', 'connection' => 'course_presentation', 'legacy' => true, 'job' => null, 'config' => 'decks'],
        ];

        $table = (string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.table', 'jobs');
        $names = array_values(array_unique(array_map(fn (array $p) => (string) config('queue.connections.' . $p['connection'] . '.queue', $p['pool']), $pools)));
        $hasJobs = Schema::hasTable($table);

        $counts = [];
        $failed = null;

        if ($hasJobs) {
            // One grouped query on the indexed `queue` column: never a scan of the whole table.
            $rows = DB::table($table)->whereIn('queue', $names)->selectRaw(
                'queue,
                 SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) AS pending,
                 SUM(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) AS retry_wait,
                 SUM(CASE WHEN reserved_at IS NOT NULL THEN 1 ELSE 0 END) AS reserved,
                 MIN(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN available_at ELSE NULL END) AS oldest_pending,
                 MIN(reserved_at) AS oldest_reserved',
                [$now, $now, $now]
            )->groupBy('queue')->get();

            foreach ($rows as $r) {
                $counts[(string) $r->queue] = $r;
            }
        }

        if (Schema::hasTable('failed_jobs')) {
            $failed = [];
            foreach (DB::table('failed_jobs')->whereIn('queue', $names)->selectRaw('queue, COUNT(*) AS n, MAX(failed_at) AS last_failed')->groupBy('queue')->get() as $r) {
                $failed[(string) $r->queue] = ['n' => (int) $r->n, 'last' => $r->last_failed ? (string) $r->last_failed : null];
            }
        }

        $activity = $hasJobs ? $this->workerActivity($table, $names, $now) : [];
        $items = [];

        foreach ($pools as $p) {
            $queue = (string) config('queue.connections.' . $p['connection'] . '.queue', $p['pool']);
            $driver = config('queue.connections.' . $p['connection'] . '.driver');
            $c = $counts[$queue] ?? null;
            $act = $activity[$queue] ?? $this->emptyActivity();
            $item = [
                'pool' => $p['pool'],
                'legacy' => $p['legacy'],
                'connection' => $p['connection'],
                'queue' => $queue,
                'driver' => $driver,
                'pending' => $c ? (int) $c->pending : 0,
                'delayed_for_retry' => $c ? (int) $c->retry_wait : 0,
                'reserved' => $c ? (int) $c->reserved : 0,
                'failed' => $failed === null ? null : ($failed[$queue]['n'] ?? 0),
                'last_failed_at' => $failed[$queue]['last'] ?? null,
                'oldest_pending_age_seconds' => $c && $c->oldest_pending !== null ? max(0, $now - (int) $c->oldest_pending) : null,
                'oldest_reserved_age_seconds' => $c && $c->oldest_reserved !== null ? max(0, $now - (int) $c->oldest_reserved) : null,
                'workers' => $act,
                'status' => self::OK,
                'notes' => [],
            ];

            $item = $this->judgeQueue($item, $p, $hasJobs, $driver);
            $items[] = $item;
        }

        return ['available' => $hasJobs, 'status' => $this->worst(array_column($items, 'status')), 'error' => $hasJobs ? null : "The queue table '{$table}' does not exist.", 'items' => $items];
    }

    /** @param array<string,mixed> $item */
    private function judgeQueue(array $item, array $pool, bool $hasJobs, mixed $driver): array
    {
        $notes = [];
        $status = self::OK;
        $raise = function (string $to, string $note) use (&$status, &$notes) {
            $status = $this->worse($status, $to);
            $notes[] = $note;
        };

        if (! $hasJobs || $driver !== 'database') {
            $item['status'] = self::UNKNOWN;
            $item['notes'] = ['This connection is not a database queue here, so its jobs cannot be counted.'];

            return $item;
        }

        $timeout = $pool['job'] ? $this->defaultOf($pool['job'], 'timeout', 3600) : 7200;
        $wait = QueuedJobWatch::WORKER_WAIT_SECONDS;

        if ($item['oldest_pending_age_seconds'] !== null && $item['oldest_pending_age_seconds'] > $wait) {
            $raise(self::WARNING, 'The oldest pending job has waited over ' . intdiv($wait, 60) . ' minutes: no worker may be running this queue.');
        }

        if ($item['oldest_reserved_age_seconds'] !== null && $item['oldest_reserved_age_seconds'] > $timeout) {
            $raise(self::WARNING, 'A reserved job is older than the job timeout (' . $timeout . 's).');
        }

        if (($item['workers']['stale_owner_gone'] ?? 0) > 0) {
            $raise(self::ERROR, $item['workers']['stale_owner_gone'] . ' reserved job(s) look abandoned (heartbeat expired and the worker process is gone): ai:queue-recover handles them.');
        }

        if (($item['failed'] ?? 0) > 0) {
            $raise(self::WARNING, $item['failed'] . ' failed job(s) recorded in failed_jobs.');
        }

        if ($pool['legacy'] && ($item['pending'] + $item['reserved'] + $item['delayed_for_retry']) === 0) {
            $notes[] = 'Empty: the legacy queue can be retired (config/queue.php, and the extra queue name on the ai-decks worker).';
        }

        $item['status'] = $status;
        $item['notes'] = $notes;

        return $item;
    }

    /**
     * What the reserved jobs say about their workers: from the heartbeat cache only (no GenerationRun::read, no cache lock, no write).
     *
     * @param array<int,string> $queues
     * @return array<string, array<string,int>> by queue name
     */
    private function workerActivity(string $table, array $queues, int $now): array
    {
        $out = [];
        $rows = DB::table($table)->whereIn('queue', $queues)->whereNotNull('reserved_at')->orderBy('id')->limit(self::MAX_RESERVED_SCANNED)->get(['queue', 'payload']);

        foreach ($rows as $row) {
            $q = (string) $row->queue;
            $out[$q] ??= $this->emptyActivity();
            $out[$q]['reserved_scanned']++;
            $parsed = AiJobRecovery::parse((string) $row->payload);

            if ($parsed === null) {
                $out[$q]['no_heartbeat']++;
                continue;
            }

            $hb = $this->heartbeat->read($parsed['key']);

            if ($hb === null) {
                $out[$q]['no_heartbeat']++;
                continue;
            }

            $out[$q]['with_heartbeat']++;
            $age = $this->heartbeat->age($hb);
            $stale = (int) config("ai_queue.{$parsed['pool']}.heartbeat_stale_seconds", 900);

            if ($age <= $stale) {
                $out[$q]['active']++;
                continue;
            }

            $alive = $this->heartbeat->ownerAlive($hb);
            $out[$q][$alive === true ? 'stale_owner_alive' : ($alive === false ? 'stale_owner_gone' : 'stale_owner_unknown')]++;
        }

        return $out;
    }

    /** @return array<string,int> */
    private function emptyActivity(): array
    {
        return ['reserved_scanned' => 0, 'with_heartbeat' => 0, 'active' => 0, 'stale_owner_alive' => 0, 'stale_owner_gone' => 0, 'stale_owner_unknown' => 0, 'no_heartbeat' => 0];
    }

    // ---------------------------------------------------------------------
    // Runs (ai_generation_runs)
    // ---------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function runs(int $failureLimit): array
    {
        $skeleton = [
            'available' => false, 'status' => self::UNKNOWN, 'error' => null,
            'by_type_status' => array_fill_keys(self::RUN_TYPES, array_fill_keys(self::RUN_STATUSES, 0)),
            'totals' => array_fill_keys(self::RUN_STATUSES, 0),
            'waiting_for_retry' => 0, 'retry_overdue' => 0,
            'running_stale_heartbeat' => null, 'running_without_heartbeat' => null,
            'updated_last_24h' => 0, 'recent_failures' => [],
        ];

        if (! Schema::hasTable(GenerationRunTracker::TABLE)) {
            return array_replace($skeleton, ['error' => 'Generation tracking is unavailable: the ai_generation_runs table does not exist (the Phase 4 migration has not been applied here).']);
        }

        $table = GenerationRunTracker::TABLE;
        $now = Carbon::now();
        $out = $skeleton;
        $out['available'] = true;

        foreach (DB::table($table)->selectRaw('generation_type, status, COUNT(*) AS n')->groupBy('generation_type', 'status')->get() as $r) {
            if (isset($out['by_type_status'][$r->generation_type][$r->status])) {
                $out['by_type_status'][$r->generation_type][$r->status] = (int) $r->n;
                $out['totals'][$r->status] += (int) $r->n;
            }
        }

        // Waiting to run again: a retry's backoff, or a recovered job put back. Overdue = it should have started 5+ minutes ago.
        $waiting = DB::table($table)->whereIn('status', ['retrying', 'abandoned'])->whereNotNull('retry_at');
        $out['waiting_for_retry'] = (clone $waiting)->count();
        $out['retry_overdue'] = (clone $waiting)->where('retry_at', '<', $now->copy()->subMinutes(5)->format('Y-m-d H:i:s'))->count();

        // The (status, updated_at) index serves this: a range per listed status.
        $out['updated_last_24h'] = DB::table($table)->whereIn('status', self::RUN_STATUSES)->where('updated_at', '>=', $now->copy()->subDay()->format('Y-m-d H:i:s'))->count();

        foreach ($this->runningHeartbeats($table) as $k => $v) {
            $out[$k] = $v;
        }

        $out['recent_failures'] = DB::table($table)->whereIn('status', ['failed', 'abandoned'])->orderByDesc('updated_at')->limit($failureLimit)
            ->get(['run_id', 'generation_type', 'sub_institute_id', 'chapter_id', 'entity_kind', 'status', 'error_kind', 'last_error', 'attempts', 'failed_at', 'updated_at'])
            ->map(fn ($r) => [
                'run_id' => (string) $r->run_id,
                'generation_type' => (string) $r->generation_type,
                'tenant' => (int) $r->sub_institute_id,
                'chapter_id' => $r->chapter_id === null ? null : (int) $r->chapter_id,
                'entity_kind' => $r->entity_kind,
                'status' => (string) $r->status,
                'error_kind' => $r->error_kind,
                'error' => $r->last_error === null ? null : ErrorSummary::clean((string) $r->last_error, 300),
                'attempts' => (int) $r->attempts,
                'at' => (string) ($r->failed_at ?? $r->updated_at),
            ])->all();

        $out['status'] = ($out['running_stale_heartbeat'] ?? 0) > 0 || $out['retry_overdue'] > 0 ? self::WARNING : self::OK;

        return $out;
    }

    /**
     * For the runs that say `running`: is a worker still beating for them? Detectable only when the heartbeat cache can be read; null
     * says "could not tell", never "none".
     *
     * @return array{running_stale_heartbeat: ?int, running_without_heartbeat: ?int}
     */
    private function runningHeartbeats(string $table): array
    {
        $stale = 0;
        $none = 0;

        try {
            $rows = DB::table($table)->where('status', 'running')->orderBy('id')->limit(self::MAX_RUNNING_SCANNED)->get(['run_id', 'generation_type', 'sub_institute_id', 'chapter_id', 'entity_kind']);

            foreach ($rows as $r) {
                $doc = $r->generation_type === 'document';
                $key = $doc
                    ? GenerateStudyDocumentJob::heartbeatKey((int) $r->sub_institute_id, (int) $r->chapter_id, (string) $r->entity_kind)
                    : GenerateCoursePresentationJob::heartbeatKey((int) $r->sub_institute_id, (int) $r->chapter_id, (string) $r->run_id);
                $hb = $this->heartbeat->read($key);

                if ($hb === null) {
                    $none++;
                } elseif ($this->heartbeat->age($hb) > (int) config('ai_queue.' . ($doc ? 'docs' : 'decks') . '.heartbeat_stale_seconds', 900)) {
                    $stale++;
                }
            }
        } catch (Throwable) {
            return ['running_stale_heartbeat' => null, 'running_without_heartbeat' => null];
        }

        return ['running_stale_heartbeat' => $stale, 'running_without_heartbeat' => $none];
    }

    // ---------------------------------------------------------------------
    // Providers (the governor's own state; no provider is called)
    // ---------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function providers(): array
    {
        $enabled = $this->governor->enabled();
        $snapshot = $this->governor->snapshot();    // reads cache entries only
        $order = ['deepseek' => 0, 'gemini' => 1];
        usort($snapshot, fn ($a, $b) => ($order[$a['provider']] ?? 9) <=> ($order[$b['provider']] ?? 9) ?: strcmp($a['provider'], $b['provider']));
        $items = [];

        foreach ($snapshot as $p) {
            $circuits = $p['circuits'] === [] ? [null] : $p['circuits'];

            foreach ($circuits as $c) {
                $state = ! $enabled ? 'OFF' : ($c === null ? 'CLOSED' : strtoupper(str_replace('_', '-', (string) $c['state'])));
                $item = [
                    'provider' => $p['provider'],
                    'circuit' => $c['circuit'] ?? null,                      // provider#key-id: never a credential
                    'state' => $state,
                    'in_flight' => $enabled ? (int) $p['in_flight'] : null,
                    'concurrency_limit' => (int) $p['concurrency_limit'],
                    'cooldown_remaining_seconds' => $c !== null && $state === 'OPEN' ? (int) ($c['retry_in_seconds'] ?? 0) : 0,
                    'recent_failures' => $c['recent_failures'] ?? 0,
                    'last_failure_kind' => $c['last_failure_kind'] ?? null,
                    'last_failure_http' => $c['last_failure_http'] ?? null,
                    'last_failure_reason' => isset($c['last_failure_reason']) ? ErrorSummary::clean((string) $c['last_failure_reason'], 160) : null,
                    'last_failure_at' => $c['last_failure_at'] ?? null,
                    'last_success_at' => $c['last_success_at'] ?? null,
                    'status' => self::OK,
                    'note' => $c === null ? ($enabled ? 'No activity recorded yet.' : 'The governor is off: nothing is tracked.') : null,
                ];
                $item['status'] = match (true) {
                    $state === 'OFF' => self::WARNING,
                    $state === 'OPEN' || $state === 'HALF-OPEN' => self::WARNING,
                    $item['in_flight'] !== null && $item['concurrency_limit'] > 0 && $item['in_flight'] >= $item['concurrency_limit'] => self::WARNING,
                    default => self::OK,
                };
                $items[] = $item;
            }
        }

        return ['available' => true, 'governor' => $enabled ? 'on' : 'off', 'status' => $this->worst(array_column($items, 'status')), 'error' => null, 'items' => $items];
    }

    // ---------------------------------------------------------------------
    // Infrastructure
    // ---------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function infrastructure(): array
    {
        $checks = [];
        $add = function (string $key, string $status, mixed $value, string $detail, bool $informational = false) use (&$checks) {
            $checks[] = ['key' => $key, 'status' => $status, 'value' => $value, 'detail' => $detail, 'informational' => $informational];
        };

        // Cache: the heartbeat, the unique locks and the governor all live here.
        $default = (string) config('cache.default', 'file');
        try {
            $store = Cache::store(null)->getStore();
            $driver = $this->driverOf($store);
            $reachable = true;
            Cache::store(null)->get('ai-status:ping');
        } catch (Throwable $e) {
            $driver = 'unknown';
            $reachable = false;
            $store = null;
        }

        $add('cache_driver', $reachable ? self::OK : self::ERROR, $default . ($driver !== $default ? " ({$driver})" : ''), $reachable ? 'The default cache store answered a read.' : 'The default cache store could not be read.');

        $gov = (string) (config('ai_queue.governor.cache_store') ?: $default);
        $add('governor_cache_store', self::OK, $gov, $gov === $default ? 'The governor uses the default cache store.' : 'The governor uses a dedicated store.', true);

        [$lockStatus, $lockDetail] = match (true) {
            ! $reachable => [self::UNKNOWN, 'The cache could not be read, so lock support is unknown.'],
            ! $store instanceof LockProvider => [self::ERROR, 'This cache store has no atomic locks; the governor, the unique-job locks and the heartbeat claim cannot work correctly.'],
            $store instanceof ArrayStore || $store instanceof NullStore => [self::ERROR, 'This store is per process: nothing is shared between workers and web processes.'],
            $store instanceof FileStore => [self::WARNING, 'File locks are atomic on ONE host only. Shared by web and workers only if they all run on the same machine; with more than one host this is NOT safe. Multi-host safety cannot be confirmed from here.'],
            $store instanceof DatabaseStore || $store instanceof RedisStore || $store instanceof MemcachedStore => [self::OK, 'Atomic locks, shared by every host that uses the same ' . $driver . ' server (that all hosts really do cannot be verified from here).'],
            default => [self::UNKNOWN, 'Lock sharing for this store type is not known.'],
        };
        $add('cache_atomic_locks', $lockStatus, $driver, $lockDetail);

        $enabled = false;
        try {
            $enabled = $this->governor->enabled();
        } catch (Throwable) {
        }
        $configured = (bool) config('ai_queue.governor.enabled', true);
        $add('governor_enabled', $enabled ? self::OK : ($configured ? self::ERROR : self::WARNING), $enabled ? 'on' : 'off',
            $enabled ? 'The circuit breaker and the concurrency limits are active.' : ($configured ? 'Enabled in config but OFF: the cache store cannot support it.' : 'Switched off in config (AI_GOVERNOR=false).'));

        $has = Schema::hasTable(GenerationRunTracker::TABLE);
        $add('generation_tracking_table', $has ? self::OK : self::WARNING, $has ? 'present' : 'missing', $has ? 'ai_generation_runs exists.' : 'ai_generation_runs does not exist: tracking silently does nothing until the migration is applied.');

        $table = (string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.table', 'jobs');
        $add('queue_tables', Schema::hasTable($table) && Schema::hasTable('failed_jobs') ? self::OK : self::ERROR, $table . ' / failed_jobs', 'The database queue tables.');

        $default = (string) config('queue.default', 'sync');
        $add('queue_default_connection', $default === 'sync' ? self::WARNING : self::OK, $default, $default === 'sync' ? 'The synchronous driver runs generation inside the web request: no worker pools are used.' : 'The default queue connection.');

        // Scheduler: whether the recovery command is registered, and (honestly) that nobody can see from here whether the scheduler runs.
        $registered = false;
        try {
            foreach (app(Schedule::class)->events() as $event) {
                if (str_contains((string) ($event->command ?? ''), 'ai:queue-recover')) {
                    $registered = true;
                    break;
                }
            }
        } catch (Throwable) {
        }
        $recoveryOn = (bool) config('ai_queue.recovery.enabled', true);
        $add('recovery_scheduled', $registered && $recoveryOn ? self::OK : self::WARNING, $registered ? ($recoveryOn ? 'every minute' : 'registered, disabled by config') : 'not registered',
            $registered ? 'ai:queue-recover is in the schedule.' : 'ai:queue-recover is not in the schedule: crashed jobs wait for retry_after.');
        $add('scheduler_running', self::UNKNOWN, 'unverifiable', 'Whether `schedule:work` / the cron entry is actually running cannot be seen from this command. Check that the host runs it.', true);

        // Each pool: the connection and the timeout / retry_after / heartbeat / lock relations the queue's safety depends on.
        foreach ([['docs', GenerateStudyDocumentJob::class, 'ai_docs'], ['decks', GenerateCoursePresentationJob::class, 'ai_decks']] as [$pool, $job, $conn]) {
            $timeout = $this->defaultOf($job, 'timeout', 3600);
            $retryAfter = (int) config("queue.connections.$conn.retry_after", 0);
            $stale = (int) config("ai_queue.$pool.heartbeat_stale_seconds", 0);
            $lock = (int) config("ai_queue.$pool.lock_ttl_seconds", 0);
            $driver = config("queue.connections.$conn.driver");

            $problems = [];
            $status = self::OK;
            if ($driver !== 'database') {
                $problems[] = "driver is '{$driver}', not database";
                $status = self::WARNING;
            }
            if ($retryAfter <= $timeout) {
                $problems[] = "retry_after ({$retryAfter}s) is not above the job timeout ({$timeout}s): a running job would be handed to a second worker";
                $status = self::ERROR;
            } elseif ($retryAfter < $timeout + 300) {
                $problems[] = "retry_after ({$retryAfter}s) leaves less than 300s over the job timeout ({$timeout}s)";
                $status = $this->worse($status, self::WARNING);
            }
            if ($stale >= $timeout) {
                $problems[] = "heartbeat_stale ({$stale}s) is not below the job timeout";
                $status = $this->worse($status, self::WARNING);
            }
            if ($pool === 'docs' && $stale <= (int) config('claude.timeout_seconds', 600) + 120) {
                $problems[] = "heartbeat_stale ({$stale}s) must exceed one model call (" . (int) config('claude.timeout_seconds', 600) . 's)';
                $status = $this->worse($status, self::WARNING);
            }
            if ($lock < $retryAfter + $timeout) {
                $problems[] = "the unique lock ({$lock}s) is shorter than retry_after + job timeout";
                $status = $this->worse($status, self::WARNING);
            }

            $add("pool_{$pool}_settings", $status, "timeout {$timeout}s, retry_after {$retryAfter}s, heartbeat_stale {$stale}s, lock {$lock}s", $problems === [] ? "Consistent: retry_after is at least 300s above the job timeout." : implode('; ', $problems));
            $add("pool_{$pool}_worker_timeout", self::UNKNOWN, "{$timeout}s expected", "The worker's own --timeout is in its command line (Supervisor), not in the app: it must equal {$timeout}s and stay below retry_after.", true);
        }

        return ['available' => true, 'status' => $this->worst(array_column(array_filter($checks, fn ($c) => ! $c['informational']), 'status')), 'error' => null, 'checks' => $checks];
    }

    // ---------------------------------------------------------------------

    /** @param callable():array<string,mixed> $build */
    private function section(string $name, callable $build): array
    {
        try {
            return $build();
        } catch (Throwable $e) {
            // A section that cannot be read says so; it never takes the others down with it.
            $base = ['available' => false, 'status' => self::UNKNOWN, 'error' => 'Could not be read: ' . ErrorSummary::clean($e->getMessage(), 200)];

            return $base + match ($name) {
                'queues' => ['items' => []],
                'runs' => ['by_type_status' => array_fill_keys(self::RUN_TYPES, array_fill_keys(self::RUN_STATUSES, 0)), 'totals' => array_fill_keys(self::RUN_STATUSES, 0), 'waiting_for_retry' => 0, 'retry_overdue' => 0,
                    'running_stale_heartbeat' => null, 'running_without_heartbeat' => null, 'updated_last_24h' => 0, 'recent_failures' => []],
                'providers' => ['governor' => 'unknown', 'items' => []],
                default => ['checks' => []],
            };
        }
    }

    private function driverOf(object $store): string
    {
        return match (true) {
            $store instanceof DatabaseStore => 'database',
            $store instanceof RedisStore => 'redis',
            $store instanceof MemcachedStore => 'memcached',
            $store instanceof FileStore => 'file',
            $store instanceof ArrayStore => 'array',
            $store instanceof NullStore => 'null',
            default => strtolower(class_basename($store)),
        };
    }

    private function defaultOf(string $class, string $property, int $fallback): int
    {
        try {
            return (int) (new ReflectionClass($class))->getDefaultProperties()[$property] ?: $fallback;
        } catch (Throwable) {
            return $fallback;
        }
    }

    private function worse(string $a, string $b): string
    {
        $rank = [self::OK => 0, self::UNKNOWN => 1, self::WARNING => 2, self::ERROR => 3];

        return $rank[$b] > $rank[$a] ? $b : $a;
    }

    /** @param array<int,string> $statuses */
    private function worst(array $statuses): string
    {
        $statuses = array_values($statuses);

        if ($statuses === []) {
            return self::UNKNOWN;
        }

        // UNKNOWN items do not cancel an OK: the answer is the worst of the rest, and UNKNOWN only when nothing else is known.
        $known = array_values(array_filter($statuses, fn (string $s) => $s !== self::UNKNOWN));

        return $known === [] ? self::UNKNOWN : array_reduce($known, fn (string $carry, string $s) => $this->worse($carry, $s), self::OK);
    }
}
