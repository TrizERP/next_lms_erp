<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('document_pdf_extractions') && !Schema::hasColumn('document_pdf_extractions', 'single_chapter_id')) {
            Schema::table('document_pdf_extractions', function (Blueprint $table) {
                $table->unsignedBigInteger('single_chapter_id')->nullable()->after('parent_document_id');
                $table->index(['parent_document_id', 'single_chapter_id'], 'dpe_single_chapter_scope_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('document_pdf_extractions') && Schema::hasColumn('document_pdf_extractions', 'single_chapter_id')) {
            Schema::table('document_pdf_extractions', function (Blueprint $table) {
                $table->dropIndex('dpe_single_chapter_scope_idx');
                $table->dropColumn('single_chapter_id');
            });
        }
    }
};
