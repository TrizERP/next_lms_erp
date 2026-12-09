<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Intelligence API (v1 gateway), Phase 1: lets one usage row say which gateway call it belongs to.
 *
 * Additive and nullable on purpose. UsageTrackingModelClient, FallbackChainModelClient and the
 * orchestration writers keep inserting rows without these columns, and every existing reader still
 * works. The tenant is not added here: `sub_institute_id` already is the tenant.
 *
 * `ai_module` already means the AI CAPABILITY (generative_ai, recruitment_ai...), so the calling PRODUCT module (fees, pal, competency)
 * gets its own column, `product_module`.
 *
 * `endpoint` + `trace_id` answer "what did this one call cost, end to end"; `job_id` ties a row to an
 * asynchronous job once Phase 4 adds them; `task_type` is cost per kind of task.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_usage_events')) {
            return;
        }

        Schema::table('ai_usage_events', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_usage_events', 'endpoint')) {
                $table->string('endpoint', 32)->nullable()->after('source');
            }
            if (! Schema::hasColumn('ai_usage_events', 'trace_id')) {
                $table->string('trace_id', 64)->nullable()->after('endpoint');
            }
            if (! Schema::hasColumn('ai_usage_events', 'job_id')) {
                $table->string('job_id', 64)->nullable()->after('trace_id');
            }
            if (! Schema::hasColumn('ai_usage_events', 'task_type')) {
                $table->string('task_type', 64)->nullable()->after('job_id');
            }
            if (! Schema::hasColumn('ai_usage_events', 'product_module')) {
                $table->string('product_module', 64)->nullable()->after('task_type');
            }
        });

        Schema::table('ai_usage_events', function (Blueprint $table) {
            // Cost per tenant per endpoint over time, and "everything for this trace".
            if (! Schema::hasIndex('ai_usage_events', 'ai_usage_events_tenant_endpoint_idx')) {
                $table->index(['sub_institute_id', 'endpoint', 'created_at'], 'ai_usage_events_tenant_endpoint_idx');
            }
            if (! Schema::hasIndex('ai_usage_events', 'ai_usage_events_trace_idx')) {
                $table->index('trace_id', 'ai_usage_events_trace_idx');
            }
            if (! Schema::hasIndex('ai_usage_events', 'ai_usage_events_job_idx')) {
                $table->index('job_id', 'ai_usage_events_job_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_usage_events')) {
            return;
        }

        Schema::table('ai_usage_events', function (Blueprint $table) {
            foreach (['ai_usage_events_tenant_endpoint_idx', 'ai_usage_events_trace_idx', 'ai_usage_events_job_idx'] as $index) {
                if (Schema::hasIndex('ai_usage_events', $index)) {
                    $table->dropIndex($index);
                }
            }
        });

        Schema::table('ai_usage_events', function (Blueprint $table) {
            foreach (['product_module', 'task_type', 'job_id', 'trace_id', 'endpoint'] as $column) {
                if (Schema::hasColumn('ai_usage_events', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
