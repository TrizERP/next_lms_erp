<?php

namespace Tests\Support;

use App\Jobs\GenerateCoursePresentationJob;
use App\Services\CoursePresentation\GenerationRun;
use Illuminate\Support\Facades\DB;

/**
 * TEST ONLY (Phase 6). The REAL presentation job (claim, heartbeat, run tracking, failed() handler, recovery, the outcome read from the
 * draft's status file) whose generation is `$calls` model calls through the REAL provider chain with mocked HTTP, moving the draft's
 * status.json queued -> running -> ready the way GenerationRun does. The orchestrator creates each status.json first.
 */
class GenerateCoursePresentationJobLoad extends GenerateCoursePresentationJob
{
    use MakesLoadCalls;

    public float $submittedAt;

    public function __construct(int $chapterId, int $tenant, string $run, public int $calls = 12)
    {
        parent::__construct($chapterId, $tenant, $run);
        $this->submittedAt = microtime(true);
    }

    protected function execute(GenerationRun $runs): void
    {
        $started = microtime(true);
        $execId = DB::table('load_runs')->insertGetId([
            'job_id' => $this->chapterId, 'kind' => 'deck', 'attempt' => max(1, $this->attempts()), 'pid' => getmypid(), 'queue' => (string) $this->queue,
            'submitted_at' => $this->submittedAt, 'started_at' => $started, 'result' => 'started', 'calls' => 0,
        ]);
        $this->setState('running');
        $made = 0;

        try {
            for ($i = 1; $i <= $this->calls; $i++) {
                $this->loadCall('deck-' . $this->chapterId, $i, $this->tenant);
                $made++;
                $this->setState('running');   // refreshes updated_at, as GenerationRun does at every stage
            }
        } catch (\Throwable $e) {
            DB::table('load_runs')->where('id', $execId)->update(['finished_at' => microtime(true), 'result' => 'error', 'calls' => $made]);
            throw $e;
        }

        $this->setState('ready');
        DB::table('load_runs')->where('id', $execId)->update(['finished_at' => microtime(true), 'result' => 'ok', 'calls' => $made, 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)]);
    }

    private function setState(string $state): void
    {
        $path = storage_path('app/course-presentation/chapter-' . $this->chapterId . '/' . $this->run . '/status.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (is_array($data) && in_array($data['state'] ?? '', ['queued', 'running'], true)) {
            $data['state'] = $state;
            $data['updated_at'] = date('c');
            file_put_contents($path, json_encode($data));
        }
    }
}
