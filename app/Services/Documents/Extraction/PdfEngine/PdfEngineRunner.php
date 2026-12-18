<?php

namespace App\Services\Documents\Extraction\PdfEngine;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Reusable Laravel runner around lms_k12/pdf-engine (bin/pdf-engine.mjs).
 *
 * Responsibilities:
 * - Validate Node.js + engine availability and authorized local paths (no shell interpolation, no remote URLs).
 * - Enforce host-level concurrency slot locks (default 1 active PDF job per host).
 * - Stream NDJSON stdout events (fragmented/multi-line safe), keep stderr separate, and support graceful cancellation.
 * - Verify output checksums, Schema 1.2.0 structure, and job identity; classify retryable vs permanent failures.
 * - Clean up per-attempt temporary directories on completion, failure, or cancellation without touching original PDFs.
 */
class PdfEngineRunner
{
    public function __construct(
        private readonly PdfEngineReadiness $readiness = new PdfEngineReadiness(),
        private readonly PdfEngineLocks $locks = new PdfEngineLocks(),
    ) {
    }

    /**
     * Execute the standalone PDF engine CLI on an authorized local PDF path.
     *
     * @param array{
     *   job_id?:string,
     *   file_name?:string,
     *   allowed_root?:string,
     *   work_root?:string,
     *   max_bytes?:int,
     *   max_pages?:int,
     *   page_limit_mode?:'reject'|'truncate',
     *   page_timeout_ms?:int,
     *   doc_timeout_ms?:int,
     *   ocr_concurrency?:int,
     *   heartbeat_ms?:int,
     *   partial_on_abort?:bool,
     *   password?:?string,
     *   write_markdown?:bool,
     *   use_slot_lock?:bool,
     *   page_start?:int,
     *   page_end?:int,
     *   carry_in?:string,
     *   carry_out?:string,
     *   output_json_path?:string,
     *   output_md_path?:string,
     *   on_event?:callable(array<string,mixed>):void,
     *   should_cancel?:callable():bool,
     * } $options
     *
     * @throws PdfEngineException
     */
    public function run(string $inputPdfPath, array $options = []): PdfExtractionResult
    {
        if (!config('pdf_engine.enabled', true)) {
            throw new PdfEngineException('engine_disabled', 'The PDF extraction engine is disabled.', 1, false, 'configuration');
        }

        $ready = $this->readiness->assertReady();
        $node = $ready['node'];
        $engineDir = $ready['dir'];
        $cliScript = $this->readiness->cliScript();

        $workRoot = rtrim((string) ($options['work_root'] ?? config('pdf_engine.work_dir', storage_path('app/pdf-engine'))), '/\\');
        $this->ensureDirectory($workRoot, 0770);
        $realWorkRoot = realpath($workRoot) ?: $workRoot;

        $allowedRoot = rtrim((string) ($options['allowed_root'] ?? $realWorkRoot), '/\\');
        $realAllowedRoot = realpath($allowedRoot);
        if ($realAllowedRoot === false || !is_dir($realAllowedRoot)) {
            throw new PdfEngineException('path_not_allowed', 'Configured PDF engine allowed storage root does not exist.', 3, false, 'configuration');
        }

        $realInput = $this->validateLocalInput($inputPdfPath, $realAllowedRoot);
        $inputSha256 = hash_file('sha256', $realInput);
        if ($inputSha256 === false) {
            throw new PdfEngineException('input_unreadable', 'Could not hash the input PDF.', 3, true, 'input');
        }

        $jobId = $this->normalizeJobId((string) ($options['job_id'] ?? ('pdf-' . Str::uuid()->toString())));
        $attemptId = Str::uuid()->toString();
        $attemptDir = $realWorkRoot . DIRECTORY_SEPARATOR . 'jobs' . DIRECTORY_SEPARATOR . $jobId . DIRECTORY_SEPARATOR . $attemptId;
        $childTmpDir = $attemptDir . DIRECTORY_SEPARATOR . 'tmp';
        $this->ensureDirectory($childTmpDir, 0700);

        // A page-range (batch) run writes its checkpoint files outside the attempt folder, which is deleted when the run ends.
        $outputJsonPath = (string) ($options['output_json_path'] ?? ($attemptDir . DIRECTORY_SEPARATOR . 'result.json'));
        $writeMarkdown = (bool) ($options['write_markdown'] ?? true);
        $outputMdPath = $writeMarkdown ? (string) ($options['output_md_path'] ?? ($attemptDir . DIRECTORY_SEPARATOR . 'result.md')) : null;
        $pageStart = isset($options['page_start']) ? max(1, (int) $options['page_start']) : null;
        $pageEnd = isset($options['page_end']) ? max((int) $pageStart, (int) $options['page_end']) : null;
        $cancelFilePath = $attemptDir . DIRECTORY_SEPARATOR . 'cancel.flag';
        $errorFilePath = $attemptDir . DIRECTORY_SEPARATOR . 'error.json';

        // Security: enforce fixed safe defaults; request parameters never override mode, language, or allowed roots.
        $ocrMode = 'smart';
        $language = 'auto';
        $ocrConcurrency = max(1, min(4, (int) ($options['ocr_concurrency'] ?? config('pdf_engine.ocr_concurrency', 1))));
        $maxBytes = max(1, (int) ($options['max_bytes'] ?? config('pdf_engine.limits.max_bytes', 209715200)));
        $maxPages = max(1, (int) ($options['max_pages'] ?? config('pdf_engine.limits.max_pages', 2000)));
        $pageLimitMode = in_array(($options['page_limit_mode'] ?? config('pdf_engine.limits.page_limit_mode', 'reject')), ['reject', 'truncate'], true)
            ? (string) ($options['page_limit_mode'] ?? config('pdf_engine.limits.page_limit_mode', 'reject'))
            : 'reject';
        $pageTimeoutMs = max(100, (int) ($options['page_timeout_ms'] ?? config('pdf_engine.limits.page_timeout_ms', 60000)));
        $docTimeoutMs = max(100, (int) ($options['doc_timeout_ms'] ?? config('pdf_engine.limits.doc_timeout_ms', 1800000)));
        $heartbeatMs = max(0, (int) ($options['heartbeat_ms'] ?? config('pdf_engine.heartbeat_ms', 10000)));
        $partialOnAbort = (bool) ($options['partial_on_abort'] ?? config('pdf_engine.partial_on_abort', false));
        $fileName = $this->sanitizeFileName((string) ($options['file_name'] ?? basename($realInput)));

        $argv = [
            $node,
            $cliScript,
            'extract',
            '--input', $realInput,
            '--output', $outputJsonPath,
        ];
        if ($outputMdPath !== null) {
            $argv[] = '--markdown';
            $argv[] = $outputMdPath;
        }
        $argv = array_merge($argv, [
            '--job-id', $jobId,
            '--file-name', $fileName,
            '--allowed-root', $realAllowedRoot,
            '--cancel-file', $cancelFilePath,
            '--error-file', $errorFilePath,
            '--ocr-mode', $ocrMode,
            '--language', $language,
            '--ocr-concurrency', (string) $ocrConcurrency,
            '--max-bytes', (string) $maxBytes,
            '--max-pages', (string) $maxPages,
            '--page-limit-mode', $pageLimitMode,
            '--page-timeout-ms', (string) $pageTimeoutMs,
            '--doc-timeout-ms', (string) $docTimeoutMs,
            '--heartbeat-ms', (string) $heartbeatMs,
        ]);
        if ($partialOnAbort) {
            $argv[] = '--partial-on-abort';
        }
        if ($pageStart !== null && $pageEnd !== null) {
            array_push($argv, '--page-start', (string) $pageStart, '--page-end', (string) $pageEnd);
        }
        if (!empty($options['carry_in']) && is_file((string) $options['carry_in'])) {
            array_push($argv, '--carry-in', (string) $options['carry_in']);
        }
        if (!empty($options['carry_out'])) {
            array_push($argv, '--carry-out', (string) $options['carry_out']);
        }

        $env = $this->readiness->env($node, $childTmpDir);
        $password = $options['password'] ?? null;
        if (is_string($password) && $password !== '') {
            $argv[] = '--password-env';
            $argv[] = 'PDF_ENGINE_PASSWORD';
            $env['PDF_ENGINE_PASSWORD'] = $password;
        }
        unset($password);

        $slotLock = null;
        $attemptLock = null;
        $diagnostics = [];

        try {
            if ($options['use_slot_lock'] ?? true) {
                $slotLock = $this->locks->slot(null, null, $realWorkRoot);
            }
            // Mark attempt folder actively owned so an orphan sweeper cannot delete an active run.
            $attemptLock = $this->acquireAttemptLock($attemptDir);

            // Process timeout sits comfortably above doc_timeout_ms + engine watchdog grace (5s + 10s).
            $processTimeoutSeconds = max(30, ((int) ceil($docTimeoutMs / 1000)) + 30);
            $process = new Process($argv, $engineDir, $env, null, (float) $processTimeoutSeconds);

            $stdoutBuffer = '';
            $stderrBuffer = '';
            $events = [];
            $resultEvent = null;
            $errorEvent = null;
            $cancelSignalledAt = null;
            $onEvent = $options['on_event'] ?? null;
            $shouldCancel = $options['should_cancel'] ?? null;

            $consumeChunk = function (string $chunk) use (&$stdoutBuffer, &$events, &$resultEvent, &$errorEvent, &$diagnostics, $jobId, $onEvent): void {
                $stdoutBuffer .= $chunk;
                while (($pos = strpos($stdoutBuffer, "\n")) !== false) {
                    $line = trim(substr($stdoutBuffer, 0, $pos));
                    $stdoutBuffer = substr($stdoutBuffer, $pos + 1);
                    if ($line === '') {
                        continue;
                    }
                    $this->handleNdjsonLine($line, $jobId, $events, $resultEvent, $errorEvent, $diagnostics, $onEvent);
                }
            };

            $process->start();

            while ($process->isRunning()) {
                $outChunk = $process->getIncrementalOutput();
                if ($outChunk !== '') {
                    $consumeChunk($outChunk);
                }
                $errChunk = $process->getIncrementalErrorOutput();
                if ($errChunk !== '') {
                    $stderrBuffer = mb_substr($stderrBuffer . $errChunk, -8192);
                }

                if ($shouldCancel !== null && $cancelSignalledAt === null && $shouldCancel()) {
                    $cancelSignalledAt = microtime(true);
                    @file_put_contents($cancelFilePath, 'cancel');
                    if (DIRECTORY_SEPARATOR !== '\\' && function_exists('posix_kill') && ($pid = $process->getPid())) {
                        @posix_kill($pid, 15); // SIGTERM on POSIX
                    }
                } elseif ($cancelSignalledAt !== null && (microtime(true) - $cancelSignalledAt) >= 8.0) {
                    // Graceful wait elapsed; terminate child cleanly so it cannot hang the queue worker.
                    $process->stop(3);
                    break;
                }

                try {
                    $process->checkTimeout();
                } catch (ProcessTimedOutException $e) {
                    @file_put_contents($cancelFilePath, 'timeout');
                    $process->stop(3);
                    throw new PdfEngineException(
                        'timeout',
                        'PDF extraction exceeded the allowed process timeout.',
                        5,
                        true,
                        'timeout',
                        null,
                        $stderrBuffer,
                        $e
                    );
                }

                usleep(100_000);
            }

            // Drain any trailing output after exit.
            $outTail = $process->getIncrementalOutput();
            if ($outTail !== '') {
                $consumeChunk($outTail);
            }
            $errTail = $process->getIncrementalErrorOutput();
            if ($errTail !== '') {
                $stderrBuffer = mb_substr($stderrBuffer . $errTail, -8192);
            }
            if (trim($stdoutBuffer) !== '') {
                $this->handleNdjsonLine(trim($stdoutBuffer), $jobId, $events, $resultEvent, $errorEvent, $diagnostics, $onEvent);
            }

            $exitCode = (int) ($process->getExitCode() ?? 1);

            if ($cancelSignalledAt !== null && !in_array($exitCode, [0, 10], true)) {
                $partial = $this->readPartialOutputsIfPresent($errorEvent, $outputJsonPath, $outputMdPath, $jobId, $inputSha256);
                throw new PdfEngineException(
                    'cancelled',
                    PdfEngineException::userFacingMessage('cancelled', 'PDF extraction was cancelled.'),
                    4,
                    false,
                    'cancelled',
                    $partial,
                    $stderrBuffer
                );
            }

            if (in_array($exitCode, [0, 10], true)) {
                if ($resultEvent === null) {
                    throw new PdfEngineException(
                        'missing_terminal_event',
                        'PDF engine exited without emitting a terminal result event.',
                        1,
                        true,
                        'internal',
                        null,
                        $stderrBuffer
                    );
                }

                return $this->validateAndBuildResult(
                    $jobId,
                    $exitCode,
                    $resultEvent,
                    $outputJsonPath,
                    $outputMdPath,
                    $inputSha256,
                    $diagnostics,
                    ($options['ocr_gap_is_partial'] ?? true) !== false
                );
            }

            // Failure path (exit 1, 2, 3, 4, 5, 6, or crash)
            $errPayload = $errorEvent['error'] ?? null;
            if (!is_array($errPayload) && is_file($errorFilePath)) {
                $decodedErrFile = json_decode((string) @file_get_contents($errorFilePath), true);
                if (is_array($decodedErrFile) && is_array($decodedErrFile['error'] ?? null)) {
                    $errPayload = $decodedErrFile['error'];
                    $errorEvent ??= $decodedErrFile;
                }
            }

            $errorCode = is_string($errPayload['code'] ?? null) ? $errPayload['code'] : 'internal_error';
            $retryable = is_bool($errPayload['retryable'] ?? null)
                ? $errPayload['retryable']
                : in_array($exitCode, [1, 5], true);
            $category = is_string($errPayload['category'] ?? null) ? $errPayload['category'] : 'internal';
            $rawMsg = is_string($errPayload['message'] ?? null) ? $errPayload['message'] : 'PDF extraction failed.';

            if ($stderrBuffer !== '') {
                Log::warning('PDF engine failed with stderr diagnostics', [
                    'job_id' => $jobId,
                    'exit_code' => $exitCode,
                    'error_code' => $errorCode,
                    'stderr' => mb_substr($stderrBuffer, -1500),
                ]);
            }

            $partial = $this->readPartialOutputsIfPresent($errorEvent, $outputJsonPath, $outputMdPath, $jobId, $inputSha256);

            throw new PdfEngineException(
                $errorCode,
                PdfEngineException::userFacingMessage($errorCode, $rawMsg),
                $exitCode,
                $retryable,
                $category,
                $partial,
                $stderrBuffer
            );
        } finally {
            $attemptLock?->release();
            $slotLock?->release();
            $this->deleteDirectory($attemptDir);
        }
    }

