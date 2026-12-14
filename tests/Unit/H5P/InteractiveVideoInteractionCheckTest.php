<?php

namespace Tests\Unit\H5P;

use App\Services\lms\H5P\InteractiveVideoInteractionCheck;
use PHPUnit\Framework\TestCase;

/**
 * NO DATABASE, no framework: plain PHPUnit on a pure class. phpunit.xml points at the live
 * shared vivek_erp, so this deliberately does not extend Tests\TestCase (which boots the app).
 */
class InteractiveVideoInteractionCheckTest extends TestCase
{
    private function mc(array $over = []): array
    {
        return array_merge([
            'time' => 15,
            'interaction_type' => 'multiple_choice',
            'question' => 'Which object is at the centre?',
            'options' => ['Earth', 'Moon', 'Sun', 'Mars'],
            'correct_answer' => '3',
        ], $over);
    }

    public function test_a_complete_set_has_no_problems(): void
    {
        $set = [
            $this->mc(),
            ['time' => 40, 'interaction_type' => 'true_false', 'question' => 'q', 'correct_answer' => '1'],
            ['time' => 41, 'interaction_type' => 'text_input', 'question' => 'A fact'],
        ];

        $this->assertSame([], InteractiveVideoInteractionCheck::problems($set));
    }

    public function test_multiple_choice_needs_two_filled_options(): void
    {
        $problems = InteractiveVideoInteractionCheck::problems([$this->mc(['options' => ['Only', '', ' ']])]);

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('Interaction 1', $problems[0]);
        $this->assertStringContainsString('two options', $problems[0]);
    }

    public function test_multiple_choice_correct_answer_must_be_one_of_the_options(): void
    {
        foreach ([null, '', '0', '5', 'abc', '2.5'] as $bad) {
            $problems = InteractiveVideoInteractionCheck::problems([$this->mc(['correct_answer' => $bad])]);
            $this->assertCount(1, $problems, 'correct_answer ' . var_export($bad, true) . ' should be rejected');
        }
        foreach (['1', '4', 4] as $good) {
            $this->assertSame([], InteractiveVideoInteractionCheck::problems([$this->mc(['correct_answer' => $good])]));
        }
    }

    public function test_true_false_correct_answer_must_be_one_or_two(): void
    {
        $tf = ['time' => 5, 'interaction_type' => 'true_false', 'question' => 'q'];

        $this->assertCount(1, InteractiveVideoInteractionCheck::problems([$tf]));
        $this->assertCount(1, InteractiveVideoInteractionCheck::problems([$tf + ['correct_answer' => '3']]));
        $this->assertSame([], InteractiveVideoInteractionCheck::problems([$tf + ['correct_answer' => '2']]));
    }

    public function test_info_cards_are_never_checked_for_an_answer(): void
    {
        $info = ['time' => 5, 'interaction_type' => 'text_input', 'question' => 'A fact'];

        $this->assertSame([], InteractiveVideoInteractionCheck::problems([$info]));
        $this->assertSame([], InteractiveVideoInteractionCheck::problems([$info + ['correct_answer' => 'anything']]));
    }

    public function test_problems_name_the_interaction_by_position(): void
    {
        $problems = InteractiveVideoInteractionCheck::problems([
            $this->mc(),
            $this->mc(['correct_answer' => '9']),
            ['time' => 9, 'interaction_type' => 'true_false', 'question' => 'q'],
        ]);

        $this->assertCount(2, $problems);
        $this->assertStringStartsWith('Interaction 2', $problems[0]);
        $this->assertStringStartsWith('Interaction 3', $problems[1]);
    }

    public function test_a_missing_or_malformed_interactions_payload_is_not_an_error_here(): void
    {
        // Required-ness and shape are the validator's job; this class only adds cross-field rules.
        $this->assertSame([], InteractiveVideoInteractionCheck::problems([]));
        $this->assertCount(1, InteractiveVideoInteractionCheck::problems([$this->mc(['options' => 'not-an-array'])]));
    }
}
