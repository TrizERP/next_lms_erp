<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per AI generation (a study document or a presentation draft), from the moment it is queued to the moment it is
 * completed, failed or abandoned. It is the persistent record of what the queue, the heartbeat, the retry rules and the recovery
 * sweep each did to ONE generation; none of those keeps history of its own (the heartbeat and the unique lock live in the cache,
 * and a finished job's row leaves `jobs`).
 *
 * `run_id` is the identity of the generation and never changes: a retry, a recovery re-run and a redelivery of the same queued job
 * all keep it. A presentation draft already has such an id (its Course Presentation run, `r` + 12 hex); a document gets a ULID
 * when its job is created.
 *
 * What is NOT here, on purpose: prompts, model output, generated content, provider names, keys or any request payload. The error
 * columns hold a short, scrubbed summary only (App\Services\Queue\ErrorSummary).
 *
 * status: queued | running | retrying | completed | failed | abandoned.  completed and failed are final.
 *
 * Run on its own, by path, as every migration on this estate:
 *   php artisan migrate --path=database/migrations/2026_11_30_150000_create_ai_generation_runs_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_generation_runs')) {
            return;
        }

        Schema::create('ai_generation_runs', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->string('run_id', 64);
            // document | presentation
            $table->string('generation_type', 16);
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('chapter_id')->nullable();
            // The kind of document (revision_notes | remedial | activities); null for a presentation.
            $table->string('entity_kind', 40)->nullable();
            // The stored content_master row, set only once the result is really stored.
            $table->unsignedBigInteger('content_id')->nullable();

            $table->string('queue_connection', 32)->nullable();
            $table->string('queue', 64)->nullable();
            // The queue's own id for the job (`jobs.id`) and Laravel's payload uuid.
            $table->string('queue_job_id', 64)->nullable();
            $table->string('job_uuid', 64)->nullable();

            $table->string('status', 16)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);

            $table->dateTime('queued_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('failed_at')->nullable();
            // When the next attempt may start (a retry's backoff, or a recovered job being put back).
            $table->dateTime('retry_at')->nullable();

            // transient | transient_exhausted | permanent | exception | abandoned | abandoned_exhausted | not_persisted ...
            $table->string('error_kind', 32)->nullable();
            $table->string('last_error', 500)->nullable();

            $table->timestamps();

            $table->unique('run_id', 'ai_gen_runs_run_id_unique');
            $table->index(['sub_institute_id', 'status'], 'ai_gen_runs_tenant_status_idx');
            $table->index(['generation_type', 'status'], 'ai_gen_runs_type_status_idx');
            $table->index(['sub_institute_id', 'chapter_id', 'generation_type'], 'ai_gen_runs_chapter_idx');
            $table->index(['status', 'updated_at'], 'ai_gen_runs_status_updated_idx');
            $table->index('queued_at', 'ai_gen_runs_queued_idx');
            $table->index('queue_job_id', 'ai_gen_runs_job_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_generation_runs');
    }
};
