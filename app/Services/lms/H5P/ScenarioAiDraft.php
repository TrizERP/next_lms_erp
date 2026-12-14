<?php

namespace App\Services\lms\H5P;

/**
 * The pure half of AI scenario drafting: the prompt it is grounded with, and turning the model's JSON into
 * blocks the studio can edit. No framework, no database, no model call (those live in the controller), so the
 * parsing and the "never trust the model's JSON" rules are unit tested.
 *
 * Nothing here is saved. The result is a DRAFT proposal the teacher edits and must confirm before publishing.
 */
class ScenarioAiDraft
{
    public const MAX_HOTSPOTS = 8;

    public const GROUND_CHARS = 6000;

    /**
     * @param  array<string,mixed>  $chapter   chapter row (chapter_name, standard_name, subject_name)
     * @param  array<int,array<string,mixed>>  $concepts  assembled concept contexts (ConceptContextBuilder::assemble)
     */
    public static function prompt(array $chapter, ?string $learningObjective, array $concepts, string $groundTruth, array $options = []): string
    {
        $count = max(2, min(self::MAX_HOTSPOTS, (int) ($options['hotspots'] ?? 5)));
        $title = trim((string) ($options['title'] ?? ''));
        $hasImage = ! empty($options['has_image']);

        $lines = [];
        foreach (array_slice(array_values($concepts), 0, 14) as $c) {
            $line = '- '.($c['name'] ?? '').': '.mb_substr(trim((string) ($c['definition'] ?? '')), 0, 280);
            foreach (array_slice((array) ($c['misconceptions'] ?? []), 0, 2) as $m) {
                $line .= "\n    common mistake: ".mb_substr((string) ($m['wrong_idea'] ?? ''), 0, 160)
                    .($m['correction'] ?? null ? ' -> '.mb_substr((string) $m['correction'], 0, 160) : '');
            }
            foreach (array_slice((array) ($c['objectives'] ?? []), 0, 2) as $o) {
                $line .= "\n    objective: ".mb_substr((string) $o, 0, 160);
            }
            $lines[] = $line;
        }

        return implode("\n", array_filter([
            'You design one interactive image lesson for a school class. Learners tap numbered hotspots on a picture; each hotspot opens a short card made of blocks.',
            '',
            'Chapter: '.($chapter['chapter_name'] ?? '').' ('.($chapter['subject_name'] ?? '').', '.($chapter['standard_name'] ?? '').')',
            $title !== '' ? 'Scenario title to use: '.$title : null,
            $learningObjective ? 'Learning objectives: '.mb_substr(trim($learningObjective), 0, 800) : null,
            '',
            'Concepts of this chapter (use these as your only source of facts):',
            implode("\n", $lines),
            '',
            'Textbook excerpt (ground truth; never contradict it, never add facts it does not support):',
            mb_substr(trim($groundTruth), 0, self::GROUND_CHARS),
            '',
            "Write exactly {$count} hotspots, each about a different concept, in the order a learner should meet them.",
            $hasImage ? 'A picture is attached to this lesson; choose hotspots that something in a typical such picture can illustrate.' : null,
            'Each hotspot has 2 to 4 blocks: start with an "info" block explaining the concept in 2-3 short sentences at the learners\' level, then at least one question block. Vary the question kinds across the lesson.',
            '',
            'Reply with JSON only, no commentary, in exactly this shape:',
            '{"title":"...","description":"<p>2 short paragraphs introducing the scenario</p>","points":[{"title":"short hotspot title","concept":"concept name","blocks":[',
            '  {"type":"info","html":"<p>...</p>"},',
            '  {"type":"multiple_choice","question":"...","options":["a","b","c","d"],"correct":2,"hint":"...","feedback_correct":"...","feedback_incorrect":"..."},',
            '  {"type":"true_false","question":"statement","answer":true,"hint":"...","feedback_correct":"...","feedback_incorrect":"..."},',
            '  {"type":"fill_blanks","sentence":"The ___ is ...","answers":["word"],"hint":"...","feedback_correct":"...","feedback_incorrect":"..."},',
            '  {"type":"drag_words","sentence":"The ___ is ...","answers":["word"],"distractors":["other"],"hint":"...","feedback_correct":"...","feedback_incorrect":"..."},',
            '  {"type":"match_pairs","question":"Match each ...","pairs":[["left","right"],["left","right"]],"hint":"...","feedback_correct":"...","feedback_incorrect":"..."}',
            ']}]}',
            'Rules: "correct" is the 1-based number of the right option. Wrong options must be plausible, not silly. Use the sentence with exactly one ___ per answer. Feedback explains WHY in one sentence. No emoji.',
        ], static fn ($l) => $l !== null));
    }

