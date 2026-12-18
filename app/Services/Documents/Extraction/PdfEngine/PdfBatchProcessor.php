<?php

namespace App\Services\Documents\Extraction\PdfEngine;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Models\Documents\DocumentPdfExtractionBatch as Batch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Reads a large PDF in page ranges ("batches") with a checkpoint after every range.
 *
 * - Each range is a separate engine run (--page-start/--page-end). Ranges run one after another because range N starts from the
 *   small carry file range N-1 wrote (OCR language memory and font-size histograms), which is what makes the joined result equal
 *   to one run over the whole PDF.
 * - A range is claimed atomically (claim token); only the holder of the token can complete it, so a stale worker cannot overwrite
 *   the work of the one that took over.
 * - A queue job works through ranges for a time budget, then asks for a continuation job. A stopped worker, a cancel or a failed
 *   range therefore never costs more than the range in progress, and no queue timeout has to cover a whole book.
 * - A retry (a new extraction attempt for the same file) adopts the finished ranges of the previous attempt.
 * - Merge and cleanup are idempotent: merging again rewrites the same merged files; cleanup removes only this document's folder.
 */
class PdfBatchProcessor
{
    private static ?bool $tableExists = null;

    public function __construct(private readonly PdfEngineRunner $runner = new PdfEngineRunner())
    {
    }

    public static function resetTableCache(): void
    {
        self::$tableExists = null;
    }

    public static function tableExists(): bool
    {
        return self::$tableExists ??= Schema::hasTable('document_pdf_extraction_batches');
    }

    public function enabledFor(bool $isTextbook): bool
    {
        return $isTextbook && (bool) config('pdf_engine.batch.enabled', true) && self::tableExists();
    }

    public static function batchSize(): int
    {
        return max(1, (int) config('pdf_engine.batch.size', 10));
    }

    public function batchDir(string $realWorkRoot, int $documentId, int $version): string
    {
        return $realWorkRoot . DIRECTORY_SEPARATOR . 'batches' . DIRECTORY_SEPARATOR . "doc-{$documentId}-v{$version}";
    }

