<?php

namespace App\Jobs;

use App\Models\lms\chapterModel;
use App\Services\ContentGenerationService;
use App\Services\Queue\FailureClassifier;
use App\Services\Queue\GenerationRunTracker;
use App\Services\Queue\JobHeartbeat;
use App\Services\Queue\JobOutcome;
use App\Services\Queue\RunContext;
use App\Services\StudyDeck\Documents\DocumentKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes ONE study document (revision notes, remedial class or classroom activities) for a chapter in the background, the way the
 * Classroom Resource drawer does it: ContentGenerationService::generateStudyDocument builds it from the chapter's own data, checks
 * it, and stores it as one content_master row with its PDF. AI Stack (Teach/Learn automations) starts it from here because a
 * document takes many model calls, far longer than one Start Agents request should wait.
 *
 * Unique per school, chapter and kind, so pressing Start twice is one document.
 *
 * RELIABILITY (config/ai_queue.php, App\Services\Queue):
 *  - A TRANSIENT failure (provider busy, rate limited, 5xx, timeout) is run again after an exponential backoff, up to `max_attempts`; a
 *    PERMANENT one (validation, bad key, no balance, missing chapter) is never retried: a model is not asked again for an answer it
 *    cannot give. Either way the reason and the time are recorded (JobOutcome) next to the one-line note the screen reads.
 *  - Every run first looks for an already-stored document and stores nothing twice, so a run after a crash is safe.
 *  - The job beats a heartbeat around every model call. A job the queue delivers a second time while another worker still holds a live
 *    heartbeat is dropped, not generated twice. A worker that dies is found by `ai:queue-recover`, which re-runs or fails the SAME row.
 */
class GenerateStudyDocumentJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 3600;
    public int $uniqueFor = 21600;

    /**
     * The identity of this generation in `ai_generation_runs` (a ULID made when the job is created). It travels in the queued payload, so a
     * retry, a recovery re-run and a redelivery of the same queued job all keep it. Null only on a job queued before tracking existed.
     */
    public ?string $runId = null;

    /** The `ai-docs` pool (config/queue.php): its own workers, so a document never waits behind a long presentation draft. */
    public const CONNECTION = 'ai_docs';

    public function __construct(
        public int $chapterId,
        public int $tenant,
        public string $kind,
        public ?int $userId = null,
        public ?string $syear = null,
        public ?string $profile = null,
    ) {
        $this->runId = (string) Str::ulid();
        $this->tries = max(1, (int) config('ai_queue.docs.max_attempts', 3));
        // The unique lock is taken when the job is DISPATCHED, so it has to outlive the longest wait in the queue plus the longest run
        // (config/ai_queue.php). A normal finish or failure releases it at once; a crash is released by ai:queue-recover.
        $this->uniqueFor = max(60, (int) config('ai_queue.docs.lock_ttl_seconds', 21600));

        // Route to the dedicated `ai-docs` database pool whenever async queuing is available so HTTP requests never hang.
        if (\App\Services\AI\Pipeline\BackgroundTick::usesAsyncAiQueue()) {
            $this->onConnection(self::CONNECTION)
                ->onQueue((string) config('queue.connections.' . self::CONNECTION . '.queue', 'ai-docs'));
        }
    }

    /** Where the reason a document was not stored is kept for the AI Stack screen (a stored document needs no marker: its row is the proof). */
    public static function failureKey(int $tenant, int $chapterId, string $kind): string
    {
        return "study-document-failure:{$tenant}:{$chapterId}:{$kind}";
    }

    /** The key of this document's heartbeat and outcome record. */
    public static function heartbeatKey(int $tenant, int $chapterId, string $kind): string
    {
        return "doc:{$tenant}:{$chapterId}:{$kind}";
    }

    public function uniqueId(): string
    {
        return "study-document:{$this->tenant}:{$this->chapterId}:{$this->kind}";
    }

    /** One generation task of a school at a time, in the order they were queued, however many workers there are (see OneAfterAnother). */
    public function middleware(): array
    {
        return [new \App\Jobs\Middleware\OneAfterAnother($this->tenant, self::heartbeatKey($this->tenant, $this->chapterId, $this->kind))];
    }

    /** Delays before attempt 2, 3, ... when the job throws (the worker applies them); explicit retries use the same numbers. */
    public function backoff(): array
    {
        return array_map(fn (int $attempt) => FailureClassifier::backoffSeconds('docs', $attempt), range(1, max(1, $this->tries - 1)));
    }

    public function handle(ContentGenerationService $content): void
    {
        @set_time_limit(0);
        $key = self::heartbeatKey($this->tenant, $this->chapterId, $this->kind);
        $heartbeat = $this->heartbeat();
        $attempt = max(1, $this->attempts());

        if (! $heartbeat->claim($key, 'docs', $attempt)) {
            // Another worker is demonstrably generating this very document (the queue delivered it a second time). It is dropped, not
            // generated twice: the worker that holds it records its own result, and a crash of that worker is found by ai:queue-recover.
            Log::warning('Study document job delivered twice; another worker holds it', ['chapter_id' => $this->chapterId, 'kind' => $this->kind]);

            return;
        }

        $this->tracker()->running($this->runContext(), $attempt);

        try {
            $this->generate($content, $key, $attempt, $heartbeat);
        } finally {
            $heartbeat->clear($key);
        }
    }

    /** The queue gave up on this job (an exception on its last attempt, or it was delivered too often after a crash). */
    public function failed(?Throwable $e = null): void
    {
        $key = self::heartbeatKey($this->tenant, $this->chapterId, $this->kind);
        $heartbeat = $this->heartbeat();

        // A duplicate delivery that was refused must not mark failed a document another worker is still writing.
        if ($heartbeat->activeElsewhere($key, 'docs')) {
            return;
        }

        $reason = $e instanceof MaxAttemptsExceededException
            ? 'The worker stopped before finishing this document, and it was tried ' . $this->tries . ' time(s). Try again.'
            : 'The document job stopped with an error' . ($e ? ': ' . $e->getMessage() : '') . '.';

        $this->recordFailure($key, $reason, 'exception', max(1, $this->attempts()));
        $heartbeat->clear($key);
    }

    // ---------------------------------------------------------------------

    private function generate(ContentGenerationService $content, string $key, int $attempt, JobHeartbeat $heartbeat): void
    {
        Cache::forget(self::failureKey($this->tenant, $this->chapterId, $this->kind));

        $kind = DocumentKind::tryFrom($this->kind);
        $chapter = chapterModel::where('id', $this->chapterId)->first();

        if ($kind === null || $chapter === null || (int) $chapter->sub_institute_id !== $this->tenant) {
            Log::warning('Study document job refused', ['chapter_id' => $this->chapterId, 'kind' => $this->kind]);
            $this->recordFailure($key, 'The chapter was not found for this school.', 'permanent', $attempt);

            return;
        }

        // Already stored (an earlier attempt finished, or a worker died after storing): nothing to write, nothing to duplicate.
        if ($stored = ContentGenerationService::storedStudyDocumentRow($this->chapterId, $this->tenant, $kind)) {
            JobOutcome::forget($key);
            // Persisted by an earlier attempt (or by a worker that died right after storing): the run is complete, and nothing is written twice.
            $this->tracker()->completed($this->runContext(), (int) $stored->id, $attempt);

            return;
        }

        $gradeId = $chapter->grade_id ?: DB::table('standard')->where('id', $chapter->standard_id)->value('grade_id');

        if (! $gradeId) {
            Log::warning('Study document job: grade could not be resolved', ['chapter_id' => $this->chapterId]);
            $this->recordFailure($key, 'The grade of this chapter could not be resolved.', 'permanent', $attempt);

            return;
        }

        // The only moments a job blocked on a model can show it is alive: just before and just after each call.
        $content->modelCallObserver = fn (string $phase) => $heartbeat->beat($key, 'docs', $attempt, 'model:' . $phase);

        $result = $this->generateDocument($content, $kind, [
            'chapter' => $chapter,
            'chapter_name' => $chapter->chapter_name,
            'grade_id' => $gradeId,
            'concept_id' => null,
            'concept_ids' => [],
            'sub_institute_id' => $this->tenant,
            'syear' => $this->syear ?? $chapter->syear,
            'created_by' => (int) ($this->userId ?? 0),
            'user_profile_name' => $this->profile,
        ]);

        $http = (int) ($result['http'] ?? 500);

        if ($http < 400 && ! empty($result['body']['success'])) {
            JobOutcome::forget($key);
            // Completed only when the stored document can be found: the proof that the result is persisted, and its id.
            $stored = ContentGenerationService::storedStudyDocumentRow($this->chapterId, $this->tenant, $kind);

            if ($stored) {
                $this->tracker()->completed($this->runContext(), (int) $stored->id, $attempt);
            } else {
                Log::warning('Study document generator reported success but no stored document was found', ['chapter_id' => $this->chapterId, 'kind' => $this->kind]);
                $this->tracker()->failed($this->runContext(), 'not_persisted', 'The generator reported success but no stored document was found.', $attempt);
            }

            return;
        }

        $reason = trim((string) ($result['body']['message'] ?? 'The document was not stored.') . ' ' . (string) (((array) ($result['body']['errors'] ?? []))[0] ?? ''));
        $transient = FailureClassifier::isTransient($http, $reason);

        if ($transient && $attempt < $this->tries) {
            // Never sooner than a paused provider said it would be worth asking again (capped: a long pause is the teacher's to retry).
            $delay = max(FailureClassifier::backoffSeconds('docs', $attempt), min(1800, (int) (FailureClassifier::retryAfterSeconds($reason) ?? 0)));
            JobOutcome::put($key, 'retrying', $reason, 'transient', $attempt, ['retry_at' => date('c', time() + $delay), 'http' => $http]);
            $this->tracker()->retrying($this->runContext(), $attempt, time() + $delay, $reason, 'transient');
            Log::warning('Study document: transient failure, will retry', ['chapter_id' => $this->chapterId, 'kind' => $this->kind, 'attempt' => $attempt, 'retry_in' => $delay, 'message' => mb_substr($reason, 0, 200)]);
            $this->release($delay);

            return;
        }

        $this->recordFailure($key, $reason, $transient ? 'transient_exhausted' : 'permanent', $attempt, [
            'http' => $http,
            'errors' => array_slice((array) ($result['body']['errors'] ?? []), 0, 5),
        ]);
    }

    /** One failure, two records: the one-line note the screen reads, and the structured reason with its time. */
    private function recordFailure(string $key, string $reason, string $kind, int $attempt, array $extra = []): void
    {
        Cache::put(self::failureKey($this->tenant, $this->chapterId, $this->kind), mb_substr($reason, 0, 400), 86400);
        JobOutcome::put($key, 'failed', $reason, $kind, $attempt, $extra);
        $this->tracker()->failed($this->runContext(), $kind, $reason, $attempt);
        Log::warning('Study document was not stored', ['chapter_id' => $this->chapterId, 'kind' => $this->kind, 'failure' => $kind, 'attempt' => $attempt, 'message' => mb_substr($reason, 0, 300)] + $extra);
    }

    /** The model work itself. A seam: a test replaces it with a scripted provider so no model is ever called. */
    protected function generateDocument(ContentGenerationService $content, DocumentKind $kind, array $input): array
    {
        return $content->generateStudyDocument($kind, $input);
    }

    protected function heartbeat(): JobHeartbeat
    {
        return app(JobHeartbeat::class);
    }

    protected function tracker(): GenerationRunTracker
    {
        return app(GenerationRunTracker::class);
    }

    /** Who this generation is, for `ai_generation_runs`. A job queued before tracking existed gets one stable id from its queue row. */
    public function runContext(): RunContext
    {
        $id = $this->runId ?? GenerationRunTracker::legacyRunId($this->uniqueId(), $this->job?->getJobId());

        return new RunContext($id, 'document', $this->tenant, $this->chapterId, $this->kind, $this->queue, $this->connection);
    }
}
