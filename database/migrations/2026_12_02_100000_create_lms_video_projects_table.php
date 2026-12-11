<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per chapter video project (Teacher Workspace > Video Generation). A project walks:
 *   plan_queued -> plan_ready -> plan_approved -> render_queued -> rendering -> ready -> published | unpublished
 * and may end in `failed` at either generation stage (the teacher can retry from the stage that failed).
 *
 * `plan` holds the scene plan (narration + on-screen text per scene) the teacher reviews and approves before any render
 * is paid for. `video_path` / `vtt_path` / `srt_path` / `poster_path` are paths on the video disk, never public URLs.
 *
 * Run on its own, by path, as every migration on this estate (shared database):
 *   php artisan migrate --path=database/migrations/2026_12_02_100000_create_lms_video_projects_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lms_video_projects', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('chapter_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedInteger('version_number')->default(1);

            $table->string('title', 255);
            $table->string('status', 24)->default('plan_queued');

            // The teacher's choices (VideoGenerationConfig on the screen), as sent.
            $table->json('config');
            // The scene plan: {title, summary, scenes:[{id,title,narration,on_screen,key_points[],visual,seconds}]}.
            $table->json('plan')->nullable();

            $table->unsignedSmallInteger('progress_percent')->nullable();
            $table->string('progress_stage', 120)->nullable();
            // A short, safe sentence for the screen; the full error is logged server-side only.
            $table->string('error_message', 500)->nullable();
            // The stage that failed (plan | render) so Retry goes back to the right place.
            $table->string('failed_stage', 16)->nullable();

            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedSmallInteger('scene_count')->nullable();

            $table->string('video_path', 500)->nullable();
            $table->string('vtt_path', 500)->nullable();
            $table->string('srt_path', 500)->nullable();
            $table->string('poster_path', 500)->nullable();

            $table->unsignedBigInteger('content_master_id')->nullable();

            $table->dateTime('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['sub_institute_id', 'chapter_id', 'created_at'], 'lms_video_projects_chapter_idx');
            $table->index(['status'], 'lms_video_projects_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lms_video_projects');
    }
};
