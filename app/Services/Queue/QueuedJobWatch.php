<?php

namespace App\Services\Queue;

use App\Jobs\GenerateStudyDocumentJob;
use App\Services\ContentGenerationService;
use App\Services\StudyDeck\ConceptContextBuilder;
use App\Services\StudyDeck\Documents\DocumentKind;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Tells "waiting in the queue" from "being generated" from "never picked up" for a background study document.
 *
 * A database-queue job is a row in `jobs`: `reserved_at` stays NULL until a worker takes it, and `created_at` is when it was queued.
 * So a job that has sat unreserved for more than 30 minutes has not been generated slowly: no worker has touched it. A reserved job is
 * never judged here however long it runs; only its own timeout and `failed_jobs` can end it. Nothing is ever deleted or rewritten
 * to settle a status: the answer is computed from the rows each time, so a worker that starts late simply moves the item on.
 *
 * Matching is done on the job's serialised command text WITHOUT unserialising it (no class is loaded from queue data).
 */
class QueuedJobWatch
{
    private ?AiJobRecovery $recovery;

    public function __construct(?AiJobRecovery $recovery = null)
    {
        $this->recovery = $recovery;
    }

    private function recovery(): AiJobRecovery
    {
        return $this->recovery ??= new AiJobRecovery();
    }

    /** Same wait Course Presentation drafts are given (GenerationRun::STALE_AFTER_SECONDS). */
    public const WORKER_WAIT_SECONDS = 1800;

    public const WORKER_NOT_RUNNING = 'The generation worker is not running. The job remained queued for more than 30 minutes.';

    /** True for a failure reason that means "the worker never started", so the screen can offer a retry. */
    public static function isWorkerFailure(?string $reason): bool
    {
        return $reason !== null && (bool) preg_match('/worker (is not running|did not start)/i', $reason);
    }

    /**
     * @return array{state:string, error?:string, retryable?:bool, content_id?:int}
     *         state: queued | running | stored | failed
     */
    public function studyDocument(int $tenant, int $chapterId, DocumentKind $kind): array
    {
        if ($stored = ContentGenerationService::storedStudyDocumentRow($chapterId, $tenant, $kind)) {
            return ['state' => 'stored', 'content_id' => (int) $stored->id];
        }

        $outcome = JobOutcome::get(GenerateStudyDocumentJob::heartbeatKey($tenant, $chapterId, $kind->value));

        // The job's own verdict (validation failed, provider refused...) wins over anything the queue says.
        if ($why = Cache::get(GenerateStudyDocumentJob::failureKey($tenant, $chapterId, $kind->value))) {
            // Retryable too: the teacher pressing Retry is the decision to spend another run (validation and provider failures included).
            return ['state' => 'failed', 'error' => (string) $why, 'retryable' => true] + $this->outcomeFields($outcome, 'failed');
        }

        $job = $this->findStudyDocumentJob($tenant, $chapterId, $kind->value);

        if ($job === null) {
            if ($missingSource = $this->missingCurriculumTextReason($chapterId, $kind)) {
                return ['state' => 'failed', 'error' => $missingSource, 'retryable' => false];
            }

            // A failed run recorded in ai_generation_runs survives across hosts/cache restarts even when cache failureKey missed.
            if ($failedRun = $this->latestFailedRun($tenant, $chapterId, $kind->value)) {
                return ['state' => 'failed', 'error' => $failedRun, 'retryable' => true];
            }

            // Not queued and not stored. Either the queue is not a database queue (nothing to judge), or the job left `jobs` without a
            // stored row or a failure reason: a crashed or timed-out job, which Laravel records in failed_jobs.
            if ($this->usesDatabaseQueue() && $this->hasFailedJob($tenant, $chapterId, $kind->value)) {
                return ['state' => 'failed', 'error' => 'The job stopped before it could store the document. Try again.', 'retryable' => true];
            }

            // On a database queue a job that is no longer in `jobs`, has stored nothing and left no failure note was lost (its row was
            // removed, or a worker died after the row was gone). Unless something is demonstrably still working on it, say so instead
            // of spinning for ever; the retry then also clears an orphaned unique lock.
            if ($this->usesDatabaseQueue() && ! $this->hasLiveHeartbeat($tenant, $chapterId, $kind->value)) {
                return ['state' => 'failed', 'error' => 'The job is no longer queued and no document was stored. Try again.', 'retryable' => true];
            }

            return ['state' => 'running'];
        }

        if ($job['reserved_at'] !== null) {
            // A worker holds it. Slow is not lost: only a job whose heartbeat is stale AND whose worker process is gone is called lost.
            $meta = $this->recovery()->inspect($job['row']);

            if ($meta !== null && $meta['abandoned']) {
                return ['state' => 'failed', 'error' => AiJobRecovery::lostMessage($meta['signal_age']), 'retryable' => true, 'abandoned' => true];
            }

            return ['state' => 'running', 'attempt' => (int) $job['row']->attempts];
        }

        // A job released for another attempt waits out its backoff: that is queued, not "no worker". The wait that counts starts when
        // it became available, not when it was first created.
        if ((int) $job['available_at'] > time()) {
            return ['state' => 'queued'] + $this->outcomeFields($outcome, 'retrying');
        }

        $queuedFor = time() - max((int) $job['created_at'], (int) $job['available_at']);

        if ($queuedFor > self::WORKER_WAIT_SECONDS) {
            return ['state' => 'failed', 'error' => self::WORKER_NOT_RUNNING, 'retryable' => true];
        }

        return ['state' => 'queued'] + $this->outcomeFields($outcome, 'retrying');
    }

