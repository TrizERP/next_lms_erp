<?php

namespace App\Services\Lms;

use App\Jobs\GenerateChapterAssessmentJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Services\Queue\GenerationRunTracker;
use App\Services\Queue\JobHeartbeat;
use App\Services\Queue\QueuedJobWatch;
use App\Services\Queue\RunContext;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Runs ONE chapter Assessment (Question Master top-up, then the paper) with a recorded lifecycle, the way the study-document job does for
 * the other resources.
 *
 * The run is a row in `ai_generation_runs` (queued, running, completed, failed, with times and the real error). It beats a heartbeat around
 * each generator call and before the database write, and keeps its live counts (how many valid questions the chapter has, how many were
 * generated) in the cache, so the screen can say what it is doing and how far it has got.
 *
 *  - Background: a GenerateChapterAssessmentJob on the `ai-docs` pool, because a hundred questions are minutes of model calls. Where the
 *    queue is `sync` (a development box) it runs right after the response instead.
 *  - Never two at once: the job is unique per chapter and the run holds a lock, so Start pressed twice or a Retry during a run does not
 *    generate a second set.
 *  - Completed only after the paper row is read back from content_master. The questions themselves are counted from the Question Master.
 *  - A failure is recorded with the actual reason. The run is resumable: running it again counts again and generates only what is missing.
 */
final class ChapterAssessmentRunner
{
    public const KIND = 'assessment';

    /** Where the reason an Assessment was not stored is kept (same key as before, so existing readers keep working). */
    public static function failureKey(int $tenant, int $chapterId): string
    {
        return "teach_learn_assessment_failure_{$tenant}_{$chapterId}";
    }

    public static function heartbeatKey(int $tenant, int $chapterId): string
    {
        return GenerateStudyDocumentJob::heartbeatKey($tenant, $chapterId, self::KIND);
    }

    private static function lockName(int $tenant, int $chapterId): string
    {
        return "assessment-run:{$tenant}:{$chapterId}";
    }

    // ---------------------------------------------------------------------
    // Starting

    /**
     * Ask for the run. Queued where there is a queue; run after the response where there is not.
     * A run that is already waiting or running is THE run: nothing is dispatched twice.
     */
    public function start(ContentAgentService $service, int $tenant, int $chapterId, ?int $userId, string $approach, string $template = 'modern_tech'): void
    {
        Cache::forget(self::failureKey($tenant, $chapterId));
        Cache::forget(ChapterQuestionBankFiller::progressKey($tenant, $chapterId));

        $job = new GenerateChapterAssessmentJob($tenant, $chapterId, $userId, $approach, $template);

        if (($missing = $this->missingCurriculumReason($tenant, $chapterId)) !== null) {
            $this->fail(app(GenerationRunTracker::class), $this->context((string) $job->runId, $tenant, $chapterId), $tenant, $chapterId, $missing, 'permanent');

            return;
        }

        if (! \App\Services\AI\Pipeline\BackgroundTick::usesAsyncAiQueue()) {
            $runId = (string) $job->runId;
            app(GenerationRunTracker::class)->queued($this->context($runId, $tenant, $chapterId, 'request'));
            app()->terminating(fn () => $this->run($service, $runId, $tenant, $chapterId, $approach, $template, [], $userId));

            return;
        }

        \App\Services\AI\Pipeline\BackgroundTick::dispatchAiJob($job, GenerateStudyDocumentJob::CONNECTION, 3600);
    }

    // ---------------------------------------------------------------------
    // Running

