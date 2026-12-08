<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\Sandbox\PathGuard;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\Orchestration\GoalPlanner;

/**
 * Turns the Requirement Analyst's raw model answer into something safe to store and act on. Pure: no database, no model.
 *
 * Nothing the model says is trusted as-is. Text is trimmed and capped; refs are made unique and safe; task types are
 * mapped onto the five known ones (an unknown type drops the task); paths go through the sandbox PathGuard (an unsafe
 * one is dropped); story refs and dependencies that point at nothing are dropped; a dependency cycle clears that
 * plan's dependencies. Every correction is listed in `warnings`, so a person reviewing the plan sees what changed.
 */
final class AnalysisValidator
{
    private const TYPE_ALIASES = [
        'analysis' => 'analysis', 'research' => 'analysis', 'design' => 'analysis', 'investigation' => 'analysis',
        'coding' => 'coding', 'code' => 'coding', 'implementation' => 'coding', 'development' => 'coding', 'dev' => 'coding', 'refactor' => 'coding',
        'testing' => 'testing', 'test' => 'testing', 'tests' => 'testing', 'qa' => 'testing',
        'review' => 'review', 'code_review' => 'review',
        'integration' => 'integration', 'git' => 'integration', 'pull_request' => 'integration', 'pr' => 'integration', 'release' => 'integration',
    ];

