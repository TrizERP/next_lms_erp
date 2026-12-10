<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Makes "Calendar events" and "Attendance" selectable in Data ingestion (/import-data).
 *
 * The importer lists whatever import_table_fields holds with is_customized_table = 1, and
 * ImportApiController::SIMPLE_IMPORT_TABLES is what actually writes the rows. A table that
 * already has rows here is left alone, so a customised field list is never overwritten.
 */
return new class extends Migration {
    private const TABLES = [
        'calendar_events' => [
            'display' => 'Calendar events',
            'fields' => [
                ['syear', 'Academic year', 0],
                ['school_date', 'School date', 1],
                ['title', 'Title', 1],
                ['description', 'Description', 0],
                ['event_type', 'Event type', 1],
                ['standard', 'Standard', 0],
            ],
        ],
        'hrms_attendances' => [
            'display' => 'Staff attendance',
            'fields' => [
                ['user_id', 'User ID', 0],
                ['employee_no', 'Employee number', 0],
                ['day', 'Attendance date', 1],
                ['punchin_time', 'Punch-in time', 0],
                ['punchout_time', 'Punch-out time', 0],
            ],
        ],
        'attendance_student' => [
            'display' => 'Student attendance',
            'fields' => [
                ['syear', 'Academic year', 0],
                ['student_id', 'Student ID', 1],
                ['attendance_date', 'Attendance date', 1],
                ['attendance_code', 'Attendance code', 1],
                ['standard_id', 'Standard ID', 0],
                ['section_id', 'Section ID', 0],
                ['term_id', 'Term ID', 0],
                ['teacher_id', 'Teacher ID', 0],
                ['created_by', 'Created by', 0],
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $def) {
            if (DB::table('import_table_fields')->where('table_name', $table)->exists()) {
                continue;
            }
            foreach ($def['fields'] as [$field, $label, $required]) {
                DB::table('import_table_fields')->insert([
                    'table_name' => $table,
                    'display_table_name' => $def['display'],
                    'field' => $field,
                    'display_field' => $label,
                    'display_status' => 1,
                    'is_required' => $required,
                    'is_customized_table' => 1,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('import_table_fields')->whereIn('table_name', array_keys(self::TABLES))->delete();
    }
};