    /**
     * Generate, save and record. Safe to call twice: a second call while one is running returns at once, and a paper that is already
     * stored is reused (ContentAgentService finds it), never written again.
     */
    public function run(ContentAgentService $service, string $runId, int $tenant, int $chapterId, string $approach, string $template, array $images, ?int $userId = null): void
    {
        $tracker = app(GenerationRunTracker::class);
        $ctx = $this->context($runId, $tenant, $chapterId);
        $key = self::heartbeatKey($tenant, $chapterId);
        $heartbeat = app(JobHeartbeat::class);

        $lock = Cache::lock(self::lockName($tenant, $chapterId), 3600);
        if (! $lock->get()) {
            // The run that holds the lock owns the outcome, so there is nothing to record.
            Log::info('Assessment run skipped: another run for this chapter is in progress', ['chapter_id' => $chapterId]);

            return;
        }

        @set_time_limit(0);
        ignore_user_abort(true);

        try {
            if (! $heartbeat->claim($key, 'docs', 1)) {
                return;
            }
            $tracker->running($ctx, 1);
            Cache::forget(self::failureKey($tenant, $chapterId));

            $service->stageObserver = fn (string $phase) => $heartbeat->beat($key, 'docs', 1, 'model:' . $phase);
            $service->actingUserId = $userId;

            try {
                $res = $service->generateChapterAssessment($tenant, $chapterId, $approach, $template, $images);
                $contentId = (int) ($res['content_id'] ?? 0);

                // Completed means the saved paper can be found again, nothing less.
                if (! empty($res['success']) && $this->paperExists($tenant, $chapterId, $contentId)) {
                    Cache::forget(self::failureKey($tenant, $chapterId));
                    $tracker->completed($ctx, $contentId, 1);

                    return;
                }

                $reason = (string) ($res['message'] ?? $res['error'] ?? '');
                $this->fail($tracker, $ctx, $tenant, $chapterId, ! empty($res['success'])
                    ? 'The assessment was reported as saved, but no stored paper could be found.'
                    : ($reason !== '' ? $reason : 'The assessment could not be generated.'), ! empty($res['success']) ? 'not_persisted' : 'error');
            } catch (Throwable $e) {
                Log::error('Assessment run failed', ['chapter_id' => $chapterId, 'error' => $e->getMessage()]);
                $this->fail($tracker, $ctx, $tenant, $chapterId, $e->getMessage(), ChapterAssessmentWriter::isTransient($e->getMessage()) ? 'transient_exhausted' : 'permanent');
            }
        } finally {
            $service->stageObserver = null;
            $service->actingUserId = null;
            $heartbeat->clear($key);
            optional($lock)->release();
        }
    }

    /** The queue gave up on the job without the runner getting to record why. */
    public function recordCrash(string $runId, int $tenant, int $chapterId, string $reason): void
    {
        $this->fail(app(GenerationRunTracker::class), $this->context($runId, $tenant, $chapterId), $tenant, $chapterId, 'The assessment job stopped: ' . $reason, 'exception');
        app(JobHeartbeat::class)->clear(self::heartbeatKey($tenant, $chapterId));
    }

    private function fail(GenerationRunTracker $tracker, RunContext $ctx, int $tenant, int $chapterId, string $reason, string $kind): void
    {
        Cache::put(self::failureKey($tenant, $chapterId), mb_substr($reason, 0, 600), 86400);
        $tracker->failed($ctx, $kind, $reason, 1);
    }

    private function paperExists(int $tenant, int $chapterId, int $contentId): bool
    {
        return $contentId > 0 && DB::table('content_master')
            ->where('id', $contentId)->where('chapter_id', $chapterId)->where('sub_institute_id', $tenant)
            ->where('show_hide', 1)->where('content_category', 'Assessment')->exists();
    }

    // ---------------------------------------------------------------------
    // Judging (from the rows, never from timing alone)