    /**
     * Page count of a PDF without loading it whole (the engine opens it in ranges).
     *
     * @throws PdfEngineException
     */
    public function pageCount(string $inputPdfPath, ?string $allowedRoot = null): int
    {
        $ready = $this->readiness->assertReady();
        $root = realpath($allowedRoot ?? (string) config('pdf_engine.work_dir', storage_path('app/pdf-engine'))) ?: '';
        $realInput = $this->validateLocalInput($inputPdfPath, $root);
        $process = new Process([$ready['node'], $this->readiness->cliScript(), 'pages', '--input', $realInput, '--allowed-root', $root], $ready['dir'], $this->readiness->env($ready['node']), null, 120.0);
        $process->run();
        foreach (array_reverse(explode("\n", trim($process->getOutput()))) as $line) {
            $e = json_decode(trim($line), true);
            if (is_array($e) && ($e['type'] ?? '') === 'result' && isset($e['pages'])) {
                return (int) $e['pages'];
            }
            if (is_array($e) && ($e['type'] ?? '') === 'error') {
                throw new PdfEngineException((string) ($e['error']['code'] ?? 'invalid_pdf'), PdfEngineException::userFacingMessage((string) ($e['error']['code'] ?? 'invalid_pdf'), 'The PDF could not be opened.'), (int) ($e['exitCode'] ?? 3), false, 'input');
            }
        }
        throw new PdfEngineException('internal_error', 'The PDF page count could not be read.', 1, true, 'internal');
    }

