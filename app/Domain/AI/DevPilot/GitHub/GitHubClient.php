<?php

namespace App\Domain\AI\DevPilot\GitHub;

use App\Domain\AI\DevPilot\Approval\ApprovalProof;

/**
 * Everything the pilot may do on GitHub. There is deliberately no merge, no delete, no force-push and no way to name a
 * protected branch as the thing being pushed: those operations do not exist on this interface, so no agent can call them.
 * Both calls demand an approval proof for exactly the thing being sent.
 */
interface GitHubClient
{
    /** @return array{branch: string, pushed: bool} */
    public function pushBranch(string $branch, string $commit, ApprovalProof $proof): array;

    /** @return array{number: int, url: string, head: string, base: string, title: string, fake: bool} */
    public function createPullRequest(string $head, string $base, string $title, string $body, string $commit, ApprovalProof $proof): array;
}
