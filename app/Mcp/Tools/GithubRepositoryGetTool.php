<?php

namespace App\Mcp\Tools;

use App\Services\Mcp\McpRequestContext;

class GithubRepositoryGetTool extends AbstractGithubTool
{
    public function name(): string
    {
        return 'github.repository.get';
    }

    public function description(): string
    {
        return 'Basic facts about one approved GitHub repository: default branch, visibility, archived state, open '
            .'issue count and last push, plus whether it is a sandbox repository where writes are allowed. Only '
            .'repositories on the server\'s approved list can be read. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'repository' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 140, 'description' => 'owner/name'],
            ],
            'required' => ['repository'],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'github.read'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);
        $repository = $this->policy->assertReadable((string) ($arguments['repository'] ?? ''));

        $data = $this->guarded(fn () => $this->github->get("repos/{$repository}"));

        return [
            'repository' => $repository,
            'description' => $data['description'] ?? null,
            'default_branch' => $data['default_branch'] ?? null,
            'private' => (bool) ($data['private'] ?? false),
            'archived' => (bool) ($data['archived'] ?? false),
            'open_issues_count' => (int) ($data['open_issues_count'] ?? 0),
            'pushed_at' => $data['pushed_at'] ?? null,
            'html_url' => $data['html_url'] ?? null,
            'sandbox' => in_array($repository, $this->policy->writable(), true),
        ];
    }
}