    /**
     * Join the page-range outputs of one PDF into the document a single run would have produced.
     *
     * @param list<string> $batchJsonPaths in page order or not; the engine orders and verifies them
     * @throws PdfEngineException
     */
    public function mergeBatches(array $batchJsonPaths, string $outputDir, string $jobId, string $inputSha256, bool $writeMarkdown = true, bool $ocrGapIsPartial = true): PdfExtractionResult
    {
        $ready = $this->readiness->assertReady();
        $realOut = realpath($outputDir);
        if ($realOut === false || !is_dir($realOut)) {
            throw new PdfEngineException('path_not_allowed', 'The merge output folder does not exist.', 3, false, 'configuration');
        }
        $jobId = $this->normalizeJobId($jobId);
        $json = $realOut . DIRECTORY_SEPARATOR . 'merged.json';
        $md = $writeMarkdown ? $realOut . DIRECTORY_SEPARATOR . 'merged.md' : null;
        $argv = [$ready['node'], $this->readiness->cliScript(), 'merge', '--job-id', $jobId, '--output', $json, '--allowed-root', $realOut, '--overwrite'];
        if ($md !== null) {
            array_push($argv, '--markdown', $md);
        }
        foreach ($batchJsonPaths as $p) {
            array_push($argv, '--batch', $p);
        }
        $process = new Process($argv, $ready['dir'], $this->readiness->env($ready['node']), null, 900.0);
        $process->run();
        $resultEvent = null;
        $errorEvent = null;
        foreach (explode("\n", trim($process->getOutput())) as $line) {
            $e = json_decode(trim($line), true);
            if (is_array($e) && ($e['type'] ?? '') === 'result') {
                $resultEvent = $e;
            } elseif (is_array($e) && ($e['type'] ?? '') === 'error') {
                $errorEvent = $e;
            }
        }
        $exit = (int) ($process->getExitCode() ?? 1);
        if (!in_array($exit, [0, 10], true) || $resultEvent === null) {
            $code = (string) ($errorEvent['error']['code'] ?? 'merge_failed');
            throw new PdfEngineException($code, 'The page ranges could not be joined into one document.', $exit ?: 1, true, 'output', null, mb_substr($process->getErrorOutput(), -2000));
        }

        return $this->validateAndBuildResult($jobId, $exit, $resultEvent, $json, $md, $inputSha256, [], $ocrGapIsPartial);
    }

