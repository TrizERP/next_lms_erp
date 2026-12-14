<?php

namespace Tests\Unit\H5P;

use App\Services\lms\H5P\InteractiveVideoAssessment as A;
use App\Services\lms\H5P\InteractiveVideoContent as C;
use App\Services\lms\H5P\InteractiveVideoInteractionCheck as Check;
use PHPUnit\Framework\TestCase;

/** NO DATABASE: plain PHPUnit on pure classes. */
class InteractiveVideoTypedKindsTest extends TestCase
{
    private function stored(array $posted): array
    {
        $built = C::stored($posted);

        return [
            'id' => 1,
            'interaction_type' => $posted['interaction_type'],
            'question' => $posted['question'],
            'options' => $built['options'] === null ? null : json_encode($built['options']),
            'correct_answer' => $built['correct_answer'],
        ];
    }

    public function test_fill_blanks_grades_case_whitespace_and_alternatives(): void
    {
        $row = $this->stored([
            'interaction_type' => 'fill_blanks', 'question' => 'The capital is ___ in ___.',
            'correct_answer' => json_encode([['Delhi', 'New Delhi'], ['India']]),
        ]);
        $this->assertTrue(A::isScored($row));
        $this->assertTrue(A::isValidAnswer($row, json_encode(['  new   DELHI', 'india'])));
        $this->assertTrue(A::grade($row, json_encode(['  new   DELHI', 'india'])));
        $this->assertFalse(A::grade($row, json_encode(['Mumbai', 'India'])));
        $this->assertSame([false, true], A::gradeTyped($row, json_encode(['Mumbai', 'India']))['details']);
        // Wrong number of answers, or an empty one, is not an answer at all.
        $this->assertFalse(A::isValidAnswer($row, json_encode(['Delhi'])));
        $this->assertFalse(A::isValidAnswer($row, json_encode(['Delhi', ' '])));
        $this->assertFalse(A::isValidAnswer($row, 'not json'));
    }

    public function test_drag_words_stores_a_shuffled_bank_and_grades_by_word(): void
    {
        $row = $this->stored([
            'interaction_type' => 'drag_words', 'question' => 'A ___ is a ___.',
            'options' => ['cell', 'unit', 'tissue', 'organ'], 'correct_answer' => json_encode(['cell', 'unit']),
        ]);
        $bank = json_decode($row['options'], true);
        $this->assertCount(4, $bank);
        $keyOf = static fn (string $w) => (string) array_search($w, $bank, true);
        $this->assertTrue(A::isValidAnswer($row, json_encode([$keyOf('cell'), $keyOf('unit')])));
        $this->assertTrue(A::grade($row, json_encode([$keyOf('cell'), $keyOf('unit')])));
        $this->assertFalse(A::grade($row, json_encode([$keyOf('unit'), $keyOf('cell')])));
        // The same word cannot fill two blanks, and keys outside the bank are refused.
        $this->assertFalse(A::isValidAnswer($row, json_encode([$keyOf('cell'), $keyOf('cell')])));
        $this->assertFalse(A::isValidAnswer($row, json_encode(['99', $keyOf('cell')])));
    }

    public function test_match_pairs_shuffles_the_right_side_and_keeps_a_correct_mapping(): void
    {
        $row = $this->stored([
            'interaction_type' => 'match_pairs', 'question' => 'Match them',
            'correct_answer' => json_encode([['Sun', 'Star'], ['Moon', 'Satellite'], ['Earth', 'Planet']]),
        ]);
        $options = json_decode($row['options'], true);
        $mapping = json_decode($row['correct_answer'], true);
        $this->assertSame(['Sun', 'Moon', 'Earth'], array_values($options['left']));
        $this->assertNotSame(['Star', 'Satellite', 'Planet'], array_values($options['right']), 'the stored order must not line up with the terms');
        $this->assertSame('Star', $options['right'][$mapping[0]]);
        $this->assertSame('Planet', $options['right'][$mapping[2]]);
        $this->assertTrue(A::grade($row, json_encode($mapping)));
        $swapped = [$mapping[1], $mapping[0], $mapping[2]];
        $this->assertFalse(A::grade($row, json_encode($swapped)));
        $this->assertFalse(A::isValidAnswer($row, json_encode([$mapping[0], $mapping[0], $mapping[2]])), 'one match cannot be used twice');
    }

    public function test_info_card_keeps_an_optional_title_and_is_not_scored(): void
    {
        $built = C::stored(['interaction_type' => 'text_input', 'question' => 'Cells are small.', 'options' => ['Did you know?']]);
        $this->assertSame(['title' => 'Did you know?'], $built['options']);
        $this->assertNull(C::stored(['interaction_type' => 'text_input', 'question' => 'x'])['options']);
        $this->assertFalse(A::isScored(['interaction_type' => 'text_input', 'correct_answer' => 'x']));
    }

    public function test_authoring_problems_are_reported_before_anything_is_stored(): void
    {
        $bad = [
            ['interaction_type' => 'fill_blanks', 'question' => 'No blank here', 'correct_answer' => '[["a"]]'],
            ['interaction_type' => 'fill_blanks', 'question' => 'One ___ two ___', 'correct_answer' => '[["a"]]'],
            ['interaction_type' => 'drag_words', 'question' => 'A ___', 'options' => ['x'], 'correct_answer' => '["a"]'],
            ['interaction_type' => 'match_pairs', 'question' => 'q', 'correct_answer' => '[["a","b"]]'],
            ['interaction_type' => 'fill_blanks', 'question' => '___', 'correct_answer' => json_encode([[str_repeat('x', 300)]])],
        ];
        $this->assertCount(5, Check::problems($bad));
        $good = [
            ['interaction_type' => 'fill_blanks', 'question' => 'A ___', 'correct_answer' => '[["a","b"]]'],
            ['interaction_type' => 'drag_words', 'question' => 'A ___', 'options' => ['a', 'z'], 'correct_answer' => '["a"]'],
            ['interaction_type' => 'match_pairs', 'question' => 'q', 'correct_answer' => '[["a","b"],["c","d"]]'],
            ['interaction_type' => 'text_input', 'question' => 'info'],
        ];
        $this->assertSame([], Check::problems($good));
    }

    public function test_learners_never_get_the_typed_answer(): void
    {
        $row = $this->stored([
            'interaction_type' => 'fill_blanks', 'question' => '___', 'correct_answer' => '[["secret"]]',
        ]);
        $this->assertArrayNotHasKey('correct_answer', A::forLearner($row));
    }
}
