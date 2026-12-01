<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds a "Recommendation" category next to New PAL's existing "Knowledge
 * Graph" tab (module_name='new-pal', confirmed live: level2_menu_id=531,
 * category_key='knowledge-graph' at sort_order 14, no 'recommendation' row
 * yet) — the same gap this task already closed for exam-assessment,
 * curriculum-planning and engagement.
 *
 * Deliberately points at the SAME backend as Teach/Learn's own
 * Recommendation tab (`/api/ai/pal/recommendation-intelligence`,
 * `PalRecommendationIntelligenceController`) rather than a new New-PAL-
 * specific engine: New PAL (`/pal/new/*`) is the content-extraction-
 * quality side of PAL (concept/misconception/assessment-bank coverage),
 * a different concern from "what should this learner do next" — there is
 * no separate New-PAL-specific recommendation signal to surface yet, so
 * this is a second Tree Strip door into the one real PAL recommendation
 * screen that already exists, not a second implementation of it.
 */
return new class extends Migration
{
    private const MODULE_NAME = 'new-pal';

    private const CATEGORY_KEY = 'recommendation';

    public function up(): void
    {
        if (! $this->ready()) {
            return;
        }

        $exists = DB::table('fees_menu_categories')
            ->where('module_name', self::MODULE_NAME)
            ->where('category_key', self::CATEGORY_KEY)
            ->exists();

        if ($exists) {
            return;
        }

        $knowledgeGraphRow = DB::table('fees_menu_categories')
            ->where('module_name', self::MODULE_NAME)
            ->where('category_key', 'knowledge-graph')
            ->first();

        if ($knowledgeGraphRow === null) {
            return;
        }

        $now = now();

        DB::table('fees_menu_categories')->insert([
            'module_name' => self::MODULE_NAME,
            'level2_menu_id' => $knowledgeGraphRow->level2_menu_id,
            'category_key' => self::CATEGORY_KEY,
            'label' => 'Recommendation',
            'description' => 'Graph-based KG recommendation intelligence for PAL.',
            'route' => '/modules/new-pal/recommendation',
            'sort_order' => (int) $knowledgeGraphRow->sort_order + 1,
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        if (! $this->ready()) {
            return;
        }

        DB::table('fees_menu_categories')
            ->where('module_name', self::MODULE_NAME)
            ->where('category_key', self::CATEGORY_KEY)
            ->delete();
    }

    private function ready(): bool
    {
        return Schema::hasTable('fees_menu_categories')
            && Schema::hasColumn('fees_menu_categories', 'module_name')
            && Schema::hasColumn('fees_menu_categories', 'level2_menu_id');
    }
};
