<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Mcp\Concerns\RequiresAdministrator;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The approved requirement plans recorded for the caller's institute, newest first. Read only. */
class OrchestrationRequirementsTool extends AbstractMcpTool
{
    use RequiresAdministrator;

    public function name(): string
    {
        return 'orchestration.requirements';
    }

    public function description(): string
    {
        return 'List the approved requirement plans recorded for this institute (newest first): task id, when it was approved, '
            .'who approved it, and its tickets with estimates and dependencies. Optionally one plan by task id. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'task_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_\\-]+$', 'maxLength' => 64],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'orchestration.read'];
    }

    protected function administratorOnlyMessage(): string
    {
        return 'Recorded requirement plans are limited to school administrators, and your login is not one.';
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        if (! Schema::hasTable('ai_audit_logs')) {
            return ['total' => 0, 'plans' => []];
        }

        $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));
        $query = DB::table('ai_audit_logs')
            ->where('event_type', OrchestrationRecordRequirementTool::EVENT)
            ->where('sub_institute_id', $context->selectedInstituteId)
            ->orderByDesc('id');

        if (isset($arguments['task_id']) && preg_match('/^[A-Za-z0-9_\-]+$/', (string) $arguments['task_id'])) {
            $query->where('payload', 'like', '%"task_id":"'.$arguments['task_id'].'"%');
        }

        $plans = [];
        foreach ($query->limit($limit)->get(['id', 'actor_id', 'created_at', 'payload']) as $row) {
            $p = json_decode((string) $row->payload, true) ?: [];
            $plans[] = [
                'record_id' => $row->id,
                'task_id' => $p['task_id'] ?? null,
                'approved_at' => $row->created_at,
                'approved_by' => $row->actor_id,
                'requirement' => $p['requirement'] ?? null,
                'note' => $p['note'] ?? null,
                'acceptance_criteria' => $p['acceptance_criteria'] ?? [],
                'tickets' => $p['tickets'] ?? [],
            ];
        }

        return ['total' => count($plans), 'plans' => $plans];
    }
}