    /**
     * Sweep orphaned attempt folders older than TTL whose attempt lock is not held.
     *
     * @return int number of orphaned attempt directories removed
     */
    public function cleanupOrphanedWorkDirs(?string $workRoot = null, ?int $ttlSeconds = null): int
    {
        $root = rtrim((string) ($workRoot ?? config('pdf_engine.work_dir', storage_path('app/pdf-engine'))), '/\\');
        $jobsDir = $root . DIRECTORY_SEPARATOR . 'jobs';
        if (!is_dir($jobsDir)) {
            return 0;
        }
        $ttl = max(60, $ttlSeconds ?? (int) config('pdf_engine.orphan_ttl_seconds', 7200));
        $cutoff = time() - $ttl;
        $removed = 0;

        foreach (glob($jobsDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $jobDir) {
            foreach (glob($jobDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $attemptDir) {
                $mtime = @filemtime($attemptDir);
                if ($mtime !== false && $mtime > $cutoff) {
                    continue;
                }
                $lockFile = $attemptDir . DIRECTORY_SEPARATOR . '.attempt.lock';
                if ($this->locks->isLocked($lockFile)) {
                    continue;
                }
                if ($this->deleteDirectory($attemptDir)) {
                    $removed++;
                }
            }
            // Remove empty parent job directory if no attempts remain.
            $remaining = @scandir($jobDir);
            if (is_array($remaining) && count(array_diff($remaining, ['.', '..'])) === 0) {
                @rmdir($jobDir);
            }
        }

        return $removed;
    }

    /** @param list<array<string,mixed>> $events @param list<array<string,mixed>> $diagnostics */
    private function handleNdjsonLine(
        string $line,
        string $expectedJobId,
        array &$events,
        ?array &$resultEvent,
        ?array &$errorEvent,
        array &$diagnostics,
        ?callable $onEvent
    ): void {
        $decoded = json_decode($line, true);
        if (!is_array($decoded) || !is_string($decoded['type'] ?? null)) {
            $diagnostics[] = ['kind' => 'malformed_ndjson', 'sample' => mb_substr($line, 0, 200)];
            Log::debug('PDF engine emitted malformed stdout line', ['job_id' => $expectedJobId, 'sample' => mb_substr($line, 0, 200)]);

            return;
        }

        $eventJobId = $decoded['jobId'] ?? null;
        if ($eventJobId !== null && $eventJobId !== $expectedJobId) {
            $diagnostics[] = ['kind' => 'unexpected_job_id', 'got' => (string) $eventJobId];
            Log::warning('PDF engine emitted event for unexpected jobId', ['expected' => $expectedJobId, 'got' => $eventJobId]);

            return;
        }

        $events[] = $decoded;
        if ($decoded['type'] === 'result') {
            $resultEvent = $decoded;
        } elseif ($decoded['type'] === 'error') {
            $errorEvent = $decoded;
        }

        if ($onEvent !== null) {
            try {
                $onEvent($decoded);
            } catch (Throwable $e) {
                Log::warning('PDF engine progress listener failed', ['job_id' => $expectedJobId, 'error' => $e->getMessage()]);
            }
        }
    }

    private function validateLocalInput(string $inputPath, string $realAllowedRoot): string
    {
        if ($inputPath === '' || str_contains($inputPath, "\0")) {
            throw new PdfEngineException('invalid_args', 'A valid local PDF path is required.', 2, false, 'usage');
        }
        // Refuse URLs (http://, https://, file://, s3://, data:, etc.); allow Windows drive letters like C:\.
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]+:(\/\/|[^\\\\\/])/', $inputPath) === 1) {
            throw new PdfEngineException('remote_input_refused', 'Only local PDF paths are permitted.', 3, false, 'input');
        }

        $realInput = realpath($inputPath);
        if ($realInput === false || !is_file($realInput)) {
            throw new PdfEngineException('input_not_found', 'Input PDF file could not be found.', 3, false, 'input');
        }
        if (!is_readable($realInput)) {
            throw new PdfEngineException('input_unreadable', 'Input PDF file cannot be read.', 3, true, 'input');
        }
        if (!$this->isWithinRoot($realInput, $realAllowedRoot)) {
            throw new PdfEngineException('path_not_allowed', 'Input PDF path is outside the authorized storage root.', 3, false, 'security');
        }

        return $realInput;
    }

