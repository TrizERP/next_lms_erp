<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\GitHub\GitHubClientFactory;
use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\Support\AiAuditLogger;


/**
 * 7. Takes an approved, passing change to a feature branch, commits it and opens a pull request, each after a person approves
 * exactly that commit / exactly that pull request. It never touches main, never merges (the client has no merge), and talks
 * only to the recorded fake client.
 */
final class GitHubIntegrationAgent extends AbstractDevAgent
{
    public function __construct(
        DevPilotPolicy $policy,
        DevModel $model,
        private readonly GitHubClientFactory $github,
        ?AiAuditLogger $auditLogger = null,
    ) {
        parent::__construct($policy, $model, $auditLogger);
    }

    public static function key(): string
    {
        return 'dev_github_integration';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirement($context);
        $review = $this->array($context, 'review');
        if (($review['verdict'] ?? '') !== 'approve' || ($review['tests_passed'] ?? false) !== true) {
            throw new SandboxViolation('The review did not approve a passing change, so nothing is committed or pushed.');
        }

        $runner = $workspace->runner();
        $branch = 'dev-pilot/' . substr(preg_replace('/[^a-z0-9]+/', '-', strtolower($workspace->runKey)) ?: 'run', 0, 40);
        $runner->policy()->branchName($branch);

        if ($runner->currentBranch() !== $branch) {
            $made = $runner->run(['git', 'checkout', '-b', $branch]);
            if ($made['exit'] !== 0) {
                throw new \RuntimeException('Could not create the feature branch: ' . $made['stderr']);
            }
        }

        $stateFile = $workspace->controlPath() . DIRECTORY_SEPARATOR . 'pr-state.json';
        $state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];

        if (empty($state['commit'])) {
            $runner->run(['git', 'add', '--', '.']);
            $diff = $runner->stagedDiff();
            if (trim($diff) === '') {
                throw new SandboxViolation('There is nothing to commit.');
            }
            $message = $this->message($requirement);
            $files = (array) ($review['files_changed'] ?? []);
            $proof = $workspace->gate()->require(
                'commit',
                ArtifactHash::commit($diff, $message, $branch),
                sprintf('Commit %d file(s) to %s: "%s"', count($files), $branch, $message),
                ['branch' => $branch, 'message' => $message, 'files' => $files, 'diff' => mb_substr($diff, 0, 20000)]
            );

            $commit = $runner->run(['git', 'commit', '-m', $message], $proof);
            if ($commit['exit'] !== 0) {
                throw new \RuntimeException('The commit failed: ' . $commit['stderr']);
            }
            $state['commit'] = trim($runner->run(['git', 'rev-parse', 'HEAD'])['stdout']);
            $state['branch'] = $branch;
            file_put_contents($stateFile, json_encode($state), LOCK_EX);
            $workspace->audit()->record('dev_pilot.commit.created', ['branch' => $branch, 'commit' => $state['commit']]);
        }

        $base = $this->policy->baseBranch();
        $title = 'Dev Pilot: ' . mb_substr($this->firstLine($requirement), 0, 100);
        $body = $this->body($requirement, $this->array($context, 'plan'), $review, $this->array($context, 'fix'));

        $proof = $workspace->gate()->require(
            'pull_request',
            ArtifactHash::pullRequest($branch, $base, $title, $body, (string) $state['commit']),
            sprintf('Push %s and open a pull request into %s: "%s"', $branch, $base, $title),
            ['head' => $branch, 'base' => $base, 'title' => $title, 'body' => $body, 'commit' => $state['commit'], 'note' => 'Recorded only: no real GitHub call is made.']
        );

        $client = $this->github->forWorkspace($workspace);
        $client->pushBranch($branch, (string) $state['commit'], $proof);
        $pr = $client->createPullRequest($branch, $base, $title, $body, (string) $state['commit'], $proof);
        $state['pull_request'] = $pr;
        file_put_contents($stateFile, json_encode($state), LOCK_EX);

        return [
            'summary' => sprintf('Branch %s committed (%s); pull request #%d recorded (not sent to GitHub, not merged).', $branch, substr((string) $state['commit'], 0, 7), $pr['number']),
            'branch' => $branch,
            'commit' => $state['commit'],
            'pull_request' => $pr,
            'merged' => false,
            'recorded_only' => true,
        ];
    }

    private function firstLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strtok($text, "\n") ?: $text));
    }

    private function message(string $requirement): string
    {
        $line = ltrim($this->firstLine($requirement), "- \t");
        $message = 'dev-pilot: ' . mb_substr($line, 0, 120);
        if (preg_match('/[\x00-\x1f\x7f]/', $message) === 1) {
            throw new SandboxViolation('The commit message contains control characters.');
        }

        return $message;
    }

    /** @param array<string, mixed> $plan @param array<string, mixed> $review @param array<string, mixed> $fix */
    private function body(string $requirement, array $plan, array $review, array $fix): string
    {
        $lines = ["Requirement:\n" . mb_substr($requirement, 0, 1500), '', 'Plan:'];
        foreach ((array) ($plan['steps'] ?? []) as $s) {
            $lines[] = sprintf('- %s (%s)', $s['title'] ?? '', implode(', ', (array) ($s['files'] ?? [])));
        }
        $lines[] = '';
        $lines[] = 'Files changed: ' . implode(', ', (array) ($review['files_changed'] ?? []));
        $lines[] = 'Tests: passing' . (! empty($fix['attempts']) ? sprintf(' (after %d fix attempt(s))', (int) $fix['attempts']) : '');
        $lines[] = 'Review: ' . ($review['verdict'] ?? '') . '; ' . count((array) ($review['findings'] ?? [])) . ' finding(s)';
        $lines[] = '';
        $lines[] = 'Opened by the Autonomous Development pilot. Needs human review before any merge.';

        return implode("\n", $lines);
    }
}
