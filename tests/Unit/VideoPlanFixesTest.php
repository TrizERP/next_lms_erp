<?php

namespace Tests\Unit;

use App\Services\CoursePresentation\SourceLoader;
use App\Services\StudyDeck\Contracts\Completer;
use App\Services\VideoGeneration\ChapterBrief;
use App\Services\VideoGeneration\FactVerifier;
use App\Services\VideoGeneration\MathExpression;
use App\Services\VideoGeneration\OutcomeRelevance;
use App\Services\VideoGeneration\PlanGenerator;
use App\Services\VideoGeneration\PlanValidator;
use Tests\TestCase;

/** Chapter-relevant outcomes, exact maths checking (separate from textbook grounding), template-aware items and math_model. */
class VideoPlanFixesTest extends TestCase
{
    public function test_exact_arithmetic_handles_fractions_negatives_decimals_percent_brackets_and_chains(): void
    {
        $holds = ['3/4 + 5/6 = 19/12', '-2/3 + 5/7 = 1/21', '(1/2 + 1/3) * 6 = 5', '0.75 = 3/4', '1/3 + 1/6 = 1/2', '(-3/4) x (2/5) = -3/10', '12 ÷ 4 = 3', '2^3 = 8', '-3 + 7 = 4 = 2 + 2', 'Step 2: 9/12 + 10/12 = 19/12.', '50% = 1/2', '-5/3 ÷ 2/5 = -25/6', '(-5/3) ÷ (2/5) = -25/6'];
        foreach ($holds as $text) {
            $eq = MathExpression::equations($text);
            $this->assertNotSame([], $eq, $text);
            foreach ($eq as $e) {
                $this->assertTrue($e['ok'], $text);
            }
        }
        $wrong = MathExpression::equations('-2/3 + 5/7 = 2/21');
        $this->assertCount(1, $wrong);
        $this->assertFalse($wrong[0]['ok']);
        $this->assertSame('1/21', $wrong[0]['lhs']);
    }

    public function test_what_it_cannot_read_is_skipped_not_guessed(): void
    {
        $this->assertSame([], MathExpression::equations('2x + 3 = 7'));
        // half of a bigger statement: a variable or operator in front of the run
        $this->assertSame([], MathExpression::equations('The equation x + 2 = 13 is solved when x = 11'));
        $this->assertSame([], MathExpression::equations('x - 2 = 13'));
        $this->assertSame([], MathExpression::equations('5 / 0 = 5'));
        // "25% of 80 = 20" continues a sentence, so "80 = 20" is not judged.
        $this->assertSame([], MathExpression::equations('25% of 80 = 20'));
    }

    public function test_validator_math_check_uses_exact_fractions(): void
    {
        $v = new PlanValidator();
        $scene = fn (string $t) => ['id' => 's1', 'narration' => 'x', 'on_screen_text' => [$t], 'visual' => ['params' => []]];
        $this->assertSame([], $v->mathIssues([$scene('3/4 + 5/6 = 19/12')]));
        $issues = $v->mathIssues([$scene('3/4 + 5/6 = 8/10')]);
        $this->assertCount(1, $issues);
        $this->assertSame('math_error', $issues[0]['code']);
    }

    public function test_only_outcomes_of_this_chapter_are_relevant_and_uncertain_ones_are_kept_for_review(): void
    {
        $concepts = [
            ['name' => 'Rational numbers', 'topic' => 'Number systems', 'definition' => 'A number written as p/q', 'objectives' => ['Add and subtract rational numbers']],
            ['name' => 'Commutative property', 'topic' => 'Properties', 'definition' => 'Order does not change the sum of rational numbers', 'objectives' => []],
        ];
        $rows = OutcomeRelevance::classify([
            ['code' => 'C-A-LO-1', 'text' => 'Generalise the properties of addition of rational numbers'],
            ['code' => 'C-B-LO-1', 'text' => 'Find the surface area and volume of cuboidal and cylindrical objects'],
            ['code' => 'C-C-LO-1', 'text' => 'Verify the properties of parallelograms and establish the relationship between them'],
        ], $concepts, [['name' => 'Number systems']], 'Rational Numbers');
        $by = array_column($rows, 'relevance', 'code');
        $this->assertSame('relevant', $by['C-A-LO-1']);
        $this->assertSame('other', $by['C-B-LO-1']);
        $this->assertSame('uncertain', $by['C-C-LO-1']); // shares only "properties": reported, never silently dropped
    }