    private function isWithinRoot(string $realPath, string $realRoot): bool
    {
        $normPath = str_replace('\\', '/', $realPath);
        $normRoot = rtrim(str_replace('\\', '/', $realRoot), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $normPath = strtolower($normPath);
            $normRoot = strtolower($normRoot);
        }

        return $normPath === $normRoot || str_starts_with($normPath, $normRoot . '/');
    }

    /** @param list<array<string,mixed>> $diagnostics */
    /**
     * A book with a few picture-only pages (maps, plates) reports completed_needs_ocr although every page was read. When
     * the caller allows it, that gap is a review warning rather than a partial result: no page failed and none was skipped.
     *
     * @param array<string,mixed> $stats
     */
    public static function resolvePartial(bool $isPartial, string $technicalStatus, array $stats, bool $ocrGapIsPartial): bool
    {
        if (!$isPartial || $ocrGapIsPartial || $technicalStatus !== 'completed_needs_ocr') {
            return $isPartial;
        }

        return ((array) ($stats['failedPages'] ?? [])) !== [] || ((array) ($stats['notProcessedPages'] ?? [])) !== [];
    }

    private function validateAndBuildResult(
        string $jobId,
        int $exitCode,
        array $resultEvent,
        string $outputJsonPath,
        ?string $outputMdPath,
        string $inputSha256,
        array $diagnostics,
        bool $ocrGapIsPartial = true
    ): PdfExtractionResult {
        if (!is_file($outputJsonPath)) {
            throw new PdfEngineException('missing_output', 'PDF engine completed without writing the JSON output file.', 6, true, 'output');
        }

        $jsonRaw = (string) @file_get_contents($outputJsonPath);
        if ($jsonRaw === '') {
            throw new PdfEngineException('missing_output', 'PDF engine wrote an empty JSON output file.', 6, true, 'output');
        }
        $jsonSha256 = hash('sha256', $jsonRaw);
        $expectedJsonSha = $resultEvent['outputs']['json']['sha256'] ?? null;
        if (is_string($expectedJsonSha) && $expectedJsonSha !== '' && !hash_equals($expectedJsonSha, $jsonSha256)) {
            throw new PdfEngineException('checksum_mismatch', 'PDF JSON output checksum did not match the engine report.', 6, true, 'output');
        }

        $doc = json_decode($jsonRaw, true);
        if (!is_array($doc)) {
            throw new PdfEngineException('invalid_output_json', 'PDF engine output file is not valid JSON.', 6, true, 'output');
        }

        $this->validateSchema($doc, $jobId, $inputSha256);

        $markdown = null;
        $markdownSha256 = null;
        if ($outputMdPath !== null) {
            if (!is_file($outputMdPath)) {
                throw new PdfEngineException('missing_output', 'PDF engine did not write the requested Markdown output file.', 6, true, 'output');
            }
            $markdown = (string) @file_get_contents($outputMdPath);
            $markdownSha256 = hash('sha256', $markdown);
            $expectedMdSha = $resultEvent['outputs']['markdown']['sha256'] ?? null;
            if (is_string($expectedMdSha) && $expectedMdSha !== '' && !hash_equals($expectedMdSha, $markdownSha256)) {
                throw new PdfEngineException('checksum_mismatch', 'PDF Markdown output checksum did not match the engine report.', 6, true, 'output');
            }
        }

        $technicalStatus = (string) ($doc['status'] ?? $resultEvent['technicalStatus'] ?? 'completed');
        $outcome = (string) ($resultEvent['outcome'] ?? ($exitCode === 10 ? 'partial' : 'completed'));
        $isPartial = $exitCode === 10 || $outcome === 'partial' || in_array($technicalStatus, ['partial', 'completed_needs_ocr'], true);
        $isPartial = self::resolvePartial($isPartial, $technicalStatus, (array) ($doc['stats'] ?? []), $ocrGapIsPartial);

        $integrity = (array) ($doc['integrity'] ?? []);
        $integrityLevel = (string) ($integrity['level'] ?? $resultEvent['verification']['level'] ?? 'not_assessed');
        $contentVerified = ($integrityLevel === 'verified') && (bool) ($resultEvent['contentVerified'] ?? false);

        return new PdfExtractionResult(
            jobId: $jobId,
            outcome: $outcome,
            exitCode: $exitCode,
            isPartial: $isPartial,
            technicalStatus: $technicalStatus,
            contentVerified: $contentVerified,
            integrityLevel: $integrityLevel,
            document: $doc,
            jsonRaw: $jsonRaw,
            markdown: $markdown,
            jsonSha256: $jsonSha256,
            markdownSha256: $markdownSha256,
            inputSha256: $inputSha256,
            resultEvent: $resultEvent,
            diagnostics: $diagnostics
        );
    }

