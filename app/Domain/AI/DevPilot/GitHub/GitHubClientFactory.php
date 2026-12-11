<?php

namespace App\Domain\AI\DevPilot\GitHub;

use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;

/** The one place that decides which GitHub implementation a workspace gets. Today: the recorded fake, always. */
class GitHubClientFactory
{
    public function forWorkspace(SandboxWorkspace $workspace): GitHubClient
    {
        return new RecordedGitHubClient($workspace->controlPath() . DIRECTORY_SEPARATOR . 'github-recording.jsonl', $workspace->audit());
    }
}
