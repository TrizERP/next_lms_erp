<?php

namespace Tests\Support;

use App\Jobs\GenerateCoursePresentationJob;
use App\Services\CoursePresentation\GenerationRun;
use Illuminate\Support\Facades\DB;

/**
 * TEST ONLY. The REAL presentation job (heartbeat claim, failed() handler, lock, run-status marking all unchanged) whose generation is
 * replaced by a script in `probe_script` (keyed by chapter_id): ok / crash / throw after `seconds`, optionally refreshing the run's
 * status.json `updated_at` every `beat_every` seconds the way GenerationRun does as a draft moves through its stages.
 */
class GenerateCoursePresentationJobProbe extends GenerateCoursePresentationJob
{
    protected function execute(GenerationRun $runs): void
    {
        $script = DB::table('probe_script')->where('chapter_id', $this->chapterId)->where('attempt', 0)->first();
        $callId = DB::table('probe_calls')->insertGetId(['job_key' => self::heartbeatKey($this->tenant, $this->chapterId, $this->run), 'attempt' => max(1, $this->attempts()), 'pid' => getmypid(), 'started_at' => microtime(true), 'result' => 'started']);
        $this->setState('running');
        $end = microtime(true) + (float) ($script->seconds ?? 1);
        $beatEvery = (float) ($script->beat_every ?? 0);
        $last = microtime(true);

        while (microtime(true) < $end) {
            usleep(250_000);
            if ($beatEvery > 0 && microtime(true) - $last >= $beatEvery) {
                $this->touchStatus();
                $last = microtime(true);
            }
        }

        $action = $script->action ?? 'ok';

        if ($action === 'crash') {
            exec('taskkill /PID ' . getmypid() . ' /F 2>&1');
            sleep(5);
        }

        if ($action === 'throw') {
            DB::table('probe_calls')->where('id', $callId)->update(['finished_at' => microtime(true), 'result' => 'threw']);
            throw new \RuntimeException('probe: draft failed unexpectedly');
        }

        DB::table('probe_calls')->where('id', $callId)->update(['finished_at' => microtime(true), 'result' => 'ok']);
        // As GenerationRun does when a draft has passed: ready for review (or stored, when AI Stack started it).
        $this->setState($action === 'stored' ? 'stored' : 'ready');
    }

    private function setState(string $state): void
    {
        $path = storage_path('app/course-presentation/chapter-' . $this->chapterId . '/' . $this->run . '/status.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (is_array($data) && in_array($data['state'] ?? '', ['queued', 'running'], true)) {
            $data['state'] = $state;
            $data['updated_at'] = date('c');
            if ($state === 'stored') {
                $data['stored'] = ['content_id' => 777];
            }
            file_put_contents($path, json_encode($data));
        }
    }

    private function touchStatus(): void
    {
        $path = storage_path('app/course-presentation/chapter-' . $this->chapterId . '/' . $this->run . '/status.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (is_array($data) && ($data['state'] ?? '') === 'running') {
            $data['updated_at'] = date('c');
            file_put_contents($path, json_encode($data));
        }
    }
}
