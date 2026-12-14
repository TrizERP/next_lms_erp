<?php

namespace App\Services\VideoGeneration;

/**
 * Puts the teaching scenes of a plan back in the textbook's order when (and only when) the plan's own order breaks it.
 *
 * A repair can add or rewrite a scene but cannot move one, so a scene that teaches an earlier part of the chapter after a later part would stay a
 * blocking error for ever. A scene is moved together with the worked example, practice and check scenes that follow it (they belong to its topic);
 * the opening hook and the closing recap stay where they are. Nothing is moved when the order is already acceptable, and no scene is rewritten.
 */
final class SceneOrder
{
    /** A scene may sit this many concepts behind the furthest one taught before it: the same tolerance the validator uses. */
    public const TOLERANCE = 3;

    /**
     * @param list<array<string,mixed>> $scenes
     * @param array<int|string,int> $orderOf concept id => position in the textbook
     * @param callable(array<string,mixed>):bool $revisits true for a scene that revisits ground already taught
     * @return array{0:list<array<string,mixed>>,1:list<string>} the scenes, and the ids of the scenes that changed place
     */
    public static function byTextbook(array $scenes, array $orderOf, callable $revisits): array
    {
        $scenes = array_values($scenes);
        $key = fn (array $s): ?int => ($idx = array_values(array_filter(array_map(fn ($cid) => $orderOf[(int) $cid] ?? null, (array) ($s['concept_ids'] ?? [])), fn ($x) => $x !== null))) === [] ? null : min($idx);

        // Is anything out of order by the validator's own rule?
        $maxSeen = -1;
        $broken = false;
        foreach ($scenes as $s) {
            if ($revisits($s)) {
                continue;
            }
            $idxs = array_values(array_filter(array_map(fn ($cid) => $orderOf[(int) $cid] ?? null, (array) ($s['concept_ids'] ?? [])), fn ($x) => $x !== null));
            if ($idxs === []) {
                continue;
            }
            $broken = $broken || min($idxs) < $maxSeen - self::TOLERANCE;
            $maxSeen = max($maxSeen, max($idxs));
        }
        if (!$broken || count($scenes) < 4) {
            return [$scenes, []];
        }

        $first = array_shift($scenes);
        $last = array_pop($scenes);
        // Units: a teaching scene plus what follows it that revisits or has no concepts of its own.
        $units = [];
        foreach ($scenes as $s) {
            $anchor = !$revisits($s) && $key($s) !== null;
            if ($anchor || $units === []) {
                $units[] = ['key' => $key($s) ?? -1, 'scenes' => [$s]];
            } else {
                $units[count($units) - 1]['scenes'][] = $s;
            }
        }
        $before = array_column($scenes, 'id');
        // A stable sort: units of equal position keep the order they had.
        $indexed = array_map(null, array_keys($units), $units);
        usort($indexed, fn ($a, $b) => [$a[1]['key'], $a[0]] <=> [$b[1]['key'], $b[0]]);
        $out = [$first];
        foreach ($indexed as [, $u]) {
            foreach ($u['scenes'] as $s) {
                $out[] = $s;
            }
        }
        $out[] = $last;
        $after = array_column(array_slice($out, 1, -1), 'id');
        $moved = array_values(array_filter($after, fn ($id, $i) => ($before[$i] ?? null) !== $id, ARRAY_FILTER_USE_BOTH));

        return [$out, $moved];
    }
}
