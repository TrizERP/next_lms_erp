<?php

namespace App\Services\Mcp;

use App\Http\Controllers\api\admissionRegistrationAPIController;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AdmissionMcpService
{
    private array $requiredFields = [
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'admission_standard' => 'Standard',
        'admission_division' => 'Division',
        'student_quota' => 'Quota',
        'admission_date' => 'Admission date',
        'enrollment_no' => 'Enrollment number',
    ];

    /**
     * Which table owns each required field.
     *
     * `validateConfirmation()` reads them through a join and cannot tell you where they
     * live; a write has to know. Keeping the map beside `$requiredFields` means adding a
     * required field forces you to say where it is written, rather than discovering at
     * runtime that it silently went nowhere.
     */
    private array $fieldOwners = [
        'first_name' => 'admission_enquiry',
        'last_name' => 'admission_enquiry',
        'admission_standard' => 'admission_enquiry',
        'admission_division' => 'admission_registration',
        'student_quota' => 'admission_registration',
        'admission_date' => 'admission_registration',
        'enrollment_no' => 'admission_registration',
    ];

    public function listEnquiries(McpRequestContext $context, array $filters): array
    {
        $rows = DB::table('admission_enquiry as ae')
            ->leftJoin('standard as s', function ($join) {
                $join->on('s.id', '=', 'ae.admission_standard')
                    ->on('s.sub_institute_id', '=', 'ae.sub_institute_id');
            })
            ->selectRaw("ae.id, ae.enquiry_no, ae.status, ae.followup_date, ae.mobile, ae.admission_standard, s.name as standard_name, CONCAT_WS(' ', ae.first_name, ae.middle_name, ae.last_name) as student_name")
            ->where('ae.sub_institute_id', $context->selectedInstituteId)
            ->where('ae.syear', $context->academicYear)
            ->when(!empty($filters['search_text']), function ($query) use ($filters) {
                $search = trim((string) $filters['search_text']);
                $query->where(function ($builder) use ($search) {
                    $builder->where('ae.enquiry_no', 'like', '%' . $search . '%')
                        ->orWhere('ae.mobile', 'like', '%' . $search . '%')
                        ->orWhereRaw("CONCAT_WS(' ', ae.first_name, ae.middle_name, ae.last_name) like ?", ['%' . $search . '%']);
                });
            })
            ->orderByDesc('ae.id')
            ->limit((int) ($filters['limit'] ?? 25))
            ->get()
            ->map(function ($row) {
                return [
                    'enquiry_id' => (int) $row->id,
                    'enquiry_no' => (string) $row->enquiry_no,
                    'student_name' => trim((string) $row->student_name),
                    'mobile' => $row->mobile,
                    'standard_id' => $row->admission_standard ? (int) $row->admission_standard : null,
                    'standard_name' => $row->standard_name,
                    'status' => $row->status ?: 'new',
                    'followup_date' => $row->followup_date,
                ];
            })
            ->filter(function ($row) use ($filters) {
                if (!empty($filters['only_pending'])) {
                    return !in_array(strtolower((string) $row['status']), ['approve', 'approved', 'converted', 'closed', 'cancel'], true);
                }
                return true;
            })
            ->values()
            ->all();

        return ToolResult::success(
            'admissions.listEnquiries',
            count($rows) > 0 ? 'Admission enquiries loaded successfully.' : 'No admission enquiries matched the current filters.',
            [
                'count' => count($rows),
                'enquiries' => $rows,
            ],
            [
                'conversationPatch' => [
                    'workflow' => 'admission_confirmation',
                    'currentStep' => 'awaiting_candidate_selection',
                    'candidateList' => $rows,
                    'selectedEntityType' => 'enquiry',
                    'workflowCompleted' => false,
                ],
            ]
        );
    }

    public function getEnquiryDetails(McpRequestContext $context, array $arguments): array
    {
        $enquiryId = (int) ($arguments['enquiry_id'] ?? 0);
        if ($enquiryId <= 0) {
            return ToolResult::failure('admissions.getEnquiryDetails', 'A valid enquiry is required.', 'MISSING_ENQUIRY_ID');
        }

        $record = DB::table('admission_enquiry as ae')
            ->leftJoin('admission_form as af', function ($join) use ($context) {
                $join->on('af.enquiry_id', '=', 'ae.id')
                    ->where('af.sub_institute_id', '=', $context->selectedInstituteId);
            })
            ->leftJoin('admission_registration as ar', function ($join) use ($context) {
                $join->on('ar.enquiry_id', '=', 'ae.id')
                    ->where('ar.sub_institute_id', '=', $context->selectedInstituteId);
            })
            ->leftJoin('standard as s', function ($join) {
                $join->on('s.id', '=', 'ae.admission_standard')
                    ->on('s.sub_institute_id', '=', 'ae.sub_institute_id');
            })
            ->leftJoin('division as d', function ($join) {
                $join->on('d.id', '=', 'ar.admission_division')
                    ->on('d.sub_institute_id', '=', 'ar.sub_institute_id');
            })
            ->leftJoin('student_quota as sq', function ($join) {
                $join->on('sq.id', '=', 'ar.student_quota')
                    ->on('sq.sub_institute_id', '=', 'ar.sub_institute_id');
            })
            ->selectRaw("ae.*, af.*, ar.*, ae.id as enquiry_id, ar.enquiry_id as registration_enquiry_id, CONCAT_WS(' ', ae.first_name, ae.middle_name, ae.last_name) as student_name, s.name as standard_name, d.name as division_name, sq.title as quota_name")
            ->where('ae.sub_institute_id', $context->selectedInstituteId)
            ->where('ae.syear', $context->academicYear)
            ->where('ae.id', $enquiryId)
            ->first();

        if (!$record) {
            return ToolResult::failure('admissions.getEnquiryDetails', 'Admission enquiry not found.', 'RECORD_NOT_FOUND');
        }

        $details = (array) $record;
        $validation = $this->validateConfirmation($context, ['enquiry_id' => $enquiryId]);

        return ToolResult::success(
            'admissions.getEnquiryDetails',
            'Admission enquiry details loaded successfully.',
            [
                'enquiry' => $this->presentAdmissionDetails($details),
                'validation' => $validation['data'],
            ],
            [
                'conversationPatch' => [
                    'workflow' => 'admission_confirmation',
                    'currentStep' => !empty($validation['data']['missing_fields']) ? 'collecting_missing_fields' : 'awaiting_confirmation',
                    'selectedEntityType' => 'enquiry',
                    'selectedEntityId' => $enquiryId,
                    'selectedCandidate' => $this->presentAdmissionDetails($details),
                    'requiredFields' => $validation['data']['missing_fields'] ?? [],
                    'workflowCompleted' => false,
                ],
            ]
        );
    }

    public function validateConfirmation(McpRequestContext $context, array $arguments): array
    {
        $enquiryId = (int) ($arguments['enquiry_id'] ?? 0);
        if ($enquiryId <= 0) {
            return ToolResult::failure('admissions.validateConfirmation', 'A valid enquiry is required.', 'MISSING_ENQUIRY_ID');
        }

        $record = DB::table('admission_enquiry as ae')
            ->leftJoin('admission_registration as ar', function ($join) use ($context) {
                $join->on('ar.enquiry_id', '=', 'ae.id')
                    ->where('ar.sub_institute_id', '=', $context->selectedInstituteId);
            })
            ->where('ae.sub_institute_id', $context->selectedInstituteId)
            ->where('ae.syear', $context->academicYear)
            ->where('ae.id', $enquiryId)
            ->selectRaw('ae.*, ar.*')
            ->first();

        if (!$record) {
            return ToolResult::failure('admissions.validateConfirmation', 'Admission enquiry not found.', 'RECORD_NOT_FOUND');
        }

        $details = (array) $record;
        $missingFields = [];
        foreach ($this->requiredFields as $field => $label) {
            $value = $details[$field] ?? null;
            if ($value === null || trim((string) $value) === '') {
                $missingFields[] = [
                    'field' => $field,
                    'label' => $label,
                ];
            }
        }

        $existingStudent = DB::table('tblstudent')
            ->where('sub_institute_id', $context->selectedInstituteId)
            ->where('admission_year', $context->academicYear)
            ->where('admission_id', $enquiryId)
            ->first();

        return ToolResult::success(
            'admissions.validateConfirmation',
            empty($missingFields)
                ? 'Admission is ready for confirmation.'
                : 'Admission is missing required fields.',
            [
                'ready' => empty($missingFields) && !$existingStudent,
                'already_confirmed' => (bool) $existingStudent,
                'missing_fields' => $missingFields,
                'allowed_actions' => [
                    'confirm' => empty($missingFields) && !$existingStudent,
                    'open_confirmation_page' => true,
                ],
            ],
            [
                'uiAction' => [
                    'type' => 'navigate',
                    'path' => '/admissions/confirmation',
                    'params' => ['enquiry_id' => $enquiryId],
                ],
            ]
        );
    }

    /**
     * Fill in the fields an admission is missing, and nothing else.
     *
     * The estate's own `admissionFormController::update()` writes some forty columns and
     * reads the session before it does, so it is reachable from a browser and from
     * nowhere else. Rather than reproduce it, this writes only the fields
     * `validateConfirmation()` names as required — seven columns across two tables.
     *
     * The narrow surface is the point, not a shortcut. This method exists to let a
     * conversation complete an admission, and the only fields a conversation should be
     * able to set are the ones that were blocking it. Anything outside that list is
     * rejected rather than ignored, so a caller is told its update did not happen.
     *
     * It does not create a registration row. An enquiry with no registration is at an
     * earlier stage of a real process, and inventing the record to make a chat reply
     * succeed would put the estate in a state its own screens never produce.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    /**
     * Show what an update WOULD change, and write nothing. The same checks as the write itself (writable fields, a real enquiry in this
     * school and year, a registration where one is needed), so a preview that passes is one the write will accept.
     *
     * @return array<string, mixed>
     */
    public function previewUpdateEnquiry(McpRequestContext $context, array $arguments): array
    {
        $plan = $this->planUpdateEnquiry($context, $arguments);

        if (isset($plan['failure'])) {
            return $plan['failure'];
        }

        $changes = [];

        foreach ($plan['clean'] as $field => $value) {
            $table = $this->fieldOwners[$field];
            $row = $table === 'admission_enquiry' ? $plan['enquiry'] : $plan['registration'];
            $changes[] = [
                'field' => $field,
                'label' => $this->requiredFields[$field],
                'from' => $row !== null && isset($row->{$field}) && $row->{$field} !== '' ? (string) $row->{$field} : null,
                'to' => $value,
            ];
        }

        return ToolResult::success(
            'admissions.updateEnquiry',
            sprintf('These %d change%s will be written to enquiry #%d once you confirm.', count($changes), count($changes) === 1 ? '' : 's', $plan['enquiry_id']),
            ['enquiry_id' => $plan['enquiry_id'], 'changes' => $changes],
            ['requiresConfirmation' => true]
        );
    }

    /**
     * Validate an update and work out where each value goes. Writes nothing.
     *
     * @return array{failure: array}|array{enquiry_id: int, clean: array<string, string>, byTable: array, enquiry: object, registration: ?object}
     */
    private function planUpdateEnquiry(McpRequestContext $context, array $arguments): array
    {
        $enquiryId = (int) ($arguments['enquiry_id'] ?? 0);
        $updates = is_array($arguments['updates'] ?? null) ? $arguments['updates'] : [];

        if ($enquiryId <= 0) {
            return ['failure' => ToolResult::failure('admissions.updateEnquiry', 'A valid enquiry is required.', 'MISSING_ENQUIRY_ID')];
        }

        $rejected = array_values(array_diff(array_keys($updates), array_keys($this->requiredFields)));

        if ($rejected !== []) {
            return ['failure' => ToolResult::failure(
                'admissions.updateEnquiry',
                'This tool may only set the fields required to confirm an admission.',
                'FIELD_NOT_WRITABLE',
                ['rejected_fields' => $rejected, 'writable_fields' => array_keys($this->requiredFields)]
            )];
        }

        $clean = [];

        foreach ($updates as $field => $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';

            if ($value !== '') {
                $clean[$field] = $value;
            }
        }

        if ($clean === []) {
            return ['failure' => ToolResult::failure(
                'admissions.updateEnquiry',
                'No values were supplied to set.',
                'NOTHING_TO_UPDATE'
            )];
        }

        $enquiry = DB::table('admission_enquiry')
            ->where('id', $enquiryId)
            ->where('sub_institute_id', $context->selectedInstituteId)
            ->where('syear', $context->academicYear)
            ->first();

        if (! $enquiry) {
            return ['failure' => ToolResult::failure('admissions.updateEnquiry', 'Admission enquiry not found.', 'RECORD_NOT_FOUND')];
        }

        $byTable = [];

        foreach ($clean as $field => $value) {
            $byTable[$this->fieldOwners[$field]][$field] = $value;
        }

        $registration = DB::table('admission_registration')
            ->where('enquiry_id', $enquiryId)
            ->where('sub_institute_id', $context->selectedInstituteId)
            ->first();

        if (isset($byTable['admission_registration']) && ! $registration) {
            return ['failure' => ToolResult::failure(
                'admissions.updateEnquiry',
                'This enquiry has no registration record yet, so those fields cannot be set. '
                . 'Register the applicant first.',
                'NOT_REGISTERED',
                ['fields_needing_registration' => array_keys($byTable['admission_registration'])]
            )];
        }

        return ['enquiry_id' => $enquiryId, 'clean' => $clean, 'byTable' => $byTable, 'enquiry' => $enquiry, 'registration' => $registration];
    }

    /** The write itself. Reached only through the tool's confirmation gate (see AdmissionsUpdateEnquiryTool). */
    public function updateEnquiry(McpRequestContext $context, array $arguments): array
    {
        $plan = $this->planUpdateEnquiry($context, $arguments);

        if (isset($plan['failure'])) {
            return $plan['failure'];
        }

        ['enquiry_id' => $enquiryId, 'byTable' => $byTable] = $plan;

        $applied = [];

        DB::transaction(function () use ($byTable, $enquiryId, $context, &$applied) {
            if (isset($byTable['admission_enquiry'])) {
                DB::table('admission_enquiry')
                    ->where('id', $enquiryId)
                    ->where('sub_institute_id', $context->selectedInstituteId)
                    ->update($byTable['admission_enquiry']);

                $applied += $byTable['admission_enquiry'];
            }

            if (isset($byTable['admission_registration'])) {
                DB::table('admission_registration')
                    ->where('enquiry_id', $enquiryId)
                    ->where('sub_institute_id', $context->selectedInstituteId)
                    ->update($byTable['admission_registration']);

                $applied += $byTable['admission_registration'];
            }
        });

        // `record()` defaults the actor from the session, which an MCP call does not
        // have — so the tenant and actor are passed explicitly. They win over the
        // defaults, and without them this write would be attributed to nobody.
        AuditLog::record([
            'module' => 'mcp',
            'action' => 'admission_update_enquiry',
            'entity_type' => 'admission_enquiry',
            'entity_id' => $enquiryId,
            'sub_institute_id' => $context->selectedInstituteId,
            'actor_id' => $context->userId,
            'new_values' => [
                'enquiry_id' => $enquiryId,
                'updated_fields' => $applied,
                'academic_year' => $context->academicYear,
            ],
        ]);

        // Re-validate rather than assume: the caller's real question is "can it be
        // confirmed now?", and answering that from the database is the only honest way.
        $validation = $this->validateConfirmation($context, ['enquiry_id' => $enquiryId]);
        $stillMissing = $validation['data']['missing_fields'] ?? [];

        return ToolResult::success(
            'admissions.updateEnquiry',
            $stillMissing === []
                ? 'Details updated. This admission is now ready to confirm.'
                : sprintf(
                    'Details updated. %d required field%s still missing.',
                    count($stillMissing),
                    count($stillMissing) === 1 ? ' is' : 's are'
                ),
            [
                'enquiry_id' => $enquiryId,
                'updated_fields' => array_keys($applied),
                'missing_fields' => $stillMissing,
                'ready' => $validation['data']['ready'] ?? false,
            ]
        );
    }

    public function previewConfirm(McpRequestContext $context, array $arguments): array
    {
        $validation = $this->validateConfirmation($context, $arguments);
        if (($validation['success'] ?? false) !== true) {
            return $validation;
        }

        if (!empty($validation['data']['already_confirmed'])) {
            return ToolResult::failure(
                'admissions.confirm',
                'This admission is already confirmed.',
                'ALREADY_CONFIRMED',
                [],
                [
                    'uiAction' => [
                        'type' => 'navigate',
                        'path' => '/admissions/confirmation',
                        'params' => ['enquiry_id' => (int) ($arguments['enquiry_id'] ?? 0)],
                    ],
                    'requiresConfirmation' => false,
                ]
            );
        }

        if (!empty($validation['data']['missing_fields'])) {
            return ToolResult::failure(
                'admissions.confirm',
                'Admission cannot be confirmed because required fields are missing.',
                'MISSING_REQUIRED_FIELDS',
                ['missing_fields' => $validation['data']['missing_fields']],
                [
                    'uiAction' => [
                        'type' => 'navigate',
                        'path' => '/admissions/confirmation',
                        'params' => ['enquiry_id' => (int) ($arguments['enquiry_id'] ?? 0)],
                    ],
                    'requiresConfirmation' => false,
                ]
            );
        }

        return ToolResult::success(
            'admissions.confirm',
            'Admission confirmation is ready. Explicit confirmation is required to continue.',
            [
                'enquiry_id' => (int) ($arguments['enquiry_id'] ?? 0),
            ],
            [
                'requiresConfirmation' => true,
                'uiAction' => [
                    'type' => 'navigate',
                    'path' => '/admissions/confirmation',
                    'params' => ['enquiry_id' => (int) ($arguments['enquiry_id'] ?? 0)],
                ],
            ]
        );
    }

    public function confirm(McpRequestContext $context, array $arguments): array
    {
        $enquiryId = (int) ($arguments['enquiry_id'] ?? 0);
        $beforeStudent = DB::table('tblstudent')
            ->where('sub_institute_id', $context->selectedInstituteId)
            ->where('admission_year', $context->academicYear)
            ->where('admission_id', $enquiryId)
            ->first();

        if ($beforeStudent) {
            return ToolResult::failure('admissions.confirm', 'This admission is already confirmed.', 'ALREADY_CONFIRMED');
        }

        // Re-validate required fields immediately before the write. previewConfirm()
        // already checks this via validateConfirmation(), but executeConfirmed() calls
        // confirm() directly with the confirmation payload and does not guarantee a fresh
        // preview() just ran - the underlying enquiry/registration data could have changed
        // (or been incomplete all along) since the confirmation was issued. saveStudent()
        // itself only checks that the standard and quota exist, not that name/DOB/etc. are
        // present, so this closes that gap without touching the shared controller method.
        $record = DB::table('admission_enquiry as ae')
            ->leftJoin('admission_registration as ar', function ($join) use ($context) {
                $join->on('ar.enquiry_id', '=', 'ae.id')
                    ->where('ar.sub_institute_id', '=', $context->selectedInstituteId);
            })
            ->where('ae.sub_institute_id', $context->selectedInstituteId)
            ->where('ae.syear', $context->academicYear)
            ->where('ae.id', $enquiryId)
            ->selectRaw('ae.*, ar.*')
            ->first();

        if (!$record) {
            return ToolResult::failure('admissions.confirm', 'Admission enquiry not found.', 'RECORD_NOT_FOUND');
        }

        $validator = Validator::make((array) $record, array_fill_keys(array_keys($this->requiredFields), 'required'));
        if ($validator->fails()) {
            return ToolResult::failure(
                'admissions.confirm',
                'Admission cannot be confirmed because required fields are missing.',
                'MISSING_REQUIRED_FIELDS',
                ['missing_fields' => array_keys($validator->errors()->messages())]
            );
        }

        $controller = app(admissionRegistrationAPIController::class);
        $request = Request::create('/api/admission_student', 'POST', [
            'type' => 'API',
            'id' => $enquiryId,
            'sub_institute_id' => $context->selectedInstituteId,
            'syear' => $context->academicYear,
            'term_id' => $context->termId,
            'user_id' => $context->userId,
        ]);

        $response = $controller->saveStudent($request);
        $payload = json_decode($response->getContent(), true) ?: [];

        $student = DB::table('tblstudent as s')
            ->leftJoin('tblstudent_enrollment as se', function ($join) use ($context) {
                $join->on('se.student_id', '=', 's.id')
                    ->where('se.syear', '=', $context->academicYear)
                    ->where('se.sub_institute_id', '=', $context->selectedInstituteId)
                    ->whereNull('se.end_date');
            })
            ->leftJoin('standard as std', 'std.id', '=', 'se.standard_id')
            ->leftJoin('division as div', 'div.id', '=', 'se.section_id')
            ->selectRaw("s.id as student_id, s.enrollment_no, CONCAT_WS(' ', s.first_name, s.middle_name, s.last_name) as student_name, std.name as standard_name, div.name as division_name")
            ->where('s.sub_institute_id', $context->selectedInstituteId)
            ->where('s.admission_year', $context->academicYear)
            ->where('s.admission_id', $enquiryId)
            ->orderByDesc('s.id')
            ->first();

        if (!$student) {
            return ToolResult::failure('admissions.confirm', 'The backend did not confirm the admission.', 'BACKEND_CONFIRMATION_FAILED', ['backend' => $payload]);
        }

        AuditLog::record([
            'module' => 'mcp',
            'action' => 'admission_confirm',
            'entity_type' => 'tblstudent',
            'entity_id' => $student->student_id,
            'new_values' => [
                'enquiry_id' => $enquiryId,
                'student_id' => (int) $student->student_id,
                'student_name' => trim((string) $student->student_name),
                'enrollment_no' => $student->enrollment_no,
                'standard_name' => $student->standard_name,
                'division_name' => $student->division_name,
                'sub_institute_id' => $context->selectedInstituteId,
                'academic_year' => $context->academicYear,
            ],
        ]);

        return ToolResult::success(
            'admissions.confirm',
            trim((string) $student->student_name) . ' admission has been confirmed successfully.',
            [
                'student_id' => (int) $student->student_id,
                'student_name' => trim((string) $student->student_name),
                'admission_number' => $student->enrollment_no,
                'standard_name' => $student->standard_name,
                'division_name' => $student->division_name,
                'status' => 'Confirmed',
                'backend' => $payload,
            ],
            [
                'uiAction' => [
                    'type' => 'navigate',
                    'path' => '/admissions/confirmation',
                    'params' => ['student_id' => (int) $student->student_id],
                ],
                'conversationPatch' => [
                    'workflowCompleted' => true,
                    'pendingAction' => null,
                    'selectedEntityId' => $enquiryId,
                    'selectedCandidate' => [
                        'student_id' => (int) $student->student_id,
                        'student_name' => trim((string) $student->student_name),
                    ],
                ],
            ]
        );
    }

    private function presentAdmissionDetails(array $details): array
    {
        return [
            'enquiry_id' => (int) ($details['enquiry_id'] ?? $details['id'] ?? 0),
            'registration_enquiry_id' => isset($details['registration_enquiry_id']) ? (int) $details['registration_enquiry_id'] : null,
            'enquiry_no' => $details['enquiry_no'] ?? null,
            'student_name' => trim((string) ($details['student_name'] ?? '')),
            'mobile' => $details['mobile'] ?? null,
            'standard_id' => isset($details['admission_standard']) ? (int) $details['admission_standard'] : null,
            'standard_name' => $details['standard_name'] ?? null,
            'division_id' => isset($details['admission_division']) ? (int) $details['admission_division'] : null,
            'division_name' => $details['division_name'] ?? null,
            'quota_id' => isset($details['student_quota']) ? (int) $details['student_quota'] : null,
            'quota_name' => $details['quota_name'] ?? null,
            'admission_date' => $details['admission_date'] ?? null,
            'status' => $details['status'] ?? 'new',
        ];
    }
}
