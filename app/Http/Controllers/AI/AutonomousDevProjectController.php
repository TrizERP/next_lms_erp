<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\ProjectService;
use App\Domain\AI\DevPilot\Work\RepositoryService;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;

/** Projects and their repositories. A repository is a seed folder the sandbox is built from; nothing is cloned. */
class AutonomousDevProjectController extends AutonomousDevController
{
    public function __construct(DevPilotPolicy $policy, AdministratorCheck $adminCheck, private readonly ProjectService $projects, private readonly RepositoryService $repositories)
    {
        parent::__construct($policy, $adminCheck);
    }

    public function index(Request $request)
    {
        return $this->guarded($request, function ($scope) use ($request) {
            $v = $request->validate(['status' => ['nullable', 'in:active,archived']]);
            [$page, $per] = $this->paging($request);

            return ['Projects loaded.', $this->page($this->projects->list($scope, $v['status'] ?? null, $per, $page))];
        });
    }

    public function store(Request $request)
    {
        return $this->guarded($request, function ($scope) use ($request) {
            $data = $request->validate([
                'project_key' => ['required', 'string', 'max:60'],
                'name' => ['required', 'string', 'max:150'],
                'description' => ['nullable', 'string', 'max:2000'],
                'settings' => ['nullable', 'array'],
            ]);

            return ['Project created.', $this->projects->create($scope, $data), 201];
        });
    }

    public function show(Request $request, string $project)
    {
        return $this->guarded($request, function ($scope) use ($project) {
            $row = $this->projects->find($scope, $this->id($project));

            return ['Project loaded.', $row->toArray() + ['repositories' => $this->repositories->forProject($scope, $row->id)->all()]];
        });
    }

    public function update(Request $request, string $project)
    {
        return $this->guarded($request, function ($scope) use ($request, $project) {
            $data = $request->validate([
                'name' => ['sometimes', 'string', 'max:150'],
                'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'settings' => ['sometimes', 'nullable', 'array'],
                'status' => ['sometimes', 'in:active,archived'],
                'default_repository_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ]);

            return ['Project updated.', $this->projects->update($scope, $this->id($project), $data)];
        });
    }

    public function destroy(Request $request, string $project)
    {
        return $this->guarded($request, function ($scope) use ($project) {
            $this->projects->delete($scope, $this->id($project));

            return ['Project deleted.'];
        });
    }

    public function repositories(Request $request, string $project)
    {
        return $this->guarded($request, fn ($scope) => ['Repositories loaded.', $this->repositories->forProject($scope, $this->id($project))->all()]);
    }

    public function storeRepository(Request $request, string $project)
    {
        return $this->guarded($request, function ($scope) use ($request, $project) {
            return ['Repository added.', $this->repositories->create($scope, $this->id($project), $this->repositoryInput($request, true)), 201];
        });
    }

    public function showRepository(Request $request, string $repository)
    {
        return $this->guarded($request, fn ($scope) => ['Repository loaded.', $this->repositories->find($scope, $this->id($repository))]);
    }

    public function updateRepository(Request $request, string $repository)
    {
        return $this->guarded($request, function ($scope) use ($request, $repository) {
            return ['Repository updated.', $this->repositories->update($scope, $this->id($repository), $this->repositoryInput($request, false))];
        });
    }

    /** @return array<string, mixed> shape only: the service checks the seed path, URL, branch and command */
    private function repositoryInput(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$required, 'string', 'max:150'],
            'provider' => ['sometimes', 'in:sandbox_seed,github'],
            'seed_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'remote_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'default_branch' => ['sometimes', 'string', 'max:100'],
            'stack' => ['sometimes', 'nullable', 'array', 'max:20'],
            'stack.*' => ['string', 'max:60'],
            'test_command' => ['sometimes', 'nullable', 'array', 'max:8'],
            'test_command.*' => ['string', 'max:200'],
        ]);
    }
}