    /**
     * Works through the ranges that are not finished.
     *
     * @param array{
     *   work_root:string, job_id:string, file_name:string, should_cancel:callable():bool,
     *   on_progress:callable(array<string,mixed>):void, ocr_gap_is_partial:bool, deadline?:float
     * } $ctx
     * @return array{state:'single'}|array{state:'continue',delay:int}|array{state:'done',result:PdfExtractionResult}
     * @throws PdfEngineException
     */
    public function advance(DocumentPdfExtraction $record, DocumentMaster $document, string $stagedInput, array $ctx): array
    {
        $version = max(1, (int) ($document->current_version ?: 1));
        $dir = $this->batchDir($ctx['work_root'], (int) $document->id, $version);
        $size = self::batchSize();
        $deadline = (float) ($ctx['deadline'] ?? (microtime(true) + (int) config('pdf_engine.batch.job_budget_seconds', 900)));

        $existing = Batch::where('extraction_id', $record->id)->count();
        if ($existing === 0) {
            $total = $this->runner->pageCount($stagedInput, $ctx['work_root']);
            if ($total <= $size) {
                return ['state' => 'single'];
            }
            $this->ensurePlan($record, $document, $version, $total, $size);
            try {
                $this->sweepAbandoned($ctx['work_root']);
            } catch (\Throwable $e) {
                Log::notice('Saved page range sweep failed', ['error' => $e->getMessage()]);
            }
        }

        $this->ensureDir($dir);
        $this->verifyCheckpoints($record, $dir);
        $inputSha = (string) hash_file('sha256', $stagedInput);

        while (true) {
            $rows = Batch::where('extraction_id', $record->id)->orderBy('batch_no')->get();
            $total = (int) ($rows->max('page_end') ?? 0);
            $done = $rows->where('status', Batch::COMPLETED);
            $donePages = (int) $done->sum(fn (Batch $b) => $b->pageCount());

            $next = $rows->first(fn (Batch $b) => $b->status !== Batch::COMPLETED);
            if ($next === null) {
                break;
            }
            if ($ctx['should_cancel']()) {
                throw new PdfEngineException('cancelled', PdfEngineException::userFacingMessage('cancelled', 'PDF extraction was cancelled.'), 4, false, 'cancelled');
            }
            if (microtime(true) > $deadline) {
                $ctx['on_progress'](['stage' => 'batch_waiting', 'total_pages' => $total, 'processed_pages' => $donePages, 'percent' => $this->percent($donePages, $total)]);

                return ['state' => 'continue', 'delay' => 1];
            }

            $token = $this->claim($next);
            if ($token === null) {
                // Another worker holds a live claim on this range (its heartbeat is recent). Look again shortly; a dead worker's claim goes stale
                // and is taken over, so this cannot wait forever.
                $ctx['on_progress'](['stage' => 'batch_waiting', 'total_pages' => $total, 'processed_pages' => $donePages, 'percent' => $this->percent($donePages, $total)]);

                return ['state' => 'continue', 'delay' => 30];
            }
            $next->refresh();

            $carryIn = null;
            if ($next->batch_no > 1) {
                $prev = $rows->firstWhere('batch_no', $next->batch_no - 1);
                $carryIn = $prev?->carry_path ? $dir . DIRECTORY_SEPARATOR . $prev->carry_path : null;
                if ($carryIn === null || !is_file($carryIn)) {
                    // The state range N starts from is gone: read range N-1 again, then come back to N.
                    $this->release($next, $token, false);
                    if ($prev !== null) {
                        $this->resetBatch($prev);
                    }
                    continue;
                }
            }

            $jsonName = sprintf('b%04d.json', $next->batch_no);
            $carryName = sprintf('c%04d.json', $next->batch_no);
            $throttle = 0.0;
            try {
                $result = $this->runner->run($stagedInput, [
                    'job_id' => $ctx['job_id'] . '-b' . $next->batch_no . '-a' . $next->attempts,
                    'file_name' => $ctx['file_name'],
                    'work_root' => $ctx['work_root'],
                    'allowed_root' => $ctx['work_root'],
                    'write_markdown' => false,
                    'ocr_gap_is_partial' => false,
                    'page_start' => (int) $next->page_start,
                    'page_end' => (int) $next->page_end,
                    'carry_in' => $carryIn,
                    'carry_out' => $dir . DIRECTORY_SEPARATOR . $carryName,
                    'output_json_path' => $dir . DIRECTORY_SEPARATOR . $jsonName,
                    'should_cancel' => $ctx['should_cancel'],
                    'on_event' => function (array $event) use ($ctx, $next, $token, $donePages, $total, &$throttle): void {
                        $type = $event['type'] ?? '';
                        if ($type !== 'progress' && $type !== 'heartbeat') {
                            return;
                        }
                        $inRange = (int) ($event['processedPages'] ?? 0);
                        $now = microtime(true);
                        if ($now - $throttle < 2.0 && $type !== 'heartbeat') {
                            return;
                        }
                        $throttle = $now;
                        DB::table('document_pdf_extraction_batches')->where('id', $next->id)->where('claim_token', $token)
                            ->update(['last_heartbeat_at' => now(), 'processed_pages' => $inRange, 'current_page' => $event['currentPage'] ?? null, 'stage' => $event['stage'] ?? null]);
                        $ctx['on_progress']([
                            'stage' => (string) ($event['stage'] ?? 'extracting_text'),
                            'total_pages' => $total,
                            'processed_pages' => $donePages + $inRange,
                            'current_page' => $event['currentPage'] ?? null,
                            'method' => $event['method'] ?? null,
                            'percent' => $this->percent($donePages + $inRange, $total),
                            'warning_count' => $event['warningCount'] ?? null,
                            'elapsed_ms' => $event['elapsedMs'] ?? null,
                        ]);
                    },
                ]);
            } catch (PdfEngineException $e) {
                if ($e->category === 'cancelled') {
                    $this->release($next, $token, false);
                    throw $e;
                }
                if ($e->errorCode === 'worker_busy') {
                    // Not this range's fault: another extraction holds the machine's PDF slot. Wait and come back.
                    $this->release($next, $token, true);

                    return ['state' => 'continue', 'delay' => 20];
                }
                $this->failAttempt($next, $token, $e);
                if ((int) $next->attempts >= (int) config('pdf_engine.batch.max_attempts', 3)) {
                    throw new PdfEngineException(
                        'batch_failed',
                        "Pages {$next->page_start}-{$next->page_end} could not be read after {$next->attempts} attempts. Retry to continue from the pages already saved.",
                        1,
                        true,
                        'internal',
                        null,
                        $e->stderrTail
                    );
                }
                continue;
            }

            $stats = (array) ($result->document['stats'] ?? []);
            $gaps = array_merge((array) ($stats['failedPages'] ?? []), (array) ($stats['notProcessedPages'] ?? []));
            $res = (array) ($result->resultEvent['resources'] ?? []);
            if ($gaps !== [] && (int) $next->attempts < (int) config('pdf_engine.batch.max_attempts', 3)) {
                // Pages that failed inside a range are read again like any failed range; after the last attempt the gap is accepted
                // and shows up as a partial result, exactly as it would in a single run.
                $this->failAttempt($next, $token, new PdfEngineException('page_failed', 'Some pages in the range could not be read.', 1, true, 'internal'));
                continue;
            }

            $jsonFile = $dir . DIRECTORY_SEPARATOR . $jsonName;
            $ok = DB::table('document_pdf_extraction_batches')->where('id', $next->id)->where('claim_token', $token)->update([
                'status' => Batch::COMPLETED,
                'json_path' => $jsonName,
                'carry_path' => $carryName,
                'json_sha256' => $result->jsonSha256,
                'json_bytes' => is_file($jsonFile) ? filesize($jsonFile) : null,
                'processed_pages' => (int) ($stats['processedPages'] ?? $next->pageCount()),
                'exit_code' => $result->exitCode,
                'error_code' => $gaps !== [] ? 'page_gaps' : null,
                'failure_reason' => null,
                'wall_ms' => $res['wallMs'] ?? null,
                'cpu_ms' => isset($res['cpuUserMs']) ? (int) $res['cpuUserMs'] + (int) ($res['cpuSystemMs'] ?? 0) : null,
                'peak_rss_mb' => $res['peakRssMB'] ?? null,
                'finished_at' => now(),
                'last_heartbeat_at' => now(),
                'updated_at' => now(),
            ]);
            if ($ok === 0) {
                // The claim was taken over while this run was finishing; the other worker's result stands.
                Log::warning('PDF batch finished after its claim was taken over; result discarded', ['batch_id' => $next->id]);
            }
            $ctx['on_progress']([
                'stage' => 'extracting_text',
                'total_pages' => $total,
                'processed_pages' => $donePages + $next->pageCount(),
                'percent' => $this->percent($donePages + $next->pageCount(), $total),
            ]);
        }

        $rows = Batch::where('extraction_id', $record->id)->orderBy('batch_no')->get();
        $total = (int) $rows->max('page_end');
        $ctx['on_progress'](['stage' => 'merging_batches', 'total_pages' => $total, 'processed_pages' => $total, 'percent' => 98]);
        $files = $rows->map(fn (Batch $b) => $dir . DIRECTORY_SEPARATOR . $b->json_path)->all();
        $result = $this->runner->mergeBatches($files, $dir, $ctx['job_id'], $inputSha, true, (bool) $ctx['ocr_gap_is_partial']);

        return ['state' => 'done', 'result' => $result];
    }

