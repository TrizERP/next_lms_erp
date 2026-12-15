<?php

namespace App\Services\VideoGeneration;

/**
 * Pairs the scenes a model wrote with the scenes that were asked for, whatever numbering or shape the reply used.
 *
 * Models answer "write scenes 4, 5 and 6" with scenes numbered 1, 2, 3, with titles only, as a bare list, as one object, or cut off after
 * the first scene. Treating any of those as "the model skipped a scene" loses finished work, so a reply is matched by, in order: the exact
 * number, the title, the position within the group (local numbering), and finally order. A scene with no narration is not a scene and is
 * reported as missing so that only it is written again. Nothing here knows a subject, standard or chapter.
 */
final class SceneMatcher
{
    /**
     * The scenes inside a reply: {"scenes":[...]}, a bare list of scenes, or one scene object.
     *
     * @param array<string,mixed> $reply
     * @return list<array<string,mixed>>
     */
    public static function scenesIn(array $reply): array
    {
        $list = $reply['scenes'] ?? null;
        if (!is_array($list)) {
            $list = array_is_list($reply) ? $reply : (isset($reply['narration']) ? [$reply] : []);
        }
        // A keyed object of scenes ({"4":{...},"5":{...}}) is a list whose keys are the numbers.
        $out = [];
        foreach ($list as $key => $scene) {
            if (!is_array($scene)) {
                continue;
            }
            if (!isset($scene['number']) && is_numeric($key) && !array_is_list($list)) {
                $scene['number'] = (int) $key;
            }
            $out[] = $scene;
        }

        return $out;
    }

    /** A scene the pipeline can use: it has something to say. */
    public static function usable(array $scene): bool
    {
        return is_string($scene['narration'] ?? null) && trim($scene['narration']) !== '';
    }

    /**
     * @param list<array<string,mixed>> $scenes  scenes found in the reply (see scenesIn)
     * @param list<array{number:int,title:string}> $expected the scenes that were asked for, in order
     * @return array{matched:array<int,array<string,mixed>>,missing:list<int>} matched is keyed by the EXPECTED number
     */
    public static function match(array $scenes, array $expected): array
    {
        $matched = [];
        $left = [];
        foreach ($scenes as $s) {
            if (self::usable($s)) {
                $left[] = $s;
            }
        }
        $pending = [];
        foreach ($expected as $e) {
            $pending[(int) $e['number']] = (string) ($e['title'] ?? '');
        }

        // 1. the exact number that was asked for
        foreach ($left as $k => $s) {
            $n = (int) ($s['number'] ?? 0);
            if ($n !== 0 && isset($pending[$n]) && !isset($matched[$n])) {
                $matched[$n] = $s;
                unset($left[$k], $pending[$n]);
            }
        }
        // 2. the title
        foreach ($left as $k => $s) {
            $title = self::key((string) ($s['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            foreach ($pending as $n => $t) {
                if (self::key($t) === $title) {
                    $matched[$n] = $s;
                    unset($left[$k], $pending[$n]);
                    break;
                }
            }
        }
        // 3. local numbering: 1..k inside the group
        $order = array_values(array_map(fn ($e) => (int) $e['number'], $expected));
        foreach ($left as $k => $s) {
            $local = (int) ($s['number'] ?? 0);
            $n = $local >= 1 && $local <= count($order) ? $order[$local - 1] : null;
            if ($n !== null && isset($pending[$n])) {
                $matched[$n] = $s;
                unset($left[$k], $pending[$n]);
            }
        }
        // 4. what is left is paired in order, but only when the counts agree (otherwise it would be a guess)
        if ($left !== [] && count($left) === count($pending)) {
            foreach (array_values($left) as $i => $s) {
                $n = array_keys($pending)[$i];
                $matched[$n] = $s;
            }
            $pending = [];
        }
        ksort($matched);

        return ['matched' => $matched, 'missing' => array_keys($pending)];
    }

    private static function key(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }
}
