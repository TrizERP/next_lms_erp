<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotCatalog;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\AgentDirectory;
use App\Domain\AI\DevPilot\Work\WorkflowContract;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;

/** What an orchestration engine needs to drive the workflow, and which of its agents are usable for this institute. */
class AutonomousDevContractController extends AutonomousDevController
{
    public function __construct(DevPilotPolicy $policy, AdministratorCheck $adminCheck, private readonly AgentDirectory $agents)
    {
        parent::__construct($policy, $adminCheck);
    }

    public function workflow(Request $request)
    {
        return $this->guarded($request, fn () => ['Workflow contract loaded.', WorkflowContract::describe((string) config('ai.route_prefix', 'api/ai'))]);
    }

    /** The six development agents, as the shared registry sees them for the caller's institute. */
    public function agents(Request $request)
    {
        return $this->guarded($request, function ($scope) {
            $rows = [];
            foreach (DevPilotCatalog::ROLES as $key => $role) {
                $d = $this->agents->find($key, $scope->selectedInstituteId);
                $rows[] = [
                    'agent_key' => $key,
                    'role' => $role,
                    'registered' => $d !== null,
                    'available' => $d?->available ?? false,
                    'name' => $d?->name,
                    'reason' => $d === null ? 'Not registered for this institute. Run ai:dev-pilot:register.' : $d->unavailableReason,
                ];
            }

            return ['Agents loaded.', $rows];
        });
    }
}
