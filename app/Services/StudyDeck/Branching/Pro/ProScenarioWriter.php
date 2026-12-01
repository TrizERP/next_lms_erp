<?php

namespace App\Services\StudyDeck\Branching\Pro;

use App\Services\StudyDeck\Contracts\Completer;
use App\Services\StudyDeck\ExtractsJson;
use App\Services\StudyDeck\Story\StoryActs;
use App\Services\StudyDeck\Story\StoryFigures;
use App\Services\StudyDeck\Story\StorySkeleton;
use App\Services\StudyDeck\Story\StoryTemplate;

/**
 * Writes the words of ONE act of a pro Branching Scenario: a scene to explore, a decision with an answer for each approach, what
 * each answer leads to, and a short closing sequence for the sound path.
 *
 * The model writes TEXT ONLY. The structure (how many slides, which answer opens which slide, where each button goes) is built by
 * code in ProScenarioBuilder, so the model cannot produce a branch that leads nowhere.
 *
 * NOTHING INVALID IS EVER RETURNED. The prompt carries the exact field limits (ProScenarioSchema, the same constants the checks read).
 * Whatever comes back is checked field by field against that schema and against the chapter (no invented figures, one sound answer, no
 * quiz wording). When a check fails, ONLY the failing fields are sent back to the model with the exact reason (never the whole lesson
 * again), the corrected fields replace the faulty ones, and the act is checked again: at most MAX_REPAIRS times. If it still fails the
 * writer throws, the job fails with the reason, and nothing is stored.
 */
class ProScenarioWriter
{
    use ExtractsJson;

    /** Word limits by kind of text: [min, max]. Kept under its old name; the values live in ProScenarioSchema. */
    public const LIMITS = ProScenarioSchema::WORD_LIMITS;

    /** The most times the failing fields are sent back (and the most times an unreadable reply is asked for again). */
    public const MAX_REPAIRS = 3;

    /** @var array<int,string> raw replies, kept so a refusal can be examined */
    public array $replies = [];

    public function __construct(private readonly Completer $completer)
    {
    }

    /**
     * @param array<string,mixed> $context ConceptContextBuilder::assemble()
     * @param array<string,mixed> $map LearningPlanBuilder::build()
     * @param array<string,mixed> $act StoryActs::plan() entry
     * @return array{written:array<string,mixed>,notes:array<int,string>,repairs:int}
     *
     * @throws \RuntimeException when the model's answer cannot be made to pass the checks
     */
    public function write(array $context, array $map, array $act, ?string $method = null): array
    {
        $title = (string) $act['title'];
        $prompt = $this->prompt($context, $map, $act, $method);
        $notes = [];
        $w = null;
        $unreadable = '';

        // The first write. A reply that is not JSON at all is asked for again in full (there is nothing to repair), never more than 3 times.
        for ($try = 0; $try < self::MAX_REPAIRS && $w === null; $try++) {
            $ask = $try === 0 ? $prompt : $prompt . "\n\nYOUR PREVIOUS ANSWER COULD NOT BE READ AS JSON ($unreadable). Reply with the one JSON object only.";
            $reply = $this->completer->complete(self::system(), $ask, 12000);
            $this->replies[] = $reply;
            try {
                $w = self::normalise($this->extractJson($reply));
            } catch (\RuntimeException $e) {
                $unreadable = mb_substr($e->getMessage(), 0, 80);
                $notes[] = 'Act "' . $title . '": the reply was not readable (' . $unreadable . ').';
            }
        }
        if ($w === null) {
            throw new \RuntimeException('Act "' . $title . '" could not be written: the model\'s reply was not readable after ' . self::MAX_REPAIRS . ' tries.');
        }

        $faults = self::allFaults($w, $context, $map);
        $repairs = 0;
        while ($faults !== [] && $repairs < self::MAX_REPAIRS) {
            $repairs++;
            $targets = self::targets($faults);
            $reply = $this->completer->complete(self::system(), $this->repairPrompt($w, $faults, $targets, $title), 6000);
            $this->replies[] = $reply;
            try {
                $fix = $this->extractJson($reply);
            } catch (\RuntimeException) {
                $notes[] = 'Act "' . $title . '": repair ' . $repairs . ' of ' . self::MAX_REPAIRS . ' was not readable.';
                continue;
            }
            [$w, $applied] = self::applyRepair($w, $fix, $targets);
            $faults = self::allFaults($w, $context, $map);
            $notes[] = 'Act "' . $title . '": repair ' . $repairs . ' of ' . self::MAX_REPAIRS . ' replaced ' . $applied . ' of ' . count($targets) . ' field(s); ' . ($faults === [] ? 'now valid' : count($faults) . ' finding(s) left') . '.';
        }

        if ($faults !== []) {
            throw new \RuntimeException('Act "' . $title . '" could not be written to the rules after ' . $repairs . ' repair attempt(s): ' . implode(' ', array_slice(array_column($faults, 'message'), 0, 4)));
        }

        return ['written' => $w, 'notes' => $notes, 'repairs' => $repairs];
    }

