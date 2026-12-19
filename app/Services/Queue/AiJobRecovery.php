<?php

namespace App\Services\Queue;

use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Services\ContentGenerationService;
use App\Services\CoursePresentation\GenerationRun;
use App\Services\StudyDeck\Documents\DocumentKind;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Finds AI generation jobs whose worker died, and recovers them without touching a job that is still alive.
 *
 * ABANDONED means all of: the job is RESERVED (a worker took it), it has a heartbeat, the last sign of life is older than the pool's
 * `heartbeat_stale_seconds`, and its owner is gone (the process no longer exists on this host) or cannot be looked up (another host).
 * A job whose owner process is alive is NEVER judged abandoned, however old its last beat: it is waiting on a long model call. A reserved
 * job with no heartbeat at all (started by code older than this) is left alone: the queue's own retry_after still covers it.
 *
 * RECOVERY of an abandoned job, each step a compare-and-swap on the row's own reserved_at, so it cannot race a worker or another sweep:
 *   - study document already stored       -> the row is removed (the work was done), lock released.
 *   - study document, attempts remain     -> the reservation is released with a backoff: the SAME row is run again. It is not copied, so
 *                                            there is never a second job; its stored-row check and content-hash storage stop a second document.
 *   - study document, attempts used up    -> failed: failed_jobs entry, failure note, lock released.
 *   - presentation draft                  -> failed (a draft is not safely re-run): failed_jobs entry, the run marked failed, lock released.
 * The unique lock is released only when the job is finished or failed, never when it is merely released for another attempt.
 */
class AiJobRecovery
{
    private JobHeartbeat $heartbeat;
    private GenerationRunTracker $tracker;

    public function __construct(?JobHeartbeat $heartbeat = null, ?GenerationRunTracker $tracker = null)
    {
        $this->heartbeat = $heartbeat ?? new JobHeartbeat();
        $this->tracker = $tracker ?? new GenerationRunTracker();
    }

    /**
     * @return array<int, array<string,mixed>> one entry per reserved AI job looked at
     */
    public function sweep(bool $dryRun = false): array
    {
        if (! (bool) config('ai_queue.recovery.enabled', true) || ! $this->usesDatabaseQueue()) {
            return [];
        }

        $report = [];

        foreach ($this->reservedRows() as $row) {
            $meta = $this->inspect($row);

            if ($meta === null) {
                continue;
            }

            if (! $meta['abandoned']) {
                $report[] = $this->entry($row, $meta, $meta['state']);
                continue;
            }

            $report[] = $this->entry($row, $meta, $dryRun ? 'would_recover' : $this->recover($row, $meta));
        }

        return $report;
    }

    /**
     * What is known about one reserved job. Read-only.
     *
     * @return array{class:string,kind:string,pool:string,key:string,tenant:int,chapter:int,variant:string,abandoned:bool,state:string,reason:string,signal_age:?int,owner_alive:?bool}|null
     */
    public function inspect(object $row): ?array
    {
        $parsed = self::parse((string) $row->payload);

        if ($parsed === null) {
            return null;
        }

        $parsed['run_id'] ??= GenerationRunTracker::legacyRunId($parsed['kind'] === 'docs' ? 'study-document:' . $parsed['tenant'] . ':' . $parsed['chapter'] . ':' . $parsed['variant'] : 'course-presentation:' . $parsed['tenant'] . ':' . $parsed['chapter'], $row->id);
        $parsed['queue'] = (string) $row->queue;
        $heartbeat = $this->heartbeat->read($parsed['key']);
        $meta = $parsed + ['abandoned' => false, 'state' => 'no_heartbeat', 'reason' => 'no heartbeat: not judged', 'signal_age' => null, 'owner_alive' => null];

        if ($heartbeat === null) {
            return $meta;
        }

        $signal = (int) $heartbeat['beat_at'];

        if ($parsed['kind'] === 'decks') {
            // A draft's own progress file is its fuller heartbeat: it is rewritten at every stage and log line.
            $signal = max($signal, $this->runUpdatedAt($parsed['chapter'], $parsed['tenant'], $parsed['variant']));
        }

        $age = max(0, time() - $signal);
        $stale = (int) config("ai_queue.{$parsed['pool']}.heartbeat_stale_seconds", 900);
        $alive = $this->heartbeat->ownerAlive($heartbeat);
        $meta['signal_age'] = $age;
        $meta['owner_alive'] = $alive;

        if ($age <= $stale) {
            return ['state' => 'active', 'reason' => "beat {$age}s ago"] + $meta;
        }

        if ($alive === true) {
            // Slow, not dead: waiting on a long model call. Never failed from here.
            return ['state' => 'slow_but_alive', 'reason' => "last beat {$age}s ago but the worker process is still running"] + $meta;
        }

        return ['abandoned' => true, 'state' => 'abandoned', 'reason' => "no sign of life for {$age}s and " . ($alive === false ? 'the worker process is gone' : 'the worker is on another host')] + $meta;
    }

