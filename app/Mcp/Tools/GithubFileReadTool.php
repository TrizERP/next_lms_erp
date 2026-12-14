<?php

namespace App\Mcp\Tools;

use App\Services\Mcp\McpRequestContext;
use Illuminate\Validation\ValidationException;

class GithubFileReadTool extends AbstractGithubTool
{
    public function name(): string
    {
        return 'github.file.read';
    }

    public function description(): string
    {
        return 'The text of one file in an approved GitHub repository, at the default branch or a given branch, tag or '
            .'commit. Refuses directories and files over the size limit. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'repository' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 140, 'description' => 'owner/name'],
                'path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => 'Path inside the repository.'],
                'ref' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Branch, tag or commit. Defaults to the default branch.'],
            ],
            'required' => ['repository', 'path'],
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
        $path = $this->policy->assertPath((string) ($arguments['path'] ?? ''));

        $query = [];
        if (isset($arguments['ref']) && $arguments['ref'] !== '') {
            $ref = (string) $arguments['ref'];
            if (! preg_match('#^[A-Za-z0-9._/@-]{1,200}$#', $ref) || str_contains($ref, '..')) {
                throw ValidationException::withMessages(['ref' => ['That is not a valid branch, tag or commit.']]);
            }
            $query['ref'] = $ref;
        }

        $data = $this->guarded(fn () => $this->github->get("repos/{$repository}/contents/".implode('/', array_map('rawurlencode', explode('/', $path))), $query));

        if (($data['type'] ?? null) !== 'file' || ! isset($data['content'])) {
            throw ValidationException::withMessages(['path' => ['That path is not a readable file.']]);
        }

        $limit = (int) config('mcp.github.max_file_bytes', 200000);
        if ((int) ($data['size'] ?? 0) > $limit) {
            throw ValidationException::withMessages(['path' => ["The file is larger than the {$limit}-byte limit."]]);
        }

        $decoded = base64_decode(str_replace("\n", '', (string) $data['content']), true);
        if ($decoded === false) {
            throw ValidationException::withMessages(['path' => ['The file could not be decoded as text.']]);
        }

        return [
            'repository' => $repository,
            'path' => $path,
            'sha' => $data['sha'] ?? null,
            'size' => (int) ($data['size'] ?? strlen($decoded)),
            'content' => $decoded,
        ];
    }
}
