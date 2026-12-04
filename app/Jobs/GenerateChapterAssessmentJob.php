<?php

namespace App\Jobs;

use App\Services\Lms\ChapterAssessmentRunner;
use App\Services\Lms\ContentAgentService;
use App\Services\Queue\RunContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

/**
 * Brings a chapter's Question Master up to its target and files the Assessment paper, in the background (the `ai-docs` pool, next to the
 * study documents). A hundred questions are minutes of work, far more than one Start Agents request can wait for.
 *
 * The work is ChapterAssessmentRunner::run: it counts what the chapter already has, generates only the shortfall, and records the run
 * (queued, running, completed, failed) with a heartbeat. The job is unique per school and chapter, so pressing Start twice is one run,
 * and it is safe to run again: a second run counts first and generates only what is still missing.
 */
class GenerateChapterAssessmentJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** One attempt: the run itself passes over the shortfall several times, and a person decides to run it again after a failure. */
    public int $tries = 1;

    public int $timeout = 3600;

    public int $uniqueFor = 21600;

    /** The identity of this run in `ai_generation_runs`; it travels in the queued payload. */
    public ?string $runId = null;

    public function __construct(
        public int $tenant,
        public int $chapterId,
        public ?int $userId = null,
        public string $approach = 'Explicit instruction / direct teaching',
        public string $template = 'modern_tech',
    ) {
        $this->runId = (string) Str::ulid();
        $this->uniqueFor = max(60, (int) config('ai_queue.docs.lock_ttl_seconds', 21600));

        if (\App\Services\AI\Pipeline\BackgroundTick::usesAsyncAiQueue()) {
            $this->onConnection(GenerateStudyDocumentJob::CONNECTION)
                ->onQueue((string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.queue', 'ai-docs'));
        }
    }

    public function uniqueId(): string
    {
        return "chapter-assessment:{$this->tenant}:{$this->chapterId}";
    }

    /** One generation task of a school at a time, in the order they were queued, however many workers there are (see OneAfterAnother). */
    public function middleware(): array
    {
        return [new \App\Jobs\Middleware\OneAfterAnother($this->tenant, ChapterAssessmentRunner::heartbeatKey($this->tenant, $this->chapterId))];
    }

    public function handle(ContentAgentService $service, ChapterAssessmentRunner $runner): void
    {
        $runner->run($service, (string) $this->runId, $this->tenant, $this->chapterId, $this->approach, $this->template, [], $this->userId);
    }

    /** The queue gave up on the job (a crash or a timeout before the runner could record anything). */
    public function failed(?Throwable $e = null): void
    {
        app(ChapterAssessmentRunner::class)->recordCrash((string) $this->runId, $this->tenant, $this->chapterId, $e?->getMessage() ?? 'The job stopped before it finished.');
    }

    public function runContext(): RunContext
    {
        return new RunContext((string) $this->runId, 'document', $this->tenant, $this->chapterId, ChapterAssessmentRunner::KIND, $this->queue, $this->connection);
    }
}
