<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\CsvData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportApiController extends Controller
{
    /**
     * Tables imported by the generic row writer below: one plain insert per row, no
     * lookups into other tables beyond a student check. `key` is the natural key used to
     * find an existing row, so re-importing the same file does not create duplicates.
     */
    private const SIMPLE_IMPORT_TABLES = [
        'calendar_events' => [
            'columns' => ['syear', 'school_date', 'title', 'description', 'event_type', 'standard'],
            'required' => ['school_date', 'title', 'event_type'],
            'key' => ['syear', 'school_date', 'title'],
            'dates' => ['school_date'],
        ],
        'attendance_student' => [
            'columns' => ['syear', 'student_id', 'attendance_date', 'attendance_code', 'standard_id', 'section_id', 'term_id', 'teacher_id', 'created_by'],
            'required' => ['student_id', 'attendance_date', 'attendance_code'],
            'key' => ['syear', 'student_id', 'attendance_date'],
            'dates' => ['attendance_date'],
        ],
        // Staff attendance. A row identifies the user by user_id or, more usefully for a
        // spreadsheet, by employee_no; `requiredAny` means at least one of them.
        'hrms_attendances' => [
            'columns' => ['user_id', 'employee_no', 'day', 'punchin_time', 'punchout_time'],
            'required' => ['day'],
            'requiredAny' => ['user_id', 'employee_no'],
            'key' => ['user_id', 'day'],
            'dates' => ['day'],
        ],
    ];

    /**
     * Writes one row of a SIMPLE_IMPORT_TABLES import.
     *
     * sub_institute_id always comes from the session, never from the file: a file must
     * not be able to write into another school. Existing rows are left alone unless the
     * upload chose overwrite (is_skip = 2).
     *
     * @return array{status: string, reason: string} status is inserted|overwritten|skipped|failed;
     *         reason says why a row was not written and is empty otherwise.
     */
    private function importSimpleRow(string $table, array $row, ?int $isSkip, $subInstituteId, $syear): array
    {
        $cfg = self::SIMPLE_IMPORT_TABLES[$table];

        $values = [];
        foreach ($cfg['columns'] as $col) {
            if (isset($row[$col]) && trim((string) $row[$col]) !== '') {
                $values[$col] = trim((string) $row[$col]);
            }
        }
        foreach ($cfg['required'] as $col) {
            if (!isset($values[$col])) {
                return ['status' => 'failed', 'reason' => "Required value missing: {$col} is empty."];
            }
        }
        foreach ($cfg['dates'] as $col) {
            $date = $this->parseImportDate($values[$col]);
            if ($date === null) {
                return ['status' => 'failed', 'reason' => "Invalid date in {$col}: \"{$values[$col]}\". Use yyyy-mm-dd or dd-mm-yyyy."];
            }
            $values[$col] = $date;
        }
        if (in_array('syear', $cfg['columns'], true)) {
            $values['syear'] = $values['syear'] ?? $syear;
        }

        if ($table === 'calendar_events') {
            $values['event_type'] = strtolower($values['event_type']);
            if (!in_array($values['event_type'], ['event', 'holiday', 'vacation'], true)) {
                return ['status' => 'failed', 'reason' => "Invalid event_type \"{$values['event_type']}\". Use event, holiday or vacation."];
            }
            if (mb_strlen($values['title']) > 50) {
                return ['status' => 'failed', 'reason' => 'Title is longer than 50 characters.'];
            }
            if (mb_strlen($values['description'] ?? '') > 500) {
                return ['status' => 'failed', 'reason' => 'Description is longer than 500 characters.'];
            }
        } elseif ($table === 'hrms_attendances') {
            $user = DB::table('tbluser')->where('sub_institute_id', $subInstituteId);
            if (isset($values['user_id'])) {
                $user->where('id', $values['user_id']);
            } elseif (isset($values['employee_no'])) {
                $user->where('employee_no', $values['employee_no']);
            } else {
                return ['status' => 'failed', 'reason' => 'Required value missing: user_id and employee_no are both empty.'];
            }
            $found = $user->get(['id', 'employee_no']);
            if ($found->count() === 0) {
                $who = isset($values['user_id']) ? "User ID {$values['user_id']}" : "Employee number {$values['employee_no']}";
                return ['status' => 'failed', 'reason' => "{$who} was not found in this school."];
            }
            if ($found->count() > 1) {
                return ['status' => 'failed', 'reason' => "Employee number {$values['employee_no']} belongs to more than one user. Use user_id instead."];
            }
            $values['user_id'] = $found[0]->id;
            $values['employee_no'] = $found[0]->employee_no ?: ($values['employee_no'] ?? null);

            foreach (['punchin_time', 'punchout_time'] as $col) {
                if (isset($values[$col])) {
                    $parsed = $this->parsePunchTime($values[$col], $values['day']);
                    if ($parsed === null) {
                        return ['status' => 'failed', 'reason' => "Invalid time in {$col}: \"{$values[$col]}\". Use hh:mm or yyyy-mm-dd hh:mm."];
                    }
                    $values[$col] = $parsed;
                }
            }
            if (isset($values['punchin_time'], $values['punchout_time'])) {
                $seconds = strtotime($values['punchout_time']) - strtotime($values['punchin_time']);
                if ($seconds < 0) {
                    return ['status' => 'failed', 'reason' => 'Punch-out time is earlier than punch-in time.'];
                }
                $values['timestamp_diff'] = gmdate('H:i:s', min($seconds, 86399));
            }
        } elseif ($table === 'attendance_student') {
            $values['attendance_code'] = strtoupper($values['attendance_code']);
            $studentExists = DB::table('tblstudent')
                ->where('id', $values['student_id'])
                ->where('sub_institute_id', $subInstituteId)
                ->exists();
            if (!$studentExists) {
                return ['status' => 'failed', 'reason' => "Student ID {$values['student_id']} does not exist in this school."];
            }
            if (mb_strlen($values['attendance_code']) > 50) {
                return ['status' => 'failed', 'reason' => 'Attendance code is longer than 50 characters.'];
            }
        }

        $values['sub_institute_id'] = $subInstituteId;
        $key = array_intersect_key($values, array_flip(array_merge($cfg['key'], ['sub_institute_id'])));
        $existingQuery = DB::table($table)->where($key);
        if ($table === 'hrms_attendances') {
            $existingQuery->whereNull('deleted_at');
        }
        $existing = $existingQuery->first();

        if ($existing) {
            if ($isSkip !== 2) {
                return ['status' => 'skipped', 'reason' => 'Already exists for the same date, so it was left unchanged.'];
            }
            if (in_array($table, ['calendar_events', 'hrms_attendances'], true)) {
                $values['updated_at'] = now();
            }
            DB::table($table)->where('id', $existing->id)->update($values);
            return ['status' => 'overwritten', 'reason' => ''];
        }

        if ($table === 'hrms_attendances') {
            $values += [
                'status' => 1,
                'client_id' => session()->get('client_id') ?: 0,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table($table)->insert($values);
        return ['status' => 'inserted', 'reason' => ''];
    }

    /**
     * Punch time as Y-m-d H:i:s. A bare time (09:05, 9:05:30, or an Excel time fraction)
     * is placed on `$day`; a full date-time is used as given.
     */
    private function parsePunchTime(string $value, string $day): ?string
    {
        if (is_numeric($value)) {
            $number = (float) $value;
            if ($number >= 0 && $number < 1) {
                return $day . ' ' . gmdate('H:i:s', (int) round($number * 86400));
            }
            if ($number > 20000) {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($number)->format('Y-m-d H:i:s');
            }
            return null;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
            return sprintf('%s %02d:%02d:%02d', $day, $m[1], $m[2], $m[3] ?? 0);
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'd-m-Y H:i:s', 'd-m-Y H:i', 'd/m/Y H:i:s', 'd/m/Y H:i'] as $format) {
            $parsed = \DateTime::createFromFormat('!' . $format, $value);
            $errors = \DateTime::getLastErrors();
            if ($parsed && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    /** Accepts Y-m-d, d-m-Y, d/m/Y and Excel serial numbers; returns Y-m-d or null. */
    private function parseImportDate(string $value): ?string
    {
        if (is_numeric($value) && (float) $value > 20000) {
            return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y'] as $format) {
            $parsed = \DateTime::createFromFormat('!' . $format, $value);
            $errors = \DateTime::getLastErrors();
            if ($parsed && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed->format('Y-m-d');
            }
        }
        return null;
    }

    public function tables(Request $request)
    {
        $getTables = DB::table('import_table_fields')
            ->groupBy('table_name')
            ->orderBy('id')
            ->get(['table_name', 'display_table_name', 'is_customized_table']);

        return response()->json([
            'status' => '1',
            'message' => 'Tables fetched successfully.',
            'data' => $getTables,
        ]);
    }

    public function parse(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,xlsx',
            'tablename' => 'required',
        ]);

        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');

        $fileUrl = $request->file('csv_file');
        $filePath = 'import';
        $generateFileName = $sub_institute_id . "_" . $syear . "_" . rand('11111', '99999') . "." . $fileUrl->getClientOriginalExtension();
        $destinationFileUrl = $filePath . "/" . $generateFileName;
        $filePath = $filePath . "/";
        $fileUrl->move($filePath, $generateFileName);
        $extension = $fileUrl->getClientOriginalExtension();

        if ($extension == "xlsx") {
            $spreadsheet = IOFactory::load($destinationFileUrl);
            $worksheet = $spreadsheet->getActiveSheet();
            $fileHeader = $worksheet->toArray()[0];
        } else {
            $file = fopen($destinationFileUrl, "r");
            $fileHeader = fgetcsv($file, 0, ',');
            fclose($file);
        }

        $csv_header_fields = [];
        foreach ($fileHeader as $header) {
            $csv_header_fields[] = Str::slug($header, ",");
        }

        $fileDetails = [];

        if ($extension != 'xlsx') {
            $file = fopen($destinationFileUrl, "r");
            $headerSkipped = false;
            while (!feof($file)) {
                $rowData = fgetcsv($file, 0, ',');
                if (!$headerSkipped) {
                    $headerSkipped = true;
                    continue;
                }
                $fileDetails[] = $rowData;
            }
            fclose($file);
        } else {
            $fileDetails = $worksheet->toArray();
            array_shift($fileDetails);
        }

        if (!empty($fileDetails) && empty(end($fileDetails))) {
            array_pop($fileDetails);
        }

        $fileDetailsCleaned = array_map(function($row) {
            return array_map('utf8_encode', $row);
        }, $fileDetails);

        $fileDetailsjson = json_encode($fileDetailsCleaned);

        if (count($fileDetails) > 0) {
            $csv_data = $fileDetails[0];
            $csv_data_id = DB::table('csv_data')->insertGetId([
                'csv_filename' => $request->file('csv_file')->getClientOriginalName(),
                'csv_header' => $request->has('header'),
                'csv_data' => $fileDetailsjson ?? $csv_data,
                'created_at' => now(),
            ]);

            if ($request->tablename == 'tblstudent') {
                $table_fields = DB::table('import_table_fields')->select('display_field', 'field', 'is_required')->whereIn('table_name', [$request->tablename, 'tblstudent_enrollment'])->where('display_status', 1)->get();
            } else if ($request->tablename == 'fees_collect') {
                $table_fields = DB::table('import_table_fields')->select('display_field', 'field', 'is_required')->whereIn('table_name', [$request->tablename, 'fees_receipt'])->where('display_status', 1)->get();
            } else if ($request->tablename == 'result_marks') {
                $table_fields = DB::table('import_table_fields')->select('display_field', 'field', 'is_required')->whereIn('table_name', [$request->tablename, 'tblstudent', 'result_create_exam'])->where('display_status', 1)->get();
            } else {
                $table_fields = DB::table('import_table_fields')->select('display_field', 'field', 'is_required')->where([['display_status', 1], ['table_name', $request->tablename]])->get();
            }
            $table_name = $request->tablename;
        } else {
            return response()->json([
                'status' => '0',
                'message' => 'No data found in the uploaded file.',
            ]);
        }

        return response()->json([
            'status' => '1',
            'message' => 'File parsed successfully.',
            'data' => [
                'csv_header_fields' => $csv_header_fields,
                'csv_data' => array_slice($fileDetailsCleaned, 0, 10),
                'table_fields' => $table_fields,
                'table_name' => $table_name,
                'csv_data_id' => $csv_data_id,
                'total_rows' => count($fileDetailsCleaned),
            ],
        ]);
    }

    public function process(Request $request)
    {
        $request->validate([
            'table_name' => 'required',
            'csv_data_file_id' => 'required',
            'fields' => 'required|array',
        ]);

        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');
        $totalFailedRecordCount = 0;
        $totalFailedRecordArray = [];
        $totalOverwiteRecordCount = 0;
        $totalOverwiteRecordArray = [];
        $totalSkipRecordCount = 0;
        $totalSkipRecordArray = [];
        $totalInsertRecordCount = 0;
        $totalRecordCount = 0;
        $failedFields = [];
        $rowIssues = [];

        $data = DB::table('csv_data')->find($request->csv_data_file_id);
        if (!$data) {
            return response()->json([
                'status' => '0',
                'message' => 'CSV data not found. Please re-upload the file.',
            ]);
        }

        $match_fields = json_decode($data->match_fields, true);
        $csv_data = json_decode($data->csv_data, true);

        // Fail up front rather than rejecting every row one by one.
        if (isset(self::SIMPLE_IMPORT_TABLES[$request->table_name])) {
            $mapped = array_values(array_filter((array) $request->fields, fn ($f) => $f !== 0 && $f !== '0' && $f !== null && $f !== ''));
            $missing = array_values(array_diff(self::SIMPLE_IMPORT_TABLES[$request->table_name]['required'], $mapped));
            $anyOf = self::SIMPLE_IMPORT_TABLES[$request->table_name]['requiredAny'] ?? [];
            if ($anyOf && !array_intersect($anyOf, $mapped)) {
                $missing[] = implode(' or ', $anyOf);
            }
            if (!empty($missing)) {
                return response()->json([
                    'status' => '0',
                    'message' => 'Map these required fields before importing: ' . implode(', ', $missing) . '.',
                ]);
            }
        }

        if (is_array($csv_data)) {
            $totalRecordCount = count($csv_data);
            foreach ($csv_data as $rowKey => $row) {
                $finalData = $prepareData = [];
                if (is_array($request->fields)) {
                    foreach ($request->fields as $key => $field) {
                        if ($request->fields[$key] != 0) $prepareData[$request->fields[$key]] = $request->custom_text[$key] ?? $row[$key];
                        $finalData[] = $prepareData;
                    }
                }
                $condition = [];
                if (isset($match_fields) && isset($data->is_skip) && !empty($match_fields) && $data->is_skip !== null) {
                    if ($data->is_skip === 1) {
                        foreach ($match_fields as $field) {
                            if (!isset($prepareData[$field])) continue;
                            $condition[$field] = $prepareData[$field];
                        }
                    } else if ($data->is_skip === 2) {
                        foreach ($match_fields as $field) {
                            if (!isset($prepareData[$field])) continue;
                            $condition[$field] = $prepareData[$field];
                        }
                    }
                }
                $condition['sub_institute_id'] = session()->get('sub_institute_id');

                if (isset($prepareData['user_profile_id'])) {
                    $user_profile_id = DB::table('tbluserprofilemaster')->select('id')->where([['name', $prepareData['user_profile_id']], ['sub_institute_id', session()->get('sub_institute_id')]])->first();
                    if ($user_profile_id) $prepareData['user_profile_id'] = $user_profile_id->id;
                }

                if (isset(self::SIMPLE_IMPORT_TABLES[$request->table_name])) {
                    $outcome = $this->importSimpleRow(
                        $request->table_name,
                        $prepareData,
                        isset($data->is_skip) ? (int) $data->is_skip : null,
                        $sub_institute_id,
                        $syear
                    );
                    // Spreadsheet row = data index + 2 (1-based, and the header is row 1).
                    $sheetRow = $rowKey + 2;
                    if ($outcome['status'] === 'inserted') {
                        $totalInsertRecordCount++;
                    } elseif ($outcome['status'] === 'overwritten') {
                        $totalOverwiteRecordCount++;
                        $totalOverwiteRecordArray[] = $rowKey + 1;
                    } elseif ($outcome['status'] === 'skipped') {
                        $totalSkipRecordCount++;
                        $totalSkipRecordArray[] = $rowKey + 1;
                        $rowIssues[] = ['row' => $sheetRow, 'status' => 'skipped', 'reason' => $outcome['reason']];
                    } else {
                        $totalFailedRecordCount++;
                        $totalFailedRecordArray[] = $rowKey + 1;
                        $rowIssues[] = ['row' => $sheetRow, 'status' => 'failed', 'reason' => $outcome['reason']];
                    }
                    continue;
                }

                if ($request->table_name == 'tbluser') {
                    $prepareData['sub_institute_id'] = session()->get('sub_institute_id');
                    $found = false;
                    $tbluser = DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->first();
                    if (isset($data->is_skip) && $data->is_skip !== null) {
                        if ($data->is_skip == 1) {
                            if ($tbluser) {
                                $found = true;
                                $totalSkipRecordCount = $totalSkipRecordCount + 1;
                                $totalSkipRecordArray[] = $rowKey + 1;
                            }
                        } else if ($data->is_skip == 2) {
                            $found = true;
                            $overwriteFound = DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->first();
                            if ($overwriteFound) {
                                DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->update($prepareData);
                                $totalOverwiteRecordCount = $totalOverwiteRecordCount + 1;
                                $totalOverwiteRecordArray[] = $rowKey + 1;
                            }
                        }
                    }
                    if (!$found) {
                        DB::table($request->table_name)->insert($prepareData);
                        $totalInsertRecordCount = $totalInsertRecordCount + 1;
                    }
                }

                if ($request->table_name == 'result_personalize_marks') {
                    $prepareData['sub_institute_id'] = session()->get('sub_institute_id');
                    $found = false;
                    $tbluser = DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->first();
                    if (isset($data->is_skip) && $data->is_skip !== null) {
                        if ($data->is_skip == 1) {
                            if ($tbluser) {
                                $found = true;
                                $totalSkipRecordCount = $totalSkipRecordCount + 1;
                                $totalSkipRecordArray[] = $rowKey + 1;
                            }
                        } else if ($data->is_skip == 2) {
                            $found = true;
                            $overwriteFound = DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->first();
                            if ($overwriteFound) {
                                DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->update($prepareData);
                                $totalOverwiteRecordCount = $totalOverwiteRecordCount + 1;
                                $totalOverwiteRecordArray[] = $rowKey + 1;
                            }
                        }
                    }
                    if (!$found) {
                        DB::table($request->table_name)->insert($prepareData);
                        $totalInsertRecordCount = $totalInsertRecordCount + 1;
                    }
                }

                if ($request->table_name == 'fees_collect') {
                    $prepareData['sub_institute_id'] = session()->get('sub_institute_id');
                    $prepareData['created_by'] = session()->get('user_id');

                    $student_id = DB::table('tblstudent as t')
                        ->join('tblstudent_enrollment as te', function ($join) {
                            $join->on('te.student_id', '=', 't.id')
                                 ->where('te.syear', '=', session()->get('syear'));
                        })
                        ->join('standard as s', 's.id', '=', 'te.standard_id')
                        ->where([
                            ['t.enrollment_no', '=', $prepareData['enrollment_no']],
                            ['t.sub_institute_id', '=', session()->get('sub_institute_id')],
                            ['s.name', '=', $prepareData['standard_id']]
                        ])
                        ->select('t.id','te.standard_id')
                        ->first();

                    if ($student_id) {
                        $prepareData['standard_id'] = $student_id->standard_id;
                        $prepareData['student_id'] = $student_id->id;
                        unset($prepareData['enrollment_no'],$condition['enrollment_no'],$condition['standard_id']);
                        $fees_receipt_data = [];
                        $fees_receipt_data['STANDARD'] = $prepareData['standard_id'] ?? null;
                        $fees_receipt_data['SYEAR'] = (isset($prepareData['syear'])) ? $prepareData['syear'] : session()->get('syear');
                        $fees_receipt_data['SUB_INSTITUTE_ID'] = $prepareData['sub_institute_id'] = session()->get('sub_institute_id');
                        $found = false;
                        if (isset($data->is_skip) && $data->is_skip !== null) {
                            if ($data->is_skip == 1) {
                                $is_found = DB::table($request->table_name)->where([['student_id', $student_id->id], ['sub_institute_id', session()->get('sub_institute_id')]])->where('syear', $syear)->where('is_deleted','N')->where($condition)->first();
                                if ($is_found) {
                                    $found = true;
                                    $totalSkipRecordCount = $totalSkipRecordCount + 1;
                                    $totalSkipRecordArray[] = $rowKey + 1;
                                }
                            } else if ($data->is_skip == 2) {
                                $found = true;
                                $overwriteFound = DB::table($request->table_name)->where([['student_id', $student_id->id], ['sub_institute_id', session()->get('sub_institute_id')]])->where('syear', $syear)->where($condition)->first();
                                if ($overwriteFound) {
                                    DB::table($request->table_name)->where([['student_id', $student_id->id], ['sub_institute_id', session()->get('sub_institute_id')]])->where('syear', $syear)->where($condition)->update($prepareData);
                                    DB::table('fees_receipt')->where([['FEES_ID', $overwriteFound->id], ['sub_institute_id', session()->get('sub_institute_id')]])->update($fees_receipt_data);
                                    $totalOverwiteRecordCount = $totalOverwiteRecordCount + 1;
                                    $totalOverwiteRecordArray[] = $rowKey + 1;
                                }
                            }
                        }
                        if (!$found) {
                            $prepareData['created_date'] = now();
                            $fees_id = DB::table($request->table_name)->insertGetId($prepareData);
                            $fees_receipt_data['FEES_ID'] = $fees_id;
                            DB::table('fees_receipt')->insert($fees_receipt_data);
                            $totalInsertRecordCount = $totalInsertRecordCount + 1;
                        }
                    } else {
                        $totalFailedRecordCount = $totalFailedRecordCount + 1;
                        $totalFailedRecordArray[] = $rowKey + 1;
                    }
                }

                if ($request->table_name == 'tblstudent') {
                    $student_enroll_data = [];
                    $sub_institute_id = isset($prepareData['sub_institute_id']) ? $prepareData['sub_institute_id'] : session()->get('sub_institute_id');
                    if (isset($prepareData['grade_id'])) {
                        $grade_id = DB::table('academic_section')->select('id')->where([['title', $prepareData['grade_id']], ['sub_institute_id', $sub_institute_id]])->first();
                        if ($grade_id) $student_enroll_data['grade_id'] = $grade_id->id;
                    }
                    if (isset($prepareData['roll_no'])) {
                       $student_enroll_data['roll_no'] =  $prepareData['roll_no'];
                    }
                    if (isset($prepareData['standard_id'])) {
                        $standard_id = DB::table('standard')->select('id')->where([['name', $prepareData['standard_id']], ['sub_institute_id', $sub_institute_id]])->first();
                        if ($standard_id) $student_enroll_data['standard_id'] = $standard_id->id;
                    }
                    if (isset($prepareData['section_id'])) {
                        $section_id = DB::table('division')->select('id')->where([['name', $prepareData['section_id']], ['sub_institute_id', $sub_institute_id]])->first();
                        if ($section_id) $student_enroll_data['section_id'] = $section_id->id;
                    }
                    if (isset($prepareData['student_quota'])) {
                        $student_quota = DB::table('student_quota')->select('id')->where([['title', $prepareData['student_quota']], ['sub_institute_id', $sub_institute_id]])->first();
                        if ($student_quota) $student_enroll_data['student_quota'] = $student_quota->id;
                    }
                    if (isset($prepareData['house_id'])) {
                        $house_id = DB::table('house_master')->select('id')->where([['house_name', $prepareData['house_id']], ['sub_institute_id',$sub_institute_id]])->first();
                        if ($house_id) $student_enroll_data['house_id'] = $house_id->id;
                    }
                    $student_enroll_data['syear'] = $prepareData['syear'] ?? session()->get('syear');
                    $student_enroll_data['start_date'] = $prepareData['start_date'] ?? date('Y-m-d');
                    $student_enroll_data['adhar'] = $prepareData['adhar'] ?? 0;
                    unset($prepareData['student_id'], $prepareData['grade_id'], $prepareData['standard_id'], $prepareData['section_id'], $prepareData['student_quota'], $prepareData['house_id'], $prepareData['syear'], $prepareData['start_date'], $prepareData['term_id'], $prepareData['adhar'], $prepareData['roll_no']);

                    $student_enroll_data['sub_institute_id'] = $prepareData['sub_institute_id'] = $sub_institute_id;

                    $found = false;
                    $student_id = DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->first();
                    if($student_id){
                        $enroll_det = DB::table('tblstudent_enrollment')->where('student_id',$student_id->id)->where(['sub_institute_id'=> $sub_institute_id,'syear'=>session()->get('syear')])->first();
                    }
                    if (isset($data->is_skip) && $data->is_skip !== null) {
                        if ($data->is_skip == 1) {
                            if($student_id && !$enroll_det){
                                $found = true;
                                $student_enroll_data['student_id'] = $student_id->id;
                                DB::table('tblstudent_enrollment')->insert($student_enroll_data);
                                $totalInsertRecordCount = $totalInsertRecordCount + 1;
                            }
                                else if ($student_id) {
                                $found = true;
                                $totalSkipRecordCount = $totalSkipRecordCount + 1;
                                $totalSkipRecordArray[] = $rowKey + 1;
                            }
                        } else if ($data->is_skip == 2) {
                            if ($student_id) {
                                $found = true;
                                DB::table($request->table_name)->where($condition)->where('sub_institute_id', $sub_institute_id)->update($prepareData);
                                $student_enroll_data['student_id'] = $student_id->id;
                                DB::table('tblstudent_enrollment')->where('student_id', $student_id->id)->where('sub_institute_id', $sub_institute_id)->where('syear', $syear)->update($student_enroll_data);
                                $totalOverwiteRecordCount = $totalOverwiteRecordCount + 1;
                                $totalOverwiteRecordArray[] = $rowKey + 1;
                            }
                        }
                    }
                    if (!$found) {
                        $student_id = DB::table($request->table_name)->insertGetId($prepareData);
                        if ($student_id) $student_enroll_data['student_id'] = $student_id;
                        DB::table('tblstudent_enrollment')->insert($student_enroll_data);
                        $totalInsertRecordCount = $totalInsertRecordCount + 1;
                    }
                }

                if ($request->table_name == 'result_marks') {
                    $prepareData['sub_institute_id'] = session()->get('sub_institute_id');
                    $found = false;

                    $result_marks = DB::table("result_marks as rs")->join('result_create_exam as rce', 'rce.id', '=', 'rs.exam_id')->join('tblstudent as s', 's.id', '=', 'rs.student_id')->selectRaw('s.id as student_id,rce.id as exam_id,rs.points,rce.standard_id')->where(['rs.sub_institute_id' => $prepareData['sub_institute_id'], 'rce.title' => $prepareData['exam_id'], 'rce.standard_id' => $prepareData['standard_id'], 's.enrollment_no' => $prepareData['student_id']])->first();

                    if (!$result_marks) {
                        $new_record = DB::table('tblstudent as s')->join('result_create_exam as rce', 's.sub_institute_id', '=', 'rce.sub_institute_id')->selectRaw('s.id as student_id,rce.id as exam_id')->where(['s.sub_institute_id' => $prepareData['sub_institute_id'], 'rce.title' => $prepareData['exam_id'], 'rce.standard_id' => $prepareData['standard_id'], 's.enrollment_no' => $prepareData['student_id']])->groupBy('s.id')->first();

                        if ($new_record) {
                            DB::table($request->table_name)->insert([
                                "student_id" => $new_record->student_id,
                                "exam_id" => $new_record->exam_id,
                                "points" => $prepareData['points'] ?? 0,
                                "sub_institute_id" => $prepareData['sub_institute_id'],
                                "created_at" => now(),
                            ]);
                            $totalInsertRecordCount = $totalInsertRecordCount + 1;
                        }
                    } else {
                        $found = true;

                        if ($result_marks) {
                            DB::table($request->table_name)->where([
                                "student_id" => $result_marks->student_id,
                                "exam_id" => $result_marks->exam_id,
                                "sub_institute_id" => $prepareData['sub_institute_id'],
                            ])->update([
                                "student_id" => $result_marks->student_id,
                                "exam_id" => $result_marks->exam_id,
                                "points" => $prepareData['points'] ?? 0,
                                "sub_institute_id" => $prepareData['sub_institute_id'],
                                "updated_at" => now(),
                            ]);
                            $totalOverwiteRecordCount = $totalOverwiteRecordCount + 1;
                            $totalOverwiteRecordArray[] = $rowKey + 1;
                        }
                    }
                }
            }
        }

        $successCount = $totalRecordCount - $totalFailedRecordCount;

        return response()->json([
            'status' => '1',
            'message' => 'Import completed.',
            'data' => [
                'totalRecordCount' => $totalRecordCount,
                'totalFailedRecordCount' => $totalFailedRecordCount,
                'totalOverwiteRecordCount' => $totalOverwiteRecordCount,
                'totalInsertRecordCount' => $totalInsertRecordCount,
                'failedFields' => $failedFields,
                'totalSkipRecordCount' => $totalSkipRecordCount,
                'totalFailedRecordArray' => $totalFailedRecordArray,
                'totalOverwiteRecordArray' => $totalOverwiteRecordArray,
                'totalSkipRecordArray' => $totalSkipRecordArray,
                'successCount' => $successCount,
                'rowIssues' => $rowIssues,
            ],
        ]);
    }

    public function matchFields(Request $request)
    {
        if ($request->skip_val) {
            DB::table('csv_data')->where('id', $request->csv_file_id)->update(['is_skip' => $request->skip_val]);
        }
        if ($request->customize_is_checked) {
            DB::table('csv_data')->where('id', $request->csv_file_id)->update(['is_customize_checked' => $request->customize_is_checked]);
        }
        if ($request->csv_file_id && count($request->completeArr)) {
            $data = json_encode($request->completeArr);
            DB::table('csv_data')->where('id', $request->csv_file_id)->update(['match_fields' => $data]);
        }

        // Auto-match: the page sends the file's headers (already slugged, so "school_date"
        // arrives as "schooldate") and the table's fields; compare with punctuation removed.
        $normalise = fn ($s) => preg_replace('/[^a-z0-9]/', '', strtolower((string) $s));
        $matched = [];
        $usedFields = [];
        $unmatchedCsv = [];
        foreach ((array) $request->input('csv_header_fields', []) as $index => $header) {
            $hit = null;
            foreach ((array) $request->input('table_fields', []) as $tableField) {
                $field = $tableField['field'] ?? null;
                if (!$field || isset($usedFields[$field])) {
                    continue;
                }
                $needle = $normalise($header);
                if ($needle !== '' && ($needle === $normalise($field) || $needle === $normalise($tableField['display_field'] ?? ''))) {
                    $hit = $tableField;
                    break;
                }
            }
            if ($hit) {
                $usedFields[$hit['field']] = true;
                $matched[] = ['csv_index' => $index, 'field' => $hit['field'], 'display_field' => $hit['display_field'] ?? $hit['field']];
            } else {
                $unmatchedCsv[] = $index;
            }
        }

        return response()->json([
            'status' => '1',
            'message' => 'Fields updated.',
            'data' => [
                'matched_fields' => $matched,
                'unmatched_csv' => $unmatchedCsv,
            ],
        ]);
    }
}