    /** The reason shown to a person when a job was lost. */
    public static function lostMessage(?int $age): string
    {
        return 'The worker generating this stopped without finishing' . ($age !== null ? " (no sign of life for {$age} seconds)" : '') . '.';
    }

    /**
     * Recover one abandoned job now. `$force` is a person pressing Retry: it ignores the attempt limit and starts the count again.
     */
    public function recover(object $row, ?array $meta = null, bool $force = false): string
    {
        $meta ??= $this->inspect($row);

        if ($meta === null || (! $meta['abandoned'] && ! $force)) {
            return 'left_alone';
        }

        try {
            return $meta['kind'] === 'docs' ? $this->recoverDocument($row, $meta, $force) : $this->recoverDraft($row, $meta);
        } catch (Throwable $e) {
            return 'error: ' . mb_substr($e->getMessage(), 0, 120);
        }
    }

    /** Drop the unique lock of a document job that has no queue row and no live owner (a crash that left only the lock). */
    public function releaseOrphanDocumentLock(int $tenant, int $chapter, string $kind): void
    {
        $key = GenerateStudyDocumentJob::heartbeatKey($tenant, $chapter, $kind);
        $heartbeat = $this->heartbeat->read($key);

        if ($heartbeat !== null && $this->heartbeat->age($heartbeat) <= (int) config('ai_queue.docs.heartbeat_stale_seconds', 900)) {
            return;
        }

        app(UniqueLock::class)->release(new GenerateStudyDocumentJob($chapter, $tenant, $kind));
        $this->heartbeat->clear($key);
    }

    /**
     * Parse any queued AI generation payload (study documents, chapter assessments, or presentation drafts)
     * into its tenant/chapter/pool metadata for priority scheduling and live worker checks.
     *
     * @return array{kind:string,pool:string,key:string,tenant:int,chapter:int,variant:string,class:string,run_id:?string}|null
     */
    public static function parseScope(string $payload): ?array
    {
        if (($base = self::parse($payload)) !== null) {
            return $base;
        }

        $data = json_decode($payload, true);
        $command = is_array($data) ? (string) ($data['data']['command'] ?? '') : '';
        if ($command === '') {
            return null;
        }

        $class = preg_match('/^O:\d+:"([^"]+)"/', $command, $cm) ? $cm[1] : '';
        if (! is_a($class, \App\Jobs\GenerateChapterAssessmentJob::class, true)) {
            return null;
        }

        if (! preg_match('/s:9:"chapterId";i:(\d+);/', $command, $c) || ! preg_match('/s:6:"tenant";i:(\d+);/', $command, $t)) {
            return null;
        }

        $runId = preg_match('/s:5:"runId";s:\d+:"([^"]+)";/', $command, $rid) === 1 ? $rid[1] : null;

        return [
            'run_id' => $runId,
            'class' => $class,
            'kind' => 'docs',
            'pool' => 'docs',
            'key' => \App\Services\Lms\ChapterAssessmentRunner::heartbeatKey((int) $t[1], (int) $c[1]),
            'tenant' => (int) $t[1],
            'chapter' => (int) $c[1],
            'variant' => 'assessment',
        ];
    }

