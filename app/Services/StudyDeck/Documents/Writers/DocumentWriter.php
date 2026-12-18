<?php

namespace App\Services\StudyDeck\Documents\Writers;

use App\Services\StudyDeck\Contracts\Completer;
use App\Services\StudyDeck\Documents\DocumentKind;
use App\Services\StudyDeck\ExtractsJson;

/**
 * The part every study-document writer shares: asking the model for structured JSON in chunks, tolerating a reply
 * that is not JSON, asking again for what is missing, and asking once more for what breaks the rules.
 *
 * It is the same discipline as the lesson deck's SlideContentGenerator (the model writes STRUCTURED fields and code
 * owns the markup; a chunk costs a few items, never the document; one retry, one repair round) so a document is no
 * less reliable than a deck. A subclass supplies what is specific to its kind: the prompt, how a raw reply is
 * cleaned, and what counts as a problem. Nothing here knows a subject, a chapter or a concept name.
 */
abstract class DocumentWriter
{
    use ExtractsJson;

    public const BLOOM = ['remember', 'understand', 'apply', 'analyze', 'evaluate', 'create'];

    /** @var array<int,string> every raw model reply, kept so a rejected document can be inspected */
    public array $replies = [];

    /** How many times an item that fails its rules is sent back to be rewritten before the document is judged. */
    protected const REPAIR_ROUNDS = 3;

    /** Further rewrites, one item at a time, for an item the group rounds could not fix. */
    protected const SOLO_REPAIR_ROUNDS = 2;

    public function __construct(protected readonly Completer $completer, protected readonly int $chunkSize = 6)
    {
    }

    abstract public function kind(): DocumentKind;

    /**
     * The shared ground rules, repeated in every prompt because every call is a separate conversation.
     */
    protected const GROUND_RULES = <<<'RULES'
- Every fact, definition, number, name, formula and example comes from the CHAPTER TEXT at the end. If the concept data and the chapter text disagree, the chapter text wins. You add nothing from outside it.
- Use the chapter text's own wording for definitions and for anything a learner must reproduce exactly.
- Plain sentence-case language. Address the learner as "you". No emoji, no exclamation marks, no Markdown, no HTML.
- Write all prose, titles, summaries, explanations, examples, and student-facing text in the language and script of the CHAPTER TEXT (for a Hindi chapter, write in Hindi Devanagari script). Keep only JSON keys, enum values, and any explicitly required prefix like "I can" or "Students will" in English where the schema asks for them.
RULES;