    /**
     * Where the Assessment stands, as the AI Stack screen's states: queued (waiting for a worker) | running | stored | failed.
     *
     * @return array{state:string,error?:string,retryable?:bool,content_id?:int,url?:string}
     */
    public function status(int $tenant, int $chapterId): array
    {
        $paper = DB::table('content_master')
            ->where('sub_institute_id', $tenant)->where('chapter_id', $chapterId)->where('show_hide', 1)->where('content_category', 'Assessment')
            ->where('description', 'like', '%' . ChapterAssessmentWriter::MARKER . '%')
            ->orderByDesc('id')->first(['id']);
        // Completed means the paper is stored AND the Question Master holds what it should (counted now, from the table).
        $gap = $paper ? app(ChapterQuestionBankFiller::class)->shortfall($tenant, $chapterId) : null;
        if ($paper && ! $gap['needs']) {
            return ['state' => 'stored', 'content_id' => (int) $paper->id, 'url' => url('/api/lms-content-view/' . (int) $paper->id)];
        }

        $run = $this->latestRun($tenant, $chapterId);
        // A note left by an EARLIER failed attempt must never outrank a run that is queued or running now.
        $active = $run !== null && in_array($run->status, ['queued', 'running'], true);
        if (! $active && ($missing = $this->missingCurriculumReason($tenant, $chapterId)) !== null) {
            return ['state' => 'failed', 'error' => $missing, 'retryable' => false];
        }
        if (! $active && ($why = Cache::get(self::failureKey($tenant, $chapterId)))) {
            return ['state' => 'failed', 'error' => (string) $why, 'retryable' => true];
        }
        if ($run !== null && $run->status === 'failed') {
            return ['state' => 'failed', 'error' => (string) ($run->last_error ?: 'The assessment could not be generated.'), 'retryable' => true];
        }

        if ($paper && ($run === null || ! in_array($run->status, ['queued', 'running'], true))) {
            // A paper exists but the Question Master is short and nothing is working on it: say so, instead of "Completed".
            return ['state' => 'failed', 'error' => "The Question Master holds {$gap['valid']} of {$gap['target']} valid questions for this chapter (or a concept has none), and nothing is generating the rest. Try again to generate only what is missing.", 'retryable' => true];
        }
        if ($run !== null && $run->status === 'queued' && ($run->queue_connection ?? null) === GenerateStudyDocumentJob::CONNECTION) {
            $job = $this->jobRow($run);
            if ($job !== null && $job->reserved_at === null) {
                // Still waiting: queued, until it has waited as long as a document is allowed to.
                $waited = time() - max((int) $job->created_at, (int) $job->available_at);

                return $waited > QueuedJobWatch::WORKER_WAIT_SECONDS
                    ? ['state' => 'failed', 'error' => QueuedJobWatch::WORKER_NOT_RUNNING, 'retryable' => true]
                    : ['state' => 'queued'];
            }
            if ($job === null && $this->isStale($tenant, $chapterId)) {
                return ['state' => 'failed', 'error' => 'The assessment job is no longer queued and nothing was stored. Try again.', 'retryable' => true];
            }

            return ['state' => 'running'];
        }

        if ($this->isStale($tenant, $chapterId)) {
            return ['state' => 'failed', 'error' => 'The process that was generating this assessment ended before it finished, and nothing was stored. Try again.', 'retryable' => true];
        }

        return ['state' => 'running'];
    }

    /**
     * Returns a clear explanation when a chapter still needs questions generated to reach target
     * but has no curriculum concepts mapped, so the caller can report the block instead of queuing.
     */
    public function missingCurriculumReason(int $tenant, int $chapterId): ?string
    {
        if (! Schema::hasTable('lms_concept') || ! Schema::hasTable('lms_question_master')) {
            return null;
        }

        $target = (int) config('assessment_bank.target_per_chapter', 100);
        $valid = app(ChapterQuestionBankFiller::class)->validCount($chapterId);
        if ($valid >= $target) {
            return null;
        }

        $hasConcepts = DB::table('lms_concept')
            ->where('chapter_id', $chapterId)
            ->where('sub_institute_id', $tenant)
            ->exists();

        if ($hasConcepts) {
            return null;
        }

        return "Curriculum / concepts are not available for this chapter ({$valid} of {$target} valid questions exist and 0 concepts are mapped). Upload and extract the chapter curriculum first before generating questions and assessment.";
    }

    /**
     * True when the latest run says it is queued or running but nothing has reported for the stale limit: whatever was running it ended
     * and left no result. Judged from the run row and the heartbeat.
     */
    public function isStale(int $tenant, int $chapterId): bool
    {
        try {
            $run = $this->latestRun($tenant, $chapterId);
            if ($run === null || ! in_array($run->status, ['queued', 'running'], true)) {
                return false;
            }
            $limit = (int) config('ai_queue.docs.heartbeat_stale_seconds', 900);
            $hb = app(JobHeartbeat::class);
            $beat = $hb->read(self::heartbeatKey($tenant, $chapterId));
            $heartbeatFresh = $beat !== null && $hb->age($beat) <= $limit;

            return ! $heartbeatFresh && (time() - (int) strtotime((string) $run->updated_at)) > $limit;
        } catch (Throwable) {
            return false;
        }
    }

