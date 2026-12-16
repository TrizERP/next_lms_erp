<?php

namespace App\Services\Mcp\GitHub;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Which repositories the GitHub tools may touch. Default-deny: an empty list reaches nothing.
 *
 * Reading needs the repository in `allowed_repositories` (or `sandbox_repositories`); writing needs it in
 * `sandbox_repositories`. The check is on the normalised `owner/name`, so casing and a pasted URL cannot slip a
 * different repository past it.
 */
class GitHubPolicy
{
    public function normalise(string $repository): string
    {
        $repository = strtolower(trim($repository));

        if (! preg_match('#^[a-z0-9](?:[a-z0-9-]{0,38})/[a-z0-9._-]{1,100}$#', $repository) || str_contains($repository, '..')) {
            throw ValidationException::withMessages([
                'repository' => ['Name the repository as owner/name, for example "acme/widgets".'],
            ]);
        }

        return $repository;
    }

    /** @return array<int, string> */
    public function readable(): array
    {
        return array_values(array_unique(array_merge(
            (array) config('mcp.github.allowed_repositories', []),
            (array) config('mcp.github.sandbox_repositories', []),
        )));
    }

    /** @return array<int, string> */
    public function writable(): array
    {
        return array_values((array) config('mcp.github.sandbox_repositories', []));
    }

    public function assertReadable(string $repository): string
    {
        $repository = $this->normalise($repository);

        if (! in_array($repository, $this->readable(), true)) {
            throw new AuthorizationException('This repository is not on the approved list for MCP access.');
        }

        return $repository;
    }

    public function assertWritable(string $repository): string
    {
        $repository = $this->normalise($repository);

        if (! in_array($repository, $this->writable(), true)) {
            throw new AuthorizationException('Writes are limited to approved sandbox repositories, and this is not one.');
        }

        return $repository;
    }

    /** A path inside a repository: relative, no traversal, no control characters. */
    public function assertPath(string $path): string
    {
        $path = ltrim(trim($path), '/');

        if ($path === '' || str_contains($path, '..') || preg_match('/[\x00-\x1f\\\\]/', $path) || strlen($path) > 500) {
            throw ValidationException::withMessages(['path' => ['The path must be a plain relative path inside the repository.']]);
        }

        return $path;
    }
}
