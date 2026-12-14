<?php

namespace App\Services\Documents\Extraction\PdfEngine;

/**
 * Host-level advisory flock coordination for PDF extraction jobs.
 *
 * - slot(): limits active PDF extraction processes on one host (default 1) to bound OCR RSS memory.
 * - document(): prevents two workers from processing the same document version concurrently.
 */
class PdfEngineLocks
{
    public function document(int $documentId, int $version = 1, ?string $workRoot = null): PdfEngineLock
    {
        $dir = rtrim($workRoot ?: (string) config('pdf_engine.work_dir', storage_path('app/pdf-engine')), '/\\')
            . DIRECTORY_SEPARATOR . '.locks';
        $this->ensureDir($dir);

        $path = $dir . DIRECTORY_SEPARATOR . "doc-{$documentId}-v{$version}.lock";
        $lock = $this->tryLock($path);
        if ($lock === null) {
            throw new PdfEngineException(
                'job_already_running',
                'This document version is already being extracted by another worker.',
                1,
                true,
                'concurrency'
            );
        }

        return $lock;
    }

    public function slot(?int $max = null, ?int $waitSeconds = null, ?string $workRoot = null): PdfEngineLock
    {
        $max = max(1, $max ?? (int) config('pdf_engine.max_concurrent_jobs', 1));
        $waitSeconds = max(0, $waitSeconds ?? (int) config('pdf_engine.slot_wait_seconds', 300));
        $dir = rtrim($workRoot ?: (string) config('pdf_engine.work_dir', storage_path('app/pdf-engine')), '/\\')
            . DIRECTORY_SEPARATOR . '.slots';
        $this->ensureDir($dir);

        $deadline = time() + $waitSeconds;
        do {
            for ($i = 0; $i < $max; $i++) {
                $lock = $this->tryLock($dir . DIRECTORY_SEPARATOR . "slot-{$i}.lock");
                if ($lock !== null) {
                    return $lock;
                }
            }
            if (time() >= $deadline) {
                break;
            }
            sleep(min(2, max(1, $deadline - time())));
        } while (true);

        throw new PdfEngineException(
            'worker_busy',
            'PDF extraction worker capacity is busy; retrying later.',
            1,
            true,
            'concurrency'
        );
    }

    public function isLocked(string $lockPath): bool
    {
        if (!is_file($lockPath)) {
            return false;
        }
        $lock = $this->tryLock($lockPath);
        if ($lock === null) {
            return true;
        }
        $lock->release();

        return false;
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new PdfEngineException(
                'output_write_failed',
                'Could not prepare the PDF engine lock directory.',
                6,
                true,
                'output'
            );
        }
    }

    private function tryLock(string $path): ?PdfEngineLock
    {
        $h = @fopen($path, 'c');
        if ($h === false) {
            throw new PdfEngineException(
                'output_write_failed',
                'Could not open a PDF engine lock file.',
                6,
                true,
                'output'
            );
        }
        if (!@flock($h, LOCK_EX | LOCK_NB)) {
            @fclose($h);

            return null;
        }

        return new PdfEngineLock($h, $path);
    }
}
