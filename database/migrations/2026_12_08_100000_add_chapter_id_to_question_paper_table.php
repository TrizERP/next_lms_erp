<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Homework and assignment papers are saved against their chapter(s), as a comma-separated list. Nullable because existing papers (and
// every other paper type) have none; the application refuses to save a NEW homework/assignment paper without it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_paper', function (Blueprint $table) {
            if (! Schema::hasColumn('question_paper', 'chapter_id')) {
                $table->string('chapter_id', 255)->nullable()->after('subject_id');
                $table->index('chapter_id', 'question_paper_chapter_id_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('question_paper', function (Blueprint $table) {
            if (Schema::hasColumn('question_paper', 'chapter_id')) {
                $table->dropIndex('question_paper_chapter_id_index');
                $table->dropColumn('chapter_id');
            }
        });
    }
};
