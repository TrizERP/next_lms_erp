<?php

namespace Tests\Support;

use App\Domain\AI\Governor\ProviderUnavailableException;
use App\Domain\AI\Support\AiProviderException;
use App\Jobs\GenerateStudyDocumentJob;
use App\Services\ContentGenerationService;
use App\Services\StudyDeck\Documents\DocumentKind;
use Illuminate\Support\Facades\DB;

/**
 * TEST ONLY (Phase 6). The REAL study-document job (queueing, unique lock, claim, heartbeat, run tracking, retry policy, failed() handler,
 * recovery) whose model work is `$calls` sequential model calls through the REAL provider chain with mocked HTTP (see MakesLoadCalls),
 * followed by storing one content row exactly as a finished document is stored. Each execution is a row in `load_runs`: when the job was
 * submitted, when this attempt started and ended, in which process, how many calls it made, and its result.
 *
 * The name contains GenerateStudyDocumentJob on purpose: the queue watch and the recovery sweep find jobs by that text.
 */
class GenerateStudyDocumentJobLoad extends GenerateStudyDocumentJob
{
    use MakesLoadCalls;

    public float $submittedAt;

    public function __construct(int $chapterId, int $tenant, string $kind, public int $calls = 5, bool $legacy = false)
    {
        parent::__construct($chapterId, $tenant, $kind);
        $this->submittedAt = microtime(true);

        if ($legacy) {
            // As a job queued before the pools existed: on the old shared queue.
            $this->onConnection('course_presentation')->onQueue('course-presentation');
        }
    }

    protected function generateDocument(ContentGenerationService $content, DocumentKind $kind, array $input): array
    {
        $attempt = max(1, $this->attempts());
        $started = microtime(true);
        $execId = DB::table('load_runs')->insertGetId([
            'job_id' => $this->chapterId, 'kind' => 'doc', 'attempt' => $attempt, 'pid' => getmypid(), 'queue' => (string) $this->queue,
            'submitted_at' => $this->submittedAt, 'started_at' => $started, 'result' => 'started', 'calls' => 0,
        ]);
        $key = self::heartbeatKey($this->tenant, $this->chapterId, $this->kind);
        $made = 0;

        try {
            for ($i = 1; $i <= $this->calls; $i++) {
                // What the real service does around every model call (ContentGenerationService::$modelCallObserver).
                $this->heartbeat()->beat($key, 'docs', $attempt, 'model:before', true);
                $this->loadCall($this->chapterId . '-' . $attempt, $i, $this->tenant);
                $this->heartbeat()->beat($key, 'docs', $attempt, 'model:after', true);
                $made++;
            }
        } catch (\Throwable $e) {
            DB::table('load_runs')->where('id', $execId)->update(['finished_at' => microtime(true), 'result' => 'error', 'calls' => $made, 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)]);

            // As ContentGenerationService maps what the chain throws, so the job's retry rules see the same http and message.
            return $e instanceof AiProviderException
                ? ['http' => 502, 'body' => ['success' => false, 'message' => 'The AI provider is temporarily unavailable (HTTP ' . $e->status . '). Try again shortly.']]
                : ['http' => 500, 'body' => ['success' => false, 'message' => 'The revision notes could not be written: ' . $e->getMessage()]];
        }

        DB::table('content_master')->insert([
            'chapter_id' => $this->chapterId, 'sub_institute_id' => $this->tenant, 'content_category' => $kind->category(),
            'filename' => 'study_revision_notes_load_all_' . substr(md5($this->chapterId . '|' . $this->kind . '|' . $attempt . '|' . microtime()), 0, 12) . '.pdf',
        ]);
        DB::table('load_runs')->where('id', $execId)->update(['finished_at' => microtime(true), 'result' => 'ok', 'calls' => $made, 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)]);

        return ['http' => 200, 'body' => ['success' => true]];
    }
}
