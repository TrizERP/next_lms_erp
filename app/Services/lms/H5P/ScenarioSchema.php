<?php

namespace App\Services\lms\H5P;

use Illuminate\Support\Facades\Schema;

/**
 * Whether the popup-hotspot migration (2026_12_10_100000) has been applied to this database.
 *
 * The code ships before the migration is run on a shared database, and the old scenario screens must keep
 * working in between. While this is false the controller behaves exactly as it did before the feature and
 * the studio endpoints answer 409 instead of failing on a missing column.
 */
class ScenarioSchema
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('h5p_scenario_point_blocks')
            && Schema::hasColumn('h5p_scenarios', 'mode')
            && Schema::hasColumn('h5p_scenario_points', 'x_pct');
    }

    /** For tests: forget what was learned, or pretend the schema is (not) there. */
    public static function forget(?bool $pretend = null): void
    {
        self::$ready = $pretend;
    }
}
