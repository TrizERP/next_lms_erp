<?php

namespace App\Domain\AI\DevPilot\GitHub;

use App\Domain\AI\DevPilot\Approval\ApprovalProof;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Audit\DevAuditTrail;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;

/**
 * The only GitHub implementation in the pilot. It talks to nothing: every call is validated exactly as a real client would
 * be, written to a recording file in the workspace's control directory, and answered with a clearly fake result
 * (`*.invalid` URL, `fake: true`). It holds no credential and takes none.
 */
final class RecordedGitHubClient implements GitHubClient
{
    public function __construct(private readonly string $recordingFile, private readonly DevAuditTrail $audit)
    {
    }

    public function pushBranch(string $branch, string $commit, ApprovalProof $proof): array
    {
        $this->assertFeatureBranch($branch);
        if ($proof->kind !== 'pull_request') {
            throw new SandboxViolation('Pushing a branch needs a pull-request approval.');
        }
        $this->record(['op' => 'push_branch', 'branch' => $branch, 'commit' => $commit, 'approval' => $proof->approvalId]);

        return ['branch' => $branch, 'pushed' => true];
    }

    public function createPullRequest(string $head, string $base, string $title, string $body, string $commit, ApprovalProof $proof): array
    {
        $this->assertFeatureBranch($head);
        if ($head === $base) {
            throw new SandboxViolation('A pull request needs a head branch different from its base.');
        }
        if (SecretScrubber::contains($title . "\n" . $body)) {
            throw new SandboxViolation('The pull request text looks like it contains a credential.');
        }
        if (! $proof->covers('pull_request', ArtifactHash::pullRequest($head, $base, $title, $body, $commit))) {
            $this->audit->record('dev_pilot.github.refused', ['op' => 'create_pull_request', 'reason' => 'no matching approval']);
            throw new SandboxViolation('Creating a pull request needs a person\'s approval for exactly this title, body, branch and commit.');
        }

        $number = count($this->recorded()) + 1;
        $pr = [
            'number' => $number,
            'url' => "https://github.invalid/sandbox/dev-pilot/pull/{$number}",
            'head' => $head,
            'base' => $base,
            'title' => $title,
            'fake' => true,
        ];
        $this->record(['op' => 'create_pull_request', 'head' => $head, 'base' => $base, 'title' => $title, 'body' => $body, 'commit' => $commit, 'approval' => $proof->approvalId, 'result' => $pr]);

        return $pr;
    }

    /** @return array<int, array<string, mixed>> */
    public function recorded(): array
    {
        if (! is_file($this->recordingFile)) {
            return [];
        }
        $rows = [];
        foreach (file($this->recordingFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && ($row['op'] ?? '') === 'create_pull_request') {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function assertFeatureBranch(string $branch): void
    {
        if (preg_match('#^(dev-pilot|feature)/[a-z0-9][a-z0-9._-]{2,60}$#', $branch) !== 1 || in_array(strtolower($branch), DevPilotPolicy::PROTECTED_BRANCHES, true)) {
            throw new SandboxViolation('Only feature branches can be pushed; never main or another protected branch.');
        }
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): void
    {
        $row = SecretScrubber::scrubArray($row) + ['at' => gmdate('c')];
        file_put_contents($this->recordingFile, json_encode($row, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        $this->audit->record('dev_pilot.github.' . $row['op'], ['branch' => $row['branch'] ?? $row['head'] ?? null, 'recorded_only' => true]);
    }
}
