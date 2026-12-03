<?php

namespace App\Services\Mcp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which teachers did their daily tasks, on a given day.
 *
 * Five yes/no checks per teacher: did they mark attendance, set homework, check
 * homework, answer a parent, and handle a leave request. The estate's own report builds
 * exactly these, and this reproduces its query rather than approximating it — the flags
 * are compared between screens and must not disagree.
 *
 * One thing the query does that is easy to lose and worth keeping: teachers are joined
 * through `timetable`, so only staff who actually have periods this year appear. A
 * teacher on leave for the year should not be listed as having failed to mark
 * attendance.
 */
class TeacherActivityService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function dailyReport(McpRequestContext $context, array $filters): array
    {
        foreach (['tbluser', 'tbluserprofilemaster', 'timetable'] as $table) {
            if (! Schema::hasTable($table)) {
                return ['count' => 0, 'teachers' => [], 'note' => 'The daily report tables are not present.'];
            }
        }

        $date = (string) ($filters['date'] ?? now()->toDateString());

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return ToolResult::failure(
                'teachers.daily_report',
                'A date in YYYY-MM-DD format is required.',
                'INVALID_DATE'
            );
        }

        $query = DB::table('tbluser as teacher')
            ->join('tbluserprofilemaster as profile', function ($join) {
                $join->on('profile.id', '=', 'teacher.user_profile_id')
                    ->where('profile.name', 'Teacher');
            })
            // Only teachers with periods this year — see the class docblock.
            ->join('timetable', function ($join) use ($context) {
                $join->on('timetable.teacher_id', '=', 'teacher.id')
                    ->where('timetable.syear', $context->academicYear);
            })
            ->select(
                'teacher.id as teacher_id',
                DB::raw("concat_ws(' ', teacher.first_name, teacher.middle_name, teacher.last_name) as teacher_name")
            )
            ->where('teacher.sub_institute_id', $context->selectedInstituteId)
            ->where('teacher.status', 1)
            ->groupBy('teacher.id', 'teacher.first_name', 'teacher.middle_name', 'teacher.last_name');

        if (! empty($filters['teacher_id'])) {
            $query->where('teacher.id', (int) $filters['teacher_id']);
        }

        $rows = $query->orderBy('teacher.first_name')->get();

        // WHO DID WHAT ON THIS DAY, read once per table.
        //
        // This used to ask, for every teacher, five correlated EXISTS subqueries over the largest tables in the school
        // (attendance_student, homework, parent_communication, leave_applications), each with `DATE(created_on) = ?` and an
        // unindexed `created_by`. `DATE(col)` stops an index being used and the per-teacher form scans the table once per
        // teacher, so one call took four minutes on a school of a few hundred teachers and stalled the whole assistant turn.
        // Here each table is read once, over the one day as a plain range, and the teachers are matched in memory.
        $start = $date.' 00:00:00';
        $end = date('Y-m-d', strtotime($date.' +1 day')).' 00:00:00';
        $tenant = $context->selectedInstituteId;

        $attendance = $this->doers('attendance_student', 'created_by', 'created_on', $start, $end, $tenant);
        $assigned = $this->doers('homework', 'created_by', 'created_on', $start, $end, $tenant);
        $checked = $this->doers('homework', 'created_by', 'submission_date', $start, $end, $tenant, static fn ($q) => $q->where('completion_status', 'Y'));
        $parents = $this->doers('parent_communication', 'reply_by', 'created_at', $start, $end, $tenant);
        $leave = $this->doers('leave_applications', 'reply', 'apply_date', $start, $end, $tenant);

        $teachers = $rows->map(static function ($row) use ($attendance, $assigned, $checked, $parents, $leave) {
            $id = (int) $row->teacher_id;
            $tasks = [
                'marked_attendance' => isset($attendance[$id]),
                'assigned_homework' => isset($assigned[$id]),
                'checked_homework' => isset($checked[$id]),
                'answered_parent' => isset($parents[$id]),
                'handled_leave' => isset($leave[$id]),
            ];

            return [
                'teacher_id' => $id,
                'teacher_name' => trim((string) $row->teacher_name),
                'tasks' => $tasks,
                'tasks_done' => count(array_filter($tasks)),
                'any_activity' => in_array(true, $tasks, true),
            ];
        })->all();

        $status = $filters['status'] ?? null;

        if ($status === 'active') {
            $teachers = array_values(array_filter($teachers, static fn (array $t) => $t['any_activity']));
        } elseif ($status === 'inactive') {
            $teachers = array_values(array_filter($teachers, static fn (array $t) => ! $t['any_activity']));
        }

        $teachers = array_slice($teachers, 0, min(max((int) ($filters['limit'] ?? 100), 1), 300));

        $active = count(array_filter($teachers, static fn (array $t) => $t['any_activity']));

        return [
            'date' => $date,
            'academic_year' => $context->academicYear,
            'count' => count($teachers),
            'with_activity' => $active,
            'without_activity' => count($teachers) - $active,
            'teachers' => $teachers,
            'note' => 'Only teachers with timetabled periods this academic year are included, so '
                . 'staff who do not teach are not reported as having missed anything. Each flag is '
                . 'whether the record exists for that date, not a judgement of quality.',
        ];
    }

    /**
     * The people (by id) who did something on a table within [start, end), read in a single query.
     *
     * A table the school does not have, or a column it lacks, is "nobody did it", the same as a day with no rows.
     *
     * @param callable(\Illuminate\Database\Query\Builder): mixed|null $extra
     * @return array<int, true> doer id => true
     */
    private function doers(string $table, string $doerColumn, string $dateColumn, string $start, string $end, int $tenant, ?callable $extra = null): array
    {
        try {
            if (! Schema::hasTable($table)) {
                return [];
            }

            $query = DB::table($table)->where('sub_institute_id', $tenant)->where($dateColumn, '>=', $start)->where($dateColumn, '<', $end)->whereNotNull($doerColumn);

            if ($extra !== null) {
                $extra($query);
            }

            return array_fill_keys(array_map('intval', $query->distinct()->pluck($doerColumn)->all()), true);
        } catch (\Throwable) {
            return [];
        }
    }
}