    public function test_only_relevant_missing_outcomes_block_and_uncertain_ones_are_listed(): void
    {
        $brief = [
            'concepts' => [], 'topics' => [], 'textbook' => '', 'evidence_text' => '', 'chapter' => 'C', 'subject' => 'Mathematics', 'standard' => '8', 'grade' => 8,
            'level' => ['style' => 'x', 'avg_sentence_words' => 14, 'max_sentence_words' => 25], 'curriculum' => ['ids' => [], 'name' => 'n', 'excerpt' => ''],
            'outcomes' => [
                ['code' => 'R1', 'text' => 'relevant one', 'relevance' => 'relevant'],
                ['code' => 'U1', 'text' => 'uncertain one', 'relevance' => 'uncertain', 'score' => 0.3],
                ['code' => 'O1', 'text' => 'other chapter', 'relevance' => 'other'],
            ],
        ];
        $plan = ['scenes' => [], 'title' => 't', 'summary' => 's'];
        $r = (new PlanValidator())->validate($plan, $brief);
        $missing = array_column(array_filter($r['issues'], fn ($i) => $i['code'] === 'missing_outcome'), 'outcome');
        $this->assertSame(['R1'], array_values($missing));
        $this->assertSame(1, $r['report']['outcomes_total']);
        $this->assertSame('U1', $r['report']['outcomes_review'][0]['code']);
        $this->assertFalse($r['report']['outcomes_review'][0]['mapped']);
        $this->assertSame(1, $r['report']['outcomes_other_chapters']);
    }

    private function verifier(array $claims): FactVerifier
    {
        $completer = $this->createMock(Completer::class);
        $completer->method('complete')->willReturn(json_encode(['scenes' => [['id' => 's1', 'claims' => $claims]]]));

        return new FactVerifier($completer);
    }

    private function verifyOne(array $claims): array
    {
        $brief = ['subject' => 'Mathematics', 'grade' => '8', 'concepts' => [], 'textbook' => 'Rational numbers are numbers of the form p/q where q is not zero.', 'evidence_text' => ''];
        $plan = ['scenes' => [['id' => 's1', 'narration' => 'Suppose we add negative two by three and five by seven. We get one by twenty one.', 'visual' => ['params' => []], 'concept_ids' => []]]];

        return $this->verifier($claims)->verify($plan, $brief)['scenes']['s1']['claims'][0];
    }

    public function test_a_correct_illustrative_calculation_is_verified_by_arithmetic_even_if_the_model_called_it_unsupported(): void
    {
        $c = $this->verifyOne([['claim' => '-2/3 + 5/7 = 1/21', 'kind' => 'math', 'verdict' => 'unsupported', 'note' => 'numbers not in textbook', 'expression' => '-2/3 + 5/7', 'stated_result' => '1/21']]);
        $this->assertSame('math_verified', $c['verdict']);
    }

    public function test_a_wrong_calculation_is_unsupported_whatever_the_model_said(): void
    {
        $c = $this->verifyOne([['claim' => '-2/3 + 5/7 = 3/21', 'kind' => 'math', 'verdict' => 'extension', 'expression' => '-2/3 + 5/7', 'stated_result' => '3/21']]);
        $this->assertSame('unsupported', $c['verdict']);
        $this->assertStringContainsString('1/21', $c['note']);
    }

    public function test_a_rule_that_is_not_in_the_textbook_still_needs_the_source(): void
    {
        $c = $this->verifyOne([['claim' => 'Every rational number is an integer', 'kind' => 'fact', 'verdict' => 'unsupported', 'note' => 'false']]);
        $this->assertSame('unsupported', $c['verdict']);
        // an unreadable calculation is not auto-approved
        $c = $this->verifyOne([['claim' => 'x', 'kind' => 'math', 'verdict' => 'supported', 'source' => 'not in the textbook at all really', 'expression' => 'a+b', 'stated_result' => 'c']]);
        $this->assertSame('unverified', $c['verdict']);
    }

