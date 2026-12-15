<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Mcp\ConfirmableMcpToolInterface;
use App\Services\Mcp\AdmissionMcpService;
use App\Services\Mcp\McpRequestContext;

/**
 * Fill in what an admission is missing.
 *
 * This is the piece that was only ever in the frontend, and without it the admissions
 * conversation could report that four fields were missing and then do nothing about it.
 *
 * It writes to the enquiry and the registration, so it is confirmable: the first call returns what WOULD change (old value to new
 * value) and a token and writes nothing; only a second call carrying that token writes, and it writes exactly the values that were
 * previewed (the stored arguments), not whatever the second call sends. All the checks the old one-step write made (writable fields,
 * a real enquiry in this school and year, a registration where needed) run in the preview too.
 *
 * `read_only: false` keeps it out of the model planner's catalogue regardless, so it is
 * reachable only from the deterministic admissions route.
 */
class AdmissionsUpdateEnquiryTool extends AbstractMcpTool implements ConfirmableMcpToolInterface
{
    public function __construct(private readonly AdmissionMcpService $service)
    {
    }

    public function name(): string
    {
        return 'admissions.updateEnquiry';
    }

    public function description(): string
    {
        return 'Set the fields an admission needs before it can be confirmed — first name, last '
            . 'name, standard, division, quota, admission date, enrollment number. Only those '
            . 'fields can be written; anything else is rejected. Use it after '
            . 'admissions.validateConfirmation reports missing fields.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'enquiry_id' => ['type' => 'integer', 'minimum' => 1],
                'updates' => [
                    'type' => 'object',
                    'description' => 'Field name to value. Only the seven confirmation-required fields are accepted.',
                    'properties' => [
                        'first_name' => ['type' => 'string'],
                        'last_name' => ['type' => 'string'],
                        'admission_standard' => ['type' => 'string', 'description' => 'Standard id.'],
                        'admission_division' => ['type' => 'string', 'description' => 'Division id.'],
                        'student_quota' => ['type' => 'string'],
                        'admission_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
                        'enrollment_no' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            'required' => ['enquiry_id', 'updates'],
            'additionalProperties' => false,
        ];
    }

    protected function isReadOnly(): bool
    {
        return false;
    }

    protected function toolAnnotations(): array
    {
        return [
            'risk' => 'approval',
            'required_permission' => 'admission.confirm',
            'requires_confirmation' => true,
        ];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        // Never a write: a direct call is a preview.
        return $this->preview($arguments, $context);
    }

    public function preview(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->previewUpdateEnquiry($context, $arguments);
    }

    public function executeConfirmed(array $arguments, McpRequestContext $context, array $confirmation): array
    {
        $this->authorize($context);

        // The values that were shown and confirmed, from the stored token, not from this call.
        return $this->service->updateEnquiry($context, $confirmation['arguments'] ?? $arguments);
    }
}