    private static function system(): string
    {
        return 'You write interactive branching-scenario lessons for school students. You reply with one JSON object and nothing else. Every fact comes from the chapter text you are given; you never invent science, measurements or numbers.';
    }

    /**
     * Every finding about an act, size rules and chapter rules together, each with the path of the field it is about.
     *
     * @param array<string,mixed> $w
     * @param array<string,mixed> $context
     * @param array<string,mixed> $map
     * @return array<int,array{path:string,message:string}>
     */
    private static function allFaults(array $w, array $context, array $map): array
    {
        return array_merge(self::faults($w), self::groundingFaults($w, $context, $map));
    }

    /**
     * The fields to send back: each failing path once, and a path inside a failing list or section is covered by that bigger path.
     *
     * @param array<int,array{path:string,message:string}> $faults
     * @return array<int,string>
     */
    private static function targets(array $faults): array
    {
        $paths = array_values(array_unique(array_column($faults, 'path')));
        $paths = array_values(array_filter($paths, function (string $p) use ($paths): bool {
            foreach ($paths as $q) {
                if ($q !== $p && (str_starts_with($p, $q . '.') || str_starts_with($p, $q . '['))) {
                    return false;
                }
            }

            return true;
        }));
        sort($paths);

        return $paths;
    }

    /**
     * Puts the corrected fields into the act. Only a field that was asked for is replaced, and only by a value of the same kind (text for a
     * text field, a list or object for a list or object); everything else the model sent back is ignored, so a repair can never touch a field that
     * was already valid.
     *
     * @param array<string,mixed> $w
     * @param array<string,mixed> $fix the model's reply: path => new value
     * @param array<int,string> $targets
     * @return array{0:array<string,mixed>,1:int} the act and how many fields were replaced
     */
    private static function applyRepair(array $w, array $fix, array $targets): array
    {
        $applied = 0;
        foreach ($targets as $path) {
            if (! array_key_exists($path, $fix)) {
                continue;
            }
            $current = ProScenarioSchema::get($w, $path);
            $new = $fix[$path];
            if (is_array($current) ? ! is_array($new) : ! is_scalar($new)) {
                continue;
            }
            $next = ProScenarioSchema::with($w, $path, is_array($new) ? $new : (string) $new);
            if ($next !== null) {
                $w = $next;
                $applied++;
            }
        }

        // The same shaping as a first reply gets (trimmed text, lists as lists), so a repaired list is checked exactly like a written one.
        return [self::normalise($w), $applied];
    }

