<?php

namespace App\Models\Documents;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentPdfExtraction extends Model
{
    protected $table = 'document_pdf_extractions';

    public const ACTIVE_STATUSES = ['queued', 'processing'];
    public const TERMINAL_STATUSES = ['completed', 'needs_review', 'partial', 'failed', 'cancelled'];

    protected $fillable = [
        'document_id',
        'sub_institute_id',
        'user_id',
        'version_number',
        'job_uuid',
        'status',
        'stage',
        'detection_source',
        'active_lock',
        'total_pages',
        'processed_pages',
        'current_page',
        'progress_percent',
        'warning_count',
        'technical_status',
        'content_verified',
        'integrity_level',
        'source_sha256',
        'json_storage_path',
        'json_sha256',
        'json_bytes',
        'markdown_storage_path',
        'markdown_sha256',
        'markdown_bytes',
        'summary_meta',
        'curriculum_status',
        'structure_storage_path',
        'structure_sha256',
        'curriculum_summary',
        'curriculum_stored_at',
        'pipeline',
        'parent_document_id',
        'single_chapter_id',
        'textbook_status',
        'textbook_stage',
        'textbook_summary',
        'review_storage_path',
        'review_sha256',
        'textbook_stored_at',
        'attempts',
        'max_attempts',
        'error_code',
        'retryable',
        'failure_reason',
        'last_heartbeat_at',
        'cancel_requested_at',
        'cancelled_by',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'version_number' => 'integer',
        'active_lock' => 'integer',
        'total_pages' => 'integer',
        'processed_pages' => 'integer',
        'current_page' => 'integer',
        'progress_percent' => 'integer',
        'warning_count' => 'integer',
        'content_verified' => 'boolean',
        'json_bytes' => 'integer',
        'markdown_bytes' => 'integer',
        'summary_meta' => 'array',
        'curriculum_summary' => 'array',
        'curriculum_stored_at' => 'datetime',
        'textbook_summary' => 'array',
        'textbook_stored_at' => 'datetime',
        'parent_document_id' => 'integer',
        'single_chapter_id' => 'integer',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'retryable' => 'boolean',
        'last_heartbeat_at' => 'datetime',
        'cancel_requested_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentMaster::class, 'document_id');
    }

    /**
     * Page-range progress of a large textbook; null for a document read in one run (or before the batch table exists).
     *
     * @return array<string,mixed>|null
     */
    public function batchSummary(): ?array
    {
        if (!\App\Services\Documents\Extraction\PdfEngine\PdfBatchProcessor::tableExists()) {
            return null;
        }
        $rows = DocumentPdfExtractionBatch::where('extraction_id', $this->id)->orderBy('batch_no')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $done = $rows->where('status', DocumentPdfExtractionBatch::COMPLETED);
        $remaining = $rows->count() - $done->count();
        $timed = $done->filter(fn ($b) => $b->wall_ms !== null && $b->wall_ms > 0);
        // An estimate only once enough ranges have finished to average over; never a guess before that.
        $eta = ($timed->count() >= 3 && $remaining > 0 && $this->isActive()) ? (int) round($timed->avg('wall_ms') / 1000 * $remaining) : null;
        $running = $rows->firstWhere('status', DocumentPdfExtractionBatch::RUNNING);

        return [
            'size' => (int) ($rows->first()->pageCount()),
            'total' => $rows->count(),
            'completed' => $done->count(),
            'running' => $running?->batch_no,
            'failed' => $rows->where('status', DocumentPdfExtractionBatch::FAILED)->pluck('batch_no')->values()->all(),
            'retried' => $rows->where('attempts', '>', 1)->count(),
            'eta_seconds' => $eta,
            'ranges' => $rows->map(fn ($b) => [
                'no' => (int) $b->batch_no, 'start' => (int) $b->page_start, 'end' => (int) $b->page_end, 'status' => $b->status,
                'attempts' => (int) $b->attempts, 'error' => $b->status === 'failed' ? $b->failure_reason : null,
            ])->all(),
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    /**
     * Public API representation. Never exposes private storage paths or bucket keys.
     *
     * @return array<string,mixed>
     */
    public function toApiSummary(): array
    {
        $meta = is_array($this->summary_meta) ? $this->summary_meta : [];

        return [
            'job_uuid' => $this->job_uuid,
            'version_number' => (int) $this->version_number,
            'status' => $this->status,
            'stage' => $this->stage,
            'detection_source' => $this->detection_source,
            'total_pages' => $this->total_pages !== null ? (int) $this->total_pages : null,
            'processed_pages' => (int) $this->processed_pages,
            'current_page' => $this->current_page !== null ? (int) $this->current_page : null,
            'progress_percent' => (int) $this->progress_percent,
            'warning_count' => (int) $this->warning_count,
            'technical_status' => $this->technical_status,
            'content_verified' => (bool) $this->content_verified,
            'integrity_level' => $this->integrity_level,
            'has_raw_preview' => !empty($this->json_storage_path) && in_array($this->status, ['completed', 'needs_review', 'partial'], true),
            'is_partial' => $this->status === 'partial',
            'curriculum_status' => $this->curriculum_status,
            'pipeline' => $this->pipeline ?? 'curriculum',
            'textbook_status' => $this->textbook_status,
            'stage_ui' => ($this->pipeline ?? 'curriculum') === 'textbook'
                ? \App\Services\Documents\Textbook\TextbookStructureService::uiStage($this, '')
                : null,
            'attempts' => (int) $this->attempts,
            'max_attempts' => (int) $this->max_attempts,
            'error_code' => $this->error_code,
            'retryable' => (bool) $this->retryable,
            'can_cancel' => $this->isActive() && $this->cancel_requested_at === null,
            'can_retry' => in_array($this->status, ['failed', 'cancelled', 'partial'], true),
            'cancel_requested' => $this->cancel_requested_at !== null,
            'failure_reason' => $this->failure_reason,
            'language_guess' => array_values((array) ($meta['language_guess'] ?? [])),
            'ocr_languages' => array_values((array) ($meta['ocr_languages'] ?? [])),
            'tables_count' => (int) ($meta['tables_count'] ?? 0),
            'review_regions_count' => (int) ($meta['review_regions_count'] ?? 0),
            'review_required_pages' => array_values((array) ($meta['review_required_pages'] ?? [])),
            'not_processed_pages' => array_values((array) ($meta['not_processed_pages'] ?? [])),
            'batch' => $this->batchSummary(),
            'last_heartbeat_at' => $this->last_heartbeat_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