    /** The prompt that asks a vision model where each hotspot belongs on the uploaded picture. */
    public static function positionPrompt(array $titles): string
    {
        $list = [];
        foreach (array_values($titles) as $i => $t) {
            $list[] = ($i + 1).'. '.$t;
        }

        return "Look at this picture. For each numbered topic below, give the point on the picture that best shows it.\n"
            ."Reply with JSON only: {\"positions\":[{\"n\":1,\"x\":0-100,\"y\":0-100,\"found\":true}]}\n"
            ."x and y are percentages of the picture's width and height measured from the top-left corner. "
            ."If a topic is not visible in the picture, set \"found\":false and leave x and y out. Never invent a location.\n\n"
            .implode("\n", $list);
    }

    /** @return array<string,mixed>|null the first JSON object in the text */
    public static function extractJson(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $text, $m)) {
            $text = trim($m[1]);
        }
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{title:string,description:string,points:array<int,array<string,mixed>>,warnings:string[]}|null
     *         null when nothing usable came back
     */
    public static function parse(string $raw): ?array
    {
        $json = self::extractJson($raw);
        if ($json === null || ! is_array($json['points'] ?? null)) {
            return null;
        }

        $warnings = [];
        $points = [];
        foreach (array_slice(array_values($json['points']), 0, self::MAX_HOTSPOTS) as $pi => $p) {
            if (! is_array($p)) {
                continue;
            }
            $title = trim(strip_tags((string) ($p['title'] ?? '')));
            if ($title === '') {
                $warnings[] = 'Hotspot '.($pi + 1).' had no title and was skipped.';

                continue;
            }
            $blocks = [];
            foreach (array_slice(array_values((array) ($p['blocks'] ?? [])), 0, ScenarioHotspotContent::MAX_BLOCKS_PER_POINT) as $bi => $b) {
                $block = is_array($b) ? self::block($b) : null;
                $problem = $block === null ? 'it was not understood' : ScenarioHotspotContent::problems([['title' => $title, 'blocks' => [$block]]]);
                if ($block === null || $problem !== []) {
                    $warnings[] = "Hotspot \"$title\", block ".($bi + 1).' was dropped: '.(is_array($problem) ? ($problem[0] ?? '') : $problem);

                    continue;
                }
                $blocks[] = $block;
            }
            if ($blocks === []) {
                $warnings[] = "Hotspot \"$title\" had no usable blocks and was skipped.";

                continue;
            }
            $points[] = ['title' => mb_substr($title, 0, 255), 'concept' => trim(strip_tags((string) ($p['concept'] ?? ''))), 'blocks' => $blocks, 'x_pct' => null, 'y_pct' => null];
        }
        if ($points === []) {
            return null;
        }

        return [
            'title' => mb_substr(trim(strip_tags((string) ($json['title'] ?? ''))), 0, 255),
            'description' => ScenarioHotspotContent::sanitizeHtml((string) ($json['description'] ?? '')),
            'points' => $points,
            'warnings' => $warnings,
        ];
    }

    /** One model block as a posted studio block, or null when it cannot be understood. */
    private static function block(array $b): ?array
    {
        $type = (string) ($b['type'] ?? $b['block_type'] ?? '');
        $extra = [
            'hint' => (string) ($b['hint'] ?? ''),
            'feedback_correct' => (string) ($b['feedback_correct'] ?? ''),
            'feedback_incorrect' => (string) ($b['feedback_incorrect'] ?? ''),
            'is_required' => true,
        ];

        switch ($type) {
            case 'info':
                return ['block_type' => 'info', 'question' => ScenarioHotspotContent::sanitizeHtml((string) ($b['html'] ?? $b['question'] ?? '')), 'is_required' => true];

            case 'multiple_choice':
                $options = array_values(array_filter(array_map(static fn ($o) => trim(strip_tags((string) $o)), (array) ($b['options'] ?? [])), static fn ($o) => $o !== ''));

                return ['block_type' => $type, 'question' => trim(strip_tags((string) ($b['question'] ?? ''))), 'options' => $options, 'correct_answer' => (string) (int) ($b['correct'] ?? 0)] + $extra;

            case 'true_false':
                $answer = $b['answer'] ?? null;
                $isTrue = $answer === true || strtolower((string) $answer) === 'true';
                $isFalse = $answer === false || strtolower((string) $answer) === 'false';
                if (! $isTrue && ! $isFalse) {
                    return null;
                }

                return ['block_type' => $type, 'question' => trim(strip_tags((string) ($b['question'] ?? ''))), 'correct_answer' => $isTrue ? '1' : '2'] + $extra;

            case 'fill_blanks':
                $answers = array_values(array_map(static fn ($a) => [trim((string) $a)], (array) ($b['answers'] ?? [])));

                return ['block_type' => $type, 'question' => trim(strip_tags((string) ($b['sentence'] ?? $b['question'] ?? ''))), 'correct_answer' => json_encode($answers, JSON_UNESCAPED_UNICODE)] + $extra;

            case 'drag_words':
                $answers = array_values(array_map(static fn ($a) => trim((string) $a), (array) ($b['answers'] ?? [])));
                $bank = array_merge($answers, array_values(array_map(static fn ($a) => trim((string) $a), (array) ($b['distractors'] ?? []))));

                return ['block_type' => $type, 'question' => trim(strip_tags((string) ($b['sentence'] ?? $b['question'] ?? ''))), 'options' => array_values(array_filter($bank, static fn ($w) => $w !== '')), 'correct_answer' => json_encode($answers, JSON_UNESCAPED_UNICODE)] + $extra;

            case 'match_pairs':
                $pairs = [];
                foreach ((array) ($b['pairs'] ?? []) as $pair) {
                    if (is_array($pair) && count($pair) >= 2) {
                        $pairs[] = [trim((string) array_values($pair)[0]), trim((string) array_values($pair)[1])];
                    }
                }

                return ['block_type' => $type, 'question' => trim(strip_tags((string) ($b['question'] ?? 'Match each item.'))), 'correct_answer' => json_encode($pairs, JSON_UNESCAPED_UNICODE)] + $extra;
        }

        return null;
    }

    /**
     * Vision answer -> positions per hotspot, in percent. Hotspots the model could not find (or put outside
     * the picture) stay null so the teacher places them by hand instead of the page guessing.
     *
     * @return array<int,array{x:?float,y:?float}> index = hotspot number - 1
     */
    public static function parsePositions(string $raw, int $count): array
    {
        $out = array_fill(0, $count, ['x' => null, 'y' => null]);
        $json = self::extractJson($raw);
        foreach ((array) ($json['positions'] ?? []) as $p) {
            if (! is_array($p) || ($p['found'] ?? true) === false) {
                continue;
            }
            $n = (int) ($p['n'] ?? 0);
            if ($n < 1 || $n > $count || ! is_numeric($p['x'] ?? null) || ! is_numeric($p['y'] ?? null)) {
                continue;
            }
            $x = (float) $p['x'];
            $y = (float) $p['y'];
            if ($x < 0 || $x > 100 || $y < 0 || $y > 100) {
                continue;
            }
            $out[$n - 1] = ['x' => round($x, 2), 'y' => round($y, 2)];
        }

        return $out;
    }
}
