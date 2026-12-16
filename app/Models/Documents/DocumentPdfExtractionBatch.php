<?php

namespace App\Models\Documents;

use Illuminate\Database\Eloquent\Model;

class DocumentPdfExtractionBatch extends Model
{
    protected $table = 'document_pdf_extraction_batches';

    public const PENDING = 'pending';
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';

    protected $fillable = [
        'extraction_id', 'document_id', 'version_number', 'source_sha256', 'batch_no', 'page_start', 'page_end',
        'status', 'attempts', 'claim_token', 'claimed_at', 'last_heartbeat_at', 'processed_pages', 'current_page', 'stage',
        'exit_code', 'error_code', 'failure_reason', 'json_path', 'carry_path', 'json_sha256', 'json_bytes',
        'wall_ms', 'cpu_ms', 'peak_rss_mb', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'extraction_id' => 'integer', 'document_id' => 'integer', 'version_number' => 'integer', 'batch_no' => 'integer',
        'page_start' => 'integer', 'page_end' => 'integer', 'attempts' => 'integer', 'processed_pages' => 'integer',
        'current_page' => 'integer', 'json_bytes' => 'integer', 'wall_ms' => 'integer', 'cpu_ms' => 'integer', 'peak_rss_mb' => 'integer',
        'claimed_at' => 'datetime', 'last_heartbeat_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
    ];

    public function pageCount(): int
    {
        return max(0, (int) $this->page_end - (int) $this->page_start + 1);
    }
}
