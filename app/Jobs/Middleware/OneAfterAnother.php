<?php

namespace App\Jobs\Middleware;

use App\Services\Queue\GenerationRunTracker;
use App\Services\Queue\JobHeartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes a school's background generation tasks (study documents and Assessments) run ONE AT A TIME, in the order they were queued,
 * however many workers are running.
 *
 * Two workers would otherwise pick up two waiting tasks together. With this gate, a worker that takes a task first checks two things:
 *   1. is any EARLIER task of the same school still waiting its turn (queued, ahead of it in the queue)? and
 *   2. is a task of the same school running right now?
 * If either is so, it waits (beating its heartbeat as "waiting_turn", so the screen says it is waiting its turn and not that it is
 * running) and starts the moment it is its turn. A task that fails ends its turn like one that completes, so the next one starts after
 * the failure has been recorded.
 *
 * It can never hold up work for ever:
 *  - a running task whose heartbeat has stopped (its worker died) loses its turn, so the line moves on;
 *  - a task waiting in a retry backoff does not hold the line;
 *  - after $maxWaitSeconds the gate stops waiting and lets the task run (a stuck gate must never be worse than no gate).
 *
 * It only orders tasks of one school: schools do not wait for each other. With the `sync` driver there is no queue and no gate.
 */
final class OneAfterAnother
{
    /** Seconds between looks while waiting. */
    private const POLL_SECONDS = 5;

    /** A lock taken this recently is honoured even before its owner's first heartbeat. */
    private const GRACE_SECONDS = 120;

    public function __construct(
        private readonly int $tenant,
        /** The heartbeat key of the job this gate guards. */
        private readonly string $heartbeatKey,
        private readonly int $maxWaitSeconds = 1500,
    ) {
    }

    public static function lockKey(int $tenant): string
    {
        return "ai-docs-sequence:{$tenant}";
    }

    public function handle(object $job, callable $next): void
    {
        $queueJobId = $this->queueJobId($job);

        if ($queueJobId === null) {
            $next($job);

            return;
        }

        $chapterId = $this->jobChapterId($job, $queueJobId);
        $heartbeat = app(JobHeartbeat::class);
        $deadline = time() + $this->maxWaitSeconds;
        $mine = false;

        try {
            while (true) {
                if (! $this->earlierTaskWaiting($queueJobId, $chapterId) && $this->take($heartbeat)) {
                    $mine = true;
                    break;
                }
                if (time() >= $deadline) {
                    Log::warning('Generation task stopped waiting for its turn and runs now', ['tenant' => $this->tenant, 'queue_job_id' => $queueJobId, 'waited_seconds' => $this->maxWaitSeconds]);
                    break;
                }
                // Alive while it waits (so it is not taken for a lost job), and honest about what it is doing.
                $heartbeat->beat($this->heartbeatKey, 'docs', 1, 'waiting_turn', true);
                sleep(self::POLL_SECONDS);
            }

            $next($job);
        } finally {
            if ($mine) {
                $this->release();
            }
        }
    }

    /** Extract the chapter id from the job object or its tracking row without failing if fields vary. */
    private function jobChapterId(object $job, int $queueJobId): int
    {
        $direct = (int) ($job->chapterId ?? ($job->chapter_id ?? 0));
        if ($direct > 0) {
            return $direct;
        }

        try {
            $tracked = DB::table(GenerationRunTracker::TABLE)
                ->where('queue_job_id', (string) $queueJobId)
                ->value('chapter_id');

            return (int) ($tracked ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /** Whether an earlier task of this school is still in line (queued, ahead of this one, and not waiting out a retry delay). */
    private function earlierTaskWaiting(int $queueJobId, int $chapterId = 0): bool
    {
        try {
            $priorityChapters = \App\Services\AI\Pipeline\BackgroundTick::activePriorityChapterIds($this->tenant);
            $isPriority = $chapterId > 0 && in_array($chapterId, $priorityChapters, true);

            $query = DB::table(GenerationRunTracker::TABLE . ' as r')
                ->join('jobs as j', 'j.id', '=', DB::raw('CAST(r.queue_job_id AS UNSIGNED)'))
                ->where('r.sub_institute_id', $this->tenant)
                ->where('r.queue_connection', 'ai_docs')
                ->where('r.status', 'queued')
                ->where('j.id', '<', $queueJobId)
                ->where('j.available_at', '<=', time());

            if ($isPriority) {
                $query->whereIn('r.chapter_id', $priorityChapters);
            }

            return $query->exists();
        } catch (Throwable) {
            return false; // a lookup that fails must not stop the work
        }
    }

    /** Take this school's turn, or take it over from a task that is no longer alive. */
    private function take(JobHeartbeat $heartbeat): bool
    {
        $key = self::lockKey($this->tenant);
        $mine = ['key' => $this->heartbeatKey, 'at' => time()];

        try {
            if (Cache::add($key, $mine, 7200)) {
                return true;
            }
            $holder = Cache::get($key);
            if (! is_array($holder)) {
                Cache::put($key, $mine, 7200);

                return true;
            }
            if (($holder['key'] ?? null) === $this->heartbeatKey) {
                return true;
            }

            // The holder is alive while it beats; one that has gone quiet (and is past its grace) has lost its worker, so the line moves on.
            $beat = $heartbeat->read((string) ($holder['key'] ?? ''));
            $alive = ($beat !== null && $heartbeat->age($beat) <= (int) config('ai_queue.docs.heartbeat_stale_seconds', 900))
                || (time() - (int) ($holder['at'] ?? 0)) < self::GRACE_SECONDS;
            if ($alive) {
                return false;
            }
            Cache::put($key, $mine, 7200);

            return true;
        } catch (Throwable) {
            return true; // a cache that cannot lock must not stop the work
        }
    }

    private function release(): void
    {
        try {
            $key = self::lockKey($this->tenant);
            $holder = Cache::get($key);
            if (is_array($holder) && ($holder['key'] ?? null) === $this->heartbeatKey) {
                Cache::forget($key);
            }
        } catch (Throwable) {
        }
    }

    private function queueJobId(object $job): ?int
    {
        $queued = $job->job ?? null;
        if (! is_object($queued) || ! method_exists($queued, 'getJobId')) {
            return null;
        }
        $id = $queued->getJobId();

        return is_numeric($id) ? (int) $id : null;
    }
}
