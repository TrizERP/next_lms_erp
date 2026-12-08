<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Models\AutonomousDev\DevProject;
use App\Models\AutonomousDev\DevRepository;
use App\Models\AutonomousDev\DevRequirement;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Development projects: the top of the work model. Every read and write is confined to the caller's institute. */
class ProjectService
{
    private const STATUSES = ['active', 'archived'];

    /** @param array<string, mixed> $data */
    public function create(McpRequestContext $scope, array $data): DevProject
    {
        $institute = $this->institute($scope);
        $key = strtolower(trim((string) ($data['project_key'] ?? '')));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{1,59}$/', $key) !== 1) {
            throw WorkException::invalid('The project key must be 2-60 lowercase letters, digits, dashes or underscores.');
        }
        if (DevProject::withTrashed()->forInstitute($institute)->where('project_key', $key)->exists()) {
            throw WorkException::conflict("A project with the key {$key} already exists.");
        }

        return DevProject::create([
            'sub_institute_id' => $institute,
            'project_key' => $key,
            'name' => $this->name($data['name'] ?? null),
            'description' => $this->description($data['description'] ?? null),
            'status' => 'active',
            'settings' => $this->settings($data['settings'] ?? null),
            'created_by' => $scope->userId,
        ]);
    }

    /** @param array<string, mixed> $data */
    public function update(McpRequestContext $scope, int $projectId, array $data): DevProject
    {
        $project = $this->find($scope, $projectId);
        $changes = [];
        if (array_key_exists('name', $data)) {
            $changes['name'] = $this->name($data['name']);
        }
        if (array_key_exists('description', $data)) {
            $changes['description'] = $this->description($data['description']);
        }
        if (array_key_exists('settings', $data)) {
            $changes['settings'] = $this->settings($data['settings']);
        }
        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], self::STATUSES, true)) {
                throw WorkException::invalid('The project status must be active or archived.');
            }
            $changes['status'] = $data['status'];
        }
        if (array_key_exists('default_repository_id', $data)) {
            $repoId = $data['default_repository_id'] === null ? null : (int) $data['default_repository_id'];
            if ($repoId !== null && ! DevRepository::forInstitute($project->sub_institute_id)->where('project_id', $project->id)->whereKey($repoId)->exists()) {
                throw WorkException::invalid('The default repository must belong to this project.');
            }
            $changes['default_repository_id'] = $repoId;
        }

        $project->fill($changes)->save();

        return $project;
    }

    public function find(McpRequestContext $scope, int $projectId): DevProject
    {
        $project = DevProject::forInstitute($this->institute($scope))->find($projectId);
        if ($project === null) {
            throw WorkException::notFound('The project');
        }

        return $project;
    }

    public function list(McpRequestContext $scope, ?string $status = null, int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $q = DevProject::forInstitute($this->institute($scope))->orderBy('name');
        if ($status !== null && $status !== '') {
            $q->where('status', $status);
        }

        return $q->paginate(max(1, min(100, $perPage)), ['*'], 'page', max(1, $page));
    }

    /** Soft delete. Refused while any requirement of the project is still being worked on. */
    public function delete(McpRequestContext $scope, int $projectId): void
    {
        $project = $this->find($scope, $projectId);
        $busy = DevRequirement::forInstitute($project->sub_institute_id)->where('project_id', $project->id)
            ->whereIn('status', [RequirementStatus::Analysing->value, RequirementStatus::InProgress->value])->exists();
        if ($busy) {
            throw WorkException::conflict('This project has requirements in progress. Cancel or finish them first.');
        }
        $project->delete();
    }

    private function institute(McpRequestContext $scope): int
    {
        if ($scope->selectedInstituteId <= 0) {
            throw WorkException::forbidden('Select an institute first.');
        }

        return $scope->selectedInstituteId;
    }

    private function name(mixed $name): string
    {
        $name = trim((string) $name);
        if ($name === '' || mb_strlen($name) > 150) {
            throw WorkException::invalid('The project name must be 1-150 characters.');
        }

        return $name;
    }

    private function description(mixed $text): ?string
    {
        $text = $text === null ? null : trim((string) $text);
        if ($text !== null && mb_strlen($text) > 2000) {
            throw WorkException::invalid('The description must be at most 2000 characters.');
        }

        return $text === '' ? null : $text;
    }

    /** @return array<string, mixed>|null */
    private function settings(mixed $settings): ?array
    {
        if ($settings === null) {
            return null;
        }
        if (! is_array($settings) || strlen((string) json_encode($settings)) > 8000) {
            throw WorkException::invalid('Project settings must be an object of at most 8 KB.');
        }

        return $settings;
    }
}
