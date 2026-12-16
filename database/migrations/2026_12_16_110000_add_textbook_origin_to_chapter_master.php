<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A textbook chapter that has no curriculum chapter yet is stored under its own chapter_master row, marked here as
 * coming from the textbook. It is not a curriculum chapter: it has no unit and no outcomes, and the chapter pickers of
 * the review screen leave it out. When the chapter is mapped later its topics and concepts move to the curriculum
 * chapter and this row goes away.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('chapter_master')) {
            return;
        }
        Schema::table('chapter_master', function (Blueprint $table) {
            if (!Schema::hasColumn('chapter_master', 'source_type')) {
                $table->string('source_type', 16)->nullable();
            }
            if (!Schema::hasColumn('chapter_master', 'source_document_id')) {
                $table->unsignedBigInteger('source_document_id')->nullable();
            }
            if (!Schema::hasColumn('chapter_master', 'source_chapter_key')) {
                $table->string('source_chapter_key', 32)->nullable();
            }
        });
        Schema::table('chapter_master', function (Blueprint $table) {
            $table->index(['source_document_id', 'source_chapter_key'], 'chapter_master_source_idx');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('chapter_master')) {
            return;
        }
        Schema::table('chapter_master', function (Blueprint $table) {
            $table->dropIndex('chapter_master_source_idx');
        });
        Schema::table('chapter_master', function (Blueprint $table) {
            $table->dropColumn(['source_type', 'source_document_id', 'source_chapter_key']);
        });
    }
};