    /** @param array<string,mixed> $doc */
    private function validateSchema(array $doc, string $jobId, string $inputSha256): void
    {
        $expectedName = (string) config('pdf_engine.supported_schema_name', 'scholar.pdf-extraction');
        $expectedVersion = (string) config('pdf_engine.supported_schema_version', '1.2.0');

        if (($doc['schema']['name'] ?? null) !== $expectedName || ($doc['schema']['version'] ?? null) !== $expectedVersion) {
            throw new PdfEngineException(
                'unsupported_schema',
                'PDF engine output schema version is unsupported.',
                6,
                false,
                'schema'
            );
        }
        if (!isset($doc['pages']) || !is_array($doc['pages']) || !isset($doc['stats']) || !is_array($doc['stats'])) {
            throw new PdfEngineException(
                'invalid_output_schema',
                'PDF engine output is missing required pages or stats fields.',
                6,
                true,
                'schema'
            );
        }
        if (($doc['job']['id'] ?? null) !== $jobId) {
            throw new PdfEngineException(
                'job_id_mismatch',
                'PDF engine output job id did not match the requested job.',
                6,
                true,
                'schema'
            );
        }
        $docSha = $doc['source']['sha256'] ?? null;
        if (is_string($docSha) && $docSha !== '' && !hash_equals($inputSha256, $docSha)) {
            throw new PdfEngineException(
                'checksum_mismatch',
                'PDF engine output source SHA-256 did not match the input PDF.',
                6,
                true,
                'schema'
            );
        }
    }