    public function __construct(private readonly PathGuard $guard, private readonly int $maxTasks, private readonly int $maxSubtasks)
    {
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{summary: string, functional_requirements: array<int, string>, technical_requirements: array<int, string>,
     *   user_stories: array<int, array<string, mixed>>, implementation_steps: array<int, string>, tasks: array<int, array<string, mixed>>,
     *   risks: array<int, string>, needs_clarification: bool, questions: array<int, string>, warnings: array<int, string>}
     */
    public function validate(array $raw): array
    {
        $warnings = [];

        $questions = self::texts($raw['questions'] ?? [], 5, 300);
        $needsClarification = ($raw['needs_clarification'] ?? false) === true && $questions !== [];

        $stories = [];
        foreach (array_slice(self::list($raw['user_stories'] ?? []), 0, 10) as $i => $s) {
            $iWant = self::text($s['i_want'] ?? '', 500);
            if ($iWant === '') {
                $warnings[] = 'Dropped a user story with no "I want".';
                continue;
            }
            $ref = $this->uniqueRef((string) ($s['ref'] ?? ''), 'US-' . ($i + 1), array_column($stories, 'ref'));
            $criteria = [];
            foreach (array_slice(self::list($s['acceptance_criteria'] ?? []), 0, 8) as $c) {
                $then = self::text($c['then'] ?? '', 300);
                if ($then !== '') {
                    $criteria[] = ['given' => self::text($c['given'] ?? '', 300), 'when' => self::text($c['when'] ?? '', 300), 'then' => $then];
                }
            }
            if ($criteria === []) {
                $warnings[] = "User story {$ref} has no testable acceptance criteria.";
            }
            $stories[] = [
                'ref' => $ref,
                'as_a' => self::text($s['as_a'] ?? '', 200) ?: 'user',
                'i_want' => $iWant,
                'so_that' => self::text($s['so_that'] ?? '', 500) ?: null,
                'acceptance_criteria' => $criteria,
                'priority' => self::priority($s['priority'] ?? 3),
            ];
        }
        $storyRefs = array_column($stories, 'ref');

        // Tasks: first pass normalises each item and its subtasks; second pass fixes up references between them.
        $tasks = [];
        $refs = [];
        foreach (self::list($raw['tasks'] ?? []) as $i => $item) {
            if (count($tasks) >= $this->maxTasks) {
                $warnings[] = sprintf('Kept the first %d tasks; the rest were dropped.', $this->maxTasks);
                break;
            }
            $task = $this->task($item, 't' . ($i + 1), $refs, $warnings);
            if ($task === null) {
                continue;
            }
            $subtasks = [];
            foreach (self::list($item['subtasks'] ?? []) as $j => $sub) {
                if (count($subtasks) >= $this->maxSubtasks) {
                    $warnings[] = "Task {$task['ref']}: kept the first {$this->maxSubtasks} subtasks.";
                    break;
                }
                $s = $this->task($sub, $task['ref'] . '_' . ($j + 1), $refs, $warnings);
                if ($s !== null) {
                    $subtasks[] = $s;
                }
            }
            $task['subtasks'] = $subtasks;
            $tasks[] = $task;
        }

        $parentOf = [];
        foreach ($tasks as $t) {
            foreach ($t['subtasks'] as $s) {
                $parentOf[$s['ref']] = $t['ref'];
            }
        }
        $fix = function (array $t) use ($refs, $storyRefs, $parentOf, &$warnings): array {
            if ($t['story_ref'] !== null && ! in_array($t['story_ref'], $storyRefs, true)) {
                $warnings[] = "Task {$t['ref']} named an unknown story {$t['story_ref']}.";
                $t['story_ref'] = null;
            }
            $deps = [];
            foreach ($t['depends_on'] as $d) {
                if (! isset($refs[$d]) || $d === $t['ref'] || ($parentOf[$t['ref']] ?? null) === $d || ($parentOf[$d] ?? null) === $t['ref']) {
                    $warnings[] = "Task {$t['ref']}: dropped dependency on {$d}.";
                    continue;
                }
                $deps[] = $d;
            }
            $t['depends_on'] = array_values(array_unique($deps));

            return $t;
        };
        foreach ($tasks as $i => $t) {
            $t = $fix($t);
            $t['subtasks'] = array_map($fix, $t['subtasks']);
            $tasks[$i] = $t;
        }

        $nodes = [];
        foreach ($tasks as $t) {
            $nodes[] = ['task_id' => $t['ref'], 'depends_on' => $t['depends_on']];
            foreach ($t['subtasks'] as $s) {
                $nodes[] = ['task_id' => $s['ref'], 'depends_on' => $s['depends_on']];
            }
        }
        if (GoalPlanner::hasCycle($nodes)) {
            $warnings[] = 'The dependencies formed a cycle and were cleared; order the tasks by hand.';
            foreach ($tasks as $i => $t) {
                $tasks[$i]['depends_on'] = [];
                foreach ($t['subtasks'] as $j => $_) {
                    $tasks[$i]['subtasks'][$j]['depends_on'] = [];
                }
            }
        }

        foreach ($tasks as $t) {
            foreach (array_merge([$t], $t['subtasks']) as $node) {
                if ($node['task_type'] === 'coding' && $node['affected_files'] === [] && ! ($node === $t && $t['subtasks'] !== [])) {
                    $warnings[] = "Coding task {$node['ref']} names no files; add them before it can run.";
                }
            }
        }

        return [
            'summary' => self::text($raw['summary'] ?? '', 600) ?: 'Requirement analysed.',
            'functional_requirements' => self::texts($raw['functional_requirements'] ?? [], 10, 300),
            'technical_requirements' => self::texts($raw['technical_requirements'] ?? [], 10, 300),
            'user_stories' => $stories,
            'implementation_steps' => self::texts($raw['implementation_steps'] ?? [], 20, 400),
            'tasks' => $tasks,
            'risks' => self::texts($raw['risks'] ?? [], 8, 300),
            'needs_clarification' => $needsClarification,
            'questions' => $needsClarification ? $questions : [],
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, true>  $refs  refs taken so far (updated)
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>|null
     */
    private function task(array $item, string $fallbackRef, array &$refs, array &$warnings): ?array
    {
        $title = self::text($item['title'] ?? '', 200);
        $rawType = strtolower(str_replace([' ', '-'], '_', trim((string) ($item['task_type'] ?? $item['type'] ?? ''))));
        $type = self::TYPE_ALIASES[$rawType] ?? null;
        if ($title === '' || $type === null) {
            $warnings[] = sprintf('Dropped a task with %s.', $title === '' ? 'no title' : "an unknown type \"{$rawType}\"");

            return null;
        }
        $ref = $this->uniqueRef((string) ($item['ref'] ?? ''), $fallbackRef, array_keys($refs));
        $refs[$ref] = true;

        $files = [];
        foreach (array_slice((array) ($item['affected_files'] ?? $item['files'] ?? []), 0, 50) as $p) {
            try {
                $files[] = $this->guard->clean((string) $p);
            } catch (SandboxViolation) {
                $warnings[] = "Task {$ref}: dropped an unsafe path.";
            }
        }

        return [
            'ref' => $ref,
            'title' => $title,
            'task_type' => $type,
            'description' => self::text($item['description'] ?? '', 4000) ?: null,
            'story_ref' => isset($item['story_ref']) && $item['story_ref'] !== '' ? (string) $item['story_ref'] : null,
            'depends_on' => array_values(array_unique(array_map('strval', (array) ($item['depends_on'] ?? [])))),
            'affected_files' => array_values(array_unique($files)),
            'implementation_steps' => self::texts($item['implementation_steps'] ?? [], 20, 500),
            'estimate' => self::text($item['estimate'] ?? '', 40) ?: null,
            'priority' => self::priority($item['priority'] ?? 3),
        ];
    }

    /** @param array<int, string> $taken */
    private function uniqueRef(string $ref, string $fallback, array $taken): string
    {
        $ref = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', $ref), '_');
        $ref = $ref === '' ? $fallback : substr($ref, 0, 30);
        $candidate = $ref;
        for ($n = 2; in_array($candidate, $taken, true); $n++) {
            $candidate = $ref . '_' . $n;
        }

        return $candidate;
    }

    /** @return array<int, array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], 'is_array'));
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string) $value), 0, $max) : '';
    }

    /** @return array<int, string> */
    private static function texts(mixed $value, int $count, int $max): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $v) {
            $t = self::text($v, $max);
            if ($t !== '') {
                $out[] = $t;
            }
            if (count($out) >= $count) {
                break;
            }
        }

        return $out;
    }

    private static function priority(mixed $value): int
    {
        return max(1, min(4, (int) $value ?: 3));
    }
}
