<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Models\AutonomousDev\DevRepository;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Collection;

/**
 * Repositories a project's agents work on. A repository is only ever a seed folder copied into a sandbox: nothing is
 * cloned from `remote_url`, which is recorded for reference (and for the recorded pull request) only. Fetching an
 * arbitrary URL from a request would be an SSRF path, so it stays out until a vetted allowlist exists.
 */
class RepositoryService
{
    private const PROVIDERS = ['sandbox_seed', 'github'];

    public function __construct(private readonly ProjectService $projects, private readonly SeedPathGuard $seeds)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(McpRequestContext $scope, int $projectId, array $data): DevRepository
    {
        $project = $this->projects->find($scope, $projectId);
        if ($project->status !== 'active') {
            throw WorkException::conflict('Repositories can only be added to an active project.');
        }

        $repo = DevRepository::create(['sub_institute_id' => $project->sub_institute_id, 'project_id' => $project->id, 'created_by' => $scope->userId, 'status' => 'active']
            + $this->attributes($data, true));

        if ($project->default_repository_id === null) {
            $project->forceFill(['default_repository_id' => $repo->id])->save();
        }

        return $repo;
    }

    /** @param array<string, mixed> $data */
    public function update(McpRequestContext $scope, int $repositoryId, array $data): DevRepository
    {
        $repo = $this->find($scope, $repositoryId);
        $changes = $this->attributes($data + ['provider' => $repo->provider, 'seed_path' => $repo->seed_path, 'remote_url' => $repo->remote_url], false, $data);
        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], ['active', 'inactive'], true)) {
                throw WorkException::invalid('The repository status must be active or inactive.');
            }
            $changes['status'] = $data['status'];
        }
        $repo->fill($changes)->save();

        return $repo;
    }

    public function find(McpRequestContext $scope, int $repositoryId): DevRepository
    {
        $repo = DevRepository::forInstitute($scope->selectedInstituteId)->find($repositoryId);
        if ($repo === null) {
            throw WorkException::notFound('The repository');
        }

        return $repo;
    }

    /** @return Collection<int, DevRepository> */
    public function forProject(McpRequestContext $scope, int $projectId): Collection
    {
        $project = $this->projects->find($scope, $projectId);

        return DevRepository::forInstitute($project->sub_institute_id)->where('project_id', $project->id)->orderBy('name')->limit(100)->get();
    }

    /**
     * Validated column values. On create every field is checked; on update only the fields present in `$present`.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $present
     * @return array<string, mixed>
     */
    private function attributes(array $data, bool $creating, ?array $present = null): array
    {
        $has = static fn (string $k): bool => $creating || array_key_exists($k, $present ?? []);
        $out = [];

        if ($has('name')) {
            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 150) {
                throw WorkException::invalid('The repository name must be 1-150 characters.');
            }
            $out['name'] = $name;
        }

        $provider = (string) ($data['provider'] ?? 'sandbox_seed');
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw WorkException::invalid('The provider must be sandbox_seed or github.');
        }
        if ($has('provider')) {
            $out['provider'] = $provider;
        }

        if ($has('seed_path') || $has('provider')) {
            $seed = $data['seed_path'] ?? null;
            if ($seed === null || trim((string) $seed) === '') {
                if ($provider === 'sandbox_seed') {
                    throw WorkException::invalid('A sandbox repository needs a seed path.');
                }
                $out['seed_path'] = null;
            } else {
                $out['seed_path'] = $this->seeds->resolve((string) $seed);
            }
        }

        if ($has('remote_url')) {
            $url = $data['remote_url'] ?? null;
            if ($url !== null && $url !== '' && preg_match('#^https://github\.com/[A-Za-z0-9_.-]{1,100}/[A-Za-z0-9_.-]{1,100}(\.git)?$#', (string) $url) !== 1) {
                throw WorkException::invalid('The remote URL must be a https://github.com/<owner>/<repo> address.');
            }
            $out['remote_url'] = $url === '' ? null : $url;
        }

        if ($has('default_branch')) {
            $branch = (string) ($data['default_branch'] ?? 'main');
            if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$#', $branch) !== 1 || str_contains($branch, '..')) {
                throw WorkException::invalid('The default branch name is not valid.');
            }
            $out['default_branch'] = $branch;
        }

        if ($has('stack')) {
            $stack = $data['stack'] ?? null;
            if ($stack !== null && (! is_array($stack) || count($stack) > 20)) {
                throw WorkException::invalid('The stack must be a list of at most 20 entries.');
            }
            $out['stack'] = $stack === null ? null : array_values(array_map(static fn ($s) => mb_substr((string) $s, 0, 60), $stack));
        }

        if ($has('test_command')) {
            $out['test_command'] = $this->testCommand($data['test_command'] ?? null);
        }

        return $out;
    }

    /**
     * An argv list, never a shell string. This only checks its shape; the sandbox CommandPolicy still decides at run
     * time whether the program may be executed at all.
     *
     * @return array<int, string>|null
     */
    private function testCommand(mixed $cmd): ?array
    {
        if ($cmd === null || $cmd === []) {
            return null;
        }
        if (! is_array($cmd) || count($cmd) > 8) {
            throw WorkException::invalid('The test command must be a list of at most 8 arguments.');
        }
        $argv = [];
        foreach ($cmd as $arg) {
            $arg = (string) $arg;
            if ($arg === '' || strlen($arg) > 120 || preg_match('/[;&|`$<>\x00-\x1f]/', $arg) === 1) {
                throw WorkException::invalid('A test command argument is empty, too long or contains shell characters.');
            }
            $argv[] = $arg;
        }

        return $argv;
    }
}
