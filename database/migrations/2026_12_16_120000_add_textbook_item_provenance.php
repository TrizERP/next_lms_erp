<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('topic_master')) {
            Schema::table('topic_master', function (Blueprint $table) {
                if (!Schema::hasColumn('topic_master', 'textbook_document_id')) {
                    $table->unsignedBigInteger('textbook_document_id')->nullable();
                }
                if (!Schema::hasColumn('topic_master', 'textbook_chapter_key')) {
                    $table->string('textbook_chapter_key', 64)->nullable();
                }
                if (!Schema::hasColumn('topic_master', 'textbook_item_key')) {
                    $table->string('textbook_item_key', 64)->nullable();
                }
                if (!Schema::hasColumn('topic_master', 'textbook_parent_key')) {
                    $table->string('textbook_parent_key', 64)->nullable();
                }
                if (!Schema::hasColumn('topic_master', 'textbook_order')) {
                    $table->unsignedInteger('textbook_order')->nullable();
                }
                if (!Schema::hasIndex('topic_master', 'topic_master_textbook_origin_uq')) {
                    $table->unique(
                        ['textbook_document_id', 'textbook_chapter_key', 'textbook_item_key'],
                        'topic_master_textbook_origin_uq'
                    );
                }
            });
        }

        if (Schema::hasTable('lms_concept')) {
            Schema::table('lms_concept', function (Blueprint $table) {
                if (!Schema::hasColumn('lms_concept', 'textbook_document_id')) {
                    $table->unsignedBigInteger('textbook_document_id')->nullable();
                }
                if (!Schema::hasColumn('lms_concept', 'textbook_chapter_key')) {
                    $table->string('textbook_chapter_key', 64)->nullable();
                }
                if (!Schema::hasColumn('lms_concept', 'textbook_item_key')) {
                    $table->string('textbook_item_key', 64)->nullable();
                }
                if (!Schema::hasColumn('lms_concept', 'textbook_parent_key')) {
                    $table->string('textbook_parent_key', 64)->nullable();
                }
                if (!Schema::hasColumn('lms_concept', 'textbook_order')) {
                    $table->unsignedInteger('textbook_order')->nullable();
                }
                if (!Schema::hasIndex('lms_concept', 'lms_concept_textbook_origin_uq')) {
                    $table->unique(
                        ['textbook_document_id', 'textbook_chapter_key', 'textbook_item_key'],
                        'lms_concept_textbook_origin_uq'
                    );
                }
                if (!Schema::hasIndex('lms_concept', 'lms_concept_textbook_order_idx')) {
                    $table->index(['topic_id', 'textbook_order'], 'lms_concept_textbook_order_idx');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('topic_master') && Schema::hasColumn('topic_master', 'textbook_document_id')) {
            Schema::table('topic_master', function (Blueprint $table) {
                if (Schema::hasIndex('topic_master', 'topic_master_textbook_origin_uq')) {
                    $table->dropUnique('topic_master_textbook_origin_uq');
                }
                $table->dropColumn([
                    'textbook_document_id',
                    'textbook_chapter_key',
                    'textbook_item_key',
                    'textbook_parent_key',
                    'textbook_order',
                ]);
            });
        }

        if (Schema::hasTable('lms_concept') && Schema::hasColumn('lms_concept', 'textbook_document_id')) {
            Schema::table('lms_concept', function (Blueprint $table) {
                if (Schema::hasIndex('lms_concept', 'lms_concept_textbook_origin_uq')) {
                    $table->dropUnique('lms_concept_textbook_origin_uq');
                }
                if (Schema::hasIndex('lms_concept', 'lms_concept_textbook_order_idx')) {
                    $table->dropIndex('lms_concept_textbook_order_idx');
                }
                $table->dropColumn([
                    'textbook_document_id',
                    'textbook_chapter_key',
                    'textbook_item_key',
                    'textbook_parent_key',
                    'textbook_order',
                ]);
            });
        }
    }
};