    /**
     * @param array<string,mixed> $w
     * @param array<int,array{path:string,message:string}> $faults
     * @param array<int,string> $targets
     */
    private function repairPrompt(array $w, array $faults, array $targets, string $topic): string
    {
        $blocks = [];
        foreach ($targets as $path) {
            $why = [];
            foreach ($faults as $f) {
                if ($f['path'] === $path || str_starts_with($f['path'], $path . '.') || str_starts_with($f['path'], $path . '[')) {
                    $why[] = '  * ' . $f['message'];
                }
            }
            $limit = ProScenarioSchema::limit($path);
            $blocks[] = '"' . $path . '"' . ($limit ? " (text, $limit[0] to $limit[1] words)" : '') . "\n  current value: " . json_encode(ProScenarioSchema::get($w, $path), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . "\n  what is wrong:\n" . implode("\n", array_values(array_unique($why)));
        }
        $keys = implode(', ', array_map(fn (string $p) => '"' . $p . '"', $targets));

        return "Some fields of a school lesson part (topic: \"$topic\") broke the rules. Rewrite ONLY the fields listed below so that each one obeys its rules. Keep the meaning, the language and the script of the current value. Add no new facts and write no number that the current text does not already contain. Do not touch anything else.\n\n"
            . implode("\n\n", $blocks)
            . "\n\nCount the words of every text before you answer. Reply with one JSON object and nothing else, whose keys are exactly these paths: $keys. A text field's value is a string; a list's value is the whole corrected list. For example: {\"flow.steps[1]\": \"New short label\"}";
    }

    /**
     * The model's JSON in the shape the rest of the code reads: strings trimmed, the lists as lists, a flag for the sound answer.
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function normalise(array $raw): array
    {
        $s = fn ($v): string => trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : ''));
        $scene = (array) ($raw['scene'] ?? []);
        $decision = (array) ($raw['decision'] ?? []);
        $flow = (array) ($raw['flow'] ?? []);

        return [
            'scene' => [
                'title' => $s($scene['title'] ?? ''),
                'situation' => $s($scene['situation'] ?? ''),
                'intro' => $s($scene['intro'] ?? ''),
                'parts' => array_values(array_map(
                    fn ($p) => ['label' => $s($p['label'] ?? ''), 'text' => $s($p['text'] ?? '')],
                    array_filter((array) ($scene['parts'] ?? []), 'is_array')
                )),
            ],
            'decision' => [
                'title' => $s($decision['title'] ?? ''),
                'kicker' => $s($decision['kicker'] ?? ''),
                'question' => $s($decision['question'] ?? ''),
                'options' => array_values(array_map(
                    fn ($o) => [
                        'text' => $s($o['text'] ?? ''), 'sound' => filter_var($o['sound'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'title' => $s($o['title'] ?? ''), 'what' => $s($o['what'] ?? ''), 'why' => $s($o['why'] ?? ''),
                    ],
                    array_filter((array) ($decision['options'] ?? []), 'is_array')
                )),
            ],
            'flow' => [
                'title' => $s($flow['title'] ?? ''),
                'intro' => $s($flow['intro'] ?? ''),
                'steps' => array_values(array_filter(array_map(fn ($x) => $s(is_array($x) ? ($x['label'] ?? '') : $x), (array) ($flow['steps'] ?? [])), fn ($x) => $x !== '')),
                'wrapup' => $s($flow['wrapup'] ?? ''),
            ],
            'conclusion' => $s($raw['conclusion'] ?? ($flow['wrapup'] ?? '')),
        ];
    }

    /**
     * The rules that need no chapter text: sizes, the one sound answer, wording.
     *
     * @param array<string,mixed> $w ProScenarioWriter::normalise()
     * @return array<int,string>
     */
    public static function check(array $w): array
    {
        return array_column(self::faults($w), 'message');
    }

    /**
     * Same rules as check(), each finding with the path of the field it is about.
     *
     * @param array<string,mixed> $w ProScenarioWriter::normalise()
     * @return array<int,array{path:string,message:string}>
     */
    public static function faults(array $w): array
    {
        $e = [];
        $add = function (string $path, string $message) use (&$e): void {
            $e[] = ['path' => $path, 'message' => $message];
        };
        // One size rule for every text field, read from the schema the model was shown.
        $size = function (string $path, string $text) use ($add): void {
            [$lo, $hi] = ProScenarioSchema::limit($path) ?? [1, 10000];
            $n = ProScenarioSchema::words($text);
            if ($n < $lo || $n > $hi) {
                $add($path, "$path must be $lo to $hi words (it is $n).");
            }
        };

        $scene = $w['scene'];
        $size('scene.title', $scene['title']);
        $size('scene.situation', $scene['situation']);
        $size('scene.intro', $scene['intro']);
        $parts = $scene['parts'];
        [$partsLo, $partsHi] = ProScenarioSchema::LISTS['scene.parts'];
        if (count($parts) < $partsLo || count($parts) > $partsHi) {
            $add('scene.parts', "scene.parts must list $partsLo to $partsHi parts to explore, 3 is best (it lists " . count($parts) . ').');
        }
        $labels = [];
        foreach ($parts as $k => $p) {
            $at = 'scene.parts[' . ($k + 1) . ']';
            $size("$at.label", $p['label']);
            if (mb_strlen($p['label']) > 34) {
                $add("$at.label", "$at.label is too long (at most 34 characters).");
            }
            if (isset($labels[mb_strtolower($p['label'])])) {
                $add("$at.label", "$at.label repeats another part.");
            }
            $labels[mb_strtolower($p['label'])] = true;
            $size("$at.text", $p['text']);
        }

        $d = $w['decision'];
        $size('decision.title', $d['title']);
        $size('decision.kicker', $d['kicker']);
        $size('decision.question', $d['question']);
        $options = $d['options'];
        [$optLo, $optHi] = ProScenarioSchema::LISTS['decision.options'];
        if (count($options) < $optLo || count($options) > $optHi) {
            $add('decision.options', "decision.options must hold exactly $optLo answers (it holds " . count($options) . ').');
        }
        $sound = count(array_filter($options, fn ($o) => $o['sound']));
        if (count($options) === 3 && $sound !== 1) {
            $add('decision.options', 'Exactly one of the 3 options must have "sound": true (it is ' . $sound . ').');
        }
        $texts = [];
        foreach ($options as $k => $o) {
            $at = 'decision.options[' . ($k + 1) . ']';
            $size("$at.text", $o['text']);
            $size("$at.title", $o['title']);
            $size("$at.what", $o['what']);
            $size("$at.why", $o['why']);
            if (preg_match('/^\(?[A-Da-d][).:]\s/', $o['text'])) {
                $add("$at.text", "$at.text must not start with a letter such as A) or B.");
            }
            if (isset($texts[mb_strtolower($o['text'])])) {
                $add("$at.text", "$at.text repeats another answer.");
            }
            $texts[mb_strtolower($o['text'])] = true;
        }
        // No answer may give itself away by a word like never, always, guess; and the answers should look alike in length.
        $tell = array_filter($options, fn ($o) => StorySkeleton::givesAway($o['text']));
        if ($tell !== [] && count($tell) < count($options)) {
            foreach ($tell as $k => $o) {
                $add('decision.options[' . ($k + 1) . '].text', 'The answer "' . mb_substr($o['text'], 0, 50) . '" gives itself away with a word like never, always, guess or blindly; write every answer as an approach a sensible student could take, in the same tone.');
            }
        }
        $lengths = array_map(fn ($o) => ProScenarioSchema::words($o['text']), $options);
        if ($lengths !== [] && max($lengths) > 2 * max(1, min($lengths)) + 4) {
            $longest = array_search(max($lengths), $lengths, true);
            $add('decision.options[' . ($longest + 1) . '].text', 'The answers differ too much in length (this one is much longer than the shortest); the longest answer must not be the sound one by habit.');
        }
        $seen = [];
        foreach ($options as $k => $o) {
            $why = mb_strtolower($o['why']);
            if (isset($seen[$why])) {
                $add('decision.options[' . ($k + 1) . '].why', 'Every answer needs its own "why" (this one repeats another).');
            }
            $seen[$why] = true;
        }

        $f = $w['flow'];
        $size('flow.title', $f['title']);
        $size('flow.intro', $f['intro']);
        [$stepLo, $stepHi] = ProScenarioSchema::LISTS['flow.steps'];
        if (count($f['steps']) < $stepLo || count($f['steps']) > $stepHi) {
            $add('flow.steps', "flow.steps must hold $stepLo to $stepHi steps (it holds " . count($f['steps']) . ').');
        }
        foreach ($f['steps'] as $k => $st) {
            $size('flow.steps[' . ($k + 1) . ']', $st);
        }
        $size('flow.wrapup', $f['wrapup']);

        // Wording rules, reported on the exact field that breaks them.
        foreach (ProScenarioSchema::leaves($w) as $path => $text) {
            if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text)) {
                $add($path, "$path contains an emoji.");
            }
            if (preg_match('/\b(?:which of the following|true or false|choose the correct|select the correct)\b/i', $text)) {
                $add($path, "$path reads like a quiz question; a decision is something the student does in the situation.");
            }
        }

