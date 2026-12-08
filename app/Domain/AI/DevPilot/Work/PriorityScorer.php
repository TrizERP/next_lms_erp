<?php

namespace App\Domain\AI\DevPilot\Work;

/**
 * The Development Manager's ordering rule. Deterministic on purpose: the model proposes a 1-4 priority per task, but
 * the order work is started in is decided here, the same way every time, so it can be explained and tested.
 *
 *   score = priority weight (40 / 30 / 20 / 10 for priority 1..4)
 *         + 5 x the number of tasks that wait on it, directly or not   (unblock the most work first)
 *         + 3 if it needs approval                                       (ask for decisions early)
 *         + a small bonus by type: analysis 4, coding 2, testing 1       (break ties in the natural order)
 */
final class PriorityScorer
{
    private const WEIGHT = [1 => 40, 2 => 30, 3 => 20, 4 => 10];

    private const TYPE_BONUS = ['analysis' => 4, 'coding' => 2, 'testing' => 1];

    /**
     * @param  array<int, array<string, mixed>>  $plan  validated plan items (with `subtasks`)
     * @param  callable(array<string, mixed>): bool  $needsApproval
     * @return array<string, float> ref => score
     */
    public static function score(array $plan, callable $needsApproval): array
    {
        $nodes = [];
        foreach ($plan as $t) {
            $nodes[$t['ref']] = $t;
            foreach ((array) ($t['subtasks'] ?? []) as $s) {
                // A subtask also waits on whatever its parent waits on.
                $s['depends_on'] = array_values(array_unique(array_merge((array) $s['depends_on'], (array) $t['depends_on'])));
                $nodes[$s['ref']] = $s;
            }
        }

        $dependants = [];
        foreach ($nodes as $ref => $n) {
            foreach ((array) $n['depends_on'] as $d) {
                $dependants[$d][] = $ref;
            }
        }
        // Breadth-first, with a visited set, so even a cyclic plan cannot loop forever.
        $reach = static function (string $ref) use ($dependants): array {
            $seen = [];
            $queue = $dependants[$ref] ?? [];
            while ($queue !== []) {
                $next = (string) array_shift($queue);
                if ($next === $ref || isset($seen[$next])) {
                    continue;
                }
                $seen[$next] = true;
                array_push($queue, ...($dependants[$next] ?? []));
            }

            return $seen;
        };

        $scores = [];
        foreach ($nodes as $ref => $n) {
            $score = self::WEIGHT[(int) ($n['priority'] ?? 3)] ?? 20;
            $score += 5 * count($reach((string) $ref));
            $score += $needsApproval($n) ? 3 : 0;
            $score += self::TYPE_BONUS[$n['task_type']] ?? 0;
            $scores[(string) $ref] = (float) min(1000, $score);
        }

        return $scores;
    }
}
