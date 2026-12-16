<?php

namespace App\Services\Mcp\GitHub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The only code that talks to GitHub, and the only code that holds its token.
 *
 * Reads are retried a bounded number of times on a dropped connection, a 5xx or a 429. A write is attempted once:
 * a retry of a POST whose reply was lost could act twice, so deciding whether to repeat it is left to the caller,
 * which can check for its own marker first (see GithubIssueCommentTool).
 */
class GitHubClient
{
    public function configured(): bool
    {
        return trim((string) config('mcp.github.token')) !== '';
    }

    /** @return array<string, mixed> */
    public function get(string $path, array $query = []): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($this->url($path), $query), retries: (int) config('mcp.github.read_retries', 2));

        return $this->decode($response);
    }

    /** @return array<string, mixed> */
    public function post(string $path, array $body): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post($this->url($path), $body), retries: 0);

        return $this->decode($response);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('mcp.github.api_url'), '/').'/'.ltrim($path, '/');
    }

    private function request(): PendingRequest
    {
        return Http::withToken((string) config('mcp.github.token'))
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'lms-mcp-server'])
            ->timeout((float) config('mcp.github.timeout_seconds', 10))
            ->connectTimeout(min(5.0, (float) config('mcp.github.timeout_seconds', 10)));
    }

    private function send(callable $call, int $retries): Response
    {
        if (! $this->configured()) {
            throw new GitHubException('GitHub access is not configured on this server (GITHUB_MCP_TOKEN is empty).');
        }

        $attempts = max(0, $retries) + 1;
        $last = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $call($this->request());
            } catch (ConnectionException) {
                $last = new GitHubException('GitHub could not be reached in time.', 0, true);

                if ($attempt < $attempts) {
                    usleep(max(0, (int) config('mcp.github.retry_backoff_ms', 250)) * 1000 * (2 ** ($attempt - 1)));

                    continue;
                }

                throw $last;
            }

            $status = $response->status();

            if (($status >= 500 || $status === 429) && $attempt < $attempts) {
                usleep(max(0, (int) config('mcp.github.retry_backoff_ms', 250)) * 1000 * (2 ** ($attempt - 1)));

                continue;
            }

            return $response;
        }

        throw $last ?? new GitHubException('GitHub did not answer.');
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $status = $response->status();

        if ($status >= 400) {
            $reason = match (true) {
                $status === 401 => 'GitHub rejected the server\'s credentials.',
                $status === 403 => 'GitHub refused the request (permissions or rate limit).',
                $status === 404 => 'GitHub has no such repository, path or item (or the token cannot see it).',
                $status === 422 => 'GitHub rejected the request as invalid.',
                $status === 429 => 'GitHub is rate limiting this server.',
                $status >= 500 => 'GitHub is failing right now.',
                default => 'GitHub answered with an error.',
            };

            throw new GitHubException($reason.' (HTTP '.$status.')', $status, $status >= 500 || $status === 429);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
