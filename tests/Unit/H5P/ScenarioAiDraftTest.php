<?php

namespace Tests\Unit\H5P;

use App\Services\lms\H5P\ScenarioAiDraft as D;
use PHPUnit\Framework\TestCase;

/** NO DATABASE, no framework, no model call: plain PHPUnit on a pure class. */
class ScenarioAiDraftTest extends TestCase
{
    private function reply(array $points): string
    {
        return "Here you go:\n```json\n".json_encode(['title' => 'The Sun', 'description' => '<p>Intro</p><script>x</script>', 'points' => $points])."\n```";
    }

    public function test_the_prompt_is_grounded_in_the_chapter_and_asks_for_json_only(): void
    {
        $prompt = D::prompt(
            ['chapter_name' => 'Matter', 'subject_name' => 'Science', 'standard_name' => 'Std 9'],
            'Describe states of matter',
            [['name' => 'Evaporation', 'definition' => 'Liquid to gas', 'misconceptions' => [['wrong_idea' => 'Only boiling evaporates', 'correction' => 'It happens at any temperature']], 'objectives' => ['Explain evaporation']]],
            'Evaporation is a surface phenomenon.',
            ['hotspots' => 4, 'title' => 'Wet cloth', 'has_image' => true]
        );
        foreach (['Matter', 'Std 9', 'Evaporation', 'Only boiling evaporates', 'Evaporation is a surface phenomenon.', 'exactly 4 hotspots', 'Wet cloth', 'JSON only', 'never add facts'] as $needle) {
            $this->assertStringContainsString($needle, $prompt);
        }
    }

    public function test_a_good_reply_becomes_editable_blocks_with_no_positions(): void
    {
        $parsed = D::parse($this->reply([[
            'title' => 'Surface', 'concept' => 'Evaporation', 'blocks' => [
                ['type' => 'info', 'html' => '<p>Only the surface.</p><script>bad()</script>'],
                ['type' => 'multiple_choice', 'question' => 'Where?', 'options' => ['Surface', 'Bottom', 'Wall'], 'correct' => 1, 'hint' => 'Think top', 'feedback_correct' => 'Yes', 'feedback_incorrect' => 'No'],
                ['type' => 'true_false', 'question' => 'It needs boiling.', 'answer' => false],
                ['type' => 'fill_blanks', 'sentence' => 'It happens at the ___.', 'answers' => ['surface']],
                ['type' => 'drag_words', 'sentence' => 'A ___ turns to gas.', 'answers' => ['liquid'], 'distractors' => ['solid']],
                ['type' => 'match_pairs', 'question' => 'Match', 'pairs' => [['wet', 'evaporates'], ['dry', 'does not']]],
            ],
        ]]));

        $this->assertNotNull($parsed);
        $this->assertSame('The Sun', $parsed['title']);
        $this->assertStringNotContainsString('script', $parsed['description']);
        $this->assertSame([], $parsed['warnings']);
        $point = $parsed['points'][0];
        $this->assertNull($point['x_pct']);
        $this->assertNull($point['y_pct']);
        $this->assertCount(6, $point['blocks']);
        $this->assertStringNotContainsString('script', $point['blocks'][0]['question']);
        $this->assertSame('1', $point['blocks'][1]['correct_answer']);
        $this->assertSame('2', $point['blocks'][2]['correct_answer']);
        $this->assertSame('Think top', $point['blocks'][1]['hint']);
    }

    public function test_bad_blocks_are_dropped_with_a_warning_not_trusted(): void
    {
        $parsed = D::parse($this->reply([[
            'title' => 'A', 'blocks' => [
                ['type' => 'info', 'html' => '<p>ok</p>'],
                ['type' => 'multiple_choice', 'question' => 'q', 'options' => ['a', 'b'], 'correct' => 7],
                ['type' => 'fill_blanks', 'sentence' => 'no blank', 'answers' => ['x']],
                ['type' => 'true_false', 'question' => 'q', 'answer' => 'maybe'],
                ['type' => 'hologram'],
            ],
        ], ['title' => '', 'blocks' => [['type' => 'info', 'html' => 'x']]], ['title' => 'Only bad', 'blocks' => [['type' => 'hologram']]]]));

        $this->assertCount(1, $parsed['points']);
        $this->assertCount(1, $parsed['points'][0]['blocks']);
        $this->assertGreaterThanOrEqual(5, count($parsed['warnings']));
    }

    public function test_unusable_replies_return_null(): void
    {
        $this->assertNull(D::parse('I cannot help with that.'));
        $this->assertNull(D::parse('{"points":"nope"}'));
        $this->assertNull(D::parse('{"points":[]}'));
    }

    public function test_hotspot_count_is_capped(): void
    {
        $many = [];
        for ($i = 0; $i < 20; $i++) {
            $many[] = ['title' => "P$i", 'blocks' => [['type' => 'info', 'html' => '<p>x</p>']]];
        }
        $this->assertCount(D::MAX_HOTSPOTS, D::parse($this->reply($many))['points']);
    }

    public function test_positions_are_used_only_when_found_and_inside_the_picture(): void
    {
        $raw = '{"positions":[{"n":1,"x":20.456,"y":80,"found":true},{"n":2,"found":false},{"n":3,"x":140,"y":10},{"n":4,"x":"a","y":1},{"n":9,"x":1,"y":1}]}';
        $p = D::parsePositions($raw, 4);
        $this->assertSame(['x' => 20.46, 'y' => 80.0], $p[0]);
        $this->assertSame(['x' => null, 'y' => null], $p[1]);
        $this->assertSame(['x' => null, 'y' => null], $p[2], 'outside the picture');
        $this->assertSame(['x' => null, 'y' => null], $p[3]);
        $this->assertSame([['x' => null, 'y' => null]], D::parsePositions('not json', 1));
    }

    public function test_the_position_prompt_lets_the_model_say_not_found(): void
    {
        $prompt = D::positionPrompt(['Leaf', 'Root']);
        $this->assertStringContainsString('1. Leaf', $prompt);
        $this->assertStringContainsString('"found":false', $prompt);
        $this->assertStringContainsString('Never invent', $prompt);
    }
}
