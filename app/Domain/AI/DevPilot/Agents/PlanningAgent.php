<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;


/** 2. Turns the analysis into a small, dependency-ordered list of steps, each naming the files it may touch. */
final class PlanningAgent extends AbstractDevAgent
{
    public static function key(): string
    {
        return 'dev_planning';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirement($context);
        $analysis = $this->array($context, 'analysis');
        if ($analysis === []) {
            throw new SandboxViolation('The planning step needs the requirement analysis.');
        }

        $answer = $this->ask(
            $context,
            "You plan the implementation of a requirement in a small project as ordered steps.\n"
            . "Reply with JSON only: {\"steps\":[{\"id\":string,\"title\":string,\"files\":[string],\"depends_on\":[string]}]}. "
            . "At most {$this->policy->maxPlanSteps()} steps. Each step lists the repo-relative files it will create or change; "
            . 'a file may be named in one step only. depends_on names earlier step ids.',
            "Requirement:\n{$requirement}\n\nAnalysis:\n" . json_encode($analysis, JSON_UNESCAPED_SLASHES) . "\n\n" . $this->digest($workspace, 8000)
        );

        $steps = self::validateSteps((array) ($answer['steps'] ?? []), $workspace, $this->policy->maxPlanSteps());
        if ($steps === []) {
            throw new \RuntimeException('The model produced no usable plan.');
        }

        $sensitive = [];
        foreach ($steps as $s) {
            foreach ($s['files'] as $p) {
                if ($workspace->guard()->isSensitive($p)) {
                    $sensitive[$p] = true;
                }
            }
        }

        return [
            'summary' => sprintf('%d step(s) planned%s.', count($steps), $sensitive ? ', ' . count($sensitive) . ' touching sensitive files that need approval' : ''),
            'steps' => $steps,
            'sensitive_files' => array_keys($sensitive),
        ];
    }

    /**
     * Pure plan validation: unknown dependencies dropped, duplicate files refused, cycles broken, paths made safe.
     *
     * @param  array<int, mixed>  $raw
     * @return array<int, array{id: string, title: string, files: array<int, string>, depends_on: array<int, string>}>
     */
    public static function validateSteps(array $raw, SandboxWorkspace $workspace, int $max): array
    {
        $steps = [];
        $ids = [];
        $claimed = [];
        foreach ($raw as $s) {
            if (! is_array($s) || count($steps) >= $max) {
                continue;
            }
            $id = preg_replace('/[^a-z0-9_]+/i', '_', (string) ($s['id'] ?? ('s' . (count($steps) + 1)))) ?: 's' . (count($steps) + 1);
            if (isset($ids[$id])) {
                $id = 's' . (count($steps) + 1);
            }
            $files = [];
            foreach ((array) ($s['files'] ?? []) as $p) {
                try {
                    $clean = $workspace->guard()->clean((string) $p);
                } catch (SandboxViolation) {
                    continue;
                }
                if (! isset($claimed[$clean])) {
                    $claimed[$clean] = true;
                    $files[] = $clean;
                }
            }
            if ($files === []) {
                continue;
            }
            $ids[$id] = true;
            $steps[] = ['id' => $id, 'title' => mb_substr((string) ($s['title'] ?? $id), 0, 160), 'files' => $files, 'depends_on' => array_map('strval', (array) ($s['depends_on'] ?? []))];
        }

        foreach ($steps as $i => $s) {
            $steps[$i]['depends_on'] = array_values(array_filter($s['depends_on'], static fn (string $d) => isset($ids[$d]) && $d !== $s['id']));
        }
        if (\App\Domain\AI\Orchestration\GoalPlanner::hasCycle(array_map(static fn ($s) => ['task_id' => $s['id'], 'depends_on' => $s['depends_on']], $steps))) {
            foreach ($steps as $i => $_) {
                $steps[$i]['depends_on'] = [];
            }
        }

        return $steps;
    }
}
