<?php

namespace App\Mcp\Tools;

use App\Domain\AI\Support\AiAuditLogger;
use App\Mcp\AbstractMcpTool;
use App\Mcp\Concerns\RequiresAdministrator;
use App\Mcp\ConfirmableMcpToolInterface;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Keep an APPROVED requirement plan (acceptance criteria and tickets) in the institute's audit ledger.
 *
 * The requirement workflow service plans and a person approves; this is where that approved plan becomes a durable record
 * the school can read back (see orchestration.requirements). It stores a record in the existing `ai_audit_logs` and changes
 * nothing else: no ticket is created in any other system and no code is touched. Preview first, then a confirmed call, like
 * every other write tool. A plan is recorded once per task id.
 */
class OrchestrationRecordRequirementTool extends AbstractMcpTool implements ConfirmableMcpToolInterface
{
    use RequiresAdministrator;

    public const EVENT = 'requirement.plan.approved';

    private const TYPES = ['feature', 'bug', 'enhancement', 'tech_debt', 'task'];

    public function __construct(private readonly AiAuditLogger $audit)
    {
    }

    public function name(): string
    {
        return 'orchestration.record_requirement';
    }

    public function description(): string
    {
        return 'Record an approved requirement plan (the requirement, its acceptance criteria and its tickets) in this institute\'s '
            .'audit ledger so it can be read back later. Previews first and writes nothing; a confirmed call stores the record once '
            .'per task id. It does not create tickets elsewhere and does not start any work.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'task_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_\\-]+$', 'maxLength' => 64],
                'requirement' => ['type' => 'string', 'minLength' => 10, 'maxLength' => 8000],
                'acceptance_criteria' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'string', 'maxLength' => 500]],
                'tickets' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 40,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'maxLength' => 20],
                            'title' => ['type' => 'string', 'maxLength' => 200],
                            'description' => ['type' => 'string', 'maxLength' => 1000],
                            'type' => ['type' => 'string', 'enum' => self::TYPES],
                            'estimate_hours' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1000],
                            'depends_on' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 20], 'maxItems' => 20],
                        ],
                        'required' => ['id', 'title'],
                    ],
                ],
                'note' => ['type' => 'string', 'maxLength' => 500, 'description' => 'The approver\'s note.'],
            ],
            'required' => ['task_id', 'requirement', 'tickets'],
            'additionalProperties' => false,
        ];
    }

    protected function isReadOnly(): bool
    {
        return false;
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'approval', 'required_permission' => 'orchestration.record', 'requires_confirmation' => true];
    }

    protected function administratorOnlyMessage(): string
    {
        return 'Recording approved requirement plans is limited to school administrators, and your login is not one.';
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        return $this->preview($arguments, $context);
    }

    public function preview(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);
        $plan = $this->clean($arguments);

        return [
            'will_record' => ! $this->exists($plan['task_id'], $context->selectedInstituteId),
            'already_recorded' => $this->exists($plan['task_id'], $context->selectedInstituteId),
            'task_id' => $plan['task_id'],
            'tickets' => count($plan['tickets']),
            'total_estimate_hours' => array_sum(array_column($plan['tickets'], 'estimate_hours')),
            'note' => 'Confirming stores this plan in the audit ledger. It creates no ticket elsewhere and starts no work.',
        ];
    }

    public function executeConfirmed(array $arguments, McpRequestContext $context, array $confirmation): array
    {
        $this->authorize($context);

        $payload = is_array($confirmation['arguments'] ?? null) ? $confirmation['arguments'] : $arguments;
        $plan = $this->clean($payload);

        if ($this->exists($plan['task_id'], $context->selectedInstituteId)) {
            return ['recorded' => true, 'already_recorded' => true, 'task_id' => $plan['task_id']];
        }

        $id = $this->audit->record(self::EVENT, $context, [
            'actor_type' => 'user',
            'related_type' => 'requirement_plan',
            'message' => sprintf('Requirement plan %s approved (%d tickets).', $plan['task_id'], count($plan['tickets'])),
            'payload' => $plan,
        ]);

        if ($id === null) {
            throw new \RuntimeException('The plan could not be written to the audit ledger.');
        }

        return ['recorded' => true, 'already_recorded' => false, 'task_id' => $plan['task_id'], 'record_id' => $id];
    }

    /** @return array<string, mixed> */
    private function clean(array $a): array
    {
        $taskId = (string) ($a['task_id'] ?? '');
        $requirement = trim((string) ($a['requirement'] ?? ''));
        if (! preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $taskId)) {
            throw ValidationException::withMessages(['task_id' => ['Invalid task id.']]);
        }
        if (mb_strlen($requirement) < 10 || mb_strlen($requirement) > 8000) {
            throw ValidationException::withMessages(['requirement' => ['The requirement must be 10 to 8000 characters.']]);
        }

        $tickets = [];
        foreach (array_slice((array) ($a['tickets'] ?? []), 0, 40) as $t) {
            if (! is_array($t) || trim((string) ($t['id'] ?? '')) === '' || trim((string) ($t['title'] ?? '')) === '') {
                throw ValidationException::withMessages(['tickets' => ['Every ticket needs an id and a title.']]);
            }
            $type = (string) ($t['type'] ?? 'task');
            $tickets[] = [
                'id' => mb_substr((string) $t['id'], 0, 20),
                'title' => mb_substr((string) $t['title'], 0, 200),
                'description' => mb_substr((string) ($t['description'] ?? ''), 0, 1000),
                'type' => in_array($type, self::TYPES, true) ? $type : 'task',
                'estimate_hours' => max(0, min(1000, (float) ($t['estimate_hours'] ?? 0))),
                'depends_on' => array_values(array_map(static fn ($d) => mb_substr((string) $d, 0, 20), array_slice((array) ($t['depends_on'] ?? []), 0, 20))),
            ];
        }
        if ($tickets === []) {
            throw ValidationException::withMessages(['tickets' => ['At least one ticket is required.']]);
        }

        return [
            'task_id' => $taskId,
            'requirement' => $requirement,
            'acceptance_criteria' => array_values(array_map(static fn ($c) => mb_substr((string) $c, 0, 500), array_slice((array) ($a['acceptance_criteria'] ?? []), 0, 30))),
            'tickets' => $tickets,
            'note' => isset($a['note']) ? mb_substr((string) $a['note'], 0, 500) : null,
        ];
    }

    private function exists(string $taskId, int $institute): bool
    {
        if (! Schema::hasTable('ai_audit_logs')) {
            return false;
        }

        return DB::table('ai_audit_logs')
            ->where('event_type', self::EVENT)
            ->where('sub_institute_id', $institute)
            ->where('payload', 'like', '%"task_id":"'.$taskId.'"%')
            ->exists();
    }
}
