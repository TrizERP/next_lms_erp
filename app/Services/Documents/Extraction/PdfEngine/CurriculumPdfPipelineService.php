<?php

namespace App\Services\Documents\Extraction\PdfEngine;

use App\Models\Documents\DocumentHistory;
use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentStorageService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Integrates lms_k12/pdf-engine into the existing Document Library pipeline with durable SQL state.
 *
 * - Persists lifecycle, stage, progress, heartbeat, cancellation, checksums, and private artifact paths
 *   in `document_pdf_extractions` (never storing huge extraction JSON blobs inside SQL).
 * - Keeps `document_master.processing_status` updated for backward compatibility while keeping
 *   extraction job status strictly separate from final teacher curriculum approval (`done`).
 */
class CurriculumPdfPipelineService
{
    private static ?bool $hasTableCache = null;
    private static ?bool $hasPipelineCache = null;

    public function __construct(
        private readonly PdfEngineRunner $runner = new PdfEngineRunner(),
        private readonly PdfEngineLocks $locks = new PdfEngineLocks(),
    ) {
    }

    public static function resetTableCache(): void
    {
        self::$hasTableCache = null;
        self::$hasPipelineCache = null;
    }

    public function hasExtractionsTable(): bool
    {
        if (self::$hasTableCache !== null) {
            return self::$hasTableCache;
        }

        return self::$hasTableCache = Schema::hasTable('document_pdf_extractions');
    }

    public function shouldUsePdfEngine(DocumentMaster $document): bool
    {
        if (!config('pdf_engine.enabled', true)) {
            return false;
        }
        $declared = strtolower((string) ($document->declared_type ?? ''));
        $isTextbook = $this->isTextbookDocument($document);
        if ($declared !== 'curriculum' && !$isTextbook) {
            return false;
        }

        return $this->isPdfDocument($document);
    }

    /** True once the pipeline columns exist (migration applied); the curriculum flow never needs them. */
    public function hasPipelineColumns(): bool
    {
        return self::$hasPipelineCache ??= $this->hasExtractionsTable() && Schema::hasColumn('document_pdf_extractions', 'pipeline');
    }

    /**
     * A textbook is any PDF declared as a textbook or queued on the textbook pipeline (under a curriculum or standalone).
     */
    public function isTextbookDocument(DocumentMaster $document): bool
    {
        if (!$this->hasPipelineColumns()) {
            return false;
        }

        if (strtolower((string) ($document->declared_type ?? '')) === 'textbook') {
            return true;
        }

        return DocumentPdfExtraction::where('document_id', $document->id)
            ->where('pipeline', 'textbook')->exists();
    }

    public function isPdfDocument(DocumentMaster $document): bool
    {
        $ext = strtolower(pathinfo((string) $document->original_file_name, PATHINFO_EXTENSION));

        return $document->mime_type === 'application/pdf' || $ext === 'pdf';
    }

    public static function progressCacheKey(int $documentId, int $version): string
    {
        return "pdf_extraction:progress:{$documentId}:v{$version}";
    }

    public static function cancelCacheKey(int $documentId, int $version): string
    {
        return "pdf_extraction:cancel:{$documentId}:v{$version}";
    }

    /**
     * Create (or return existing active) queued extraction row when a curriculum PDF is uploaded or queued.
     */
    /**
     * @param array<string,mixed> $extra extra columns for a new row, e.g. pipeline and parent_document_id for a textbook
     */
    public function ensureQueuedRecord(
        DocumentMaster $document,
        int $userId,
        string $detectionSource = 'explicit',
        array $extra = []
    ): ?DocumentPdfExtraction {
        if (!$this->hasExtractionsTable()) {
            return null;
        }

        $version = max(1, (int) ($document->current_version ?: 1));

        return DB::transaction(function () use ($document, $userId, $version, $detectionSource, $extra): DocumentPdfExtraction {
            $active = DocumentPdfExtraction::where('document_id', $document->id)
                ->where('version_number', $version)
                ->where('active_lock', 1)
                ->first();

            if ($active !== null) {
                return $active;
            }

            $jobUuid = (string) Str::uuid();
            $row = DocumentPdfExtraction::create($extra + [
                'document_id' => $document->id,
                'sub_institute_id' => (int) $document->sub_institute_id,
                'user_id' => $userId,
                'version_number' => $version,
                'job_uuid' => $jobUuid,
                'status' => 'queued',
                'stage' => 'queued',
                'detection_source' => $detectionSource,
                'active_lock' => 1,
                'source_sha256' => $document->checksum_sha256,
                'max_attempts' => 3,
            ]);

            Cache::forget(self::cancelCacheKey((int) $document->id, $version));
            Cache::put(self::progressCacheKey((int) $document->id, $version), $row->toApiSummary(), now()->addHours(24));

            return $row;
        });
    }

    public function latestForDocument(DocumentMaster $document): ?DocumentPdfExtraction
    {
        if (!$this->hasExtractionsTable()) {
            return null;
        }

        $version = max(1, (int) ($document->current_version ?: 1));

        return DocumentPdfExtraction::where('document_id', $document->id)
            ->where('version_number', $version)
            ->orderByDesc('id')
            ->first()
            ?? DocumentPdfExtraction::where('document_id', $document->id)->orderByDesc('id')->first();
    }

    /**
     * Batch-load latest extraction summary per document (current_version) without N+1 queries.
     *
     * @param iterable<int,DocumentMaster> $documents
     * @return array<int,DocumentPdfExtraction> keyed by document_id
     */
    public function latestBatchForDocuments(iterable $documents): array
    {
        if (!$this->hasExtractionsTable()) {
            return [];
        }

        $docs = [];
        foreach ($documents as $doc) {
            $docs[(int) $doc->id] = max(1, (int) ($doc->current_version ?: 1));
        }
        if ($docs === []) {
            return [];
        }

        $rows = DocumentPdfExtraction::whereIn('document_id', array_keys($docs))
            ->orderByDesc('id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $docId = (int) $row->document_id;
            $wantedVer = $docs[$docId] ?? 1;
            if (!isset($out[$docId]) && (int) $row->version_number === $wantedVer) {
                $out[$docId] = $row;
            }
        }
        foreach ($rows as $row) {
            $docId = (int) $row->document_id;
            if (!isset($out[$docId])) {
                $out[$docId] = $row;
            }
        }

        return $out;
    }

