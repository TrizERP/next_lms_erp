<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\AssignmentService;
use App\Domain\AI\DevPilot\Work\ExecutionRecorder;
use App\Domain\AI\DevPilot\Work\TaskGraphService;
use App\Domain\AI\DevPilot\Work\TaskStatus;
use App\Domain\AI\DevPilot\Work\TaskType;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Tasks, subtasks, dependencies, agent assignment and execution history. Running a task is not done here: the
 * requirement's workflow picks ready tasks up (`advance`), so there is exactly one path that starts an agent.
 */
class AutonomousDevTaskController extends AutonomousDevController
{
    public function __construct(
        DevPilotPolicy $policy,
        AdministratorCheck $adminCheck,
        private readonly TaskGraphService $tasks,
        private readonly AssignmentService $assignments,
        private readonly ExecutionRecorder $executions,
    ) {
        parent::__construct($policy, $adminCheck);
    }

    public function store(Request $request, string $requirement)
    {
        return $this->guarded($request, function ($scope) use ($request, $requirement) {
            $data = $request->validate($this->rules(true) + ['parent_task_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);
            $parent = isset($data['parent_task_id']) ? (int) $data['parent_task_id'] : null;
            unset($data['parent_task_id']);

            return ['Task created.', $this->tasks->createTask($scope, $this->id($requirement), $data, $parent), 201];
        });
    }

    public function show(Request $request, string $task)
    {
        return $this->guarded($request, function ($scope) use ($task) {
            $row = $this->tasks->find($scope, $this->id($task));

            return ['Task loaded.', $row->toArray() + [
                'depends_on' => $row->dependencies()->pluck('depends_on_task_id')->map(static fn ($i) => (int) $i)->all(),
                'subtasks' => $row->subtasks()->orderBy('sort_order')->orderBy('id')->get()->all(),
                'assignment' => $this->assignments->active($row),
                'open_execution' => $this->executions->open($row),
            ]];
        });
    }

    public function update(Request $request, string $task)
    {
        return $this->guarded($request, function ($scope) use ($request, $task) {
            return ['Task updated.', $this->tasks->update($scope, $this->id($task), $request->validate($this->rules(false)))];
        });
    }

    /** A manual status change: ready, pending, blocked or cancelled. The agents' own transitions are not available here. */
    public function status(Request $request, string $task)
    {
        return $this->guarded($request, function ($scope) use ($request, $task) {
            $data = $request->validate(['status' => ['required', Rule::in(array_map(static fn (TaskStatus $s) => $s->value, TaskStatus::cases()))]]);

            return ['Task status updated.', $this->tasks->transition($scope, $this->id($task), TaskStatus::from($data['status']))];
        });
    }

    public function addDependency(Request $request, string $task)
    {
        return $this->guarded($request, function ($scope) use ($request, $task) {
            $data = $request->validate(['depends_on_task_id' => ['required', 'integer', 'min:1']]);

            return ['Dependency added.', $this->tasks->addDependency($scope, $this->id($task), (int) $data['depends_on_task_id']), 201];
        });
    }

    public function removeDependency(Request $request, string $task, string $dependsOn)
    {
        return $this->guarded($request, function ($scope) use ($task, $dependsOn) {
            $this->tasks->removeDependency($scope, $this->id($task), $this->id($dependsOn));

            return ['Dependency removed.'];
        });
    }

    /** Assign an agent; without `agent_key` the default agent for the task's type. */
    public function assign(Request $request, string $task)
    {
        return $this->guarded($request, function ($scope) use ($request, $task) {
            $data = $request->validate(['agent_key' => ['nullable', 'string', 'max:100'], 'reason' => ['nullable', 'string', 'max:300']]);

            return ['Agent assigned.', $this->assignments->assign($scope, $this->id($task), $data['agent_key'] ?? null, 'user', $data['reason'] ?? null), 201];
        });
    }

    public function release(Request $request, string $task)
    {
        return $this->guarded($request, function ($scope) use ($task) {
            $this->assignments->release($scope, $this->id($task));

            return ['Agent released.'];
        });
    }

    public function executions(Request $request, string $task)
    {
        return $this->guarded($request, fn ($scope) => ['Execution history loaded.', $this->executions->forTask($scope, $this->id($task))->all()]);
    }

    /**
     * Shape rules only; the graph service checks types, paths, limits and sensitive files.
     *
     * @return array<string, array<int, mixed>>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:200'],
            'task_type' => $creating ? ['required', Rule::in(TaskType::values())] : ['prohibited'],   // a task keeps its type and so its agent role
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'priority' => ['sometimes', 'integer', 'between:1,4'],
            'priority_score' => ['sometimes', 'numeric', 'between:0,1000'],
            'estimate' => ['sometimes', 'nullable', 'string', 'max:40'],
            'implementation_steps' => ['sometimes', 'array', 'max:20'],
            'implementation_steps.*' => ['string', 'max:500'],
            'affected_files' => ['sometimes', 'array', 'max:50'],
            'affected_files.*' => ['string', 'max:300'],
            'requires_approval' => ['sometimes', 'boolean'],
            'story_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
