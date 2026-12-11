<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MODELS = ['gemini-flash-latest', 'gemini-3.6-flash'];

    public function up(): void
    {
        if (! Schema::hasTable('ai_models') || ! Schema::hasColumn('ai_models', 'max_output_tokens')) {
            return;
        }

        DB::table('ai_models')
            ->where('provider', 'gemini')
            ->whereIn('model_id', self::MODELS)
            ->update([
                'max_output_tokens' => 65536,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_models') || ! Schema::hasColumn('ai_models', 'max_output_tokens')) {
            return;
        }

        DB::table('ai_models')
            ->where('provider', 'gemini')
            ->whereIn('model_id', self::MODELS)
            ->where('max_output_tokens', 65536)
            ->update([
                'max_output_tokens' => 1466,
                'updated_at' => now(),
            ]);
    }
};
