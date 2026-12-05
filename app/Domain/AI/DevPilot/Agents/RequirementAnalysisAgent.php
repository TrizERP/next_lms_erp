<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;


/** 1. Understands the requirement against the real files in the workspace and names what has to change. */
final class RequirementAnalysisAgent extends AbstractDevAgent
{
    public static function key(): string
    {
        return 'dev_requirement_analysis';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirement($context);

        $answer = $this->ask(
            $context,
            "You analyse a software requirement against an existing small project.\n"
            . "Reply with JSON only: {\"summary\":string,\"goals\":[string],\"affected_files\":[string],\"risks\":[string],"
            . "\"needs_clarification\":bool,\"questions\":[string]}. affected_files are repo-relative paths (existing or new). "
            . 'Set needs_clarification true only if the requirement cannot be implemented without an answer.',
            "Requirement:\n{$requirement}\n\n" . $this->digest($workspace)
        );

        if (($answer['needs_clarification'] ?? false) === true) {
            $questions = array_slice(array_map('strval', (array) ($answer['questions'] ?? [])), 0, 5);
            throw new SandboxViolation('The requirement needs clarification: ' . implode(' | ', $questions));
        }

        $affected = [];
        foreach (array_slice((array) ($answer['affected_files'] ?? []), 0, 30) as $path) {
            try {
                $affected[] = $workspace->guard()->clean((string) $path);
            } catch (SandboxViolation) {
                // A path the sandbox would refuse is not carried forward.
            }
        }
        $affected = array_values(array_unique($affected));
        $text = static fn (mixed $list, int $max): array => array_slice(array_map(static fn ($x) => mb_substr((string) $x, 0, 300), (array) $list), 0, $max);

        return [
            'summary' => mb_substr((string) ($answer['summary'] ?? ''), 0, 400) ?: 'Requirement analysed.',
            'requirement' => $requirement,
            'goals' => $text($answer['goals'] ?? [], 8),
            'affected_files' => $affected,
            'sensitive_files' => array_values(array_filter($affected, fn (string $p) => $workspace->guard()->isSensitive($p))),
            'risks' => $text($answer['risks'] ?? [], 8),
            'files_seen' => count($workspace->tree()),
        ];
    }
}
