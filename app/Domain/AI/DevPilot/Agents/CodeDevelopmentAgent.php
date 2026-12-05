<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;


/**
 * 3. Writes the code the plan calls for. It can only name files the plan names, and it writes nothing at all until every
 * proposed file is valid; a change to a sensitive file waits for a person's approval of exactly that content.
 */
final class CodeDevelopmentAgent extends AbstractDevAgent
{
    public static function key(): string
    {
        return 'dev_code_development';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirement($context);
        $steps = (array) ($this->array($context, 'plan')['steps'] ?? []);
        if ($steps === []) {
            throw new SandboxViolation('The code step needs the implementation plan.');
        }

        $files = $this->remember($workspace, 'code:' . hash('sha256', $requirement . json_encode($steps)), function () use ($context, $workspace, $steps, $requirement): array {
            $proposed = [];
            foreach ($steps as $step) {
                $paths = array_map('strval', (array) ($step['files'] ?? []));
                $current = '';
                foreach ($paths as $p) {
                    if ($workspace->exists($p)) {
                        $current .= "\n=== current {$p} ===\n" . mb_substr($workspace->read($p), 0, 8000) . "\n";
                    }
                }
                $answer = $this->ask(
                    $context,
                    "You write code for one step of a plan. Reply with JSON only: {\"files\":[{\"path\":string,\"content\":string}]}. "
                    . 'Give the COMPLETE new content of each file. Only these paths may appear: ' . implode(', ', $paths) . '. '
                    . 'Never include credentials, tokens or keys.',
                    "Requirement:\n{$requirement}\n\nStep: " . ($step['title'] ?? '') . "\n{$current}",
                    6000
                );
                $proposed += $this->proposedFiles($workspace, $answer, $paths);
            }

            return $proposed;
        });

        $written = $this->apply($workspace, $files);

        return [
            'summary' => sprintf('%d file(s) written: %s.', count($written), implode(', ', array_column($written, 'path'))),
            'files_written' => array_column($written, 'path'),
            'sensitive_files' => array_column(array_filter($written, static fn ($w) => $w['sensitive']), 'path'),
        ];
    }

    /** @param array<string, string> $files @return array<int, array{path: string, bytes: int, sensitive: bool}> */
    private function apply(SandboxWorkspace $workspace, array $files): array
    {
        $sensitive = $workspace->sensitiveSubset($files);
        $proof = null;
        if ($sensitive !== []) {
            $proof = $workspace->gate()->require(
                'file_change',
                ArtifactHash::fileChange($sensitive),
                sprintf('Change %d sensitive file(s): %s', count($sensitive), implode(', ', array_keys($sensitive))),
                ['files' => array_map(static fn (string $c) => mb_substr($c, 0, 6000), $sensitive)]
            );
        }

        return $workspace->applyFiles($files, $proof);
    }
}