    /**
     * The numbers in the strings of $item that none of $allowed contains: the validator's grounding rule, applied while the
     * model can still be asked to fix them (a number it worked out for an example the chapter does not give would otherwise only
     * be found when the whole document is rejected, again on the next run with the same example).
     *
     * `$allowed` is the chapter text and whatever else the model was shown. A "step 2" or a slide number is not a claim, and
     * `$procedure` names fields (by key) that hold what the teacher or students do: group sizes and minutes up to 60 are
     * not claims there either (the validator's own rule for those fields).
     *
     * @param array<string,mixed> $item
     * @param array<int,string> $allowed
     * @param array<int,string> $procedure keys whose strings are procedure
     * @return array<int,string>
     */
    public static function ungroundedNumbers(array $item, array $allowed, array $procedure = []): array
    {
        $text = '';
        $steps = '';
        $collect = function ($value, bool $inProcedure) use (&$collect, &$text, &$steps, $procedure): void {
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $collect($v, $inProcedure || in_array($k, $procedure, true));
                }
            } elseif (is_string($value)) {
                if ($inProcedure) {
                    $steps .= ' ' . $value;
                } else {
                    $text .= ' ' . $value;
                }
            }
        };
        $collect($item, false);
        $steps = preg_replace('/(?<![\d.,])([1-9]|[1-5][0-9]|60)(?![\d]|[.,]\d)/', '', $steps) ?? $steps;
        $text = preg_replace('/\b(?:slide|step)\s+\d+\b/i', '', $text . ' ' . $steps) ?? $text;

        $pool = mb_strtolower(implode(' ', $allowed));
        preg_match_all('/\d+(?:[.,]\d+)?/u', $text, $found);
        $bad = [];
        foreach (array_unique($found[0]) as $number) {
            if (!preg_match('/(?<![\d.])' . preg_quote($number, '/') . '(?![\d])/u', $pool)) {
                $bad[] = $number;
            }
        }

        return $bad;
    }

    /**
     * What a number in the wording may come from: the chapter text, the concepts' own names and definitions, and the questions
     * the model was shown (the sources the validator's grounding check allows). @param array<int,mixed> $shown further text, any depth
     * @return array<int,string>
     */
    protected static function numbersAllowedFrom(array $context, array $map, array $shown = []): array
    {
        $allowed = [(string) ($context['ground_truth'] ?? '')];
        foreach ((array) ($map['concepts'] ?? []) as $c) {
            $allowed[] = (string) ($c['name'] ?? '') . ' ' . (string) ($c['definition'] ?? '');
        }
        array_walk_recursive($shown, function ($value) use (&$allowed): void {
            if (is_string($value)) {
                $allowed[] = strip_tags($value);
            }
        });

        return $allowed;
    }

    /** The instruction a model gets back for numbers that are not in the chapter text. @param array<int,string> $numbers */
    protected static function numberProblem(array $numbers): string
    {
        return 'These numbers are not in the chapter text or in the questions you were shown: ' . implode(', ', array_slice($numbers, 0, 12))
            . '. Use only numbers that the chapter text gives. If an example needs a result the chapter does not state, say what is to be done with the chapter\'s own numbers instead of working out a new one.';
    }

    protected function ask(string $system, string $prompt, int $maxTokens): string
    {
        return $this->replies[] = $this->completer->complete($system, $prompt, $maxTokens);
    }

    /** The reply as an array, or null when it is not JSON. A reply that is not JSON is a reason to ask again, not a crash. */
    protected function readJson(string $reply): ?array
    {
        try {
            return $this->extractJson($reply);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Ask for one item per work item, in chunks.
     *
     * For each chunk: ask; ask again once for any item the reply left out; then check what came back against the
     * rules and, if anything breaks them, ask ONCE MORE for just those items, showing the model its own text and
     * what is wrong. An item that is still missing after the retry stops the run (a document with a hole in it is
     * worse than none); an item that still breaks a rule is kept and left for the validator to report.
     *
     * @param array<int|string,array<string,mixed>> $work work items by key (a concept id, an activity id)
     * @param callable(array<int|string,array<string,mixed>>):string $prompt the prompt for a set of work items
     * @param callable(array<string,mixed>,array<int|string,array<string,mixed>>):array<int|string,array<string,mixed>> $parse a decoded reply -> cleaned items by key (only keys that were asked for)
     * @param callable(array<string,mixed>,array<string,mixed>):array<int,string> $problems cleaned item, its work item -> what is wrong with it
     * @param callable(int,int):void|null $progress
     * @return array<int|string,array<string,mixed>> cleaned items by key
     */
    protected function inChunks(array $work, string $system, int $maxTokens, string $what, callable $prompt, callable $parse, callable $problems, ?callable $progress = null): array
    {
        $done = [];

        foreach (array_chunk($work, $this->chunkSize, true) as $chunk) {
            $got = $this->take($this->ask($system, $prompt($chunk), $maxTokens), $parse, $chunk);

            $missing = array_diff_key($chunk, $got);
            if ($missing) {
                $retry = $prompt($chunk) . "\n\nYour reply was missing " . $what . ' for: ' . implode(', ', array_map(fn ($k) => $this->label($chunk[$k], (string) $k), array_keys($missing)))
                    . ' (or had them malformed). Return ALL of the items above again, complete, as strictly valid JSON.';
                $got = $this->take($this->ask($system, $retry, $maxTokens), $parse, $chunk) + $got;
            }

            // A reply with a bracket out of place (or cut short) loses EVERY item in it, twice in a row if the reply is long. One item per
            // request is short enough to come back whole, so each item still missing is asked for alone before the run is stopped.
            foreach (array_keys(array_diff_key($chunk, $got)) as $key) {
                $one = [$key => $chunk[$key]];
                for ($solo = 0; $solo < self::SOLO_REPAIR_ROUNDS && !isset($got[$key]); $solo++) {
                    $took = $this->take($this->ask($system, $prompt($one) . "\n\nReturn ONLY this one item, as strictly valid JSON in which every bracket is closed in the right order.", $maxTokens), $parse, $one);
                    if (isset($took[$key])) {
                        $got[$key] = $took[$key];
                    }
                }
            }

            $still = array_diff_key($chunk, $got);
            if ($still) {
                throw new \RuntimeException('No ' . $what . ' was written for ' . implode('; ', array_map(fn ($k) => $this->label($chunk[$k], (string) $k), array_keys($still))) . '.');
            }

            // Up to REPAIR_ROUNDS rewrites, each only for the items still wrong: a single round left a 35-word row in a 32-word limit
            // and the whole document failed at the end. A rewrite replaces an item unless it is worse.
            for ($round = 0; $round < self::REPAIR_ROUNDS; $round++) {
                $issues = [];
                foreach ($got as $key => $item) {
                    if ($found = $problems($item, $chunk[$key])) {
                        $issues[$key] = $found;
                    }
                }
                if (!$issues) {
                    break;
                }
                $notes = [];
                foreach ($issues as $key => $found) {
                    $notes[] = $this->label($chunk[$key], (string) $key) . ': ' . implode(' ', $found) . ' Your current text: ' . json_encode($got[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                $fix = $prompt(array_intersect_key($chunk, $issues))
                    . "\n\nThese need fixing. Rewrite each one IN FULL, fixing what is wrong and keeping what was good. Where a word is over its limit, remove ONLY the extra words and keep the meaning and the rest of the wording as it is; where a word count is under, add only what is missing. Count the words of your new text before answering. Where a number is not in the chapter, remove it or replace it with what the chapter says:\n" . implode("\n", $notes);
                $fixed = $this->take($this->ask($system, $fix, $maxTokens), $parse, array_intersect_key($chunk, $issues));
                foreach ($fixed as $key => $item) {
                    if (count($problems($item, $chunk[$key])) <= count($issues[$key])) {
                        $got[$key] = $item;
                    }
                }
            }

            // What is still wrong is rewritten ALONE: a rewrite of several items at once keeps changing the ones that were right, and
            // an item one word over its limit failed whole documents after the group rounds.
            foreach ($got as $key => $item) {
                for ($solo = 0; $solo < self::SOLO_REPAIR_ROUNDS; $solo++) {
                    $found = $problems($got[$key], $chunk[$key]);
                    if (!$found) {
                        break;
                    }
                    $one = [$key => $chunk[$key]];
                    $fix = $prompt($one) . "\n\nThis one needs fixing. Rewrite it IN FULL: remove ONLY the extra words where a limit is exceeded and keep the meaning and the rest of the wording; count the words before answering; remove or replace any number the chapter does not give:\n"
                        . $this->label($chunk[$key], (string) $key) . ': ' . implode(' ', $found) . ' Your current text: ' . json_encode($got[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $fixed = $this->take($this->ask($system, $fix, $maxTokens), $parse, $one);
                    if (isset($fixed[$key]) && count($problems($fixed[$key], $chunk[$key])) <= count($found)) {
                        $got[$key] = $fixed[$key];
                    }
                }
            }

            $done += $got;
            if ($progress) {
                $progress(count($done), count($work));
            }
        }

        return $done;
    }

    /**
     * @param callable(array<string,mixed>,array<int|string,array<string,mixed>>):array<int|string,array<string,mixed>> $parse
     * @param array<int|string,array<string,mixed>> $chunk
     * @return array<int|string,array<string,mixed>>
     */
    private function take(string $reply, callable $parse, array $chunk): array
    {
        $json = $this->readJson($reply);

        return $json === null ? [] : $parse($json, $chunk);
    }

    /** What an item is called in a message to the model: its name when it has one, otherwise its key. */
    protected function label(array $item, string $key): string
    {
        return (string) ($item['name'] ?? $item['title'] ?? $key);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Cleaning: a model sometimes returns a list where text was asked for, or text where a list was; flatten it
    // rather than crash, and never let a stray type reach the stored document.

    protected function str(mixed $v): string
    {
        if (is_array($v)) {
            $v = implode(' ', array_map(fn ($x) => $this->str($x), array_values($v)));
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $v));
    }

    protected function nullable(mixed $v): ?string
    {
        $s = $this->str($v);

        return $s === '' ? null : $s;
    }

    /**
     * A list of non-empty strings, at most `$max` of them.
     *
     * @return array<int,string>
     */
    protected function strings(mixed $v, int $max): array
    {
        if (is_string($v)) {
            $v = [$v];
        }

        return array_slice(array_values(array_filter(array_map(fn ($x) => $this->str($x), (array) $v), fn ($s) => $s !== '')), 0, $max);
    }

    protected function bloom(mixed $v): string
    {
        $b = strtolower($this->str($v));
        $b = $b === 'analyse' ? 'analyze' : $b;

        return in_array($b, self::BLOOM, true) ? $b : 'understand';
    }

    protected function dok(mixed $v): int
    {
        return in_array((int) $v, [1, 2, 3, 4], true) ? (int) $v : 2;
    }

    protected function minutes(mixed $v, int $default = 3, int $max = 60): int
    {
        return min($max, max(1, (int) ($v ?: $default)));
    }

    public static function words(string $s): int
    {
        return count(array_filter(preg_split('/\s+/u', trim($s)) ?: []));
    }

    /**
     * The last resort for a text that is a little over its word limit after the model has been asked to shorten it: removes ONLY
     * filler (adverbs such as "just" or "really", then articles), from the end backwards, and then trailing words, never leaving
     * the text ending on a connector ("and", "of", "with"). It acts only when the text is over by at most $maxCut words; a text far
     * over its limit is left for the model, because cutting that much would change what it says.
     */
    public static function shortenToLimit(string $text, int $limit, int $maxCut = 3): string
    {
        $over = self::words($text) - $limit;
        if ($over <= 0 || $over > $maxCut) {
            return $text;
        }
        $tokens = array_values(array_filter(preg_split('/\s+/u', trim($text)) ?: []));
        $bare = fn (string $t): string => mb_strtolower(trim($t, " \t.,;:!?\"'()"));
        $endsSentence = (bool) preg_match('/[.!?]$/u', (string) end($tokens));

        foreach ([['very', 'really', 'just', 'also', 'then', 'simply', 'actually', 'quite', 'only'], ['the', 'a', 'an']] as $tier) {
            for ($i = count($tokens) - 1; $i >= 1 && count($tokens) > $limit; $i--) {
                if (in_array($bare($tokens[$i]), $tier, true)) {
                    array_splice($tokens, $i, 1);
                }
            }
        }
        while (count($tokens) > $limit) {
            array_pop($tokens);
        }
        $dangling = ['and', 'or', 'to', 'of', 'the', 'a', 'an', 'in', 'on', 'with', 'for', 'by', 'at', 'from', 'that', 'is', 'are', 'then'];
        while (count($tokens) > 1 && in_array($bare((string) end($tokens)), $dangling, true)) {
            array_pop($tokens);
        }
        $out = implode(' ', $tokens);
        if ($endsSentence && !preg_match('/[.!?]$/u', $out)) {
            $out = rtrim($out, ',;:') . '.';
        }

        return $out;
    }

    /**
     * A diagram spec as the model wrote it, kept only if the diagram renderer can draw it; otherwise null. The notes
     * (one explanation per label) are kept as pairs so the assembler can turn each into a numbered, explained part.
     *
     * @return array{0:?array<string,mixed>,1:array<int,array{label:string,text:string}>}
     */
    protected function diagram(mixed $spec, mixed $notes): array
    {
        if (!is_array($spec) || $spec === []) {
            return [null, []];
        }
        $spec['layout'] = strtolower($this->str($spec['layout'] ?? ''));
        $spec['title'] = $this->str($spec['title'] ?? '');
        if (isset($spec['center'])) {
            $spec['center'] = $this->str($spec['center']);
        }
        foreach (['nodes'] as $list) {
            if (isset($spec[$list])) {
                $spec[$list] = array_values(array_filter(array_map(fn ($n) => $this->str(is_array($n) ? ($n['text'] ?? '') : $n), (array) $spec[$list]), fn ($s) => $s !== ''));
            }
        }
        foreach (['left', 'right'] as $side) {
            if (isset($spec[$side]) && is_array($spec[$side])) {
                $spec[$side] = ['heading' => $this->str($spec[$side]['heading'] ?? ''), 'items' => $this->strings($spec[$side]['items'] ?? [], 5)];
            }
        }

        $pairs = [];
        foreach ((array) $notes as $n) {
            if (is_array($n) && $this->str($n['label'] ?? '') !== '' && $this->str($n['text'] ?? '') !== '') {
                $pairs[] = ['label' => $this->str($n['label']), 'text' => $this->str($n['text'])];
            }
        }

        return [\App\Services\StudyDeck\DiagramRenderer::problems($spec) === [] ? $spec : null, $pairs];
    }

    /**
     * The text every prompt ends with: the chapter, the only source of facts.
     *
     * @param array<string,mixed> $context ConceptContextBuilder::assemble()
     */
    protected function chapterBlock(array $context): string
    {
        return "CHAPTER TEXT (the only source of facts)\n" . $context['ground_truth'];
    }

    /**
     * How much of the model's own rewriting of a sentence counts as the same sentence: the share of the content
     * words of `$a` that also occur in `$b`, 0 to 1. The deck's own measure, so "repeats the explanation" means the
     * same thing in a document as on a slide.
     */
    protected static function overlap(string $a, string $b): float
    {
        return \App\Services\StudyDeck\SlideContentGenerator::overlap($a, $b);
    }

    /**
     * Is this wording one of the listed ideas? The same words, or most of the same content words. Used so a
     * misconception in a document always traces to the concept data and is never the model's own.
     *
     * @param array<int,string> $listed
     */
    public static function traces(string $text, array $listed): bool
    {
        $norm = fn (string $s) => mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $s)));
        $t = $norm($text);
        if ($t === '') {
            return false;
        }
        foreach ($listed as $candidate) {
            $c = $norm((string) $candidate);
            if ($c === '') {
                continue;
            }
            if ($t === $c || str_contains($c, $t) || str_contains($t, $c)) {
                return true;
            }
            if (self::overlap($t, $c) >= 0.5 || self::overlap($c, $t) >= 0.5) {
                return true;
            }
        }

        return false;
    }
}