    public function test_beat_items_are_dropped_for_templates_without_an_item_list(): void
    {
        $g = new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class));
        $raw = fn (string $template) => ['title' => 'T', 'narration' => 'One sentence here. Another one follows now.', 'visual' => ['template' => $template, 'description' => 'd', 'animation_sequence' => [['at_sentence' => 1, 'action' => 'Thing appears', 'items' => [1, 2]]], 'params' => []], 'on_screen_text' => []];
        $this->assertArrayNotHasKey('items', $g->normalize($raw('comparison'), [], 's1')['visual']['animation_sequence'][0]);
        $this->assertSame([1, 2], $g->normalize($raw('process_flow'), [], 's1')['visual']['animation_sequence'][0]['items']);
        $this->assertSame([1, 2], $g->normalize($raw('math_model'), [], 's1')['visual']['animation_sequence'][0]['items']);
    }

    public function test_math_model_needs_a_kind_and_plain_numbers(): void
    {
        $v = new PlanValidator();
        $scene = fn (array $params) => ['id' => 's1', 'narration' => 'Look at the line. Minus three fourths is here. Half is here.', 'on_screen_text' => [], 'concept_ids' => [], 'visual' => ['template' => 'math_model', 'description' => 'd', 'animation_sequence' => [['at_sentence' => 2, 'action' => 'Point drops', 'items' => [1]]], 'params' => $params]];
        $ok = $v->visuals([$scene(['kind' => 'number_line', 'items' => [['label' => '-3/4', 'note' => 'left of zero'], ['label' => '1/2', 'note' => 'right of zero']]])])['issues'];
        $this->assertSame([], array_values(array_filter($ok, fn ($i) => $i['severity'] === 'error')));
        $bad = $v->visuals([$scene(['kind' => 'number_line', 'items' => [['label' => 'about half', 'note' => '']]])])['issues'];
        $this->assertContains('bad_math_model', array_column($bad, 'code'));
        $big = $v->visuals([$scene(['kind' => 'fraction_bar', 'items' => [['label' => '3/20', 'note' => '']]])])['issues'];
        $this->assertContains('bad_math_model', array_column($big, 'code'));
    }

    public function test_knowledge_checks_grow_with_topics_and_outcomes_without_a_fixed_count(): void
    {
        $g = new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class));
        $concepts = array_fill(0, 12, ['id' => 1, 'difficulty' => 'Medium']);
        $few = $g->sceneRange(['concepts' => $concepts, 'topics' => [['name' => 'a']], 'outcomes' => []], ['durationMode' => 'auto', 'videoType' => 'full_chapter']);
        $many = $g->sceneRange(['concepts' => $concepts, 'topics' => array_fill(0, 9, ['name' => 'a']), 'outcomes' => array_fill(0, 8, ['code' => 'x', 'text' => 't', 'relevance' => 'relevant'])], ['durationMode' => 'auto', 'videoType' => 'full_chapter']);
        $this->assertGreaterThan($few['checks'], $many['checks']);
        $this->assertLessThanOrEqual(intdiv(max(1, $many['target'] - 2), 2), $many['checks']);
    }

    /** A complete reply that is a bare list of scenes (or nests them under one key) is the same plan as {"scenes": [...]}; it must not read as "skipped scene N". */
    public function test_a_scene_reply_in_another_shape_is_normalised_not_reported_as_skipped(): void
    {
        $scenes = [['number' => 4, 'title' => 'a', 'narration' => 'One. Two.'], ['number' => 5, 'title' => 'b', 'narration' => 'Three. Four.']];

        $this->assertSame($scenes, PlanGenerator::normaliseReply($scenes)['scenes']);
        $this->assertSame($scenes, PlanGenerator::normaliseReply(['scenes' => $scenes])['scenes']);
        $this->assertSame($scenes, PlanGenerator::normaliseReply(['plan' => ['scenes' => $scenes]])['scenes']);
        $this->assertSame($scenes, PlanGenerator::normaliseReply(['title' => 't', 'items' => $scenes])['scenes']);
        // Replies that carry no scenes are left exactly as they are (the outline reply, an empty reply).
        $this->assertSame(['title' => 't', 'summary' => 's'], PlanGenerator::normaliseReply(['title' => 't', 'summary' => 's']));
        $this->assertSame([], PlanGenerator::normaliseReply([]));
    }
}
