<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * image_library_picture_checks: every verdict the AI picture check gave, for pictures kept AND pictures dropped.
 *
 * WHY A TABLE FOR PICTURES THAT WERE NEVER STORED
 * The check runs before a picture is stored, so a picture it turns away leaves no asset row. Without a record of that:
 *   - the next harvest would download and pay to check the same file again;
 *   - nobody could ever look at what the filter threw away, which is the only way to learn whether it is throwing away good
 *     pictures (the evaluation measured it keeping about 94% of the usable ones; this is how that is watched in production).
 * One row per (source file, topic, prompt version): a changed prompt asks again, the same prompt never does. The same file can be
 * good for one topic and wrong for another, which is why the topic is part of the key.
 *
 * Forward-only; apply this one file with --path (the repository has hundreds of never-applied migrations).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_library_picture_checks', function (Blueprint $table) {
            $table->id();
            $table->string('source_system', 32);                 // commons | ...
            $table->string('source_asset_id', 191);              // 'File:Foo.jpg' for commons
            $table->integer('topic_id');
            $table->unsignedBigInteger('asset_id')->nullable();  // set once the picture is stored; stays null for a dropped one
            $table->unsignedTinyInteger('grade');                // 0-3, the rubric in docs/image-library/eval/RUBRIC.md
            $table->boolean('passed');                           // grade >= 2: worth a teacher's time. NOT approval.
            $table->string('kind', 24)->nullable();             // photograph | diagram | map | chart | apparatus_or_circuit | artwork | other
            $table->json('reasons')->nullable();                 // rubric codes, main reason first
            $table->json('labels_read')->nullable();             // printed labels the model transcribed
            $table->string('note', 255)->nullable();
            $table->string('model', 64)->nullable();             // the configured model name (an alias can move: keep what was asked)
            $table->string('prompt_version', 32);
            $table->string('outcome', 16)->default('checked');   // checked | stored | dropped
            $table->timestamps();

            $table->unique(['source_system', 'source_asset_id', 'topic_id', 'prompt_version'], 'uq_image_library_picture_checks_pair');
            $table->index(['topic_id', 'passed'], 'idx_image_library_picture_checks_topic');
            $table->index('asset_id', 'idx_image_library_picture_checks_asset');
        });
    }

    public function down(): void
    {
        // Forward-only: the repository blocks DROP TABLE and has no rollback path.
    }
};
