<?php

namespace App\Jobs;

use App\Services\CoursePresentation\GenerationRun;
use App\Services\Queue\GenerationRunTracker;
use App\Services\Queue\JobHeartbeat;
use App\Services\Queue\JobOutcome;
use App\Services\Queue\RunContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one Course Presentation draft in the background (see GenerationRun). A generation takes a long time, so it
 * never runs inside the teacher's request when a queue worker is available. A Create-button run stores nothing: the draft
 * waits in its review folder until a teacher approves it. A run AI Stack started (`auto_store`) is stored by this job as soon
 * as it passes. Unique per chapter and school, so a double click is one run.
 *
 * RELIABILITY (config/ai_queue.php, App\Services\Queue): a draft is NOT safely run twice (its folder is half written), so it keeps
 * one attempt; a draft whose worker is lost is failed with a clear reason and the teacher starts a new one. Its liveness is the
 * heartbeat written here (start and end) together with the run's own progress file, which GenerationRun rewrites at every stage.
 */
class GenerateCoursePresentationJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 7200;
    public int $uniqueFor = 21600;

    /** The `ai-decks` pool (config/queue.php). Study documents have their own pool, so a long draft never blocks them. */
    public const CONNECTION = 'ai_decks';

    public function __construct(public int $chapterId, public int $tenant, public string $run)
    {
        $this->tries = max(1, (int) config('ai_queue.decks.max_attempts', 1));
        // Taken when the job is dispatched: it must outlive the wait plus the run (config/ai_queue.php). Released at once on a normal
        // finish or failure, and by ai:queue-recover after a crash.
        $this->uniqueFor = max(60, (int) config('ai_queue.decks.lock_ttl_seconds', 21600));

        // Its own queue, so it is not left waiting in `default` where no worker runs. With the synchronous driver the controller
        // runs it after the response, as before.
        if (config('queue.default') !== 'sync') {
            $this->onConnection(self::CONNECTION)->onQueue((string) config('queue.connections.' . self::CONNECTION . '.queue', 'ai-decks'));
        }
    }

    public static function heartbeatKey(int $tenant, int $chapterId, string $run): string
    {
        return "deck:{$tenant}:{$chapterId}:{$run}";
    }

    public function uniqueId(): string
    {
        return "course-presentation:{$this->tenant}:{$this->chapterId}";
    }

    public function handle(GenerationRun $runs): void
    {
        @set_time_limit(0);
        $key = self::heartbeatKey($this->tenant, $this->chapterId, $this->run);
        $heartbeat = $this->heartbeat();

        if (! $heartbeat->claim($key, 'decks', max(1, $this->attempts()))) {
            // Delivered a second time while a worker still holds it: dropped. (GenerationRun::execute would also refuse a run that
            // is no longer `queued`.)
            Log::warning('Presentation job delivered twice; another worker holds it', ['chapter_id' => $this->chapterId, 'run' => $this->run]);

            return;
        }

        $this->tracker()->running($this->runContext(), max(1, $this->attempts()));

        try {
            $this->execute($runs);
            $this->trackOutcome();
        } finally {
            $heartbeat->clear($key);
        }
    }

    /** The queue gave up on this job (an exception, a timeout, or it was delivered too often after a crash). */
    public function failed(?Throwable $e = null): void
    {
        $key = self::heartbeatKey($this->tenant, $this->chapterId, $this->run);
        $heartbeat = $this->heartbeat();

        if ($heartbeat->activeElsewhere($key, 'decks')) {
            return;
        }

        $reason = $e instanceof MaxAttemptsExceededException
            ? 'The worker stopped before finishing this draft. Nothing was stored. Start a new draft.'
            : 'The draft job stopped with an error' . ($e ? ': ' . $e->getMessage() : '') . '. Nothing was stored. Start a new draft.';

        try {
            // Only a run still queued or running is changed; a stored or failed one is left exactly as it is.
            $this->runs()->failRun($this->chapterId, $this->tenant, $this->run, $reason);
        } catch (Throwable) {
        }

        JobOutcome::put($key, 'failed', $reason, 'exception', max(1, $this->attempts()));
        $this->tracker()->failed($this->runContext(), 'exception', $reason, max(1, $this->attempts()));
        $heartbeat->clear($key);
    }

    /** The generation itself. A seam: a test replaces it so no model is ever called. */
    protected function execute(GenerationRun $runs): void
    {
        // A worker that was started before the pipeline's code was changed still runs the OLD code. Better a clear refusal at once than a run that
        // follows rules the code no longer has (this is how a run once spent most of an hour in one stage).
        if (config('course_presentation_pilot.generation.worker_guard', true) && $runs->codeChangedSince((int) ($_SERVER['REQUEST_TIME'] ?? 0))) {
            $runs->failRun($this->chapterId, $this->tenant, $this->run, 'The queue worker was started before the generation code was changed, so it would run the old code. Restart the queue worker (php artisan queue:work) and try again.');

            return;
        }
        $runs->execute($this->chapterId, $this->tenant, $this->run);
        // A run AI Stack started stores itself once it has passed (see GenerationRun::autoStore); a Create-button run does not.
        $runs->autoStore($this->chapterId, $this->tenant, $this->run);
    }

    protected function runs(): GenerationRun
    {
        return app(GenerationRun::class);
    }

    protected function heartbeat(): JobHeartbeat
    {
        return app(JobHeartbeat::class);
    }

    protected function tracker(): GenerationRunTracker
    {
        return app(GenerationRunTracker::class);
    }

    /** Who this generation is, for `ai_generation_runs`: the draft's own run id is its identity (already unique, already everywhere). */
    public function runContext(): RunContext
    {
        return new RunContext($this->run, 'presentation', $this->tenant, $this->chapterId, null, $this->queue, $this->connection);
    }

    /**
     * What the draft's own status file says it ended as, which is the truth about the result: stored (with its content id), ready for a
     * teacher's review, or failed. A run that is still queued or running here (the job was a duplicate that did nothing) is left alone.
     */
    private function trackOutcome(): void
    {
        try {
            $status = $this->runs()->read($this->chapterId, $this->tenant, $this->run);
        } catch (Throwable) {
            return;
        }

        if (! is_array($status)) {
            return;
        }

        $attempt = max(1, $this->attempts());
        $state = (string) ($status['state'] ?? '');

        if (! empty($status['auto_store_error'])) {
            $this->tracker()->failed($this->runContext(), 'store_failed', (string) $status['auto_store_error'], $attempt);
        } elseif ($state === 'stored') {
            $this->tracker()->completed($this->runContext(), (int) ($status['stored']['content_id'] ?? 0) ?: null, $attempt);
        } elseif ($state === 'ready') {
            // Generated and validated; a Create-button draft waits there for a teacher's approval, which is the end of THIS job's work.
            $this->tracker()->completed($this->runContext(), null, $attempt);
        } elseif ($state === 'failed') {
            $this->tracker()->failed($this->runContext(), 'draft_failed', (string) ($status['error'] ?? 'The draft failed.'), $attempt);
        }
    }
}
