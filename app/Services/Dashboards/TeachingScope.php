<?php

namespace App\Services\Dashboards;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The classes a teacher teaches: the ones they are class teacher of plus every class on their timetable.
 *
 * Same rule the teacher's own dashboard uses (RoleWorkspaceApiController::teachingPairs), so "my classes" means one thing
 * everywhere. A teacher's module dashboard is built only from these.
 */
class TeachingScope
{
    /** @return array<int, array{0: int, 1: int}> (standard id, division id) pairs; empty when none can be found. */
    public function pairs(int $tenant, int $syear, int $userId): array
    {
        try {
            if (! Schema::hasTable('class_teacher') || ! Schema::hasTable('timetable')) {
                return [];
            }

            $scope = static fn ($q) => $q->where('sub_institute_id', $tenant)->where('syear', $syear)->where('teacher_id', $userId);

            $rows = $scope(DB::table('class_teacher'))->get(['standard_id', 'division_id'])
                ->concat($scope(DB::table('timetable'))->select('standard_id', 'division_id')->distinct()->get());
        } catch (Throwable) {
            return [];
        }

        return $rows
            ->filter(static fn ($r) => (int) $r->standard_id > 0 && (int) $r->division_id > 0)
            ->map(static fn ($r) => [(int) $r->standard_id, (int) $r->division_id])
            ->unique(static fn (array $p) => $p[0].'-'.$p[1])
            ->values()
            ->all();
    }
}
