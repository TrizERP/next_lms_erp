<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autonomous Development: the work model the pilot agents act on.
 *
 * Until now a pilot run was one requirement string, one sandbox and one workflow run, with no record of the project,
 * repository or tasks it served. These tables give the Development Manager and Requirement Analyst agents something to
 * read and write: a project owns repositories and requirements; a requirement is analysed into user stories and tasks;
 * tasks nest (subtasks via `parent_task_id`), depend on each other, are assigned to registered agents, and every agent
 * attempt leaves an execution record. Approvals live here too, so "what is waiting for a person" is one query instead of
 * a walk over sandbox folders.
 *
 * Orchestration state stays where it is (`workflow_runs` / `workflow_steps`); rows here only point at it.
 * Every table is tenant-scoped by `sub_institute_id`, which the services always take from the authenticated scope.
 * Work records are soft-deleted, never hard-deleted, so the audit trail behind a change survives.
 *
 * Only creates tables, idempotently. Run it on its own:
 *
 *   php artisan migrate --path=database/migrations/2026_12_07_100000_create_autonomous_dev_tables.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dev_projects')) {
            Schema::create('dev_projects', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->string('project_key', 60);
                $table->string('name', 150);
                $table->text('description')->nullable();
                $table->string('status', 24)->default('active')->index();   // active | archived
                $table->unsignedBigInteger('default_repository_id')->nullable();
                $table->json('settings')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['sub_institute_id', 'project_key'], 'dev_projects_tenant_key_unique');
            });
        }

        if (! Schema::hasTable('dev_repositories')) {
            Schema::create('dev_repositories', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->unsignedBigInteger('project_id')->index();
                $table->string('name', 150);
                $table->string('provider', 24)->default('sandbox_seed');     // sandbox_seed | github
                $table->string('seed_path', 500)->nullable();                // must resolve inside ai.dev_pilot.seed_roots
                $table->string('remote_url', 500)->nullable();               // informational until remote cloning is allowed
                $table->string('default_branch', 100)->default('main');
                $table->json('stack')->nullable();
                $table->json('test_command')->nullable();
                $table->string('status', 24)->default('active')->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('dev_requirements')) {
            Schema::create('dev_requirements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('repository_id')->nullable()->index();
                $table->string('reference', 30);                              // REQ-2026-0001
                $table->string('title', 200);
                $table->text('body');
                $table->string('type', 24)->default('functional');            // functional | technical
                $table->unsignedTinyInteger('priority')->default(3);          // 1 highest .. 4 lowest
                $table->string('status', 32)->default('draft');
                $table->json('analysis')->nullable();
                $table->json('clarification_questions')->nullable();
                $table->json('clarification_answers')->nullable();
                $table->string('workflow_run_reference', 60)->nullable()->index();   // the latest orchestration run
                $table->string('workspace_key', 64)->nullable();                     // the sandbox every run of it works in
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['sub_institute_id', 'reference'], 'dev_requirements_tenant_ref_unique');
                $table->index(['sub_institute_id', 'project_id', 'status'], 'dev_requirements_project_status_idx');
            });
        }

        if (! Schema::hasTable('dev_user_stories')) {
            Schema::create('dev_user_stories', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->unsignedBigInteger('requirement_id')->index();
                $table->string('reference', 30);                              // US-1, local to the requirement
                $table->string('as_a', 200);
                $table->string('i_want', 500);
                $table->string('so_that', 500)->nullable();
                $table->json('acceptance_criteria')->nullable();              // [{given, when, then}]
                $table->unsignedTinyInteger('priority')->default(3);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('dev_tasks')) {
            Schema::create('dev_tasks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('requirement_id');
                $table->unsignedBigInteger('parent_task_id')->nullable()->index();
                $table->unsignedBigInteger('story_id')->nullable()->index();
                $table->string('reference', 30);                              // TSK-2026-0001
                $table->string('title', 200);
                $table->text('description')->nullable();
                $table->string('task_type', 24);                              // analysis | coding | testing | review | integration
                $table->unsignedTinyInteger('priority')->default(3);
                $table->decimal('priority_score', 8, 3)->default(0);
                $table->string('status', 32)->default('pending');
                $table->boolean('requires_approval')->default(false);
                $table->string('approval_status', 24)->nullable();            // pending | approved | rejected
                $table->string('blocked_reason', 300)->nullable();            // why the workflow parked it; cleared when it moves on
                $table->json('implementation_steps')->nullable();
                $table->json('affected_files')->nullable();
                $table->string('estimate', 40)->nullable();
                $table->string('workflow_run_reference', 60)->nullable()->index();
                $table->unsignedBigInteger('workflow_step_id')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['sub_institute_id', 'reference'], 'dev_tasks_tenant_ref_unique');
                $table->index(['sub_institute_id', 'requirement_id', 'status'], 'dev_tasks_requirement_status_idx');
                $table->index(['sub_institute_id', 'project_id', 'status'], 'dev_tasks_project_status_idx');
            });
        }

        if (! Schema::hasTable('dev_task_dependencies')) {
            Schema::create('dev_task_dependencies', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->unsignedBigInteger('task_id');
                $table->unsignedBigInteger('depends_on_task_id')->index();
                $table->string('type', 24)->default('finish_to_start');
                $table->timestamps();

                $table->unique(['task_id', 'depends_on_task_id'], 'dev_task_deps_pair_unique');
            });
        }

        if (! Schema::hasTable('dev_agent_assignments')) {
            Schema::create('dev_agent_assignments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->unsignedBigInteger('task_id');
                $table->string('agent_key', 100)->index();
                $table->unsignedBigInteger('agent_id')->nullable();           // ai_agents.id when the agent is a manifest row
                $table->string('role', 24);                                   // manager | analyst | coding | testing | review | integration
                $table->string('assigned_by', 24)->default('user');           // user | dev_manager
                $table->unsignedBigInteger('assigned_by_user_id')->nullable();
                $table->string('reason', 300)->nullable();
                $table->string('status', 24)->default('active');              // active | released | reassigned
                $table->timestamp('released_at')->nullable();
                $table->timestamps();

                $table->index(['task_id', 'status'], 'dev_assignments_task_status_idx');
            });
        }

        if (! Schema::hasTable('dev_execution_records')) {
            Schema::create('dev_execution_records', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->unsignedBigInteger('task_id')->index();
                $table->unsignedBigInteger('assignment_id')->nullable()->index();
                $table->string('agent_key', 100)->index();
                $table->string('run_reference', 60)->nullable()->index();
                $table->unsignedSmallInteger('attempt')->default(1);
                $table->string('status', 24)->default('running');             // running | completed | failed | awaiting_approval | cancelled
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->string('input_hash', 64)->nullable();
                $table->json('output')->nullable();                           // scrubbed of secrets before it is stored
                $table->string('error_code', 60)->nullable();
                $table->string('safe_error', 500)->nullable();
                $table->json('usage')->nullable();
                $table->string('workspace_key', 64)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('dev_approvals')) {
            Schema::create('dev_approvals', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->string('subject_type', 32);                           // requirement | task_plan | task | file_change | commit | pull_request
                $table->unsignedBigInteger('subject_id');
                $table->string('kind', 32);
                $table->string('status', 24)->default('pending');             // pending | approved | rejected
                $table->string('summary', 500);
                $table->json('details')->nullable();
                $table->string('requested_by_agent', 100)->nullable();
                $table->string('artifact_hash', 64)->nullable();
                $table->string('external_reference', 80)->nullable();         // the sandbox approval id, when mirrored
                $table->string('workspace_key', 64)->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->string('note', 300)->nullable();
                $table->timestamps();

                $table->index(['sub_institute_id', 'status'], 'dev_approvals_tenant_status_idx');
                $table->index(['subject_type', 'subject_id'], 'dev_approvals_subject_idx');
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'dev_approvals', 'dev_execution_records', 'dev_agent_assignments', 'dev_task_dependencies',
            'dev_tasks', 'dev_user_stories', 'dev_requirements', 'dev_repositories', 'dev_projects',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