    /**
     * Request durable cancellation for the active extraction of a document.
     * Queued jobs are cancelled immediately; running jobs receive cancel_requested_at + cancel-file signal.
     */
    public function requestCancel(int $documentId, int $version = 1, ?int $userId = null): ?DocumentPdfExtraction
    {
        Cache::put(self::cancelCacheKey($documentId, $version), true, now()->addHours(24));

        if (!$this->hasExtractionsTable()) {
            return null;
        }

        return DB::transaction(function () use ($documentId, $version, $userId): ?DocumentPdfExtraction {
            $row = DocumentPdfExtraction::where('document_id', $documentId)
                ->where('version_number', $version)
                ->where('active_lock', 1)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return DocumentPdfExtraction::where('document_id', $documentId)
                    ->where('version_number', $version)
                    ->orderByDesc('id')
                    ->first();
            }

            $now = now();
            $row->cancel_requested_at = $now;
            $row->cancelled_by = $userId;

            // If still queued and no worker holds the document lock, cancel immediately before execution.
            // A job whose worker died (no process holds the document lock and the heartbeat stopped) can never act on the
            // cancel request itself, so it is cancelled here instead of staying "processing" until the queue hands it out again.
            $orphaned = $row->status === 'processing' && !$this->isDocumentLocked($documentId, $version)
                && ($row->last_heartbeat_at === null || $row->last_heartbeat_at->lt(now()->subSeconds(120)));
            if (($row->status === 'queued' || $orphaned) && !$this->isDocumentLocked($documentId, $version)) {
                $row->status = 'cancelled';
                $row->stage = 'cancelled';
                $row->active_lock = null;
                $row->error_code = 'cancelled';
                $row->retryable = $orphaned;
                $row->failure_reason = $orphaned ? 'The extraction stopped before finishing and was cancelled; retry it.' : 'PDF extraction was cancelled before execution.';
                $row->finished_at = $now;
                $row->save();

                DocumentMaster::where('id', $documentId)->update([
                    'processing_status' => 'failed',
                    'processing_error' => $row->failure_reason,
                ]);
            } else {
                $row->save();
            }

            Cache::put(self::progressCacheKey($documentId, $version), $row->toApiSummary(), now()->addHours(24));

            return $row;
        });
    }

    /**
     * Prepare a fresh isolated retry attempt when no live worker holds the document.
     *
     * @throws PdfEngineException when an active extraction is still running
     */
    public function prepareRetry(DocumentMaster $document, int $userId): DocumentPdfExtraction
    {
        $version = max(1, (int) ($document->current_version ?: 1));
        Cache::forget(self::cancelCacheKey((int) $document->id, $version));

        if (!$this->hasExtractionsTable()) {
            throw new PdfEngineException('engine_unavailable', 'Extraction job tracking table is not available.', 1, false, 'configuration');
        }

        return DB::transaction(function () use ($document, $userId, $version): DocumentPdfExtraction {
            $active = DocumentPdfExtraction::where('document_id', $document->id)
                ->where('version_number', $version)
                ->where('active_lock', 1)
                ->lockForUpdate()
                ->first();

            if ($active !== null) {
                $staleCutoff = now()->subSeconds(max(120, ((int) ceil(((int) config('pdf_engine.limits.doc_timeout_ms', 1800000)) / 1000)) + 60));
                $isStale = $active->status === 'processing'
                    && !$this->isDocumentLocked((int) $document->id, $version)
                    && ($active->last_heartbeat_at === null || $active->last_heartbeat_at->lt($staleCutoff));

                if (!$isStale) {
                    throw new PdfEngineException('job_already_running', 'An extraction job is already queued or running for this document version.', 1, true, 'concurrency');
                }

                $active->status = 'failed';
                $active->stage = 'failed';
                $active->active_lock = null;
                $active->error_code = 'worker_restarted';
                $active->retryable = true;
                $active->failure_reason = 'Previous worker stopped before finishing.';
                $active->finished_at = now();
                $active->save();
            }

            $previous = DocumentPdfExtraction::where('document_id', $document->id)
                ->where('version_number', $version)
                ->orderByDesc('id')
                ->first();

            $row = DocumentPdfExtraction::create($this->carriedPipeline($previous) + [
                'document_id' => $document->id,
                'sub_institute_id' => (int) $document->sub_institute_id,
                'user_id' => $userId,
                'version_number' => $version,
                'job_uuid' => (string) Str::uuid(),
                'status' => 'queued',
                'stage' => 'queued',
                'detection_source' => $previous?->detection_source ?? 'explicit',
                'active_lock' => 1,
                'source_sha256' => $document->checksum_sha256,
                'max_attempts' => 3,
            ]);

            $document->update([
                'processing_status' => 'pending',
                'processing_error' => null,
            ]);

            Cache::put(self::progressCacheKey((int) $document->id, $version), $row->toApiSummary(), now()->addHours(24));

            return $row;
        });
    }

    /** @return array<string,mixed>|null */
    public function progressSnapshot(int $documentId, int $version = 1): ?array
    {
        if ($this->hasExtractionsTable()) {
            $row = DocumentPdfExtraction::where('document_id', $documentId)
                ->where('version_number', $version)
                ->orderByDesc('id')
                ->first();
            if ($row !== null) {
                return $row->toApiSummary();
            }
        }

        $val = Cache::get(self::progressCacheKey($documentId, $version));

        return is_array($val) ? $val : null;
    }

    public function isAlreadyCompleted(DocumentMaster $document): bool
    {
        $version = max(1, (int) ($document->current_version ?: 1));
        if ($this->hasExtractionsTable()) {
            $done = DocumentPdfExtraction::where('document_id', $document->id)
                ->where('version_number', $version)
                ->whereIn('status', ['completed', 'needs_review'])
                ->where('source_sha256', (string) $document->checksum_sha256)
                ->whereNotNull('json_storage_path')
                ->exists();
            if ($done && in_array($document->processing_status, ['ready_for_review', 'done'], true)) {
                return true;
            }
        }

        if (!in_array($document->processing_status, ['ready_for_review', 'done'], true)) {
            return false;
        }

        return $this->findCompletedHistory((int) $document->id, $version, (string) $document->checksum_sha256) !== null;
    }

    /**
     * Build a safe, tenant-verified raw extraction preview from the private stored JSON & Markdown artifacts.
     *
     * @return array<string,mixed>
     * @throws PdfEngineException
     */
    public function buildRawPreview(DocumentMaster $document, DocumentStorageService $storage, ?int $version = null): array
    {
        $row = null;
        if ($this->hasExtractionsTable()) {
            $q = DocumentPdfExtraction::where('document_id', $document->id)
                ->whereIn('status', ['completed', 'needs_review', 'partial']);
            if ($version !== null) {
                $q->where('version_number', $version);
            } else {
                $q->where('version_number', max(1, (int) ($document->current_version ?: 1)));
            }
            $row = $q->orderByDesc('id')->first()
                ?? DocumentPdfExtraction::where('document_id', $document->id)
                    ->whereIn('status', ['completed', 'needs_review', 'partial'])
                    ->orderByDesc('id')
                    ->first();
        }

        $jsonPath = $row?->json_storage_path;
        $jsonSha = $row?->json_sha256;
        $mdPath = $row?->markdown_storage_path;

        if ($jsonPath === null) {
            $hist = DocumentHistory::where('document_id', $document->id)
                ->whereIn('action', ['pdf_extraction_completed', 'pdf_extraction_partial'])
                ->orderByDesc('id')
                ->first();
            if ($hist !== null) {
                $jsonPath = $hist->storage_path;
                $jsonSha = $hist->checksum_sha256;
                $mdPath = $hist->details['markdown_storage_path'] ?? null;
            }
        }

        if (!$jsonPath) {
            throw new PdfEngineException('artifact_not_found', 'No extracted content artifact is available for this document yet.', 4, false, 'output');
        }

        $jsonRaw = $storage->get($jsonPath);
        if ($jsonSha && !hash_equals($jsonSha, hash('sha256', $jsonRaw))) {
            throw new PdfEngineException('checksum_mismatch', 'Stored extraction artifact failed integrity verification.', 6, false, 'output');
        }
        $decoded = json_decode($jsonRaw, true);
        if (!is_array($decoded)) {
            throw new PdfEngineException('invalid_output_json', 'Stored extraction artifact is unreadable.', 6, false, 'output');
        }

        $markdown = null;
        if ($mdPath) {
            try {
                $markdown = $storage->get($mdPath);
            } catch (Throwable) {
                $markdown = null;
            }
        }

        // Exact per-page Markdown, cut at the engine's own `<!-- page N -->` markers. Null when no Markdown artifact exists.
        $markdownByPage = $markdown !== null ? PdfMarkdownPages::split($markdown) : null;

        $pagesOut = [];
        $selectedChunks = [];
        foreach ((array) ($decoded['pages'] ?? []) as $page) {
            $pageNum = (int) ($page['pageNumber'] ?? 0);
            $pageStatus = (string) ($page['status'] ?? 'ok');
            $selectedText = trim((string) ($page['selected']['text'] ?? $page['text'] ?? ''));
            if ($pageStatus === 'ok' && $selectedText !== '') {
                $selectedChunks[] = "--- Page {$pageNum} ---\n{$selectedText}";
            }

            $tables = [];
            foreach ((array) ($page['tables'] ?? []) as $t) {
                $tables[] = [
                    'id' => $t['id'] ?? null,
                    'detection' => $t['detection'] ?? null,
                    'header_rows' => (int) ($t['headerRows'] ?? 0),
                    'rows' => (array) ($t['rows'] ?? []),
                    'continued_from' => $t['continuedFrom'] ?? null,
                    'continues_on' => $t['continuesOn'] ?? null,
                ];
            }

            $reviewRegions = [];
            foreach ((array) ($page['regions'] ?? []) as $r) {
                if (!empty($r['reviewRequired']) || in_array(($r['status'] ?? ''), ['conflict', 'uncertain'], true)) {
                    $reviewRegions[] = [
                        'id' => $r['id'] ?? null,
                        'kind' => $r['kind'] ?? null,
                        'status' => $r['status'] ?? null,
                        'bbox' => $r['bbox'] ?? null,
                        'conflicts' => (array) ($r['conflicts'] ?? []),
                        'uncertain' => (array) ($r['uncertain'] ?? []),
                    ];
                }
            }

            $pagesOut[] = [
                'page_number' => $pageNum,
                'status' => $pageStatus,
                'reason' => $page['reason'] ?? null,
                'extraction_method' => $page['extraction']['method'] ?? ($pageStatus === 'ok' ? 'text_layer' : null),
                'selected_source' => $page['selected']['source'] ?? ($page['extraction']['source'] ?? null),
                'extraction_status' => $page['extraction']['status'] ?? null,
                'review_required' => (bool) ($page['extraction']['reviewRequired'] ?? false),
                'languages' => array_values((array) ($page['language']['languageGuess'] ?? [])),
                'ocr_languages' => array_values((array) ($page['ocr']['languages'] ?? ($page['ocrResult']['languages']['used'] ?? []))),
                'selected_text' => $selectedText,
                'markdown' => $markdownByPage !== null ? ($markdownByPage[$pageNum] ?? null) : null,
                'text_layer_text' => isset($page['textLayer']['text']) ? trim((string) $page['textLayer']['text']) : null,
                'ocr_text' => isset($page['ocrResult']['text']) ? trim((string) $page['ocrResult']['text']) : null,
                'tables' => $tables,
                'review_regions' => $reviewRegions,
                'warnings' => array_values((array) ($page['warnings'] ?? [])),
            ];
        }

        $integrity = (array) ($decoded['integrity'] ?? []);

        return [
            'document_id' => (int) $document->id,
            'title' => $document->title,
            'original_file_name' => $document->original_file_name,
            'version_number' => $row?->version_number ?? (int) ($document->current_version ?: 1),
            'schema_version' => $decoded['schema']['version'] ?? null,
            'engine_version' => $decoded['engine']['version'] ?? null,
            'extraction' => $row ? $row->toApiSummary() : [
                'status' => ($decoded['status'] ?? 'completed') === 'partial' ? 'partial' : 'completed',
                'technical_status' => $decoded['status'] ?? 'completed',
                'content_verified' => ($integrity['level'] ?? '') === 'verified',
                'integrity_level' => $integrity['level'] ?? 'not_assessed',
            ],
            'stats' => (array) ($decoded['stats'] ?? []),
            'quality' => (array) ($decoded['quality'] ?? []),
            'ocr' => (array) ($decoded['ocr'] ?? []),
            'integrity' => [
                'level' => $integrity['level'] ?? 'not_assessed',
                'fully_verified' => (bool) ($integrity['fullyVerified'] ?? false),
                'reasons' => array_values((array) ($integrity['reasons'] ?? [])),
                'review_regions' => array_values((array) ($integrity['reviewRegions'] ?? [])),
                'unresolved' => array_values((array) ($integrity['unresolved'] ?? [])),
                'not_processed' => array_values((array) ($integrity['notProcessed'] ?? [])),
                'note' => $integrity['note'] ?? 'Technical extraction completion is not content verification.',
            ],
            'warnings' => array_values((array) ($decoded['warnings'] ?? [])),
            'logical_tables' => array_values((array) ($decoded['logicalTables'] ?? [])),
            'paragraph_links' => array_values((array) ($decoded['paragraphLinks'] ?? [])),
            'selected_text' => implode("\n\n", $selectedChunks),
            'markdown' => $markdown,
            'pages' => $pagesOut,
        ];
    }

    /**
     * Run curriculum PDF extraction for one DocumentMaster version.
     *
     * @param array<string,mixed> $runnerOverrides optional test/config overrides passed through to PdfEngineRunner
     * @return array{
     *   already_completed:bool,
     *   is_partial:bool,
     *   text:string,
     *   used_ocr:bool,
     *   warnings:list<array<string,mixed>>,
     *   result:?PdfExtractionResult,
     *   artifacts:array<string,mixed>,
     *   extraction_record:?DocumentPdfExtraction
     * }
     *
     * @throws PdfEngineException
     */
    public function extract(
        DocumentMaster $document,
        DocumentStorageService $storage,
        int $userId,
        int $attempt = 1,
        array $runnerOverrides = [],
        string $detectionSource = 'explicit',
        ?string $preStagedPdfPath = null
    ): array {
        $version = max(1, (int) ($document->current_version ?: 1));
        $workRoot = rtrim((string) ($runnerOverrides['work_root'] ?? config('pdf_engine.work_dir', storage_path('app/pdf-engine'))), '/\\');
        if (!is_dir($workRoot) && !@mkdir($workRoot, 0770, true) && !is_dir($workRoot)) {
            throw new PdfEngineException('output_write_failed', 'Could not prepare PDF engine work directory.', 6, true, 'output');
        }
        $realWorkRoot = realpath($workRoot) ?: $workRoot;

        $docLock = $this->locks->document((int) $document->id, $version, $realWorkRoot);
        $stagingDir = null;
        $record = null;

        try {
            if ($this->isAlreadyCompleted($document)) {
                return [
                    'already_completed' => true,
                    'is_partial' => false,
                    'text' => (string) $document->extracted_text,
                    'used_ocr' => false,
                    'warnings' => [],
                    'result' => null,
                    'artifacts' => [],
                    'extraction_record' => $this->latestForDocument($document),
                ];
            }

            if ($this->hasExtractionsTable()) {
                $record = $this->claimOrCreateActiveRecord($document, $userId, $version, $attempt, $detectionSource);
                if ($record->cancel_requested_at !== null || Cache::get(self::cancelCacheKey((int) $document->id, $version))) {
                    return $this->abortCancelledBeforeRun($document, $record, $userId, $version, $attempt);
                }
            } elseif (Cache::get(self::cancelCacheKey((int) $document->id, $version))) {
                $reason = PdfEngineException::userFacingMessage('cancelled', 'PDF extraction was cancelled.');
                $this->recordTerminalAudit($document, $userId, $version, 'pdf_extraction_cancelled', null, [
                    'attempt' => $attempt, 'error_code' => 'cancelled', 'exit_code' => 4, 'retryable' => false, 'category' => 'cancelled', 'failure_reason' => $reason,
                ]);
                throw new PdfEngineException('cancelled', $reason, 4, false, 'cancelled');
            }

            $jobId = $record?->job_uuid
                ?: ("doc-{$document->sub_institute_id}-{$document->id}-v{$version}-a{$attempt}-" . substr(Str::uuid()->toString(), 0, 8));

            // Stage a local PDF copy inside allowed_root without touching the original object on storage.
            $stagingDir = $realWorkRoot . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . $jobId;
            if (!is_dir($stagingDir) && !@mkdir($stagingDir, 0700, true) && !is_dir($stagingDir)) {
                throw new PdfEngineException('output_write_failed', 'Could not create isolated PDF staging directory.', 6, true, 'output');
            }
            $stagedInput = $stagingDir . DIRECTORY_SEPARATOR . 'input.pdf';
            if ($preStagedPdfPath !== null && is_file($preStagedPdfPath)) {
                if (!@copy($preStagedPdfPath, $stagedInput)) {
                    throw new PdfEngineException('output_write_failed', 'Could not copy staged PDF into isolated workspace.', 6, true, 'output');
                }
                if ($document->checksum_sha256) {
                    $actual = hash_file('sha256', $stagedInput);
                    if ($actual === false || !hash_equals((string) $document->checksum_sha256, $actual)) {
                        throw new PdfEngineException('input_checksum_mismatch', 'Stored PDF checksum verification failed before extraction.', 3, true, 'input');
                    }
                }
            } else {
                $this->stageInputFromStorage($storage, (string) $document->storage_path, $stagedInput, $document->checksum_sha256);
            }

            $progressState = [
                'job_id' => $jobId,
                'job_uuid' => $record?->job_uuid ?? $jobId,
                'document_id' => (int) $document->id,
                'sub_institute_id' => (int) $document->sub_institute_id,
                'version_number' => $version,
                'status' => 'processing',
                'stage' => 'validating_pdf',
                'total_pages' => null,
                'processed_pages' => 0,
                'current_page' => null,
                'method' => null,
                'percent' => 0,
                'warning_count' => 0,
                'elapsed_ms' => 0,
                'last_heartbeat_at' => now()->toIso8601String(),
                'failure_reason' => null,
                'updated_at' => now()->toIso8601String(),
            ];
            $progressRow = null;
            $lastDbWriteAt = 0.0;
            $lastStage = null;
            $throttleSeconds = max(1, (int) config('pdf_engine.progress_throttle_seconds', 2));

            $writeProgress = function (bool $forceDb = false) use (&$progressState, &$progressRow, &$lastDbWriteAt, &$lastStage, $document, $record, $userId, $version, $throttleSeconds): void {
                $progressState['updated_at'] = now()->toIso8601String();
                Cache::put(self::progressCacheKey((int) $document->id, $version), $progressState, now()->addHours(24));

                $nowMono = microtime(true);
                $stageChanged = $progressState['stage'] !== $lastStage;
                if (!$forceDb && !$stageChanged && ($nowMono - $lastDbWriteAt) < $throttleSeconds) {
                    return;
                }
                $lastDbWriteAt = $nowMono;
                $lastStage = $progressState['stage'];

                if ($record !== null && $record->active_lock === 1) {
                    $record->forceFill([
                        'status' => in_array($progressState['status'], DocumentPdfExtraction::ACTIVE_STATUSES, true) ? $progressState['status'] : $record->status,
                        'stage' => $progressState['stage'],
                        'total_pages' => $progressState['total_pages'],
                        'processed_pages' => (int) $progressState['processed_pages'],
                        'current_page' => $progressState['current_page'],
                        'progress_percent' => max(0, min(100, (int) $progressState['percent'])),
                        'warning_count' => (int) $progressState['warning_count'],
                        'last_heartbeat_at' => now(),
                    ])->save();
                }

                if ($progressRow === null) {
                    $progressRow = DocumentHistory::create([
                        'document_id' => $document->id,
                        'entry_type' => 'audit',
                        'action' => 'pdf_extraction_progress',
                        'user_id' => $userId,
                        'version_number' => $version,
                        'details' => $progressState,
                        'created_at' => now(),
                    ]);
                } else {
                    $progressRow->details = $progressState;
                    $progressRow->save();
                }
            };

            $writeProgress(true);

            try {
                $runOptions = array_merge([
                    'job_id' => $jobId,
                    'file_name' => (string) $document->original_file_name,
                    'work_root' => $realWorkRoot,
                    'allowed_root' => $realWorkRoot,
                    'write_markdown' => true,
                    'ocr_gap_is_partial' => !$this->isTextbookDocument($document),
                    'should_cancel' => function () use ($document, $version, $record): bool {
                        if (Cache::get(self::cancelCacheKey((int) $document->id, $version))) {
                            return true;
                        }
                        if ($record !== null) {
                            return DocumentPdfExtraction::where('id', $record->id)
                                ->whereNotNull('cancel_requested_at')
                                ->exists();
                        }

                        return false;
                    },
                    'on_event' => function (array $event) use (&$progressState, $writeProgress): void {
                        $type = $event['type'] ?? '';
                        if ($type === 'started') {
                            $progressState['stage'] = 'validating_pdf';
                            $progressState['elapsed_ms'] = (int) ($event['elapsedMs'] ?? 0);
                            $progressState['last_heartbeat_at'] = now()->toIso8601String();
                            $writeProgress(true);
                        } elseif ($type === 'progress' || $type === 'heartbeat') {
                            $progressState['stage'] = (string) ($event['stage'] ?? $progressState['stage']);
                            $progressState['total_pages'] = $event['totalPages'] ?? $progressState['total_pages'];
                            $progressState['processed_pages'] = (int) ($event['processedPages'] ?? $progressState['processed_pages']);
                            $progressState['current_page'] = $event['currentPage'] ?? $progressState['current_page'];
                            $progressState['method'] = $event['method'] ?? $progressState['method'];
                            $progressState['percent'] = (int) ($event['percent'] ?? $progressState['percent']);
                            $progressState['warning_count'] = (int) ($event['warningCount'] ?? $progressState['warning_count']);
                            $progressState['elapsed_ms'] = (int) ($event['elapsedMs'] ?? $progressState['elapsed_ms']);
                            $progressState['last_heartbeat_at'] = (string) ($event['ts'] ?? now()->toIso8601String());
                            $writeProgress(false);
                        } elseif ($type === 'result') {
                            $progressState['stage'] = 'completed';
                            $progressState['percent'] = 100;
                            $progressState['elapsed_ms'] = (int) ($event['elapsedMs'] ?? $progressState['elapsed_ms']);
                            $progressState['last_heartbeat_at'] = now()->toIso8601String();
                            $writeProgress(true);
                        } elseif ($type === 'error') {
                            $progressState['stage'] = ($event['outcome'] ?? '') === 'cancelled' ? 'cancelled' : 'failed';
                            $progressState['elapsed_ms'] = (int) ($event['elapsedMs'] ?? $progressState['elapsed_ms']);
                            $progressState['failure_reason'] = $event['error']['message'] ?? null;
                            $writeProgress(true);
                        }
                    },
                ], $runnerOverrides);

                // A large textbook is read in page ranges with a checkpoint after each; everything after this block (artifacts, record,
                // structure) is the same for a single run and for ranges joined by the engine.
                $batchOutcome = null;
                $batches = new PdfBatchProcessor($this->runner);
                if ($record !== null && $batches->enabledFor($this->isTextbookDocument($document))) {
                    $batchOutcome = $batches->advance($record, $document, $stagedInput, [
                        'work_root' => $realWorkRoot,
                        'job_id' => $jobId,
                        'file_name' => (string) $document->original_file_name,
                        'should_cancel' => $runOptions['should_cancel'],
                        'ocr_gap_is_partial' => !$this->isTextbookDocument($document),
                        'on_progress' => function (array $fields) use (&$progressState, $writeProgress): void {
                            foreach ($fields as $k => $v) {
                                if ($v !== null) {
                                    $progressState[$k] = $v;
                                }
                            }
                            $progressState['last_heartbeat_at'] = now()->toIso8601String();
                            $writeProgress(false);
                        },
                    ]);
                    if ($batchOutcome['state'] === 'continue') {
                        $record->forceFill(['status' => 'processing', 'stage' => 'batch_waiting', 'last_heartbeat_at' => now()])->save();
                        $progressState['stage'] = 'batch_waiting';
                        $writeProgress(true);
                        Cache::put(self::progressCacheKey((int) $document->id, $version), $record->fresh()->toApiSummary(), now()->addHours(24));

                        return [
                            'already_completed' => false, 'continued' => true, 'continue_delay' => (int) $batchOutcome['delay'], 'is_partial' => false,
                            'text' => '', 'used_ocr' => false, 'warnings' => [], 'result' => null, 'artifacts' => [], 'extraction_record' => $record,
                        ];
                    }
                }
                $result = ($batchOutcome['state'] ?? 'single') === 'done' ? $batchOutcome['result'] : $this->runner->run($stagedInput, $runOptions);
                $usedBatches = ($batchOutcome['state'] ?? 'single') === 'done';
            } catch (PdfEngineException $e) {
                $partialArtifacts = [];
                if ($e->partialOutputs !== null) {
                    $partialArtifacts = $this->storeArtifacts(
                        $storage,
                        (int) $document->sub_institute_id,
                        (int) $document->id,
                        $version,
                        $jobId,
                        (string) $e->partialOutputs['json_raw'],
                        $e->partialOutputs['markdown'] ?? null,
                        true
                    );
                }

                $terminalStatus = $e->category === 'cancelled' ? 'cancelled' : 'failed';
                $willRetry = $e->retryable && $attempt < ($record?->max_attempts ?? 3);

                if ($record !== null) {
                    if ($willRetry) {
                        $record->forceFill([
                            'status' => 'queued',
                            'stage' => 'queued',
                            'active_lock' => 1,
                            'error_code' => $e->errorCode,
                            'retryable' => true,
                            'failure_reason' => $e->safeMessage,
                            'last_heartbeat_at' => now(),
                        ])->save();
                    } else {
                        $record->forceFill([
                            'status' => $terminalStatus,
                            'stage' => $terminalStatus,
                            'active_lock' => null,
                            'error_code' => $e->errorCode,
                            'retryable' => $e->retryable,
                            'failure_reason' => $e->safeMessage,
                            'json_storage_path' => $partialArtifacts['json_path'] ?? $record->json_storage_path,
                            'json_sha256' => $partialArtifacts['json_sha256'] ?? $record->json_sha256,
                            'json_bytes' => $partialArtifacts['json_bytes'] ?? $record->json_bytes,
                            'markdown_storage_path' => $partialArtifacts['markdown_path'] ?? $record->markdown_storage_path,
                            'markdown_sha256' => $partialArtifacts['markdown_sha256'] ?? $record->markdown_sha256,
                            'markdown_bytes' => $partialArtifacts['markdown_bytes'] ?? $record->markdown_bytes,
                            'last_heartbeat_at' => now(),
                            'finished_at' => now(),
                        ])->save();
                    }
                }

                $progressState['status'] = $willRetry ? 'queued' : $terminalStatus;
                $progressState['stage'] = $willRetry ? 'queued' : $terminalStatus;
                $progressState['failure_reason'] = $e->safeMessage;
                $writeProgress(true);
                if ($record !== null) {
                    Cache::put(self::progressCacheKey((int) $document->id, $version), $record->toApiSummary(), now()->addHours(24));
                }

                $this->recordTerminalAudit(
                    $document,
                    $userId,
                    $version,
                    $terminalStatus === 'cancelled' ? 'pdf_extraction_cancelled' : 'pdf_extraction_failed',
                    $partialArtifacts['json_path'] ?? null,
                    [
                        'job_id' => $jobId,
                        'attempt' => $attempt,
                        'error_code' => $e->errorCode,
                        'exit_code' => $e->exitCode,
                        'retryable' => $e->retryable,
                        'category' => $e->category,
                        'failure_reason' => $e->safeMessage,
                        'partial_markdown_path' => $partialArtifacts['markdown_path'] ?? null,
                    ],
                    $partialArtifacts['json_sha256'] ?? null,
                    $partialArtifacts['json_bytes'] ?? null
                );

                throw $e;
            }

            $artifacts = $this->storeArtifacts(
                $storage,
                (int) $document->sub_institute_id,
                (int) $document->id,
                $version,
                $jobId,
                $result->jsonRaw,
                $result->markdown,
                $result->isPartial
            );

            if (!empty($usedBatches)) {
                $keepHours = (int) config('pdf_engine.batch.keep_after_merge_hours', 0);
                if ($keepHours === 0) {
                    $batches->cleanup((int) $document->id, $version, $realWorkRoot);
                }
            }

            $meta = $result->summaryMetadata();
            $meta['markdown_storage_path'] = $artifacts['markdown_path'] ?? null;
            $meta['markdown_sha256'] = $artifacts['markdown_sha256'] ?? null;
            $meta['markdown_bytes'] = $artifacts['markdown_bytes'] ?? null;

            $needsReview = !$result->isPartial && (
                $result->technicalStatus === 'completed_needs_review'
                || $meta['review_regions_count'] > 0
                || $meta['review_required_pages'] !== []
            );
            $finalStatus = $result->isPartial ? 'partial' : ($needsReview ? 'needs_review' : 'completed');

            if ($record !== null) {
                $record->forceFill([
                    'status' => $finalStatus,
                    'stage' => $result->isPartial ? 'partial' : 'completed',
                    'active_lock' => null,
                    'total_pages' => $meta['total_pages'],
                    'processed_pages' => $meta['processed_pages'],
                    'current_page' => $meta['total_pages'],
                    'progress_percent' => $result->isPartial ? min(99, max(0, (int) $progressState['percent'])) : 100,
                    'warning_count' => $meta['warnings_count'],
                    'technical_status' => $result->technicalStatus,
                    'content_verified' => $result->contentVerified,
                    'integrity_level' => $result->integrityLevel,
                    'source_sha256' => $meta['source_sha256'],
                    'json_storage_path' => $artifacts['json_path'],
                    'json_sha256' => $artifacts['json_sha256'],
                    'json_bytes' => $artifacts['json_bytes'],
                    'markdown_storage_path' => $artifacts['markdown_path'],
                    'markdown_sha256' => $artifacts['markdown_sha256'],
                    'markdown_bytes' => $artifacts['markdown_bytes'],
                    'summary_meta' => $this->compactSummaryMeta($meta),
                    'error_code' => null,
                    'retryable' => false,
                    'failure_reason' => null,
                    'last_heartbeat_at' => now(),
                    'finished_at' => now(),
                ])->save();
            }

            $progressState['status'] = $finalStatus;
            $progressState['stage'] = $result->isPartial ? 'partial' : 'completed';
            $progressState['percent'] = $result->isPartial ? min(99, (int) $progressState['percent']) : 100;
            $progressState['total_pages'] = $meta['total_pages'];
            $progressState['processed_pages'] = $meta['processed_pages'];
            $progressState['warning_count'] = $meta['warnings_count'];
            $writeProgress(true);
            if ($record !== null) {
                Cache::put(self::progressCacheKey((int) $document->id, $version), $record->toApiSummary(), now()->addHours(24));
            }

            $this->recordTerminalAudit(
                $document,
                $userId,
                $version,
                $result->isPartial ? 'pdf_extraction_partial' : 'pdf_extraction_completed',
                $artifacts['json_path'],
                $meta,
                $artifacts['json_sha256'],
                $artifacts['json_bytes']
            );

            $warnings = $this->buildTeacherWarnings($result);

            return [
                'already_completed' => false,
                'is_partial' => $result->isPartial,
                'text' => $result->selectedText(),
                'used_ocr' => $result->usedOcr(),
                'warnings' => $warnings,
                'result' => $result,
                'artifacts' => $artifacts,
                'extraction_record' => $record,
            ];
        } finally {
            $docLock->release();
            if ($stagingDir !== null) {
                $this->deleteDirectory($stagingDir);
            }
        }
    }

    /**
     * A retry of a textbook stays a textbook of the same curriculum. Curriculum rows carry nothing extra, so the
     * curriculum flow is unchanged (and works before the pipeline migration has run).
     *
     * @return array<string,mixed>
     */
    private function carriedPipeline(?DocumentPdfExtraction $previous): array
    {
        if ($previous === null || !$this->hasPipelineColumns() || ($previous->pipeline ?? 'curriculum') === 'curriculum') {
            return [];
        }

        $carried = [
            'pipeline' => $previous->pipeline,
            'parent_document_id' => $previous->parent_document_id,
            'single_chapter_id' => $previous->single_chapter_id,
        ];
        if (is_array($previous->textbook_summary['target'] ?? null)) {
            $carried['textbook_summary'] = ['target' => $previous->textbook_summary['target']];
        }

        return $carried;
    }

    private function claimOrCreateActiveRecord(
        DocumentMaster $document,
        int $userId,
        int $version,
        int $attempt,
        string $detectionSource
    ): DocumentPdfExtraction {
        return DB::transaction(function () use ($document, $userId, $version, $attempt, $detectionSource): DocumentPdfExtraction {
            $row = DocumentPdfExtraction::where('document_id', $document->id)
                ->where('version_number', $version)
                ->where('active_lock', 1)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $previous = DocumentPdfExtraction::where('document_id', $document->id)->orderByDesc('id')->first();
                $row = DocumentPdfExtraction::create($this->carriedPipeline($previous) + [
                    'document_id' => $document->id,
                    'sub_institute_id' => (int) $document->sub_institute_id,
                    'user_id' => $userId,
                    'version_number' => $version,
                    'job_uuid' => (string) Str::uuid(),
                    'status' => 'processing',
                    'stage' => 'validating_pdf',
                    'detection_source' => $detectionSource,
                    'active_lock' => 1,
                    'source_sha256' => $document->checksum_sha256,
                    'attempts' => max(1, $attempt),
                    'max_attempts' => 3,
                    'started_at' => now(),
                    'last_heartbeat_at' => now(),
                ]);

                return $row;
            }

            if ($row->cancel_requested_at !== null) {
                return $row;
            }

            // A continuation of a large textbook (it queued itself between page ranges) is not a new attempt.
            $continuing = in_array((string) $row->stage, ['batch_waiting', 'merging_batches'], true) || $this->hasBatchRows((int) $row->id);
            $row->forceFill([
                'status' => 'processing',
                'stage' => $continuing ? (string) $row->stage : 'validating_pdf',
                'attempts' => $continuing ? max(1, (int) $row->attempts) : max($attempt, (int) $row->attempts + 1),
                'started_at' => $row->started_at ?? now(),
                'last_heartbeat_at' => now(),
            ])->save();

            return $row;
        });
    }

    private function hasBatchRows(int $extractionId): bool
    {
        return PdfBatchProcessor::tableExists() && DB::table('document_pdf_extraction_batches')->where('extraction_id', $extractionId)->exists();
    }

    private function abortCancelledBeforeRun(
        DocumentMaster $document,
        DocumentPdfExtraction $record,
        int $userId,
        int $version,
        int $attempt
    ): array {
        $reason = PdfEngineException::userFacingMessage('cancelled', 'PDF extraction was cancelled.');
        $record->forceFill([
            'status' => 'cancelled',
            'stage' => 'cancelled',
            'active_lock' => null,
            'error_code' => 'cancelled',
            'retryable' => false,
            'failure_reason' => $reason,
            'finished_at' => now(),
        ])->save();

        Cache::put(self::progressCacheKey((int) $document->id, $version), $record->toApiSummary(), now()->addHours(24));

        $this->recordTerminalAudit($document, $userId, $version, 'pdf_extraction_cancelled', null, [
            'job_id' => $record->job_uuid,
            'attempt' => $attempt,
            'error_code' => 'cancelled',
            'exit_code' => 4,
            'retryable' => false,
            'category' => 'cancelled',
            'failure_reason' => $reason,
        ]);

        throw new PdfEngineException('cancelled', $reason, 4, false, 'cancelled');
    }

    private function isDocumentLocked(int $documentId, int $version): bool
    {
        $workRoot = rtrim((string) config('pdf_engine.work_dir', storage_path('app/pdf-engine')), '/\\');
        $lockPath = (realpath($workRoot) ?: $workRoot) . DIRECTORY_SEPARATOR . '.locks' . DIRECTORY_SEPARATOR . "doc-{$documentId}-v{$version}.lock";

        return $this->locks->isLocked($lockPath);
    }

    /** @param array<string,mixed> $meta @return array<string,mixed> */
    private function compactSummaryMeta(array $meta): array
    {
        return [
            'schema_version' => $meta['schema_version'] ?? null,
            'engine_version' => $meta['engine_version'] ?? null,
            'total_pages' => $meta['total_pages'] ?? 0,
            'processed_pages' => $meta['processed_pages'] ?? 0,
            'failed_pages' => $meta['failed_pages'] ?? [],
            'not_processed_pages' => $meta['not_processed_pages'] ?? [],
            'ocr_pages' => $meta['ocr_pages'] ?? [],
            'review_required_pages' => $meta['review_required_pages'] ?? [],
            'review_regions_count' => $meta['review_regions_count'] ?? 0,
            'unresolved_count' => $meta['unresolved_count'] ?? 0,
            'tables_count' => $meta['tables_count'] ?? 0,
            'logical_tables_count' => $meta['logical_tables_count'] ?? 0,
            'paragraph_links_count' => $meta['paragraph_links_count'] ?? 0,
            'warnings_count' => $meta['warnings_count'] ?? 0,
            'language_guess' => $meta['language_guess'] ?? [],
            'ocr_languages' => $meta['ocr_languages'] ?? [],
            'resources' => $meta['resources'] ?? [],
        ];
    }

    /** @param array<string,mixed> $details */
    private function recordTerminalAudit(
        DocumentMaster $document,
        int $userId,
        int $version,
        string $action,
        ?string $storagePath,
        array $details,
        ?string $sha256 = null,
        ?int $size = null
    ): void {
        DocumentHistory::create([
            'document_id' => $document->id,
            'entry_type' => 'audit',
            'action' => $action,
            'user_id' => $userId,
            'version_number' => $version,
            'storage_path' => $storagePath,
            'checksum_sha256' => $sha256,
            'size' => $size,
            'details' => $details,
            'created_at' => now(),
        ]);
    }

    private function findCompletedHistory(int $documentId, int $version, string $checksumSha256): ?DocumentHistory
    {
        $rows = DocumentHistory::where('document_id', $documentId)
            ->where('action', 'pdf_extraction_completed')
            ->where('version_number', $version)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        foreach ($rows as $row) {
            if (($row->details['source_sha256'] ?? null) === $checksumSha256 && !empty($row->storage_path)) {
                return $row;
            }
        }

        return null;
    }

    private function stageInputFromStorage(DocumentStorageService $storage, string $storagePath, string $destPath, ?string $expectedSha256): void
    {
        $stream = null;
        try {
            $stream = $storage->readStream($storagePath);
        } catch (Throwable) {
            $stream = null;
        }

        if (is_resource($stream)) {
            $out = @fopen($destPath, 'wb');
            if ($out === false) {
                fclose($stream);
                throw new PdfEngineException('output_write_failed', 'Could not open local staging file for PDF extraction.', 6, true, 'output');
            }
            stream_copy_to_stream($stream, $out);
            fclose($stream);
            fclose($out);
        } else {
            $bytes = $storage->get($storagePath);
            if (@file_put_contents($destPath, $bytes) === false) {
                throw new PdfEngineException('output_write_failed', 'Could not write local staging file for PDF extraction.', 6, true, 'output');
            }
        }

        if (!is_file($destPath) || filesize($destPath) === 0) {
            throw new PdfEngineException('empty_file', 'The stored PDF file is empty.', 3, false, 'input');
        }
        if ($expectedSha256 !== null && $expectedSha256 !== '') {
            $actual = hash_file('sha256', $destPath);
            if ($actual === false || !hash_equals($expectedSha256, $actual)) {
                throw new PdfEngineException('input_checksum_mismatch', 'Stored PDF checksum verification failed before extraction.', 3, true, 'input');
            }
        }
    }

    /** @return array{json_path:string,json_sha256:string,json_bytes:int,markdown_path:?string,markdown_sha256:?string,markdown_bytes:?int} */
    private function storeArtifacts(
        DocumentStorageService $storage,
        int $subInstituteId,
        int $documentId,
        int $version,
        string $jobId,
        string $jsonRaw,
        ?string $markdown,
        bool $isPartial
    ): array {
        $sub = $isPartial ? '/partial' : '';
        $base = "documents/extractions/{$subInstituteId}/{$documentId}/v{$version}/{$jobId}{$sub}";
        $jsonStored = $storage->putPrivate("{$base}/extraction.json", $jsonRaw);
        $mdStored = $markdown !== null ? $storage->putPrivate("{$base}/extraction.md", $markdown) : null;

        return [
            'json_path' => $jsonStored['storage_path'],
            'json_sha256' => $jsonStored['checksum_sha256'],
            'json_bytes' => $jsonStored['size'],
            'markdown_path' => $mdStored['storage_path'] ?? null,
            'markdown_sha256' => $mdStored['checksum_sha256'] ?? null,
            'markdown_bytes' => $mdStored['size'] ?? null,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function buildTeacherWarnings(PdfExtractionResult $result): array
    {
        $warnings = [];
        $meta = $result->summaryMetadata();

        if ($result->isPartial) {
            $warnings[] = [
                'type' => 'partial_extraction',
                'message' => 'PDF extraction was only partially completed; unprocessed pages remain and partial output is stored separately.',
            ];
        }
        if ($result->usedOcr()) {
            $warnings[] = [
                'type' => 'ocr_applied',
                'message' => 'Scanned or mixed pages were extracted using offline OCR.',
            ];
        }
        if (!$result->contentVerified) {
            $warnings[] = [
                'type' => 'verification_required',
                'message' => 'Technical extraction completed (' . $result->integrityLevel . '). Curriculum content requires teacher review and approval.',
            ];
        }
        if ($meta['review_regions_count'] > 0 || $meta['review_required_pages'] !== []) {
            $warnings[] = [
                'type' => 'review_required',
                'message' => 'One or more pages or picture regions contain OCR/text-layer disagreements or low-confidence text requiring human review.',
            ];
        }

        return $warnings;
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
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
