<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable extraction lifecycle & artifact registry for curriculum PDFs processed by lms_k12/pdf-engine.
 *
 * Kept separate from document_extractions (which is bound to Chapter/CoursePresentation + Neo4j) and
 * document_master.processing_status (which tracks IDMS review/approval compatibility).
 * Large JSON and Markdown payloads stay in private Laravel storage; only paths, SHA-256 checksums,
 * and lightweight summary metadata live here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('document_pdf_extractions')) {
            Schema::create('document_pdf_extractions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('document_id');
                $table->unsignedInteger('sub_institute_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedInteger('version_number')->default(1);
                $table->char('job_uuid', 36)->unique();

                // queued | processing | completed | needs_review | partial | failed | cancelled
                $table->string('status', 32)->default('queued');
                $table->string('stage', 48)->nullable();
                // explicit | auto_detected | manual_override
                $table->string('detection_source', 24)->default('explicit');

                // 1 when queued/processing, NULL once terminal so UNIQUE (document_id, version_number, active_lock)
                // prevents duplicate active extraction jobs while preserving unlimited historical attempts.
                $table->unsignedTinyInteger('active_lock')->nullable()->default(1);

                $table->unsignedInteger('total_pages')->nullable();
                $table->unsignedInteger('processed_pages')->default(0);
                $table->unsignedInteger('current_page')->nullable();
                $table->unsignedTinyInteger('progress_percent')->default(0);
                $table->unsignedInteger('warning_count')->default(0);

                $table->string('technical_status', 32)->nullable();
                $table->boolean('content_verified')->default(false);
                $table->string('integrity_level', 32)->nullable();

                $table->char('source_sha256', 64)->nullable();
                $table->string('json_storage_path', 500)->nullable();
                $table->char('json_sha256', 64)->nullable();
                $table->unsignedBigInteger('json_bytes')->nullable();
                $table->string('markdown_storage_path', 500)->nullable();
                $table->char('markdown_sha256', 64)->nullable();
                $table->unsignedBigInteger('markdown_bytes')->nullable();
                $table->json('summary_meta')->nullable();

                // Curriculum structure (chapters/topics/outcomes read from the PDF) and its database storage.
                // curriculum_status: detected | needs_attention | storing | stored | store_failed | structure_failed
                $table->string('curriculum_status', 24)->nullable();
                $table->string('structure_storage_path', 500)->nullable();
                $table->char('structure_sha256', 64)->nullable();
                $table->json('curriculum_summary')->nullable();
                $table->timestamp('curriculum_stored_at')->nullable();

                $table->unsignedSmallInteger('attempts')->default(0);
                $table->unsignedSmallInteger('max_attempts')->default(3);
                $table->string('error_code', 64)->nullable();
                $table->boolean('retryable')->default(false);
                $table->text('failure_reason')->nullable();

                $table->timestamp('last_heartbeat_at')->nullable();
                $table->timestamp('cancel_requested_at')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->foreign('document_id')->references('id')->on('document_master')->onDelete('cascade');
                $table->unique(['document_id', 'version_number', 'active_lock'], 'uq_dpe_active_doc_version');
                $table->index(['sub_institute_id', 'document_id', 'version_number'], 'idx_dpe_tenant_doc_ver');
                $table->index(['sub_institute_id', 'status', 'updated_at'], 'idx_dpe_tenant_status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_pdf_extractions');
    }
};
