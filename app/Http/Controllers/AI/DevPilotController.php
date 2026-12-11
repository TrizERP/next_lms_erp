<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\Approval\DevApprovalService;
use App\Domain\AI\DevPilot\Audit\DevAuditTrail;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\DevPilotWorkflow;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;
use Throwable;

/**
 * Autonomous Development pilot: start a sandboxed run, see what is waiting for approval, approve or reject it.
 *
 * Off unless `ai.dev_pilot.enabled`. Administrators only. The institute always comes from the authenticated scope; a
 * workspace can only be opened by the institute that created it. Resuming a run that stopped at an approval uses the
 * existing `POST /orchestration/runs/{ref}/resume`.
 */
class DevPilotController extends AiController
{
    public function __construct(
        private readonly DevPilotPolicy $policy,
        private readonly DevPilotWorkflow $workflow,
        private readonly DevApprovalService $approvals,
        private readonly AdministratorCheck $adminCheck,
    ) {
    }

    public function start(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if ($refusal = $this->refuse($scope)) {
                return $refusal;
            }
            $data = $request->validate(['requirement' => ['required', 'string', 'min:5', 'max:4000']]);

            @set_time_limit(600);
            $result = $this->workflow->start($data['requirement'], $scope);

            return $this->success('Autonomous development run finished or paused.', [
                'workspace' => $result['workspace'],
                'run' => $result['run'],
                'approvals' => $this->approvals->list($this->open($scope, $result['workspace'])),
            ]);
        } catch (SandboxViolation|\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function show(Request $request, string $workspace)
    {
        try {
            $scope = $this->scope($request);
            if ($refusal = $this->refuse($scope)) {
                return $refusal;
            }
            $ws = $this->open($scope, $workspace);

            return $this->success('Workspace loaded.', [
                'workspace' => $ws->runKey,
                'files' => $ws->tree(),
                'approvals' => $this->approvals->list($ws),
                'audit' => DevAuditTrail::read($ws->controlPath(), 100),
            ]);
        } catch (SandboxViolation $e) {
            return $this->failure($e->getMessage(), 404);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function decide(Request $request, string $workspace, string $approvalId)
    {
        try {
            $scope = $this->scope($request);
            if ($refusal = $this->refuse($scope)) {
                return $refusal;
            }
            $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:300']]);
            $ws = $this->open($scope, $workspace);

            $record = $this->approvals->decide($ws, $approvalId, $data['decision'] === 'approve', $scope, $this->adminCheck->isAdministrator($scope), $data['note'] ?? null);

            return $this->success('Decision recorded. Resume the run to continue.', ['approval' => $record]);
        } catch (SandboxViolation $e) {
            return $this->failure($e->getMessage(), 403);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    private function open($scope, string $workspace): SandboxWorkspace
    {
        return SandboxWorkspace::open($this->policy, (int) $scope->selectedInstituteId, $workspace);
    }

    private function refuse($scope)
    {
        if (! $this->policy->enabled()) {
            return $this->failure('Autonomous Development is switched off for this installation.', 409);
        }
        if ($scope->isStudent || ! $this->adminCheck->isAdministrator($scope)) {
            return $this->failure('Autonomous Development is for administrators only.', 403);
        }

        return null;
    }
}
