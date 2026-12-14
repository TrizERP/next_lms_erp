<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\GitHub\GitHubClient;
use App\Services\Mcp\GitHub\GitHubException;
use App\Services\Mcp\GitHub\GitHubPolicy;
use Illuminate\Validation\ValidationException;

/**
 * Common shape of the GitHub tools: platform-owned (not institute data), administrator-only, and bounded by the
 * repository allow-list in GitHubPolicy. The token is held by GitHubClient and goes no further than that class.
 */
abstract class AbstractGithubTool extends AbstractMcpTool
{
    public function __construct(
        protected readonly GitHubClient $github,
        protected readonly GitHubPolicy $policy,
    ) {
    }

    /** @return array<int, string> */
    protected function allowedRoles(): array
    {
        return ['admin'];
    }

    public function tenantScope(): string
    {
        return 'platform';
    }

    /** @return array<int, string> */
    public function capabilities(): array
    {
        return array_merge(parent::capabilities(), ['external:github']);
    }

    public function timeoutSeconds(): int
    {
        // Enough for the client's own timeout across its bounded read retries, plus a margin.
        $client = (float) config('mcp.github.timeout_seconds', 10);
        $attempts = max(0, (int) config('mcp.github.read_retries', 2)) + 1;

        return (int) ceil($client * $attempts) + 10;
    }

    /**
     * Run a GitHub call and turn its failure into a message that is safe to hand back to a client.
     *
     * @template T
     * @param  callable(): T  $call
     * @return T
     */
    protected function guarded(callable $call): mixed
    {
        try {
            return $call();
        } catch (GitHubException $e) {
            // A permanent failure (not found, refused, not configured) is reported to the caller as a validation message, which
            // the MCP server passes through verbatim; a transient one stays an internal error, which clients know to retry.
            if ($e->retryable) {
                throw new \RuntimeException($e->getMessage());
            }

            throw ValidationException::withMessages(['github' => [$e->getMessage()]]);
        }
    }
}