    /** Removes the finished ranges once the merged result is stored. Only this document's folder, only after a successful merge. */
    public function cleanup(int $documentId, int $version, string $realWorkRoot): void
    {
        $dir = $this->batchDir($realWorkRoot, $documentId, $version);
        $base = realpath($realWorkRoot . DIRECTORY_SEPARATOR . 'batches');
        $real = realpath($dir);
        if ($base === false || $real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_dir($real)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($real);
    }

    /**
     * Removes saved page ranges of documents that no longer have an active extraction and were untouched for $ttlHours.
     * Active documents are never touched: their ranges are what a retry or resume starts from.
     */
    public function sweepAbandoned(string $realWorkRoot, int $ttlHours = 72): int
    {
        $base = realpath($realWorkRoot . DIRECTORY_SEPARATOR . 'batches');
        if ($base === false) {
            return 0;
        }
        $removed = 0;
        foreach (glob($base . DIRECTORY_SEPARATOR . 'doc-*-v*') ?: [] as $dir) {
            if (!is_dir($dir) || filemtime($dir) > time() - $ttlHours * 3600 || !preg_match('/doc-(\d+)-v(\d+)$/', $dir, $m)) {
                continue;
            }
            $active = DocumentPdfExtraction::where('document_id', (int) $m[1])->where('version_number', (int) $m[2])->where('active_lock', 1)->exists();
            if ($active) {
                continue;
            }
            $this->cleanup((int) $m[1], (int) $m[2], $realWorkRoot);
            if (self::tableExists()) {
                Batch::where('document_id', (int) $m[1])->where('version_number', (int) $m[2])->delete();
            }
            $removed++;
        }

        return $removed;
    }

    private function percent(int $pages, int $total): int
    {
        return $total > 0 ? max(0, min(97, (int) floor($pages / $total * 97))) : 0;
    }

    /** Creates the ranges, or adopts the finished ranges of the previous attempt on the same file with the same plan. */
    private function ensurePlan(DocumentPdfExtraction $record, DocumentMaster $document, int $version, int $total, int $size): void
    {
        $plan = [];
        for ($no = 1, $start = 1; $start <= $total; $no++, $start += $size) {
            $plan[$no] = [$start, min($total, $start + $size - 1)];
        }

        DB::transaction(function () use ($record, $document, $version, $total, $size, $plan): void {
            $sha = (string) ($record->source_sha256 ?: $document->checksum_sha256);
            $previousId = Batch::where('document_id', $document->id)->where('version_number', $version)->where('source_sha256', $sha)
                ->where('extraction_id', '!=', $record->id)->orderByDesc('extraction_id')->value('extraction_id');
            if ($previousId !== null) {
                $old = Batch::where('extraction_id', $previousId)->orderBy('batch_no')->get();
                $samePlan = $old->count() === count($plan) && $old->every(fn (Batch $b) => ($plan[$b->batch_no] ?? null) === [(int) $b->page_start, (int) $b->page_end]);
                if ($samePlan) {
                    foreach ($old as $b) {
                        $b->extraction_id = $record->id;
                        if ($b->status !== Batch::COMPLETED) {
                            $b->status = Batch::PENDING;
                            $b->claim_token = null;
                            $b->claimed_at = null;
                        }
                        $b->save();
                    }

                    return;
                }
                // Another plan (batch size changed): the old ranges cannot be joined with new ones.
                Batch::where('extraction_id', $previousId)->delete();
            }
            $now = now();
            foreach ($plan as $no => [$a, $b]) {
                // insertOrIgnore + the unique key make a repeated call harmless.
                DB::table('document_pdf_extraction_batches')->insertOrIgnore([
                    'extraction_id' => $record->id, 'document_id' => $document->id, 'version_number' => $version, 'source_sha256' => $sha,
                    'batch_no' => $no, 'page_start' => $a, 'page_end' => $b, 'status' => Batch::PENDING, 'attempts' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
        $record->forceFill(['total_pages' => $total])->save();
    }

    /** A finished range counts only while its files are really there. */
    private function verifyCheckpoints(DocumentPdfExtraction $record, string $dir): void
    {
        foreach (Batch::where('extraction_id', $record->id)->where('status', Batch::COMPLETED)->get() as $b) {
            $json = $b->json_path ? $dir . DIRECTORY_SEPARATOR . $b->json_path : null;
            $carry = $b->carry_path ? $dir . DIRECTORY_SEPARATOR . $b->carry_path : null;
            $valid = $json !== null && $carry !== null && is_file($json) && is_file($carry) && ($b->json_bytes === null || filesize($json) === (int) $b->json_bytes);
            if (!$valid) {
                $this->resetBatch($b);
            }
        }
        // A range left "running" by a worker that stopped is taken over once its heartbeat is stale (see claim()).
    }

    private function resetBatch(Batch $b): void
    {
        $b->forceFill(['status' => Batch::PENDING, 'claim_token' => null, 'json_path' => null, 'carry_path' => null, 'json_sha256' => null, 'json_bytes' => null, 'finished_at' => null])->save();
    }

    private function claim(Batch $b): ?string
    {
        $token = (string) Str::uuid();
        $stale = now()->subSeconds((int) config('pdf_engine.batch.stale_claim_seconds', 300));
        $n = DB::table('document_pdf_extraction_batches')->where('id', $b->id)
            ->where(function ($q) use ($stale): void {
                $q->where('status', Batch::PENDING)->orWhere('status', Batch::FAILED)
                    ->orWhere(fn ($r) => $r->where('status', Batch::RUNNING)->where(fn ($s) => $s->whereNull('last_heartbeat_at')->orWhere('last_heartbeat_at', '<', $stale)));
            })
            ->update([
                'status' => Batch::RUNNING, 'claim_token' => $token, 'claimed_at' => now(), 'last_heartbeat_at' => now(),
                'attempts' => DB::raw('attempts + 1'), 'started_at' => now(), 'processed_pages' => 0, 'stage' => 'starting', 'updated_at' => now(),
            ]);

        return $n === 1 ? $token : null;
    }

    private function release(Batch $b, string $token, bool $refundAttempt): void
    {
        DB::table('document_pdf_extraction_batches')->where('id', $b->id)->where('claim_token', $token)->update([
            'status' => Batch::PENDING, 'claim_token' => null,
            'attempts' => $refundAttempt ? DB::raw('GREATEST(attempts - 1, 0)') : DB::raw('attempts'),
            'updated_at' => now(),
        ]);
    }

    private function failAttempt(Batch $b, string $token, PdfEngineException $e): void
    {
        $b->refresh();
        $final = (int) $b->attempts >= (int) config('pdf_engine.batch.max_attempts', 3);
        DB::table('document_pdf_extraction_batches')->where('id', $b->id)->where('claim_token', $token)->update([
            'status' => $final ? Batch::FAILED : Batch::PENDING, 'claim_token' => null,
            'error_code' => $e->errorCode, 'failure_reason' => mb_substr($e->safeMessage, 0, 500), 'finished_at' => $final ? now() : null, 'updated_at' => now(),
        ]);
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new PdfEngineException('output_write_failed', 'Could not create the folder for saved page ranges.', 6, true, 'output');
        }
    }
}
