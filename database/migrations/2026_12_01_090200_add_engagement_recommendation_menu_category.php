<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds a "Recommendation" category next to Engagement's existing
 * "Knowledge Graph" tab, mirroring the Exam & Assessment / Curriculum
 * Planning migrations exactly: reuses the same level2_menu_id as this
 * module's own "knowledge-graph" row (read live, not hardcoded).
 */
return new class extends Migration
{
    private const MODULE_NAME = 'engagement';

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
            'description' => 'Graph-based KG recommendation intelligence for Engagement.',
            'route' => '/modules/engagement/recommendation',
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
