<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotCatalog;
use App\Models\AutonomousDev\DevAgentAssignment;
use App\Models\AutonomousDev\DevTask;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which registered agent does a task. An agent can be named explicitly or chosen from the task's type; either way it
 * must be a development agent registered for this institute, available, allowed for the caller's role, and of the role
 * the task needs (a testing agent never gets a coding task). One task has at most one active assignment.
 */
class AssignmentService
{
    private const ASSIGNABLE = [TaskStatus::Pending, TaskStatus::Ready, TaskStatus::Assigned, TaskStatus::Blocked, TaskStatus::Failed];

    public function __construct(private readonly TaskGraphService $tasks, private readonly AgentDirectory $agents)
    {
    }

    /**
     * @param  string|null  $agentKey  null: the default agent for the task's type
     * @param  string  $assignedBy  user | dev_manager
     */
    public function assign(McpRequestContext $scope, int $taskId, ?string $agentKey = null, string $assignedBy = 'user', ?string $reason = null): DevAgentAssignment
    {
        if (! in_array($assignedBy, ['user', 'dev_manager'], true)) {
            throw WorkException::invalid('assigned_by must be user or dev_manager.');
        }
        $task = $this->tasks->find($scope, $taskId);
        $status = TaskStatus::from($task->status);
        if (! in_array($status, self::ASSIGNABLE, true)) {
            throw WorkException::conflict("A {$status->value} task cannot be (re)assigned.");
        }
        if ($this->tasks->isContainer($task)) {
            throw WorkException::invalid('This task has subtasks; assign agents to the subtasks instead.');
        }

        $type = TaskType::from($task->task_type);
        $agentKey = $agentKey !== null && trim($agentKey) !== '' ? trim($agentKey) : $type->defaultAgentKey();
        $role = TaskType::roleOfAgent($agentKey);
        if ($role === null) {
            throw WorkException::invalid("{$agentKey} is not a development agent.");
        }
        if ($role !== $type->role()) {
            throw WorkException::invalid("{$agentKey} does the {$role} role and cannot take a {$type->value} task.");
        }

        $descriptor = $this->agents->find($agentKey, $task->sub_institute_id);
        if ($descriptor === null || $descriptor->domain !== DevPilotCatalog::DOMAIN) {
            throw WorkException::conflict("The agent {$agentKey} is not registered for this institute. Run ai:dev-pilot:register first.");
        }
        if (! $descriptor->available) {
            throw WorkException::conflict("The agent {$agentKey} is not available: " . ($descriptor->unavailableReason ?? 'unknown reason') . '.');
        }
        if (! $descriptor->permitsRole($scope->role)) {
            throw WorkException::forbidden("Your role may not assign work to {$agentKey}.");
        }

        return DB::transaction(function () use ($scope, $task, $agentKey, $role, $assignedBy, $reason): DevAgentAssignment {
            $current = $this->active($task);
            if ($current !== null && $current->agent_key === $agentKey) {
                // Same agent again (e.g. a retry after a failure): keep the assignment, but a ready task still moves on.
                if ($task->status === TaskStatus::Ready->value) {
                    $this->tasks->move($task, TaskStatus::Assigned);
                }

                return $current;
            }
            if ($current !== null) {
                $current->forceFill(['status' => 'reassigned', 'released_at' => now()])->save();
            }

            $assignment = DevAgentAssignment::create([
                'sub_institute_id' => $task->sub_institute_id,
                'task_id' => $task->id,
                'agent_key' => $agentKey,
                'agent_id' => $this->agentRowId($agentKey, $task->sub_institute_id),
                'role' => $role,
                'assigned_by' => $assignedBy,
                'assigned_by_user_id' => $scope->userId,
                'reason' => $reason === null ? null : mb_substr(trim($reason), 0, 300),
                'status' => 'active',
            ]);

            // Only a ready task becomes "assigned"; a pending or blocked one keeps waiting, now with an agent lined up.
            if ($task->status === TaskStatus::Ready->value) {
                $this->tasks->move($task, TaskStatus::Assigned);
            }

            return $assignment;
        });
    }

    public function release(McpRequestContext $scope, int $taskId): void
    {
        $task = $this->tasks->find($scope, $taskId);
        $current = $this->active($task);
        if ($current === null) {
            throw WorkException::notFound('An active assignment for this task');
        }
        if (in_array($task->status, [TaskStatus::Running->value, TaskStatus::AwaitingApproval->value], true)) {
            throw WorkException::conflict('The agent is working on this task; it cannot be released now.');
        }

        DB::transaction(function () use ($task, $current): void {
            $current->forceFill(['status' => 'released', 'released_at' => now()])->save();
            if ($task->status === TaskStatus::Assigned->value) {
                $this->tasks->move($task, TaskStatus::Ready);
            }
        });
    }

    public function active(DevTask $task): ?DevAgentAssignment
    {
        return DevAgentAssignment::forInstitute($task->sub_institute_id)->where('task_id', $task->id)->where('status', 'active')->latest('id')->first();
    }

    private function agentRowId(string $agentKey, int $subInstituteId): ?int
    {
        if (! Schema::hasTable('ai_agents')) {
            return null;
        }
        $id = DB::table('ai_agents')->where('agent_key', $agentKey)
            ->where(static fn ($q) => $q->where('sub_institute_id', $subInstituteId)->orWhereNull('sub_institute_id'))
            ->orderByRaw('sub_institute_id is null')   // the institute's own row wins over the global one
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
