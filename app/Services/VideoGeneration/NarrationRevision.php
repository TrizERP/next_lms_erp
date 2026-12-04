<?php

namespace App\Services\VideoGeneration;

/**
 * Tracks which scenes' narration was changed after the plan was first written (or last approved), so the teacher is asked to approve the REVISED
 * narration before anything is spoken or rendered again.
 *
 * `revision.scenes[id]` keeps the narration as it was when the plan was last approved ("from"). A scene whose narration is changed back to that text
 * drops out of the list. Voice, timings and subtitles are not stored with the plan: they are made from the narration at render time, and the voice
 * cache is keyed by the words, so only the revised scenes are spoken again.
 */
final class NarrationRevision
{
    /**
     * @param list<array<string,mixed>> $before scenes as stored
     * @param list<array<string,mixed>> $after  scenes as edited
     * @param array<string,array<string,mixed>> $prior the revision.scenes already recorded
     * @return array<string,array{from:string,at:string}> the scenes whose narration differs from the approved one
     */
    public static function track(array $before, array $after, array $prior): array
    {
        $original = [];
        foreach ($before as $s) {
            $original[(string) $s['id']] = (string) ($prior[(string) $s['id']]['from'] ?? $s['narration']);
        }
        $out = [];
        foreach ($after as $s) {
            $id = (string) $s['id'];
            if (isset($original[$id]) && self::same($original[$id], (string) $s['narration']) === false) {
                $out[$id] = ['from' => $original[$id], 'at' => (string) ($prior[$id]['at'] ?? now()->toIso8601String())];
            }
        }

        return $out;
    }

    private static function same(string $a, string $b): bool
    {
        return Narration::clean($a) === Narration::clean($b);
    }
}