    /**
     * @return array{kind:string,pool:string,key:string,tenant:int,chapter:int,variant:string,class:string}|null variant = document kind, or run id; class = the job class the row holds (a subclass in tests)
     */
    public static function parse(string $payload): ?array
    {
        $data = json_decode($payload, true);
        $command = is_array($data) ? (string) ($data['data']['command'] ?? '') : '';

        if ($command === '' || ! preg_match('/s:9:"chapterId";i:(\d+);/', $command, $c) || ! preg_match('/s:6:"tenant";i:(\d+);/', $command, $t)) {
            return null;
        }

        $class = preg_match('/^O:\d+:"([^"]+)"/', $command, $cm) ? $cm[1] : '';

        if (is_a($class, GenerateStudyDocumentJob::class, true) && preg_match('/s:4:"kind";s:\d+:"([a-z_]+)";/', $command, $k)) {
            $runId = preg_match('/s:5:"runId";s:\d+:"([^"]+)";/', $command, $rid) === 1 ? $rid[1] : null;

            return ['run_id' => $runId, 'class' => $class, 'kind' => 'docs', 'pool' => 'docs', 'key' => GenerateStudyDocumentJob::heartbeatKey((int) $t[1], (int) $c[1], $k[1]), 'tenant' => (int) $t[1], 'chapter' => (int) $c[1], 'variant' => $k[1]];
        }

        if (is_a($class, GenerateCoursePresentationJob::class, true) && preg_match('/s:3:"run";s:\d+:"(r[0-9a-f]+)";/', $command, $r)) {
            return ['run_id' => $r[1], 'class' => $class, 'kind' => 'decks', 'pool' => 'decks', 'key' => GenerateCoursePresentationJob::heartbeatKey((int) $t[1], (int) $c[1], $r[1]), 'tenant' => (int) $t[1], 'chapter' => (int) $c[1], 'variant' => $r[1]];
        }

        return null;
    }

    // ---------------------------------------------------------------------

    private function recoverDocument(object $row, array $meta, bool $force): string
    {
        $kind = DocumentKind::tryFrom($meta['variant']);
        $max = (int) config('ai_queue.docs.max_attempts', 3);
        $attempts = (int) $row->attempts;

        if ($kind !== null && ($stored = ContentGenerationService::storedStudyDocumentRow($meta['chapter'], $meta['tenant'], $kind))) {
            // The worker died after storing: the work is done, only the reservation is left.
            if (! $this->deleteIfUnchanged($row)) {
                return 'skipped_changed';
            }
            $this->finish($meta);
            JobOutcome::forget($meta['key']);
            $this->tracker->completed($this->contextOf($meta, $row), (int) $stored->id, $attempts);

            return 'completed_already';
        }

        if ($force || $attempts < $max) {
            $delay = $force ? 0 : FailureClassifier::backoffSeconds('docs', max(1, $attempts));
            $changed = DB::table($this->table())
                ->where('id', $row->id)
                ->where('reserved_at', $row->reserved_at)
                ->update(['reserved_at' => null, 'available_at' => time() + $delay, 'attempts' => $force ? 0 : $attempts]);

            if ($changed !== 1) {
                return 'skipped_changed';
            }

            $this->heartbeat->clear($meta['key']);
            JobOutcome::put($meta['key'], 'retrying', self::lostMessage($meta['signal_age']), 'abandoned', max(1, $attempts), ['retry_at' => date('c', time() + $delay)]);
            // The SAME run, now abandoned and waiting to run again: its next attempt moves it back to running.
            $this->tracker->abandoned($this->contextOf($meta, $row), self::lostMessage($meta['signal_age']), max(1, $attempts), time() + $delay);

            return 'released_for_retry';
        }

        return $this->failRow($row, $meta, self::lostMessage($meta['signal_age']) . " It was tried {$attempts} time(s).", 'abandoned_exhausted', function () use ($meta) {
            Cache::put(GenerateStudyDocumentJob::failureKey($meta['tenant'], $meta['chapter'], $meta['variant']), self::lostMessage($meta['signal_age']) . ' Try again.', 86400);
        });
    }

