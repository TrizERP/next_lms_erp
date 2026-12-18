<?php

namespace App\Jobs;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineException;
use App\Services\Documents\Extraction\TextExtractionManager;
use App\Services\Documents\Understanding\DocumentClassificationService;
use App\Services\Documents\Understanding\LocalCurriculumDetector;
use App\Services\Documents\Duplicate\DocumentDuplicateDetector;
use App\Services\Documents\DocumentAuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessDocumentPipelineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $documentId;
    public int $userId;
    public int $tries = 3;
    public int $timeout = 1920;

    public function __construct(int $documentId, int $userId)
    {
        $this->documentId = $documentId;
        $this->userId = $userId;
        $this->timeout = max(300, (int) config('pdf_engine.job_timeout_seconds', 1920));

        $conn = config('pdf_engine.queue_connection');
        if (is_string($conn) && trim($conn) !== '') {
            $this->onConnection(trim($conn))
                ->onQueue((string) config('pdf_engine.queue', 'pdf-extraction'));
        }
    }

    /** @return list<int> seconds to wait between retryable attempts */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    /**
     * Execute the job: Extraction -> Understanding/AI -> Metadata & Tags -> Duplicates -> Ready for Review
     */
    public function handle(
        DocumentStorageService $storage,
        TextExtractionManager $extractionManager,
        DocumentClassificationService $classifierService,
        DocumentDuplicateDetector $duplicateDetector
    ): void {
        $document = DocumentMaster::find($this->documentId);
        if (!$document) {
            return;
        }

        $tempPath = null;
        $pdfService = app(CurriculumPdfPipelineService::class);
        $usedPdfEngine = $pdfService->shouldUsePdfEngine($document);
        // A textbook filed under a curriculum is read by the same engine but with its own structure builder, and it
        // never goes to the cloud classifier: the textbook flow is fully offline.
        $isTextbook = $usedPdfEngine && $pdfService->isTextbookDocument($document);
        $extraWarnings = [];

        if ($usedPdfEngine && $pdfService->isAlreadyCompleted($document)) {
            return;
        }

        // Set status to processing
        $document->update([
            'processing_status' => 'processing',
            'processing_error' => null,
        ]);

        try {
            $detectionSource = 'explicit';
            if (!$usedPdfEngine && config('pdf_engine.enabled', true) && $pdfService->isPdfDocument($document)
                && in_array(strtolower((string) ($document->declared_type ?? '')), ['', 'general'], true)
            ) {
                $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'idms_' . uniqid() . '.pdf';
                $content = $storage->get($document->storage_path);
                file_put_contents($tempPath, $content);

                $detected = app(LocalCurriculumDetector::class)->detect($tempPath, (string) $document->original_file_name);
                if ($detected['is_curriculum']) {
                    $usedPdfEngine = true;
                    $detectionSource = 'auto_detected';
                    if (\Illuminate\Support\Facades\Schema::hasColumn('document_master', 'declared_type')) {
                        $document->declared_type = 'curriculum';
                        $document->save();
                    }
                    $extraWarnings[] = [
                        'type' => 'auto_detected_curriculum',
                        'message' => 'Automatically detected as a curriculum PDF and extracted with the offline PDF engine.',
                    ];
                } elseif ($detected['uncertain']) {
                    $extraWarnings[] = [
                        'type' => 'curriculum_detection_uncertain',
                        'message' => 'Document type could not be confirmed automatically. If this is a curriculum PDF, switch its type to Curriculum in the details panel.',
                    ];
                }
            }

            if ($usedPdfEngine) {
                $pdfOutcome = $pdfService->extract(
                    $document,
                    $storage,
                    $this->userId,
                    max(1, $this->attempts()),
                    [],
                    $detectionSource,
                    $tempPath
                );
                if ($pdfOutcome['already_completed']) {
                    return;
                }
                if (!empty($pdfOutcome['continued'])) {
                    // A large textbook is read in page ranges: this job saved its checkpoints and hands the rest to a fresh job
                    // (queued after the document lock was released by extract()).
                    self::dispatch($this->documentId, $this->userId)->delay(max(0, (int) ($pdfOutcome['continue_delay'] ?? 1)));

                    return;
                }
                if ($pdfOutcome['is_partial']) {
                    $document->update([
                        'processing_status' => 'failed',
                        'processing_error' => 'PDF extraction was only partially completed; unprocessed pages remain and partial results were saved separately.',
                        'warnings' => array_merge($extraWarnings, $pdfOutcome['warnings']),
                    ]);

                    return;
                }

                // Read the chapter structure out of the finished extraction. A failure here is recorded on the
                // extraction row and never fails the extraction itself (the text and artifacts are kept).
                if ($pdfOutcome['result'] !== null) {
                    if ($isTextbook) {
                        app(\App\Services\Documents\Textbook\TextbookStructureService::class)
                            ->buildAndStore($document, $pdfOutcome['extraction_record'] ?? null, $pdfOutcome['result']->document, $storage);
                    } else {
                        app(\App\Services\Documents\Curriculum\CurriculumStructureService::class)
                            ->buildAndStore($document, $pdfOutcome['extraction_record'] ?? null, $pdfOutcome['result'], $storage);
                    }
                }

                $extractionResult = [
                    'text' => $pdfOutcome['text'],
                    'used_ocr' => $pdfOutcome['used_ocr'],
                    'is_empty' => trim($pdfOutcome['text']) === '',
                ];
                $extraWarnings = array_merge($extraWarnings, $pdfOutcome['warnings']);
            } else {
                // 1. Download file stream to a temporary local file for parsing (reuse staged copy if already downloaded)
                if ($tempPath === null) {
                    $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'idms_' . uniqid() . '.' . pathinfo($document->original_file_name, PATHINFO_EXTENSION);
                    $content = $storage->get($document->storage_path);
                    file_put_contents($tempPath, $content);
                }

                // 2. Extract Text
                $extractionResult = $extractionManager->extractText($tempPath, $document->mime_type, $document->original_file_name, $document->sub_institute_id);
            }
            $document->extracted_text = $extractionResult['text'];

            // 3. AI / Rule-based Classification
            $classification = $isTextbook
                ? ['metadata' => ['category' => 'Education', 'summary' => '', 'confidence' => 1.0], 'warnings' => [], 'department_id' => null]
                : $classifierService->classify(
                    $extractionResult['text'],
                    $document->original_file_name,
                    $document->sub_institute_id
                );

            $meta = $classification['metadata'];
            // A curriculum PDF read by the PDF engine is a curriculum whatever the general classifier guessed;
            // a textbook uploaded under a curriculum is a textbook, never a second curriculum.
            $document->document_type = $isTextbook ? 'Textbook' : ($usedPdfEngine ? 'Curriculum' : ($meta['document_type'] ?? 'General Correspondence'));
            $document->category = $meta['category'] ?? 'Administrative';
            $document->department_id = $classification['department_id'] ?? $document->department_id;
            $document->subject = $meta['subject'] ?? pathinfo($document->original_file_name, PATHINFO_FILENAME);
            $document->document_date = $meta['document_date'] ?? null;
            $document->academic_year = $meta['academic_year'] ?? null;
            $document->people = $meta['people'] ?? [];
            $document->organization = $meta['organization'] ?? '';
            $document->project = $meta['project'] ?? null;
            $document->lifecycle_status = $meta['lifecycle_status'] ?? 'active';
            $document->summary = $meta['summary'] ?? '';
            $document->confidence = $meta['confidence'] ?? 0.50;
            $document->keywords = $meta['keywords'] ?? [];

            // 4. Tags
            $suggestedTags = [];
            foreach (($meta['suggested_tags'] ?? []) as $tag) {
                $suggestedTags[] = [
                    'name' => trim($tag),
                    'source' => 'ai',
                    'status' => 'suggested',
                ];
            }
            $document->syncTags($suggestedTags);

            // 5. Recompute View Principals
            $document->recomputeViewPrincipals();

            // 6. Duplicate Detection
            /*
             * Load the real uploader rather than a placeholder identity. detectDuplicates()
             * scopes its lookup through DocumentMaster::visibleTo(), which needs the uploader's
             * department_id and user_profile_id to build the principal list. A stub object with
             * only an id silently narrowed the candidate set to "organization-visible documents",
             * so a duplicate the uploader cannot see would have been offered as a new version.
             * The stub is kept only as the last resort, with every property visibleTo() reads
             * present, so the fallback path cannot throw either.
             */
            $user = DB::table('tbluser as u')
                ->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
                ->select('u.id', 'u.user_profile_id', 'u.department_id', 'u.is_admin')
                ->where('u.id', $this->userId)
                ->first();

            if (!$user) {
                $user = (object)[
                    'id' => $this->userId,
                    'is_admin' => 0,
                    'user_profile_id' => 0,
                    'department_id' => null,
                ];
            }

            $dupWarnings = $duplicateDetector->detectDuplicates($document, $user, $document->sub_institute_id);

            $allWarnings = array_merge($classification['warnings'] ?? [], $dupWarnings, $extraWarnings);
            if ($extractionResult['used_ocr'] && !$usedPdfEngine) {
                $allWarnings[] = ['type' => 'ocr_applied', 'message' => 'Scanned text extracted via OCR'];
            }
            $document->warnings = $allWarnings;

            // Pipeline complete -> Set ready_for_review (never auto-approve to 'done')
            $document->processing_status = 'ready_for_review';
            $document->processing_error = null;
            $document->save();

            DocumentAuditService::log($document, 'pipeline_completed', $this->userId, [
                'status' => 'ready_for_review',
                'confidence' => $document->confidence,
                'type' => $document->document_type,
                'engine' => $usedPdfEngine ? 'pdf-engine' : 'legacy',
            ]);

        } catch (PdfEngineException $e) {
            Log::error("IDMS PDF Engine Error for Document #{$this->documentId}", [
                'error_code' => $e->errorCode,
                'exit_code' => $e->exitCode,
                'retryable' => $e->retryable,
                'category' => $e->category,
            ]);
            $willRetry = $e->retryable && $this->job !== null && $this->attempts() < $this->tries;
            $document->update([
                'processing_status' => $willRetry ? 'pending' : 'failed',
                'processing_error' => $e->safeMessage,
            ]);

            if ($e->retryable && $this->job !== null) {
                throw $e;
            }
        } catch (Throwable $e) {
            Log::error("IDMS Pipeline Error for Document #{$this->documentId}: " . $e->getMessage());
            $document->update([
                'processing_status' => 'failed',
                'processing_error' => $e->getMessage(),
            ]);
        } finally {
            if ($tempPath && file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Handle job failure without losing file
     */
    public function failed(Throwable $exception): void
    {
        Log::error("IDMS Pipeline Job permanently failed for Document #{$this->documentId}: " . $exception->getMessage());
        $document = DocumentMaster::find($this->documentId);
        if ($document) {
            $document->update([
                'processing_status' => 'failed',
                'processing_error' => $exception->getMessage(),
            ]);

            if (app(CurriculumPdfPipelineService::class)->hasExtractionsTable()) {
                DocumentPdfExtraction::where('document_id', $document->id)
                    ->where('version_number', max(1, (int) ($document->current_version ?: 1)))
                    ->where('active_lock', 1)
                    ->update([
                        'status' => 'failed',
                        'stage' => 'failed',
                        'active_lock' => null,
                        'failure_reason' => mb_substr($exception->getMessage(), 0, 500),
                        'finished_at' => now(),
                        'updated_at' => now(),
                    ]);
            }
        }
    }
}
