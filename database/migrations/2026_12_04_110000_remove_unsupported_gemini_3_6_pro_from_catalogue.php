<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `gemini-3.6-pro` was seeded in the model catalogue but the Gemini API does not serve it (it is absent from the model list of every key
 * checked on 2026-12-04), so it could only ever answer 404 when tried as a fallback. Nothing in ai_api_keys names it. Past usage rows keep the
 * id as history. config/ai.php `unsupported_gemini_models` already stops the client from trying it; this removes the row itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_models')) {
            return;
        }

        DB::table('ai_models')->where('provider', 'gemini')->where('model_id', 'gemini-3.6-pro')->delete();
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_models')
            || DB::table('ai_models')->where('provider', 'gemini')->where('model_id', 'gemini-3.6-pro')->exists()) {
            return;
        }

        DB::table('ai_models')->insert([
            'provider' => 'gemini',
            'model_id' => 'gemini-3.6-pro',
            'label' => 'Gemini 3.6 Pro',
            'max_output_tokens' => 8192,
            'sort_order' => 3,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