    private function recoverDraft(object $row, array $meta): string
    {
        $reason = self::lostMessage($meta['signal_age']) . ' Nothing was stored. Start a new draft.';

        return $this->failRow($row, $meta, $reason, 'abandoned', function () use ($meta, $reason) {
            app(GenerationRun::class)->failRun($meta['chapter'], $meta['tenant'], $meta['variant'], $reason);
        });
    }

    private function failRow(object $row, array $meta, string $reason, string $kind, callable $note): string
    {
        if (! $this->deleteIfUnchanged($row)) {
            return 'skipped_changed';
        }

        try {
            app('queue.failer')->log(GenerateStudyDocumentJob::CONNECTION, (string) $row->queue, (string) $row->payload, new RuntimeException($reason));
        } catch (Throwable) {
            // No failed-jobs table: the failure note below is still written.
        }

        $note();
        JobOutcome::put($meta['key'], 'failed', $reason, $kind, (int) $row->attempts);

        if ($meta['kind'] === 'docs') {
            $this->tracker->failed($this->contextOf($meta, $row), $kind, $reason, (int) $row->attempts);
        } else {
            // A draft whose worker is gone is not run again: abandoned, and final.
            $this->tracker->abandoned($this->contextOf($meta, $row), $reason, (int) $row->attempts, null);
        }

        $this->finish($meta);

        return 'failed';
    }

    /** Release the unique lock and forget the dead owner's heartbeat: the job is over. */
    private function finish(array $meta): void
    {
        // The class the row really holds (the lock key contains it).
        $class = $meta['class'];
        $job = new $class($meta['chapter'], $meta['tenant'], $meta['variant']);

        try {
            app(UniqueLock::class)->release($job);
        } catch (Throwable) {
        }

        $this->heartbeat->clear($meta['key']);
    }

    /** @param array<string,mixed> $meta */
    private function contextOf(array $meta, object $row): RunContext
    {
        $docs = $meta['kind'] === 'docs';

        return new RunContext(
            (string) $meta['run_id'],
            $docs ? 'document' : 'presentation',
            (int) $meta['tenant'],
            (int) $meta['chapter'],
            $docs ? (string) $meta['variant'] : null,
            (string) $row->queue,
            $docs ? GenerateStudyDocumentJob::CONNECTION : GenerateCoursePresentationJob::CONNECTION
        );
    }

    private function deleteIfUnchanged(object $row): bool
    {
        return DB::table($this->table())->where('id', $row->id)->where('reserved_at', $row->reserved_at)->delete() === 1;
    }

    private function runUpdatedAt(int $chapter, int $tenant, string $run): int
    {
        try {
            $status = app(GenerationRun::class)->read($chapter, $tenant, $run);
        } catch (Throwable) {
            return 0;
        }

        $at = is_array($status) ? strtotime((string) ($status['updated_at'] ?? '')) : false;

        return $at === false ? 0 : $at;
    }

    /** @return array<int, object> */
    private function reservedRows(): array
    {
        try {
            return DB::table($this->table())
                ->whereIn('queue', $this->queues())
                ->whereNotNull('reserved_at')
                ->orderBy('id')
                ->limit((int) config('ai_queue.recovery.max_per_sweep', 50))
                ->get()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int,string> */
    private function queues(): array
    {
        return array_values(array_unique(array_filter([
            (string) config('queue.connections.ai_docs.queue', 'ai-docs'),
            (string) config('queue.connections.ai_decks.queue', 'ai-decks'),
            (string) config('queue.connections.course_presentation.queue', 'course-presentation'),
        ])));
    }

    private function table(): string
    {
        return (string) config('queue.connections.ai_docs.table', 'jobs');
    }

    private function usesDatabaseQueue(): bool
    {
        return config('queue.default') !== 'sync'
            && config('queue.connections.ai_docs.driver') === 'database'
            && Schema::hasTable($this->table());
    }

    /** @return array<string,mixed> */
    private function entry(object $row, array $meta, string $action): array
    {
        return [
            'job_id' => (int) $row->id,
            'pool' => $meta['pool'],
            'key' => $meta['key'],
            'attempts' => (int) $row->attempts,
            'signal_age' => $meta['signal_age'],
            'owner_alive' => $meta['owner_alive'],
            'result' => $action,
            'reason' => $meta['reason'],
        ];
    }
}
