<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Extraction\PdfEngine\PdfEngineException;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineLocks;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineReadiness;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineRunner;
use Illuminate\Support\Str;
use Tests\TestCase;

class PdfEngineRunnerTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'laravel-pdf-runner-test-' . Str::uuid()->toString();
        mkdir($this->tempDir, 0770, true);
        config([
            'pdf_engine.enabled' => true,
            'pdf_engine.dir' => dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'pdf-engine',
            'pdf_engine.node' => 'node',
            'pdf_engine.work_dir' => $this->tempDir,
            'pdf_engine.ocr_concurrency' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $this->deleteDir($this->tempDir);
        parent::tearDown();
    }

    private function fixture(string ...$parts): string
    {
        return dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'pdf-engine'
            . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
    }

    private function stageFixture(string $sourcePath, string $name = 'input.pdf'): string
    {
        $dest = $this->tempDir . DIRECTORY_SEPARATOR . $name;
        copy($sourcePath, $dest);

        return $dest;
    }

    public function test_readiness_confirms_real_node_and_describe_contract(): void
    {
        $readiness = new PdfEngineReadiness();
        $status = $readiness->check();

        $this->assertTrue($status['ok'], implode('; ', $status['problems']));
        $this->assertNotNull($status['node']);
        $this->assertSame('1.2.0', $status['describe']['schema']['version'] ?? null);
        $this->assertSame(10, $status['describe']['exitCodes']['PARTIAL'] ?? null);
    }

    public function test_missing_node_and_missing_engine_directory_fail_cleanly_without_retry(): void
    {
        config(['pdf_engine.node' => $this->tempDir . DIRECTORY_SEPARATOR . 'missing-node-bin']);
        $readiness = new PdfEngineReadiness();
        $missingNode = $readiness->check();
        $this->assertFalse($missingNode['ok']);

        $runner = new PdfEngineRunner();
        $pdf = $this->stageFixture($this->fixture('step2', 'en-textbook.pdf'));

        try {
            $runner->run($pdf);
            $this->fail('Expected PdfEngineException for missing Node.');
        } catch (PdfEngineException $e) {
            $this->assertSame('engine_unavailable', $e->errorCode);
            $this->assertFalse($e->retryable);
        }

        config([
            'pdf_engine.node' => 'node',
            'pdf_engine.dir' => $this->tempDir . DIRECTORY_SEPARATOR . 'missing-engine-dir',
        ]);
        try {
            $runner->run($pdf);
            $this->fail('Expected PdfEngineException for missing engine dir.');
        } catch (PdfEngineException $e) {
            $this->assertSame('engine_unavailable', $e->errorCode);
            $this->assertFalse($e->retryable);
        }
    }

    public function test_extracts_english_hindi_gujarati_and_mixed_language_fixtures_and_cleans_up(): void
    {
        $runner = new PdfEngineRunner();
        $cases = [
            'english' => [$this->fixture('step2', 'en-textbook.pdf'), '/Matter in Our Surroundings/i'],
            'hindi' => [$this->fixture('step2', 'hi-text.pdf'), '/[\x{0900}-\x{097F}]{5,}/u'],
            'gujarati_scan' => [$this->fixture('step3', 'scan-curriculum-gu.pdf'), '/[\x{0A80}-\x{0AFF}]{5,}/u'],
            'mixed_multi' => [$this->fixture('step4', 'mixed-multi.pdf'), '/ordinary text page in English/i'],
        ];

        foreach ($cases as $label => [$src, $pattern]) {
            $input = $this->stageFixture($src, "{$label}.pdf");
            $beforeSha = hash_file('sha256', $input);
            $events = [];

            $res = $runner->run($input, [
                'job_id' => "unit-{$label}",
                'file_name' => "{$label}.pdf",
                'on_event' => function (array $e) use (&$events): void {
                    $events[] = $e;
                },
            ]);

            $this->assertSame(0, $res->exitCode, $label);
            $this->assertFalse($res->isPartial, $label);
            $this->assertSame('1.2.0', $res->document['schema']['version'] ?? null);
            $this->assertMatchesRegularExpression($pattern, $res->selectedText(), $label);
            $this->assertNotEmpty($res->markdown);
            $this->assertSame($beforeSha, hash_file('sha256', $input), 'Original input PDF must remain untouched');
            $this->assertSame('started', $events[0]['type'] ?? null);
            $this->assertSame('result', end($events)['type'] ?? null);
        }

        // All attempt directories must be cleaned up.
        $jobsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'jobs';
        if (is_dir($jobsDir)) {
            foreach (glob($jobsDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $jobSub) {
                $this->assertSame([], glob($jobSub . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: []);
            }
        }
    }

    public function test_security_rejects_remote_urls_outside_roots_and_handles_passwords_safely(): void
    {
        $runner = new PdfEngineRunner();

        try {
            $runner->run('https://example.com/curriculum.pdf');
            $this->fail('Expected remote URL rejection.');
        } catch (PdfEngineException $e) {
            $this->assertSame('remote_input_refused', $e->errorCode);
            $this->assertFalse($e->retryable);
        }

        // Fixture outside work_dir must be rejected when work_dir is the allowed root.
        try {
            $runner->run($this->fixture('step2', 'en-textbook.pdf'));
            $this->fail('Expected path_not_allowed for input outside allowed root.');
        } catch (PdfEngineException $e) {
            $this->assertSame('path_not_allowed', $e->errorCode);
            $this->assertFalse($e->retryable);
        }

        // Password-protected PDF: refused without password, refused with wrong password, opened via env only.
        $pwInput = $this->stageFixture($this->fixture('step2', 'password.pdf'), 'pw.pdf');
        try {
            $runner->run($pwInput, ['job_id' => 'pw-none']);
            $this->fail('Expected password_protected error.');
        } catch (PdfEngineException $e) {
            $this->assertSame('password_protected', $e->errorCode);
            $this->assertFalse($e->retryable);
        }

        try {
            $runner->run($pwInput, ['job_id' => 'pw-wrong', 'password' => 'wrong-pw-xyz']);
            $this->fail('Expected incorrect_password error.');
        } catch (PdfEngineException $e) {
            $this->assertSame('incorrect_password', $e->errorCode);
            $this->assertFalse($e->retryable);
            $this->assertStringNotContainsString('wrong-pw-xyz', $e->safeMessage . $e->stderrTail);
        }

        $unlocked = $runner->run($pwInput, ['job_id' => 'pw-ok', 'password' => 'secret']);
        $this->assertSame(0, $unlocked->exitCode);
        $this->assertStringNotContainsString('"password"', $unlocked->jsonRaw);
        $this->assertFalse(getenv('PDF_ENGINE_PASSWORD'));
    }

    public function test_handles_corrupted_partial_timeout_cancellation_and_concurrent_isolation(): void
    {
        $runner = new PdfEngineRunner();

        // Corrupted PDF -> non-retryable exit 3
        $corrupted = $this->stageFixture($this->fixture('step2', 'corrupted.pdf'), 'corrupted.pdf');
        try {
            $runner->run($corrupted, ['job_id' => 'corrupt-1']);
            $this->fail('Expected corrupted_pdf.');
        } catch (PdfEngineException $e) {
            $this->assertSame('corrupted_pdf', $e->errorCode);
            $this->assertSame(3, $e->exitCode);
            $this->assertFalse($e->retryable);
        }

        // Partial truncation -> exit 10, isPartial = true
        $mixed = $this->stageFixture($this->fixture('step4', 'mixed-en.pdf'), 'mixed-en.pdf');
        $partial = $runner->run($mixed, [
            'job_id' => 'partial-1',
            'max_pages' => 2,
            'page_limit_mode' => 'truncate',
        ]);
        $this->assertSame(10, $partial->exitCode);
        $this->assertTrue($partial->isPartial);
        $this->assertSame('partial', $partial->technicalStatus);

        // Timeout -> exit 5, retryable = true
        $large = $this->stageFixture($this->fixture('step2', 'large.pdf'), 'large.pdf');
        try {
            $runner->run($large, ['job_id' => 'timeout-1', 'doc_timeout_ms' => 40]);
            $this->fail('Expected timeout.');
        } catch (PdfEngineException $e) {
            $this->assertSame('timeout', $e->errorCode);
            $this->assertSame(5, $e->exitCode);
            $this->assertTrue($e->retryable);
        }

        // Graceful cancellation on a multi-page scan -> exit 4, retryable = false
        $scan = $this->stageFixture($this->fixture('step3', 'scan-large-en.pdf'), 'scan-large.pdf');
        $cancelNow = false;
        try {
            $runner->run($scan, [
                'job_id' => 'cancel-1',
                'on_event' => function (array $e) use (&$cancelNow): void {
                    if (($e['type'] ?? '') === 'progress' && (int) ($e['processedPages'] ?? 0) >= 1) {
                        $cancelNow = true;
                    }
                },
                'should_cancel' => function () use (&$cancelNow): bool {
                    return $cancelNow;
                },
            ]);
            $this->fail('Expected cancelled exception.');
        } catch (PdfEngineException $e) {
            $this->assertTrue($cancelNow);
            $this->assertSame('cancelled', $e->errorCode);
            $this->assertSame(4, $e->exitCode);
            $this->assertFalse($e->retryable);
        }

        // Slot lock enforces single active job when max=1 & wait=0
        $locks = new PdfEngineLocks();
        $slot = $locks->slot(1, 0, $this->tempDir);
        try {
            $locks->slot(1, 0, $this->tempDir);
            $this->fail('Expected slot busy exception.');
        } catch (PdfEngineException $e) {
            $this->assertSame('worker_busy', $e->errorCode);
            $this->assertTrue($e->retryable);
        } finally {
            $slot->release();
        }
    }

    public function test_ndjson_fragmentation_unexpected_job_ids_invalid_schema_checksum_mismatch_and_orphan_sweep(): void
    {
        $stubEngine = $this->tempDir . DIRECTORY_SEPARATOR . 'stub-engine';
        mkdir($stubEngine . DIRECTORY_SEPARATOR . 'bin', 0770, true);
        mkdir($stubEngine . DIRECTORY_SEPARATOR . 'node_modules', 0770, true);

        $script = <<<'JS'
import fs from 'node:fs';
const args = process.argv.slice(2);
const cmd = args[0];
if (cmd === 'describe') {
  console.log(JSON.stringify({ schema: { name: 'scholar.pdf-extraction', version: '1.2.0' }, exitCodes: { OK: 0, PARTIAL: 10 } }));
  process.exit(0);
}
const get = (k) => { const i = args.indexOf(k); return i >= 0 ? args[i + 1] : null; };
const out = get('--output');
const md = get('--markdown');
const jobId = get('--job-id');
const scenario = (get('--file-name') || '').replace(/\.pdf$/, '') || 'fragmented';
if (scenario === 'no_terminal') {
  process.stdout.write(JSON.stringify({ v: 1, type: 'started', jobId }) + '\n');
  process.exit(0);
}
const doc = {
  schema: { name: 'scholar.pdf-extraction', version: scenario === 'bad_schema' ? '0.9.0' : '1.2.0' },
  engine: { name: 'scholar-pdf-engine', version: '0.4.0' },
  status: 'completed',
  stats: { totalPages: 1, processedPages: 1 },
  pages: [{ pageNumber: 1, status: 'ok', text: 'Hello' }],
  job: { id: jobId },
};
const jsonRaw = JSON.stringify(doc);
fs.writeFileSync(out, jsonRaw);
if (md) fs.writeFileSync(md, 'Hello\n');
const fullLine = JSON.stringify({
  v: 1, type: 'result', jobId, outcome: 'completed', exitCode: 0,
  outputs: { json: { sha256: scenario === 'bad_checksum' ? '0'.repeat(64) : undefined } },
}) + '\n';
// Emit fragmented chunks, malformed stdout line, foreign jobId, and multi-event chunk
process.stdout.write(JSON.stringify({ v: 1, type: 'started', jobId }) + '\n' + 'not-json\n' + JSON.stringify({ v: 1, type: 'progress', jobId: 'other-job', stage: 'analyzing_pages' }) + '\n');
const half = Math.floor(fullLine.length / 2);
process.stdout.write(fullLine.slice(0, half));
setTimeout(() => { process.stdout.write(fullLine.slice(half)); }, 40);
JS;
        file_put_contents($stubEngine . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'pdf-engine.mjs', $script);

        config(['pdf_engine.dir' => $stubEngine]);
        $runner = new PdfEngineRunner();
        $input = $this->tempDir . DIRECTORY_SEPARATOR . 'dummy.pdf';
        file_put_contents($input, "%PDF-1.4\n%%EOF\n");

        // Fragmented + malformed + foreign jobId -> succeeds cleanly and filters foreign jobId
        $events = [];
        $res = $runner->run($input, [
            'job_id' => 'frag-1',
            'file_name' => 'fragmented.pdf',
            'on_event' => function (array $e) use (&$events): void {
                $events[] = $e;
            },
        ]);
        $this->assertSame('frag-1', $res->jobId);
        $this->assertCount(2, $events); // started + result (malformed + other-job ignored)
        $this->assertCount(2, $res->diagnostics);

        // Unsupported schema
        try {
            $runner->run($input, ['job_id' => 'bad-schema-1', 'file_name' => 'bad_schema.pdf']);
            $this->fail('Expected unsupported_schema.');
        } catch (PdfEngineException $e) {
            $this->assertSame('unsupported_schema', $e->errorCode);
            $this->assertFalse($e->retryable);
        }

        // Checksum mismatch
        try {
            $runner->run($input, ['job_id' => 'bad-sha-1', 'file_name' => 'bad_checksum.pdf']);
            $this->fail('Expected checksum_mismatch.');
        } catch (PdfEngineException $e) {
            $this->assertSame('checksum_mismatch', $e->errorCode);
            $this->assertTrue($e->retryable);
        }

        // Missing terminal event
        try {
            $runner->run($input, ['job_id' => 'no-term-1', 'file_name' => 'no_terminal.pdf']);
            $this->fail('Expected missing_terminal_event.');
        } catch (PdfEngineException $e) {
            $this->assertSame('missing_terminal_event', $e->errorCode);
            $this->assertTrue($e->retryable);
        }

        // Orphan sweeper removes stale unlocked attempt dir and preserves locked attempt dir
        $staleAttempt = $this->tempDir . DIRECTORY_SEPARATOR . 'jobs' . DIRECTORY_SEPARATOR . 'old-job' . DIRECTORY_SEPARATOR . 'a1';
        $lockedAttempt = $this->tempDir . DIRECTORY_SEPARATOR . 'jobs' . DIRECTORY_SEPARATOR . 'live-job' . DIRECTORY_SEPARATOR . 'a2';
        mkdir($staleAttempt, 0770, true);
        mkdir($lockedAttempt, 0770, true);
        touch($staleAttempt, time() - 10000);
        touch($lockedAttempt, time() - 10000);
        $h = fopen($lockedAttempt . DIRECTORY_SEPARATOR . '.attempt.lock', 'c');
        flock($h, LOCK_EX | LOCK_NB);

        $removed = $runner->cleanupOrphanedWorkDirs($this->tempDir, 600);
        $this->assertSame(1, $removed);
        $this->assertDirectoryDoesNotExist($staleAttempt);
        $this->assertDirectoryExists($lockedAttempt);
        flock($h, LOCK_UN);
        fclose($h);
    }

    private function deleteDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
