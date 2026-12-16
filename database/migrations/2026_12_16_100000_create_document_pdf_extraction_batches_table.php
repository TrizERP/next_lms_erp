<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per page batch of a large PDF read by the local PDF engine.
 *
 * A textbook of hundreds of pages is read in page ranges (default 10 pages). Each finished range is a checkpoint: the row is marked
 * completed only after the engine wrote that range's JSON and the small carry file (OCR language memory, font-size histograms)
 * the next range starts from. A stopped worker, a cancel or a failed range therefore costs at most that range; a retry reads only
 * the ranges that are not completed. (document_id, version_number, batch_no) identifies a range across attempts, which is how a
 * retry adopts the checkpoints of the previous attempt of the same file.
 *
 * Additive: a new table. Nothing else is altered; application code checks the table exists, so single-run extraction keeps working
 * until this migration runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('document_pdf_extraction_batches')) {
            return;
        }

        Schema::create('document_pdf_extraction_batches', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('extraction_id');
            $table->unsignedBigInteger('document_id');
            $table->unsignedInteger('version_number')->default(1);
            $table->char('source_sha256', 64)->nullable();
            $table->unsignedInteger('batch_no');
            $table->unsignedInteger('page_start');
            $table->unsignedInteger('page_end');
            // pending | running | completed | failed
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            // Atomic claim: only the worker holding this token may finish the range.
            $table->char('claim_token', 36)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->unsignedInteger('processed_pages')->default(0);
            $table->unsignedInteger('current_page')->nullable();
            $table->string('stage', 32)->nullable();
            $table->unsignedSmallInteger('exit_code')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('failure_reason', 500)->nullable();
            // Checkpoint files live under the PDF engine work folder; only names relative to it are stored.
            $table->string('json_path', 500)->nullable();
            $table->string('carry_path', 500)->nullable();
            $table->char('json_sha256', 64)->nullable();
            $table->unsignedBigInteger('json_bytes')->nullable();
            $table->unsignedInteger('wall_ms')->nullable();
            $table->unsignedInteger('cpu_ms')->nullable();
            $table->unsignedInteger('peak_rss_mb')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['extraction_id', 'batch_no'], 'uq_dpeb_extraction_batch');
            $table->index(['document_id', 'version_number', 'batch_no'], 'idx_dpeb_doc_ver_batch');
            $table->index(['status', 'last_heartbeat_at'], 'idx_dpeb_status_hb');
            $table->foreign('extraction_id')->references('id')->on('document_pdf_extractions')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_pdf_extraction_batches');
    }
};
