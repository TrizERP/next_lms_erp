<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Models\AutonomousDev\DevProject;
use App\Models\AutonomousDev\DevRequirement;
use App\Services\Mcp\McpRequestContext;

/**
 * One call from "choose a module, describe the change" to a requirement the agents can work on: builds a seed from the
 * module's (and the optional source module's) real files, files it under a project and repository it creates for that purpose,
 * and creates the requirement against that repository. It uses the same project, repository and requirement services as the
 * rest of the API; it only removes the hand-made seed folder and the manual project set-up.
 */
final class ModuleRequirementService
{
    public const PROJECT_KEY = 'module-development';

    public function __construct(
        private readonly ModuleSeedBuilder $seeds,
        private readonly ProjectService $projects,
        private readonly RepositoryService $repositories,
        private readonly RequirementService $requirements,
    ) {
    }

    /**
     * @param  array{module: string, label?: string, href?: string}  $target
     * @param  array{module: string, label?: string, href?: string}|null  $source
     * @param  array{title: string, body: string}  $text
     */
    public function create(McpRequestContext $scope, array $target, ?array $source, array $text): DevRequirement
    {
        $modules = [$target] + ($source ? [1 => $source] : []);
        $seed = $this->seeds->build($scope->selectedInstituteId, array_values($modules));

        $project = DevProject::withTrashed()->forInstitute($scope->selectedInstituteId)->where('project_key', self::PROJECT_KEY)->first();
        if ($project === null) {
            $project = $this->projects->create($scope, ['project_key' => self::PROJECT_KEY, 'name' => 'Module development', 'description' => 'Requirements raised against existing modules; each gets a seed built from the module\'s real files.']);
        } elseif ($project->trashed() || $project->status !== 'active') {
            throw WorkException::conflict('The "Module development" project is archived or deleted. Make it active again, then submit.');
        }

        $label = $target['label'] ?? $target['module'];
        $repo = $this->repositories->create($scope, $project->id, [
            'name' => mb_substr($label . ($source ? ' + ' . ($source['label'] ?? $source['module']) : '') . ' · ' . date('Y-m-d H:i'), 0, 150),
            'provider' => 'sandbox_seed',
            'seed_path' => $seed['path'],
            'default_branch' => 'main',
            'stack' => ['php'],
            'test_command' => ['php', 'tests/run.php'],
        ]);

        return $this->requirements->create($scope, $project->id, ['title' => $text['title'], 'body' => $text['body'], 'type' => 'functional', 'repository_id' => $repo->id]);
    }
}
