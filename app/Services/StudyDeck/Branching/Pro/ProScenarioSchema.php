<?php

namespace App\Services\StudyDeck\Branching\Pro;

/**
 * The ONE description of what a pro Branching Scenario act must look like: every field, its type and its word limits, and the size of each
 * list. The prompt shown to the model (ProScenarioSchema::promptBlock) and the checks that refuse a reply (ProScenarioWriter::faults) both read
 * it, so the model is never told one thing while the code checks another. A change to a limit is made here and nowhere else.
 *
 * A "path" names a field: `scene.situation`, `decision.options[2].what`, `flow.steps[1]`. Numbers in paths count from 1, as in a message a
 * person reads. `[]` in a rule stands for "each item".
 */
final class ProScenarioSchema
{
    /** Word limits by kind of text: [min, max]. The slides are read on a screen, not on paper. */
    public const WORD_LIMITS = [
        'situation' => [15, 60],
        'part' => [8, 38],
        'question' => [8, 40],
        'option' => [4, 22],
        'what' => [10, 50],
        'why' => [10, 60],
        'wrapup' => [6, 34],
        'step' => [2, 10],
    ];

    /** Every text field: path rule => [min words, max words, what it is]. */
    public const FIELDS = [
        'scene.title' => [1, 9, 'a short heading for the situation (not "Scene 1")'],
        'scene.situation' => [15, 60, 'the situation, told to "you", present tense: who, where, what has to be decided'],
        'scene.intro' => [1, 24, 'one short instruction, for example "Select a marker to see what matters."'],
        'scene.parts[].label' => [1, 4, 'a name taken from the chapter\'s own vocabulary'],
        'scene.parts[].text' => [8, 38, 'what that part is and why it matters here'],
        'decision.title' => [1, 10, 'for example "A decision for the school farm team"'],
        'decision.kicker' => [1, 8, 'for example "Scenario · School farm"'],
        'decision.question' => [8, 40, 'what should be done, as something a person does (never a quiz question)'],
        'decision.options[].text' => [4, 22, 'what the person does; no letter in front'],
        'decision.options[].title' => [1, 12, 'a heading for that answer\'s consequence screen, different for each answer'],
        'decision.options[].what' => [10, 50, 'what happens as a result'],
        'decision.options[].why' => [10, 60, 'the science behind it, taken from the chapter, different for each answer'],
        'flow.title' => [1, 10, 'a heading for the closing sequence'],
        'flow.intro' => [1, 24, 'what the student is about to watch'],
        'flow.steps[]' => [2, 10, 'a short LABEL of one step, not a sentence'],
        'flow.wrapup' => [6, 34, 'one sentence: what the student now understands'],
    ];

    /** How many items each list holds: path => [min, max]. */
    public const LISTS = [
        'scene.parts' => [ProScenarioFormat::MIN_SPOTS, 4],
        'decision.options' => [3, 3],
        'flow.steps' => [3, 5],
    ];

    /** [min, max] words for a field path such as `decision.options[2].what`, or null when the path has no word rule. */
    public static function limit(string $path): ?array
    {
        $rule = self::FIELDS[preg_replace('/\[\d+\]/', '[]', $path)] ?? null;

        return $rule === null ? null : [$rule[0], $rule[1]];
    }

    public static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** The field rules and the JSON shape, for the model. Generated from the constants above, so it cannot drift from the checks. */
    public static function promptBlock(): string
    {
        $lines = [];
        foreach (self::FIELDS as $path => [$lo, $hi, $what]) {
            $lines[] = sprintf('- %s: text, %d to %d words. %s.', $path, $lo, $hi, $what);
        }
        foreach (self::LISTS as $path => [$lo, $hi]) {
            $lines[] = sprintf('- %s: a list of %s.', $path, $lo === $hi ? "exactly $lo items" : "$lo to $hi items");
        }
        $lines[] = '- decision.options[].sound: true or false; exactly ONE of the 3 options is true.';
        $lines[] = '- conclusion: one sentence naming what the student now knows after this part.';

        return "FIELD LIMITS (every one is checked by a program; a reply that breaks one is refused, so count the words)\n" . implode("\n", $lines) . "\n\n"
            . "Reply with this JSON and nothing else:\n"
            . "{\n"
            . '  "scene": {"title": "...", "situation": "...", "intro": "...", "parts": [{"label": "...", "text": "..."}]},' . "\n"
            . '  "decision": {"title": "...", "kicker": "...", "question": "...", "options": [{"text": "...", "sound": false, "title": "...", "what": "...", "why": "..."}]},' . "\n"
            . '  "flow": {"title": "...", "intro": "...", "steps": ["..."], "wrapup": "..."},' . "\n"
            . '  "conclusion": "..."' . "\n"
            . '}';
    }

    /**
     * Reads a value by path from a normalised act.
     *
     * @param array<string,mixed> $w
     */
    public static function get(array $w, string $path): mixed
    {
        $node = $w;
        foreach (self::segments($path) as [$key, $index]) {
            if (! is_array($node) || ! array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
            if ($index !== null) {
                if (! is_array($node) || ! array_key_exists($index - 1, $node)) {
                    return null;
                }
                $node = $node[$index - 1];
            }
        }

        return $node;
    }

    /**
     * Writes a value by path, only where the path already exists in the act (a repair replaces a field; it never adds one).
     *
     * @param array<string,mixed> $w
     * @return array<string,mixed>|null the act with the value replaced, or null when the path is not there
     */
    public static function with(array $w, string $path, mixed $value): ?array
    {
        if (self::get($w, $path) === null) {
            return null;
        }
        $ref = &$w;
        foreach (self::segments($path) as [$key, $index]) {
            $ref = &$ref[$key];
            if ($index !== null) {
                $ref = &$ref[$index - 1];
            }
        }
        $ref = $value;

        return $w;
    }

    /** @return array<int,array{0:string,1:?int}> */
    private static function segments(string $path): array
    {
        $out = [];
        foreach (explode('.', $path) as $part) {
            if (! preg_match('/^([a-z_]+)(?:\[(\d+)\])?$/', $part, $m)) {
                return [];
            }
            $out[] = [$m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null];
        }

        return $out;
    }

    /**
     * Every text in the act with its path, for the checks that look at wording rather than size.
     *
     * @param array<string,mixed> $w
     * @return array<string,string>
     */
    public static function leaves(array $w): array
    {
        $out = [];
        $walk = function (mixed $node, string $path) use (&$walk, &$out): void {
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    $walk($v, is_int($k) ? $path . '[' . ($k + 1) . ']' : ($path === '' ? (string) $k : $path . '.' . $k));
                }
            } elseif (is_string($node)) {
                $out[$path] = $node;
            }
        };
        $walk($w, '');

        return $out;
    }
}
