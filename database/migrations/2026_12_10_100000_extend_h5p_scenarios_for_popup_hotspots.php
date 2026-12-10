<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scenario-based learning: popup hotspots with content/question blocks.
 *
 * ADDITIVE ONLY. Nothing here renames, retypes or drops a column, so the Blade UI, the mobile API,
 * PAL (config/pal_h5p.php binds h5p_scenarios / h5p_scenario_points by column name) and
 * H5PContentAdapter keep reading exactly what they read today.
 *
 *  - Existing rows get status = 'published', mode = 'exploration', coord_unit = 'px': they behave
 *    as before until a teacher re-saves them in the new studio (which converts positions to %).
 *  - Positions: x_pct / y_pct are the new source of truth (percent of the image, 4 decimals).
 *    position_x / position_y are NOT NULL, so they are still written (the percent, rounded) for rows
 *    saved by the new studio. An old reader would draw such a row at the wrong place; that is why
 *    coord_unit exists and why every reader that matters (this app) is switched to it.
 *  - Popup content lives in h5p_scenario_point_blocks. A point's legacy `description` is still its
 *    first info block when it has no blocks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('h5p_scenarios', function (Blueprint $table) {
            // Draft is what AI output and unfinished work are; learners only ever see 'published'.
            $table->string('status', 16)->default('published')->after('file_path');
            // exploration: free, retry-friendly. assessment: mandatory blocks, server-graded, attempt limit.
            $table->string('mode', 16)->default('exploration')->after('status');
            // 0 = unlimited attempts. Only read in assessment mode.
            $table->unsignedSmallInteger('max_attempts')->default(0)->after('mode');
            $table->unsignedTinyInteger('pass_percentage')->default(0)->after('max_attempts');
            $table->boolean('ai_generated')->default(false)->after('pass_percentage');
            // Natural size, recorded at upload so the stage can reserve its box before the image loads.
            $table->unsignedInteger('image_width')->nullable()->after('ai_generated');
            $table->unsignedInteger('image_height')->nullable()->after('image_width');
            $table->timestamp('published_at')->nullable()->after('image_height');
            $table->index(['sub_institute_id', 'chapter_id', 'status'], 'h5p_scenarios_tenant_chapter_status_idx');
        });

        Schema::table('h5p_scenario_points', function (Blueprint $table) {
            $table->decimal('x_pct', 8, 4)->nullable()->after('position_y');
            $table->decimal('y_pct', 8, 4)->nullable()->after('x_pct');
            // 'px' = legacy pixel coordinates in position_x/y; 'pct' = x_pct/y_pct are authoritative.
            $table->string('coord_unit', 8)->default('px')->after('y_pct');
            $table->unsignedInteger('sort_order')->default(0)->after('coord_unit');
            $table->index('scenario_id', 'h5p_scenario_points_scenario_idx');
        });

        Schema::create('h5p_scenario_point_blocks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('point_id');
            $table->unsignedBigInteger('scenario_id');
            $table->unsignedInteger('sort_order')->default(0);

            // info | image | audio | video | multiple_choice | true_false | fill_blanks | drag_words | match_pairs
            $table->string('block_type', 24);
            $table->string('title', 160)->nullable();
            // info: sanitised HTML. Question kinds: the same shapes as h5p_video_interactions.
            $table->mediumText('question')->nullable();
            $table->text('options')->nullable();
            // varchar(255) like h5p_video_interactions so InteractiveVideoContent's size rule applies unchanged.
            $table->string('correct_answer')->nullable();
            // Uploaded file URL, or a normalised YouTube embed URL.
            $table->text('media_url')->nullable();
            $table->string('media_alt', 255)->nullable();
            $table->string('caption', 255)->nullable();
            $table->text('hint')->nullable();
            $table->text('feedback_correct')->nullable();
            $table->text('feedback_incorrect')->nullable();
            // Completion rule: the hotspot is done when every required block is satisfied.
            $table->boolean('is_required')->default(true);

            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('updated_by')->nullable();
            $table->bigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['point_id', 'sort_order'], 'h5p_scenario_blocks_point_order_idx');
            $table->index('scenario_id', 'h5p_scenario_blocks_scenario_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('h5p_scenario_point_blocks');
        Schema::table('h5p_scenario_points', function (Blueprint $table) {
            $table->dropIndex('h5p_scenario_points_scenario_idx');
            $table->dropColumn(['x_pct', 'y_pct', 'coord_unit', 'sort_order']);
        });
        Schema::table('h5p_scenarios', function (Blueprint $table) {
            $table->dropIndex('h5p_scenarios_tenant_chapter_status_idx');
            $table->dropColumn(['status', 'mode', 'max_attempts', 'pass_percentage', 'ai_generated', 'image_width', 'image_height', 'published_at']);
        });
    }
};
