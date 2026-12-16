<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\GitPublishService;
use App\Domain\AI\DevPilot\Work\LiveApplyService;
use App\Domain\AI\DevPilot\Work\MigrationApplyService;
use App\Domain\AI\DevPilot\Work\ModuleRequirementService;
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
        private readonly LiveApplyService $live,
        private readonly MigrationApplyService $migrations,
        private readonly ModuleRequirementService $moduleRequirements,
        private readonly GitPublishService $gitPublish,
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

    /** The files the sandbox changed, each with its diff against the live application and whether it may be applied. */
    public function liveChanges(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['Changes loaded.', $this->live->changes($scope, $this->id($requirement))]);
    }

    /** What committing the applied files to the administrator's git branch would do, per repository. Changes nothing. */
    public function publishPreview(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['Git plan loaded.', $this->gitPublish->preview($scope, $this->id($requirement))]);
    }

    /** Commits exactly the applied files to the current branch of each repository and pushes it. Off unless ai.dev_pilot.git_publish_enabled. */
    public function publish(Request $request, string $requirement)
    {
        return $this->guarded($request, function ($scope) use ($request, $requirement) {
            $request->validate(['confirm' => ['required', 'accepted'], 'repo' => ['nullable', 'in:backend,frontend']]);

            return ['The change was committed to your branch.', $this->gitPublish->publish($scope, $this->id($requirement), $request->input('repo'))];
        });
    }

    /** Writes the chosen files into the live application. Off unless ai.dev_pilot.live_apply_enabled. */
    public function applyLive(Request $request, string $requirement)
    {
        return $this->guarded($request, function ($scope) use ($request, $requirement) {
            $data = $request->validate(['files' => ['required', 'array', 'min:1', 'max:100'], 'files.*' => ['required', 'string', 'max:200']]);

            return ['The changes were written to the live application.', $this->live->apply($scope, $this->id($requirement), $data['files'])];
        });
    }

    /** Chooses a module (and an optional source module) and a description; builds the seed from the real module files and creates the requirement. */
    public function forModule(Request $request)
    {
        return $this->guarded($request, function ($scope) use ($request) {
            $data = $request->validate([
                'title' => ['required', 'string', 'max:200'],
                'body' => ['required', 'string', 'min:5', 'max:4000'],
                'target.module' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_\-]+$/'],
                'target.label' => ['nullable', 'string', 'max:120'],
                'target.href' => ['nullable', 'string', 'max:300'],
                'source.module' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9_\-]+$/'],
                'source.label' => ['nullable', 'string', 'max:120'],
                'source.href' => ['nullable', 'string', 'max:300'],
            ]);
            $source = ! empty($data['source']['module']) ? $data['source'] : null;

            return ['Requirement created from the module\'s real files.', $this->moduleRequirements->create($scope, $data['target'], $source, ['title' => $data['title'], 'body' => $data['body']]), 201];
        });
    }

    /** Migrations the agents wrote, each checked for being additive. */
    public function migrationsFor(Request $request, string $requirement)
    {
        return $this->guarded($request, fn ($scope) => ['Migrations loaded.', $this->migrations->migrations($scope, $this->id($requirement))]);
    }

    /** Runs the chosen migrations on the database. Off unless ai.dev_pilot.migrate_enabled. */
    public function applyMigrations(Request $request, string $requirement)
    {
        return $this->guarded($request, function ($scope) use ($request, $requirement) {
            $data = $request->validate(['files' => ['required', 'array', 'min:1', 'max:10'], 'files.*' => ['required', 'string', 'max:200'], 'confirm' => ['required', 'accepted']]);

            return ['The migration was run.', $this->migrations->apply($scope, $this->id($requirement), $data['files'])];
        });
    }
}
