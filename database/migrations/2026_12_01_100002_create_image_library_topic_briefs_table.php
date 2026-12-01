<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reviewed list of what a good picture of each topic looks like.
 *
 * docs/image-library/briefs/std-<n>/*.csv are drafts; this table is where they are loaded, reviewed by a teacher and
 * approved. It does two jobs: it is the filter vocabulary (topic keywords, preferred image types and styles) the library
 * UI and the agent tool offer, and it supplies the search phrases the harvester asks each source for, so a picture is
 * looked for by what the topic needs, not by whatever the chapter happens to be called.
 *
 * KEYED BY TOPIC, NOT CHAPTER. In standard 10 Science the chapter names are shifted against their topics from chapter
 * 1016 onward, so topic_master.id is the only reliable key. concept_names is a copy for reading; concepts inherit a brief
 * from their topic.
 *
 * review_status: draft (AI-written, unchecked) -> approved (a teacher checked it) | needs_change.
 * The CSV importer never overwrites an approved row unless told to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_library_topic_briefs', function (Blueprint $table) {
            $table->id();
            $table->integer('sub_institute_id')->default(1);
            $table->integer('standard_id')->nullable();
            $table->integer('subject_id')->nullable();
            $table->integer('chapter_id')->nullable();
            $table->integer('topic_id');
            $table->string('topic_name', 500);
            $table->text('concept_names')->nullable();
            $table->json('visual_terms')->nullable();   // ["chloroplast labelled diagram", ...]
            $table->json('image_types')->nullable();    // keys from config/image_library.php, preferred first
            $table->json('styles')->nullable();
            $table->json('avoid')->nullable();
            $table->json('hi_terms')->nullable();
            $table->json('gu_terms')->nullable();
            $table->unsignedTinyInteger('priority')->default(2); // 1 core visual, 2 useful, 3 no picture needed
            $table->string('review_status', 16)->default('draft');
            $table->integer('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('source_file', 191)->nullable();
            $table->timestamps();

            $table->unique(['sub_institute_id', 'topic_id'], 'uq_image_library_topic_briefs_topic');
            $table->index(['standard_id', 'subject_id'], 'idx_image_library_topic_briefs_class');
            $table->index('chapter_id', 'idx_image_library_topic_briefs_chapter');
            $table->index(['review_status', 'priority'], 'idx_image_library_topic_briefs_review');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_library_topic_briefs');
    }
};
