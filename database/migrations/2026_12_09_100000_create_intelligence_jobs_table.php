<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Intelligence API's job index (docs/intelligence-api/mapping.md section 4).
 *
 * Two engines run asynchronous work today, with two id spaces: `workflow_runs.id` (integer) for named workflows and
 * the orchestration queue's ticket (string) for goals. A product must see neither, so every job gets an opaque
 * `job_id` here that points at the engine's own reference. This table holds no result and no engine text: live
 * state is always read from the engine, and `status` is only the last status the gateway observed.
 *
 * `(sub_institute_id, product, idempotency_key)` is unique, which is what makes a retried POST /workflows return
 * the job it already started instead of starting a second one. `request_hash` lets a reused key with a DIFFERENT
 * body be told apart (409) from a genuine retry.
 *
 * Additive and reversible. Run it on its own with `--path`, never a bare `php artisan migrate` on the shared estate.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('intelligence_jobs')) {
            return;
        }

        Schema::create('intelligence_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('job_id', 40)->unique();
            // The tenant column every AI table here uses; for K-12 it is the institute id.
            $table->unsignedBigInteger('sub_institute_id');
            // The API's product name (k12, g2g, eb), not the engine's.
            $table->string('product', 16);
            $table->string('kind', 16);                 // workflow | generate
            $table->string('engine', 16);               // workflow | orchestration
            // workflow_runs.id as text, or the orchestration queue ticket. Null only while the job is being reserved.
            $table->string('engine_ref', 64)->nullable();
            $table->string('status', 24);               // queued|running|awaiting_approval|completed|failed|cancelled
            $table->string('workflow_key', 100)->nullable();
            $table->string('idempotency_key', 128)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->string('trace_id', 64);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['sub_institute_id', 'product', 'idempotency_key'], 'intelligence_jobs_idem_unique');
            $table->index(['sub_institute_id', 'product', 'created_at'], 'intelligence_jobs_tenant_idx');
            $table->index(['engine', 'engine_ref'], 'intelligence_jobs_engine_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intelligence_jobs');
    }
};
