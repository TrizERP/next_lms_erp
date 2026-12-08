<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('content_master', 'video_data')) {
            return;
        }

        // Laravel has no longBlob(): binary() is a plain BLOB on MySQL/MariaDB (64 KB), far too small for an MP4. LONGBLOB (4 GB) needs raw SQL.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `content_master` ADD COLUMN `video_data` LONGBLOB NULL');

            return;
        }

        // SQLite (isolated tests) has a single untyped-size BLOB, so the portable builder call is already correct there.
        Schema::table('content_master', function (Blueprint $table) {
            $table->binary('video_data')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('content_master', 'video_data')) {
            return;
        }

        Schema::table('content_master', function (Blueprint $table) {
            $table->dropColumn('video_data');
        });
    }
};
