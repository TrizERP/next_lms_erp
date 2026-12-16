<?php

namespace Tests\Feature\Documents;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Models\Documents\DocumentPdfExtractionBatch as Batch;
use App\Services\Documents\Extraction\PdfEngine\PdfBatchProcessor;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineException;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineRunner;
use App\Services\Documents\Extraction\PdfEngine\PdfExtractionResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The page-range ("batch") processor of large textbooks: plan, atomic claim, checkpoints, resume, retry adoption, cancel, merge.
 * The engine is replaced by a stand-in that writes the checkpoint files, so only the Laravel side is exercised here.
 * Runs ONLY against a throwaway database named iso_* on 127.0.0.1 and rolls back after every test.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=iso_e2e DB_USERNAME=root DB_PASSWORD= \
 *   php vendor/phpunit/phpunit/phpunit tests/Feature/Documents/PdfBatchCheckpointIsolatedTest.php
 */
class PdfBatchCheckpointIsolatedTest extends TestCase
{
    private static bool $migrated = false;
    private string $work;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) DB::connection()->getDatabaseName();
        $host = (string) config('database.connections.' . config('database.default') . '.host');
        if (!in_array($host, ['127.0.0.1', 'localhost'], true) || !str_starts_with($db, 'iso_')) {
            $this->markTestSkipped("Not an isolated database ($host / $db); these tests never run against the shared one.");
        }
        if (!self::$migrated) {
            (require base_path('database/migrations/2026_12_15_100000_add_textbook_pipeline_to_document_pdf_extractions.php'))->up();
            (require base_path('database/migrations/2026_12_16_100000_create_document_pdf_extraction_batches_table.php'))->up();
            self::$migrated = true;
        }
        PdfBatchProcessor::resetTableCache();
        DB::beginTransaction();
        config(['pdf_engine.batch.size' => 10, 'pdf_engine.batch.max_attempts' => 3, 'pdf_engine.batch.stale_claim_seconds' => 120]);
        $this->work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdfbatch-test-' . Str::random(8);
        mkdir($this->work, 0770, true);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $this->rm($this->work);
        parent::tearDown();
    }

    private function rm(string $d): void
    {
        if (!is_dir($d)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $i) {
            $i->isDir() ? @rmdir($i->getPathname()) : @unlink($i->getPathname());
        }
        @rmdir($d);
    }

    /** @return array{0:DocumentMaster,1:DocumentPdfExtraction,2:string} */
    private function book(): array
    {
        $row = (array) DB::table('document_master')->orderBy('id')->first();
        unset($row['id']);
        $sha = hash('sha256', 'book' . microtime());
        $id = DB::table('document_master')->insertGetId(array_merge($row, ['title' => 'Big book', 'original_file_name' => 'big.pdf', 'checksum_sha256' => $sha, 'current_version' => 1, 'deleted_at' => null]));
        $rec = DocumentPdfExtraction::create([
            'document_id' => $id, 'sub_institute_id' => (int) ($row['sub_institute_id'] ?? 1), 'version_number' => 1, 'job_uuid' => (string) Str::uuid(),
            'status' => 'processing', 'stage' => 'validating_pdf', 'active_lock' => 1, 'pipeline' => 'textbook', 'source_sha256' => $sha,
        ]);
        $pdf = $this->work . DIRECTORY_SEPARATOR . 'input.pdf';
        file_put_contents($pdf, '%PDF-1.4 stand-in');

        return [DocumentMaster::findOrFail($id), $rec, $pdf];
    }

    /** A stand-in engine: writes the checkpoint files a real range run would, and records what it was asked to do. */
    private function engine(int $pages, array $script = []): object
    {
        return new class($pages, $script) extends PdfEngineRunner {
            public array $calls = [];
            public array $merged = [];
            public function __construct(private int $pages, private array $script)
            {
            }
            public function pageCount(string $p, ?string $r = null): int
            {
                return $this->pages;
            }
            public function run(string $in, array $o = []): PdfExtractionResult
            {
                $no = (int) floor(($o['page_start'] - 1) / 10) + 1;
                $this->calls[] = ['no' => $no, 'start' => $o['page_start'], 'end' => $o['page_end'], 'carry_in' => $o['carry_in'] ?? null];
                $step = $this->script[$no][count(array_filter($this->calls, fn ($c) => $c['no'] === $no)) - 1] ?? null;
                if ($step instanceof \Throwable) {
                    throw $step;
                }
                file_put_contents($o['output_json_path'], json_encode(['pages' => range($o['page_start'], $o['page_end'])]));
                file_put_contents($o['carry_out'], json_encode(['afterPage' => $o['page_end']]));
                $doc = ['stats' => ['processedPages' => $o['page_end'] - $o['page_start'] + 1, 'failedPages' => $step === 'gap' ? [$o['page_start']] : [], 'notProcessedPages' => []]];

                return new PdfExtractionResult('j', 'completed', 0, false, 'completed', false, 'not_assessed', $doc, '{}', null, hash('sha256', '{}'), null, 'x', ['resources' => ['wallMs' => 1000 * $no, 'peakRssMB' => 500, 'cpuUserMs' => 800]]);
            }
            public function mergeBatches(array $files, string $dir, string $jobId, string $sha, bool $md = true, bool $gap = true): PdfExtractionResult
            {
                $this->merged[] = array_map('basename', $files);

                return new PdfExtractionResult($jobId, 'completed', 0, false, 'completed', false, 'not_assessed', ['stats' => []], '{}', null, hash('sha256', '{}'), null, $sha, []);
            }
        };
    }

    private function ctx(array $over = []): array
    {
        return $over + ['work_root' => $this->work, 'job_id' => 'job-1', 'file_name' => 'big.pdf', 'should_cancel' => fn () => false, 'on_progress' => function (): void {
        }, 'ocr_gap_is_partial' => false];
    }

    public function test_a_book_is_planned_read_range_by_range_in_order_and_merged_once(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $eng = $this->engine(47);
        $out = (new PdfBatchProcessor($eng))->advance($rec, $doc, $pdf, $this->ctx());

        $this->assertSame('done', $out['state']);
        $this->assertSame([[1, 10], [11, 20], [21, 30], [31, 40], [41, 47]], array_map(fn ($c) => [$c['start'], $c['end']], $eng->calls));
        $this->assertNull($eng->calls[0]['carry_in'], 'the first range has nothing to carry');
        $this->assertStringEndsWith('c0001.json', (string) $eng->calls[1]['carry_in'], 'range 2 starts from the state range 1 wrote');
        $this->assertCount(1, $eng->merged);
        $this->assertSame(['b0001.json', 'b0002.json', 'b0003.json', 'b0004.json', 'b0005.json'], $eng->merged[0]);
        $this->assertSame(5, Batch::where('extraction_id', $rec->id)->where('status', 'completed')->count());
    }

    public function test_a_book_that_fits_one_range_is_read_as_before(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $out = (new PdfBatchProcessor($this->engine(10)))->advance($rec, $doc, $pdf, $this->ctx());
        $this->assertSame('single', $out['state']);
        $this->assertSame(0, Batch::where('extraction_id', $rec->id)->count());
    }

    public function test_planning_twice_does_not_duplicate_ranges(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $p = new PdfBatchProcessor($this->engine(25));
        $m = new \ReflectionMethod($p, 'ensurePlan');
        $m->setAccessible(true);
        $m->invoke($p, $rec, $doc, 1, 25, 10);
        $m->invoke($p, $rec, $doc, 1, 25, 10);
        $this->assertSame(3, Batch::where('extraction_id', $rec->id)->count());
    }

    public function test_a_job_stops_after_its_time_budget_and_the_next_one_resumes_without_repeating_finished_ranges(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $eng = $this->engine(47);
        $p = new PdfBatchProcessor($eng);
        $first = $p->advance($rec, $doc, $pdf, $this->ctx(['deadline' => microtime(true) - 1]));
        $this->assertSame('continue', $first['state'], 'no time left: nothing runs, a continuation is requested');
        $this->assertSame([], $eng->calls);

        // two ranges are finished by a previous job, then the budget is gone
        $n = 0;
        $second = $p->advance($rec, $doc, $pdf, $this->ctx(['should_cancel' => function () use (&$n) {
            return false;
        }, 'deadline' => microtime(true) + 3600]));
        $this->assertSame('done', $second['state']);
        $before = count($eng->calls);
        $this->assertSame(5, $before);

        // a further call (a duplicate continuation job) finds everything complete: no range is read again, merge is idempotent
        $third = $p->advance($rec, $doc, $pdf, $this->ctx());
        $this->assertSame('done', $third['state']);
        $this->assertCount($before, $eng->calls);
        $this->assertCount(2, $eng->merged);
    }

    public function test_cancel_stops_before_the_next_range_and_releases_the_claim(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $eng = $this->engine(47);
        $calls = 0;
        try {
            (new PdfBatchProcessor($eng))->advance($rec, $doc, $pdf, $this->ctx(['should_cancel' => function () use (&$calls, $eng) {
                $calls++;

                return count($eng->calls) >= 2;
            }]));
            $this->fail('cancel must throw');
        } catch (PdfEngineException $e) {
            $this->assertSame('cancelled', $e->category);
        }
        $this->assertSame(2, count($eng->calls));
        $this->assertSame(2, Batch::where('extraction_id', $rec->id)->where('status', 'completed')->count());
        $this->assertSame(0, Batch::where('extraction_id', $rec->id)->where('status', 'running')->count());
    }

    public function test_a_failed_range_is_retried_and_only_that_range_is_read_again(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $eng = $this->engine(30, [2 => [new PdfEngineException('timeout', 'slow', 5, true, 'timeout')]]);
        $out = (new PdfBatchProcessor($eng))->advance($rec, $doc, $pdf, $this->ctx());
        $this->assertSame('done', $out['state']);
        $this->assertSame([1, 2, 2, 3], array_map(fn ($c) => $c['no'], $eng->calls));
        $this->assertSame(2, (int) Batch::where('extraction_id', $rec->id)->where('batch_no', 2)->value('attempts'));
    }

    public function test_a_range_that_keeps_failing_stops_the_extraction_but_keeps_the_saved_ranges(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $boom = new PdfEngineException('timeout', 'slow', 5, true, 'timeout');
        $eng = $this->engine(30, [2 => [$boom, $boom, $boom]]);
        try {
            (new PdfBatchProcessor($eng))->advance($rec, $doc, $pdf, $this->ctx());
            $this->fail('must stop');
        } catch (PdfEngineException $e) {
            $this->assertSame('batch_failed', $e->errorCode);
            $this->assertTrue($e->retryable);
            $this->assertStringContainsString('11-20', $e->safeMessage);
        }
        $this->assertSame('completed', Batch::where('extraction_id', $rec->id)->where('batch_no', 1)->value('status'));
        $this->assertSame('failed', Batch::where('extraction_id', $rec->id)->where('batch_no', 2)->value('status'));
        $this->assertSame('pending', Batch::where('extraction_id', $rec->id)->where('batch_no', 3)->value('status'));

        // the user's Retry creates a new attempt for the same file: it adopts range 1 and reads only 2 and 3
        $rec->forceFill(['active_lock' => null, 'status' => 'failed'])->save();
        $new = DocumentPdfExtraction::create([
            'document_id' => $doc->id, 'sub_institute_id' => $rec->sub_institute_id, 'version_number' => 1, 'job_uuid' => (string) Str::uuid(),
            'status' => 'processing', 'stage' => 'validating_pdf', 'active_lock' => 1, 'pipeline' => 'textbook', 'source_sha256' => $rec->source_sha256,
        ]);
        $eng2 = $this->engine(30);
        $out = (new PdfBatchProcessor($eng2))->advance($new, $doc, $pdf, $this->ctx());
        $this->assertSame('done', $out['state']);
        $this->assertSame([2, 3], array_map(fn ($c) => $c['no'], $eng2->calls), 'range 1 is not read again');
        $this->assertSame(0, Batch::where('extraction_id', $rec->id)->count(), 'the ranges moved to the new attempt, none were duplicated');
        $this->assertSame(3, Batch::where('extraction_id', $new->id)->count());
    }

    public function test_a_finished_range_whose_file_is_gone_is_read_again(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $eng = $this->engine(30);
        $p = new PdfBatchProcessor($eng);
        $p->advance($rec, $doc, $pdf, $this->ctx());
        $dir = $p->batchDir($this->work, (int) $doc->id, 1);
        unlink($dir . DIRECTORY_SEPARATOR . 'b0002.json');
        $eng2 = $this->engine(30);
        $p2 = new PdfBatchProcessor($eng2);
        $p2->advance($rec, $doc, $pdf, $this->ctx());
        $this->assertSame([2], array_map(fn ($c) => $c['no'], $eng2->calls));
    }

    public function test_a_range_whose_carry_state_is_missing_makes_the_previous_range_run_again(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $p = new PdfBatchProcessor($this->engine(30));
        $p->advance($rec, $doc, $pdf, $this->ctx());
        $dir = $p->batchDir($this->work, (int) $doc->id, 1);
        DB::table('document_pdf_extraction_batches')->where('extraction_id', $rec->id)->where('batch_no', 3)->update(['status' => 'pending']);
        unlink($dir . DIRECTORY_SEPARATOR . 'c0002.json');
        $eng = $this->engine(30);
        (new PdfBatchProcessor($eng))->advance($rec, $doc, $pdf, $this->ctx());
        $this->assertSame([2, 3], array_map(fn ($c) => $c['no'], $eng->calls));
    }

    public function test_a_live_claim_is_respected_and_a_stale_one_is_taken_over(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $p = new PdfBatchProcessor($this->engine(30));
        $m = new \ReflectionMethod($p, 'ensurePlan');
        $m->setAccessible(true);
        $m->invoke($p, $rec, $doc, 1, 30, 10);
        $b = Batch::where('extraction_id', $rec->id)->where('batch_no', 1)->first();
        $claim = new \ReflectionMethod($p, 'claim');
        $claim->setAccessible(true);
        $t1 = $claim->invoke($p, $b);
        $this->assertNotNull($t1);
        $this->assertNull($claim->invoke($p, $b), 'a second worker cannot claim a range with a live heartbeat');
        DB::table('document_pdf_extraction_batches')->where('id', $b->id)->update(['last_heartbeat_at' => now()->subMinutes(10)]);
        $t2 = $claim->invoke($p, $b);
        $this->assertNotNull($t2);
        $this->assertNotSame($t1, $t2);
        // the worker that lost the claim cannot complete the range any more
        $n = DB::table('document_pdf_extraction_batches')->where('id', $b->id)->where('claim_token', $t1)->update(['status' => 'completed']);
        $this->assertSame(0, $n);
    }

    public function test_a_busy_machine_slot_does_not_count_as_a_failed_attempt(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $eng = $this->engine(30, [1 => [new PdfEngineException('worker_busy', 'busy', 1, true, 'concurrency')]]);
        $out = (new PdfBatchProcessor($eng))->advance($rec, $doc, $pdf, $this->ctx());
        $this->assertSame('continue', $out['state']);
        $this->assertSame(0, (int) Batch::where('extraction_id', $rec->id)->where('batch_no', 1)->value('attempts'));
    }

    public function test_pages_that_fail_inside_a_range_are_read_again_and_then_accepted_as_a_visible_gap(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $eng = $this->engine(20, [1 => ['gap', 'gap', 'gap']]);
        $out = (new PdfBatchProcessor($eng))->advance($rec, $doc, $pdf, $this->ctx());
        $this->assertSame('done', $out['state']);
        $this->assertSame(3, count(array_filter($eng->calls, fn ($c) => $c['no'] === 1)));
        $this->assertSame('page_gaps', Batch::where('extraction_id', $rec->id)->where('batch_no', 1)->value('error_code'));
    }

    public function test_batch_progress_reaches_the_api_and_gives_an_estimate_only_after_three_ranges(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $p = new PdfBatchProcessor($this->engine(60));
        $m = new \ReflectionMethod($p, 'ensurePlan');
        $m->setAccessible(true);
        $m->invoke($p, $rec, $doc, 1, 60, 10);
        $this->assertNull($rec->fresh()->batchSummary()['eta_seconds']);
        DB::table('document_pdf_extraction_batches')->where('extraction_id', $rec->id)->whereIn('batch_no', [1, 2, 3])->update(['status' => 'completed', 'wall_ms' => 30000]);
        $s = $rec->fresh()->toApiSummary()['batch'];
        $this->assertSame(6, $s['total']);
        $this->assertSame(3, $s['completed']);
        $this->assertSame(90, $s['eta_seconds'], '3 ranges left x 30 s average');
        $this->assertCount(6, $s['ranges']);
    }

    public function test_finished_ranges_are_removed_after_merge_and_abandoned_ones_are_swept(): void
    {
        [$doc, $rec, $pdf] = $this->book();
        $p = new PdfBatchProcessor($this->engine(20));
        $p->advance($rec, $doc, $pdf, $this->ctx());
        $dir = $p->batchDir($this->work, (int) $doc->id, 1);
        $this->assertDirectoryExists($dir);
        $p->cleanup((int) $doc->id, 1, $this->work);
        $this->assertDirectoryDoesNotExist($dir);

        // an abandoned folder of a document with no active extraction is swept once old; an active one never is
        $p->advance($rec, $doc, $pdf, $this->ctx());
        touch($dir, time() - 10 * 3600);
        $this->assertSame(0, $p->sweepAbandoned($this->work, 5), 'the extraction is still active: its ranges are what a resume starts from');
        $rec->forceFill(['active_lock' => null, 'status' => 'failed'])->save();
        $this->assertSame(1, $p->sweepAbandoned($this->work, 5));
        $this->assertDirectoryDoesNotExist($dir);
    }
}
