<?php

namespace Tests\Support;

use App\Jobs\GenerateStudyDocumentJob;
use App\Services\ContentGenerationService;
use App\Services\StudyDeck\Documents\DocumentKind;
use Illuminate\Support\Facades\DB;

/**
 * TEST ONLY. The REAL study-document job (its retries, heartbeat claim, failed() handler, outcome records and stored-row check all run
 * unchanged) with the one thing that costs money replaced: generateDocument() follows a script in `probe_script` instead of asking a
 * model. Actions: ok (store a row, as a real run would), fail (return http/message), throw, crash (kill this very process, no cleanup),
 * each after `seconds`, optionally beating a heartbeat every `beat_every` seconds while it "waits for the provider".
 * Every call is logged to `probe_calls`, so a test can count exactly how many times a model WOULD have been asked.
 *
 * The class name contains GenerateStudyDocumentJob on purpose: the queue watch finds jobs by that text.
 */
class GenerateStudyDocumentJobProbe extends GenerateStudyDocumentJob
{
    protected function generateDocument(ContentGenerationService $content, DocumentKind $kind, array $input): array
    {
        $chapter = $this->chapterId;
        $attempt = max(1, $this->attempts());
        $script = DB::table('probe_script')->where('chapter_id', $chapter)->where('attempt', $attempt)->first()
            ?? DB::table('probe_script')->where('chapter_id', $chapter)->where('attempt', 0)->first();
        $action = $script->action ?? 'ok';
        $started = microtime(true);
        $callId = DB::table('probe_calls')->insertGetId(['job_key' => self::heartbeatKey($this->tenant, $chapter, $this->kind), 'attempt' => $attempt, 'pid' => getmypid(), 'started_at' => $started, 'result' => 'started']);

        $this->wait((float) ($script->seconds ?? 1), (float) ($script->beat_every ?? 0), $attempt);

        $finish = function (string $result) use ($callId): void {
            DB::table('probe_calls')->where('id', $callId)->update(['finished_at' => microtime(true), 'result' => $result]);
        };

        if ($action === 'crash') {
            // A hard crash: no finally, no failed(), no cleanup: the process is simply gone.
            exec('taskkill /PID ' . getmypid() . ' /F 2>&1');
            sleep(5);
        }

        if ($action === 'store_then_crash') {
            // The worst moment to die: the document is stored, the job has not finished.
            DB::table('content_master')->insert([
                'chapter_id' => $chapter, 'sub_institute_id' => $this->tenant, 'content_category' => $kind->category(),
                'filename' => 'study_revision_notes_probe_all_' . substr(md5($chapter . 'stc'), 0, 12) . '.pdf',
            ]);
            exec('taskkill /PID ' . getmypid() . ' /F 2>&1');
            sleep(5);
        }

        if ($action === 'throw') {
            $finish('threw');
            throw new \RuntimeException('probe: unexpected failure');
        }

        if ($action === 'fail') {
            $finish('fail ' . $script->http);

            return ['http' => (int) $script->http, 'body' => ['success' => false, 'message' => (string) $script->message]];
        }

        // ok: store one row exactly as a finished document is stored (found later by storedStudyDocumentRow)
        DB::table('content_master')->insert([
            'chapter_id' => $chapter, 'sub_institute_id' => $this->tenant, 'content_category' => $kind->category(),
            'filename' => 'study_' . match ($kind) {
                DocumentKind::RevisionNotes => 'revision_notes',
                DocumentKind::Remedial => 'remedial_class',
                DocumentKind::Activities => 'classroom_activity',
            } . '_probe_all_' . substr(md5($chapter . microtime()), 0, 12) . '.pdf',
        ]);
        $finish('ok');

        return ['http' => 200, 'body' => ['success' => true]];
    }

    private function wait(float $seconds, float $beatEvery, int $attempt): void
    {
        $end = microtime(true) + $seconds;
        $lastBeat = microtime(true);

        while (microtime(true) < $end) {
            usleep(250_000);
            if ($beatEvery > 0 && microtime(true) - $lastBeat >= $beatEvery) {
                $this->heartbeat()->beat(self::heartbeatKey($this->tenant, $this->chapterId, $this->kind), 'docs', $attempt, 'model:before', true);
                $lastBeat = microtime(true);
            }
        }
    }
}
