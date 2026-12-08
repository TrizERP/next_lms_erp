<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\RequirementToTaskWorkflow;
use App\Domain\AI\DevPilot\Work\WorkApprovalService;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;

/**
 * Everything waiting for a person, in one list: plan approvals, task approvals, and the sandbox's file, commit and pull
 * request gates (mirrored here by the workflow). Deciding is the administrator's; it does not run anything. Call the
 * requirement's `advance` afterwards to continue.
 */
class AutonomousDevApprovalController extends AutonomousDevController
{
    public function __construct(
        DevPilotPolicy $policy,
        AdministratorCheck $adminCheck,
        private readonly WorkApprovalService $approvals,
        private readonly RequirementToTaskWorkflow $workflow,
    ) {
        parent::__construct($policy, $adminCheck);
    }

    public function index(Request $request)
    {
        return $this->guarded($request, function ($scope) use ($request) {
            $filters = $request->validate([
                'status' => ['nullable', 'in:pending,approved,rejected'],
                'subject_type' => ['nullable', 'in:' . implode(',', WorkApprovalService::SUBJECTS)],
            ]);
            [$page, $per] = $this->paging($request);

            return ['Approvals loaded.', $this->page($this->approvals->list($scope, $filters, $per, $page))];
        });
    }

    public function show(Request $request, string $approval)
    {
        return $this->guarded($request, fn ($scope) => ['Approval loaded.', $this->approvals->find($scope, $this->id($approval))]);
    }

    public function decide(Request $request, string $approval)
    {
        return $this->guarded($request, function ($scope) use ($request, $approval) {
            $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:300']]);
            $row = $this->workflow->decide($scope, $this->id($approval), $data['decision'] === 'approve', $this->adminCheck->isAdministrator($scope), $data['note'] ?? null);

            return ['Decision recorded. Advance the requirement to continue.', $row];
        });
    }
}