    /** @return array<string,mixed>|null */
    private function readPartialOutputsIfPresent(?array $errorEvent, string $outputJsonPath, ?string $outputMdPath, string $jobId, string $inputSha256): ?array
    {
        if (!is_file($outputJsonPath)) {
            return null;
        }
        $jsonRaw = (string) @file_get_contents($outputJsonPath);
        $doc = json_decode($jsonRaw, true);
        if (!is_array($doc)) {
            return null;
        }
        try {
            $this->validateSchema($doc, $jobId, $inputSha256);
        } catch (PdfEngineException) {
            return null;
        }
        $md = ($outputMdPath !== null && is_file($outputMdPath)) ? (string) @file_get_contents($outputMdPath) : null;

        return [
            'json_raw' => $jsonRaw,
            'json_sha256' => hash('sha256', $jsonRaw),
            'markdown' => $md,
            'markdown_sha256' => $md !== null ? hash('sha256', $md) : null,
            'document' => $doc,
            'reported_outputs' => $errorEvent['partialOutputs'] ?? null,
        ];
    }

    private function normalizeJobId(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._:-]/', '-', $raw) ?: ('pdf-' . Str::uuid()->toString());

        return substr($clean, 0, 128);
    }

    private function sanitizeFileName(string $name): string
    {
        $base = basename(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $name));
        $base = preg_replace('/[\x00-\x1F\x7F]/', '', $base) ?: 'document.pdf';

        return mb_substr($base, 0, 255);
    }

    private function ensureDirectory(string $dir, int $mode): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new PdfEngineException('output_write_failed', 'Could not create isolated PDF engine directory.', 6, true, 'output');
        }
    }

    private function acquireAttemptLock(string $attemptDir): ?PdfEngineLock
    {
        $path = $attemptDir . DIRECTORY_SEPARATOR . '.attempt.lock';
        $h = @fopen($path, 'c');
        if ($h === false) {
            return null;
        }
        @flock($h, LOCK_EX | LOCK_NB);

        return new PdfEngineLock($h, $path);
    }

    private function deleteDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }
        $ok = true;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $ok = ($item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname())) && $ok;
        }

        return @rmdir($dir) && $ok;
    }
}
