<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets document_pdf_extractions carry a textbook extraction next to a curriculum one.
 *
 * Why the existing columns are not enough: curriculum_status / curriculum_summary and the UI stage mapping describe a
 * curriculum (chapters detected, matched, stored). A textbook needs its own lifecycle (matching chapters, extracting
 * topics and concepts, review, storing), a link to the curriculum document it belongs to, and a place for the
 * reviewer's edits. The structure artifact reuses the generic structure_storage_path / structure_sha256 columns.
 *
 * Additive and nullable: every existing row keeps pipeline = 'curriculum' and nothing else changes. No data is
 * rewritten. Application code checks for these columns, so the curriculum flow keeps working until this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('document_pdf_extractions')) {
            return;
        }

        Schema::table('document_pdf_extractions', function (Blueprint $table) {
            if (!Schema::hasColumn('document_pdf_extractions', 'pipeline')) {
                $table->string('pipeline', 16)->default('curriculum')->after('detection_source');
            }
            if (!Schema::hasColumn('document_pdf_extractions', 'parent_document_id')) {
                // The curriculum document a textbook belongs to. Null for curriculum rows.
                $table->unsignedBigInteger('parent_document_id')->nullable()->after('pipeline');
            }
            if (!Schema::hasColumn('document_pdf_extractions', 'textbook_status')) {
                // structuring | awaiting_review | storing | stored | store_failed | structure_failed
                $table->string('textbook_status', 24)->nullable()->after('curriculum_stored_at');
            }
            if (!Schema::hasColumn('document_pdf_extractions', 'textbook_stage')) {
                // matching_chapters | extracting_topics | extracting_concepts while the structure is being built
                $table->string('textbook_stage', 32)->nullable()->after('textbook_status');
            }
            if (!Schema::hasColumn('document_pdf_extractions', 'textbook_summary')) {
                $table->json('textbook_summary')->nullable()->after('textbook_stage');
            }
            if (!Schema::hasColumn('document_pdf_extractions', 'review_storage_path')) {
                // The reviewer's edits, kept as a private artifact beside structure.json
                $table->string('review_storage_path', 500)->nullable()->after('textbook_summary');
            }
            if (!Schema::hasColumn('document_pdf_extractions', 'review_sha256')) {
                $table->char('review_sha256', 64)->nullable()->after('review_storage_path');
            }
            if (!Schema::hasColumn('document_pdf_extractions', 'textbook_stored_at')) {
                $table->timestamp('textbook_stored_at')->nullable()->after('review_sha256');
            }
        });

        if (!Schema::hasIndex('document_pdf_extractions', 'idx_dpe_parent_pipeline')) {
            Schema::table('document_pdf_extractions', function (Blueprint $table) {
                $table->index(['parent_document_id', 'pipeline'], 'idx_dpe_parent_pipeline');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('document_pdf_extractions')) {
            return;
        }

        if (Schema::hasIndex('document_pdf_extractions', 'idx_dpe_parent_pipeline')) {
            Schema::table('document_pdf_extractions', function (Blueprint $table) {
                $table->dropIndex('idx_dpe_parent_pipeline');
            });
        }

        Schema::table('document_pdf_extractions', function (Blueprint $table) {
            foreach ([
                'textbook_stored_at', 'review_sha256', 'review_storage_path', 'textbook_summary',
                'textbook_stage', 'textbook_status', 'parent_document_id', 'pipeline',
            ] as $column) {
                if (Schema::hasColumn('document_pdf_extractions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