    /**
     * The structured reason and time recorded for a failed or retrying document (JobOutcome), when there is one of the wanted state.
     *
     * @param array<string,mixed>|null $outcome
     * @return array<string,mixed>
     */
    private function outcomeFields(?array $outcome, string $state): array
    {
        if ($outcome === null || ($outcome['state'] ?? '') !== $state) {
            return [];
        }

        return array_filter([
            'failure_kind' => $outcome['kind'] ?? null,
            'attempt' => $outcome['attempt'] ?? null,
            $state === 'failed' ? 'failed_at' : 'retry_at' => $state === 'failed' ? ($outcome['at'] ?? null) : ($outcome['retry_at'] ?? null),
            'last_error' => $state === 'retrying' ? ($outcome['reason'] ?? null) : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Retry a document whose worker never started.
     *
     * - The job is still queued, unreserved: it is KEPT (so a late worker cannot run it twice) and only its wait clock restarts.
     * - The job is gone without a stored row: the stale failure note is cleared and a fresh job is queued.
     * - Reserved or stored: nothing to retry.
     *
     * @return array{state:string, error?:string, retryable?:bool, content_id?:int}
     */
    public function retryStudyDocument(int $tenant, int $chapterId, DocumentKind $kind, ?int $userId, ?string $syear, ?string $profile): array
    {
        $current = $this->studyDocument($tenant, $chapterId, $kind);

        // Only a failed document is retried here (a failure the job itself reported, a lost job, or a worker that never started). Stored,
        // queued (still inside its wait) and running are left alone.
        if (($current['state'] ?? '') !== 'failed' || empty($current['retryable'])) {
            return $current;
        }

        $job = $this->findStudyDocumentJob($tenant, $chapterId, $kind->value);

        if ($job !== null) {
            if ($job['reserved_at'] === null) {
                // A job that is waiting is the live attempt: an older failure note must not keep showing over it.
                Cache::forget(GenerateStudyDocumentJob::failureKey($tenant, $chapterId, $kind->value));
                DB::table($this->table())
                    ->where('id', $job['id'])
                    ->whereNull('reserved_at')
                    ->update(['created_at' => time(), 'available_at' => time()]);
                \App\Services\AI\Pipeline\BackgroundTick::ensureAiQueueWorker(
                    $this->connection(),
                    implode(',', $this->queueNames()),
                    3600
                );
            } elseif (! empty($current['abandoned'])) {
                // Its worker is gone: put the SAME row back for a fresh run (never a copy), counting the attempts from the start.
                $this->recovery()->recover($job['row'], null, true);
                \App\Services\AI\Pipeline\BackgroundTick::ensureAiQueueWorker(
                    $this->connection(),
                    implode(',', $this->queueNames()),
                    3600
                );
            }

            \App\Services\AI\Pipeline\BackgroundTick::dispatchPriorityScope($tenant, [$chapterId], 'docs');

            return $this->studyDocument($tenant, $chapterId, $kind);
        }

        // No job row and no live owner, yet a failure to retry: a crash can leave only the unique lock behind, and a dispatch under a
        // held lock is silently dropped. Drop an orphaned lock so the new job is really queued.
        $this->recovery()->releaseOrphanDocumentLock($tenant, $chapterId, $kind->value);
        Cache::forget(GenerateStudyDocumentJob::failureKey($tenant, $chapterId, $kind->value));
        JobOutcome::forget(GenerateStudyDocumentJob::heartbeatKey($tenant, $chapterId, $kind->value));
        $job = new GenerateStudyDocumentJob($chapterId, $tenant, $kind->value, $userId, $syear, $profile);
        if (\App\Services\AI\Pipeline\BackgroundTick::usesAsyncAiQueue()) {
            \App\Services\AI\Pipeline\BackgroundTick::dispatchAiJob($job, $this->connection(), 3600);
            \App\Services\AI\Pipeline\BackgroundTick::dispatchPriorityScope($tenant, [$chapterId], 'docs');

            return ['state' => 'queued'];
        }

        dispatch($job)->afterResponse();

        return ['state' => 'running'];
    }

    // ---------------------------------------------------------------------

    private function connection(): string
    {
        return GenerateStudyDocumentJob::CONNECTION;
    }

    /**
     * Where a study-document job may be waiting: its own pool, and the legacy shared queue that older jobs (queued before the pools
     * existed) still sit in until the ai-decks worker has drained it.
     *
     * @return array<int, string>
     */
    private function queueNames(): array
    {
        return array_values(array_unique([
            $this->queueName(),
            (string) config('queue.connections.course_presentation.queue', 'course-presentation'),
        ]));
    }

    private function usesDatabaseQueue(): bool
    {
        return config('queue.connections.' . $this->connection() . '.driver') === 'database' && Schema::hasTable($this->table());
    }

    private function latestFailedRun(int $tenant, int $chapterId, string $kind): ?string
    {
        try {
            if (! Schema::hasTable(GenerationRunTracker::TABLE)) {
                return null;
            }

            $run = DB::table(GenerationRunTracker::TABLE)
                ->where('generation_type', 'document')
                ->where('sub_institute_id', $tenant)
                ->where('chapter_id', $chapterId)
                ->where('entity_kind', $kind)
                ->orderByDesc('id')
                ->first(['status', 'last_error']);

            if ($run !== null && $run->status === 'failed') {
                return (string) ($run->last_error ?: 'The document could not be generated.');
            }
        } catch (Throwable) {
        }

        return null;
    }

    private function missingCurriculumTextReason(int $chapterId, DocumentKind $kind): ?string
    {
        try {
            if (! ConceptContextBuilder::hasExtractedText($chapterId)) {
                return 'Curriculum / textbook content is not available for this chapter, so ' . $kind->label() . ' cannot be generated. Upload and extract the chapter textbook first.';
            }
        } catch (Throwable) {
        }

        return null;
    }

    private function table(): string
    {
        return (string) config('queue.connections.' . $this->connection() . '.table', 'jobs');
    }

    private function queueName(): string
    {
        return (string) config('queue.connections.' . $this->connection() . '.queue', 'ai-docs');
    }

    /** @return array{id:int, reserved_at:?int, created_at:int, available_at:int, row:object}|null */
    private function findStudyDocumentJob(int $tenant, int $chapterId, string $kind): ?array
    {
        if (! $this->usesDatabaseQueue()) {
            return null;
        }

        try {
            $rows = DB::table($this->table())
                ->whereIn('queue', $this->queueNames())
                ->where('payload', 'like', '%GenerateStudyDocumentJob%')
                ->orderByDesc('id')
                ->limit(500)
                ->get(['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']);
        } catch (Throwable) {
            return null;
        }

        foreach ($rows as $row) {
            if (self::payloadMatches((string) $row->payload, $tenant, $chapterId, $kind)) {
                return [
                    'id' => (int) $row->id,
                    'reserved_at' => $row->reserved_at === null ? null : (int) $row->reserved_at,
                    'created_at' => (int) $row->created_at,
                    'available_at' => (int) $row->available_at,
                    'row' => $row,
                ];
            }
        }

        return null;
    }

    private function hasLiveHeartbeat(int $tenant, int $chapterId, string $kind): bool
    {
        $heartbeat = new JobHeartbeat();
        $record = $heartbeat->read(GenerateStudyDocumentJob::heartbeatKey($tenant, $chapterId, $kind));

        return $record !== null && $heartbeat->age($record) <= (int) config('ai_queue.docs.heartbeat_stale_seconds', 900);
    }

    private function hasFailedJob(int $tenant, int $chapterId, string $kind): bool
    {
        if (! Schema::hasTable('failed_jobs')) {
            return false;
        }

        try {
            $rows = DB::table('failed_jobs')
                ->whereIn('queue', $this->queueNames())
                ->where('payload', 'like', '%GenerateStudyDocumentJob%')
                ->orderByDesc('id')
                ->limit(200)
                ->get(['payload', 'failed_at']);
        } catch (Throwable) {
            return false;
        }

        // Only a failure newer than the last stored/queued state matters; a very old one is not this attempt's.
        $cutoff = time() - 86400;
        foreach ($rows as $row) {
            if (strtotime((string) $row->failed_at) >= $cutoff && self::payloadMatches((string) $row->payload, $tenant, $chapterId, $kind)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a queue payload is a GenerateStudyDocumentJob for exactly this school, chapter and kind. */
    public static function payloadMatches(string $payload, int $tenant, int $chapterId, string $kind): bool
    {
        $data = json_decode($payload, true);
        $command = is_array($data) ? (string) ($data['data']['command'] ?? '') : '';

        if ($command === '' || ! str_contains($command, 'GenerateStudyDocumentJob')) {
            return false;
        }

        return preg_match('/s:9:"chapterId";i:' . $chapterId . ';/', $command) === 1
            && preg_match('/s:6:"tenant";i:' . $tenant . ';/', $command) === 1
            && preg_match('/s:4:"kind";s:' . strlen($kind) . ':"' . preg_quote($kind, '/') . '";/', $command) === 1;
    }
}