    // ---------------------------------------------------------------------
    // Retrying

    /**
     * Try again an Assessment that is not stored. It never creates a second copy of anything:
     *  - a paper already stored is reported as stored;
     *  - a job still waiting in the queue is KEPT and only its wait clock restarts (a late worker cannot run it twice);
     *  - a live run is left alone;
     *  - a run that is gone is cleaned up and started again (it counts again and generates only what is still missing).
     *
     * @return array{state:string,error?:string,retryable?:bool,content_id?:int,url?:string}
     */
    public function retry(ContentAgentService $service, int $tenant, int $chapterId, ?int $userId, string $approach): array
    {
        $current = $this->status($tenant, $chapterId);
        if ($current['state'] === 'stored' || $current['state'] === 'running') {
            return $current;
        }

        $run = $this->latestRun($tenant, $chapterId);
        $job = $run !== null ? $this->jobRow($run) : null;
        if ($job !== null && $job->reserved_at === null) {
            Cache::forget(self::failureKey($tenant, $chapterId));
            DB::table($this->jobsTable())->where('id', $job->id)->whereNull('reserved_at')->update(['created_at' => time(), 'available_at' => time()]);
            \App\Services\AI\Pipeline\BackgroundTick::dispatchPriorityScope($tenant, [$chapterId], 'docs');

            return $this->status($tenant, $chapterId);
        }

        // Nothing live: close the dead run, free its locks, and start a fresh one.
        $this->releaseDeadRun($tenant, $chapterId);
        try {
            app(UniqueLock::class)->release(new GenerateChapterAssessmentJob($tenant, $chapterId));
        } catch (Throwable) {
        }
        $this->start($service, $tenant, $chapterId, $userId, $approach);
        \App\Services\AI\Pipeline\BackgroundTick::dispatchPriorityScope($tenant, [$chapterId], 'docs');

        return ['state' => \App\Services\AI\Pipeline\BackgroundTick::usesAsyncAiQueue() ? 'queued' : 'running'];
    }

    /** Frees the lock and the heartbeat of a run known to be dead, and closes its row, so a retry starts clean. */
    public function releaseDeadRun(int $tenant, int $chapterId): void
    {
        $run = $this->latestRun($tenant, $chapterId);
        if ($run === null || ! in_array($run->status, ['queued', 'running'], true)) {
            return;
        }
        Cache::lock(self::lockName($tenant, $chapterId))->forceRelease();
        app(JobHeartbeat::class)->clear(self::heartbeatKey($tenant, $chapterId));
        DB::table(GenerationRunTracker::TABLE)->where('id', $run->id)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'failed_at' => now(), 'error_kind' => 'abandoned', 'last_error' => 'The run was no longer active and was closed so it could be started again.', 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------------

    private function latestRun(int $tenant, int $chapterId): ?object
    {
        try {
            return DB::table(GenerationRunTracker::TABLE)
                ->where('generation_type', 'document')->where('sub_institute_id', $tenant)->where('chapter_id', $chapterId)
                ->where('entity_kind', self::KIND)->orderByDesc('id')->first();
        } catch (Throwable) {
            return null;
        }
    }

    private function jobsTable(): string
    {
        return (string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.table', 'jobs');
    }

    private function jobRow(object $run): ?object
    {
        if (! is_numeric($run->queue_job_id ?? null)) {
            return null;
        }
        try {
            return DB::table($this->jobsTable())->where('id', (int) $run->queue_job_id)->first(['id', 'reserved_at', 'created_at', 'available_at']);
        } catch (Throwable) {
            return null;
        }
    }

    private function context(string $runId, int $tenant, int $chapterId, string $connection = GenerateStudyDocumentJob::CONNECTION): RunContext
    {
        return new RunContext($runId, 'document', $tenant, $chapterId, self::KIND, null, $connection);
    }
}
