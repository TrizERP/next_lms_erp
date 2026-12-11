<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\RequirementService;
use App\Domain\AI\DevPilot\Work\RequirementToTaskWorkflow;
use App\Domain\AI\DevPilot\Work\TaskGraphService;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;

/**
 * Requirements and the requirement-to-task workflow: create one, start its analysis, answer the analyst, advance the
 * run after each decision, and read where it stands. `start` and `advance` run agents and can take minutes (bounded by
 * ai.dev_pilot.run_timeout); when they stop for a person they say so in `progress.phase`.
 */
class AutonomousDevRequirementController extends AutonomousDevController
{
    public function __construct(
        DevPilotPolicy $policy,
        AdministratorCheck $adminCheck,
        private readonly RequirementService $requirements,
        private readonly RequirementToTaskWorkflow $workflow,
        private readonly TaskGraphService $tasks,
    ) {
        parent::__construct($policy, $adminCheck);
    }

    public function index(Request $request)
    {
        return $this->guarded($request, function ($scope) use ($request) {
            $filters = $request->validate([
                'project_id' => ['nullable', 'integer', 'min:1'],
                'status' => ['nullable', 'string', 'max:32'],
            ]);
            [$page, $per] = $this->paging($request);

            return ['Requirements loaded.', $this->page($this->requirements->list($scope, $filters, $per, $page))];
        });
    }

    public function store(Request $request, string $project)
    {
        return $this->guarded($request, function ($scope) use ($request, $project) {
            $data = $request->validate([
                'title' => ['required', 'string', 'max:200'],
                'body' => ['required', 'string', 'min:5', 'max:4000'],
                'type' => ['sometimes', 'in:functional,technical'],
                'priority' => ['sometimes', 'integer', 'between:1,4'],
                'repository_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ]);

            return ['Requirement created.', $this->requirements->create($scope, $this->id($project), $data), 201];
        });
    }

    public function show(Request $request, string $requirement)
    {
        return $this->guarded($request, function ($scope) use ($requirement) {
            $row = $this->requirements->find($scope, $this->id($requirement));

            return ['Requirement loaded.', $row->toArray() + ['user_stories' => $row->stories()->orderBy('id')->get()->all()]];
        });
    }

    public function clarifications(Request $request, string $requirement)
    {
        return $this->guarded($request, function ($scope) use ($request, $requirement) {
            $data = $request->validate(['answers' => ['required', 'array', 'min:1', 'max:5'], 'answers.*' => ['required', 'string', 'max:1000']]);
            $this->requirements->answerClarifications($scope, $this->id($requirement), $data['answers']);

            return ['Answers recorded. Advance the requirement to continue the analysis.', $this->workflow->progress($scope, $this->id($requirement))];
        });
    }

    public function start(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['The analysis ran as far as it can without a person.', $this->workflow->start($scope, $this->id($requirement))]);
    }

    public function advance(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['The run continued as far as it can without a person.', $this->workflow->advance($scope, $this->id($requirement))]);
    }

    public function progress(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['Progress loaded.', $this->workflow->progress($scope, $this->id($requirement))]);
    }

    public function cancel(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['Requirement cancelled.', $this->workflow->cancel($scope, $this->id($requirement))]);
    }

    /** The requirement's tasks as a tree: each with its dependencies, its agent and its subtasks. */
    public function tasks(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['Tasks loaded.', $this->tasks->tree($scope, $this->id($requirement))]);
    }
}
