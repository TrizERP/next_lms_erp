<?php

namespace App\Mcp\Tools;

use App\Services\Mcp\McpRequestContext;

class GithubPullsListTool extends AbstractGithubTool
{
    public function name(): string
    {
        return 'github.pulls.list';
    }

    public function description(): string
    {
        return 'The pull requests of one approved GitHub repository, newest first: number, title, author, branches, '
            .'draft flag and dates. Defaults to open ones. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'repository' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 140, 'description' => 'owner/name'],
                'state' => ['type' => 'string', 'enum' => ['open', 'closed', 'all'], 'default' => 'open'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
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

        $state = in_array($arguments['state'] ?? 'open', ['open', 'closed', 'all'], true) ? ($arguments['state'] ?? 'open') : 'open';
        $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));

        $rows = $this->guarded(fn () => $this->github->get("repos/{$repository}/pulls", [
            'state' => $state, 'per_page' => $limit, 'sort' => 'created', 'direction' => 'desc',
        ]));

        $pulls = [];
        foreach (array_slice(array_values($rows), 0, $limit) as $pull) {
            $pulls[] = [
                'number' => (int) ($pull['number'] ?? 0),
                'title' => (string) ($pull['title'] ?? ''),
                'state' => (string) ($pull['state'] ?? ''),
                'draft' => (bool) ($pull['draft'] ?? false),
                'author' => $pull['user']['login'] ?? null,
                'head' => $pull['head']['ref'] ?? null,
                'base' => $pull['base']['ref'] ?? null,
                'created_at' => $pull['created_at'] ?? null,
                'updated_at' => $pull['updated_at'] ?? null,
                'html_url' => $pull['html_url'] ?? null,
            ];
        }

        return ['repository' => $repository, 'state' => $state, 'count' => count($pulls), 'pulls' => $pulls];
    }
}