        return $e;
    }

    /**
     * No figure the chapter does not contain, and every part label drawn from the chapter's own words.
     *
     * @param array<string,mixed> $w
     * @return array<int,string>
     */
    public static function grounding(array $w, array $context, array $map): array
    {
        return array_column(self::groundingFaults($w, $context, $map), 'message');
    }

    /**
     * @param array<string,mixed> $w
     * @return array<int,array{path:string,message:string}>
     */
    public static function groundingFaults(array $w, array $context, array $map): array
    {
        $allowed = StoryFigures::allowed($context, $map);
        $e = [];
        // [where it is named in a message, the path to send back, its text]
        $regions = [
            ['The scene', 'scene', $w['scene']['title'] . ' ' . $w['scene']['situation'] . ' ' . $w['scene']['intro'] . ' ' . implode(' ', array_map(fn ($p) => $p['label'] . ' ' . $p['text'], $w['scene']['parts']))],
            ['The decision', 'decision.question', $w['decision']['title'] . ' ' . $w['decision']['question']],
            ['The closing sequence', 'flow', $w['flow']['title'] . ' ' . $w['flow']['intro'] . ' ' . implode(' ', $w['flow']['steps']) . ' ' . $w['flow']['wrapup']],
        ];
        foreach ($w['decision']['options'] as $k => $o) {
            $regions[] = ['Answer ' . ($k + 1), 'decision.options[' . ($k + 1) . ']', $o['text'] . ' ' . $o['title'] . ' ' . $o['what'] . ' ' . $o['why']];
        }
        foreach ($regions as [$where, $path, $text]) {
            foreach (StoryFigures::errors($where, $text, $allowed) as $message) {
                $e[] = ['path' => $path, 'message' => $message];
            }
        }

        return $e;
    }

    /**
     * @param array<string,mixed> $context
     * @param array<string,mixed> $map
     * @param array<string,mixed> $act
     */
    private function prompt(array $context, array $map, array $act, ?string $method): string
    {
        $mission = $act['kind'] === StoryActs::MISSION;
        $ids = $mission ? $act['required_ids'] : $act['concept_ids'];
        $concepts = [];
        foreach ($ids as $id) {
            $c = $map['concepts'][$id] ?? null;
            if ($c) {
                $concepts[] = ['name' => $c['name'], 'definition' => $c['definition'] ?? '', 'common_wrong_ideas' => array_values(array_filter(array_column((array) ($c['misconceptions'] ?? []), 'wrong_idea')))];
            }
        }
        $input = json_encode(['topic' => $act['title'], 'about' => $act['description'] ?? '', 'concepts_to_teach' => $concepts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $methodLine = $method !== null && ($m = StoryTemplate::methodRule($method)) !== null ? "\n- TEACHING METHOD: $m" : '';
        $scope = $mission
            ? 'This is the FINAL MISSION: one realistic situation that needs several of the ideas below working together. Apply the chapter; do not introduce new ideas. Many ideas must fit, so be BRIEF: every field has a hard maximum, and a closing step is a label of a few words, not a sentence.'
            : 'This lesson part is about the topic below. Every idea listed in concepts_to_teach must be needed to understand the situation, the answers or the explanations.';
        $schema = ProScenarioSchema::promptBlock();

        return <<<PROMPT
Write ONE part of an interactive branching scenario for a school student (about 13 to 14 years old). The student explores a real situation, makes a decision, and finds out what that choice leads to. The structure is fixed; you write only the words.

{$scope}

What the student does, in order:
1. EXPLORE: a picture of the situation with 3 or 4 parts they can open ("scene"). Each part explains one thing that matters for the decision.
2. DECIDE: a question about what to do, with exactly 3 answers ("decision"). Exactly ONE answer is the sound one; the other two are things a sensible student might really do but that are weaker, with a real reason why.
3. SEE THE CONSEQUENCE: each answer opens its own screen saying what happens and why. Nobody is told "wrong"; a weaker answer shows what it misses.
4. WATCH: a short sequence of 3 to 5 steps that tells how the sound path works ("flow").

Rules
- The situation is concrete and told to "you" (the student or a person in the story), in the present tense: who, where, what has to be decided. Not a list of facts.
- The decision question is NOT a quiz question (never "which of the following"). Each answer is something a person does in the situation.
- All three answers have a similar length and tone; no giveaway words such as never, always, just, guess, blindly. Put the sound answer in ANY position. Every answer has its own "title" and its own "why".
- LANGUAGE: write every word the student reads in the language of the CHAPTER TEXT below (a Hindi chapter is written in Hindi, an English chapter in English), in the same script. Only the JSON keys stay in English.
- Every fact, term and number comes from the CHAPTER TEXT or the concept definitions. Invent no science, measurements or results. Write no number the chapter text does not contain (say "many", "a few" instead). No emoji.{$methodLine}

{$schema}

PART DATA
{$input}

CHAPTER TEXT (the only source of facts)
{$context['ground_truth']}
PROMPT;
    }
}
