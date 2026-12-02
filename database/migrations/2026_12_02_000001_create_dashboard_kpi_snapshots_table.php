<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per dashboard figure per day, so a dashboard can say how a figure has moved since the day before.
 *
 * The figures on a dashboard are read live and keep no history; the Brain's findings are refreshed in place. Without a record
 * of what a figure was yesterday, "vs yesterday" can only be guessed. Written when a school-wide view is opened and by the nightly
 * `dashboards:snapshot`, one row per (school, year, dashboard, figure, day), overwritten within the day.
 *
 * Run with --path: a bare migrate on this estate would try to re-create tables that already exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dashboard_kpi_snapshots')) {
            return;
        }

        Schema::create('dashboard_kpi_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedInteger('syear')->default(0);
            $table->string('slug', 60);
            $table->string('kpi_key', 120);
            $table->string('label', 160);
            $table->decimal('value', 20, 2);
            $table->string('display', 60)->nullable();
            $table->string('format', 10)->default('count');
            $table->date('taken_on');
            $table->timestamps();

            $table->unique(['sub_institute_id', 'syear', 'slug', 'kpi_key', 'taken_on'], 'dashboard_kpi_snapshots_unique');
            $table->index(['sub_institute_id', 'slug', 'taken_on'], 'dashboard_kpi_snapshots_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_kpi_snapshots');
    }
};
