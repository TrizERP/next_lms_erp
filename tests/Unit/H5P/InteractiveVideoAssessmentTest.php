<?php

namespace Tests\Unit\H5P;

use App\Services\lms\H5P\InteractiveVideoAssessment as A;
use PHPUnit\Framework\TestCase;

/** NO DATABASE, no framework (phpunit.xml points at the live shared DB): plain PHPUnit on a pure class. */
class InteractiveVideoAssessmentTest extends TestCase
{
    private function mc(int $id, string $correct = '3'): array
    {
        return ['id' => $id, 'interaction_type' => 'multiple_choice', 'options' => '{"1":"A","2":"B","3":"C"}', 'correct_answer' => $correct];
    }

    private function tf(int $id, string $correct = '1'): array
    {
        return ['id' => $id, 'interaction_type' => 'true_false', 'options' => '{"1":"true","2":"false"}', 'correct_answer' => $correct];
    }

    private function info(int $id): array
    {
        return ['id' => $id, 'interaction_type' => 'text_input', 'options' => null, 'correct_answer' => null];
    }

    public function test_choice_questions_are_graded_and_info_cards_are_not(): void
    {
        $this->assertTrue(A::grade($this->mc(1), '3'));
        $this->assertFalse(A::grade($this->mc(1), '2'));
        $this->assertTrue(A::grade($this->tf(2), ' 1 '));
        $this->assertNull(A::grade($this->info(3), '1'));
        $this->assertNull(A::grade($this->mc(4, ''), '1'), 'a choice question with no stored answer cannot be scored');
    }

    public function test_an_answer_must_be_one_of_the_options(): void
    {
        $this->assertTrue(A::isValidChoice($this->mc(1), '2'));
        $this->assertFalse(A::isValidChoice($this->mc(1), '9'));
        $this->assertFalse(A::isValidChoice($this->mc(1), ''));
        $this->assertFalse(A::isValidChoice($this->mc(1), ['3']));
        $legacyTf = ['id' => 5, 'interaction_type' => 'true_false', 'options' => null, 'correct_answer' => '2'];
        $this->assertTrue(A::isValidChoice($legacyTf, '2'));
        $this->assertFalse(A::isValidChoice($legacyTf, '3'));
    }

    public function test_the_learner_view_never_carries_the_correct_answer(): void
    {
        $view = A::forLearner($this->mc(1));
        $this->assertArrayNotHasKey('correct_answer', $view);
        $this->assertSame('{"1":"A","2":"B","3":"C"}', $view['options']);
    }

    public function test_summary_counts_only_scored_questions_and_lists_what_is_missing(): void
    {
        $items = [$this->mc(1), $this->info(2), $this->tf(3), $this->mc(4)];
        $partial = A::summarise($items, [1 => true, 3 => false]);
        $this->assertSame(3, $partial['scored']);
        $this->assertSame(2, $partial['answered']);
        $this->assertSame(1, $partial['correct']);
        $this->assertFalse($partial['complete']);
        $this->assertSame([4], $partial['missing']);

        $full = A::summarise($items, [1 => true, 3 => true, 4 => false]);
        $this->assertTrue($full['complete']);
        $this->assertSame(67, $full['percent']);
        $this->assertSame(4, $full['total']);
    }

    public function test_a_video_with_no_scored_questions_completes_without_a_percentage(): void
    {
        $s = A::summarise([$this->info(1)], []);
        $this->assertTrue($s['complete']);
        $this->assertNull($s['percent']);
    }

    public function test_attempt_ids_are_plain_tokens(): void
    {
        $this->assertTrue(A::isValidRegistration('3f2b8c1e-9a4d-4e7f-8b21-0c5d6e7f8a9b'));
        $this->assertFalse(A::isValidRegistration("x'; DROP TABLE y;--"));
        $this->assertFalse(A::isValidRegistration('short'));
        $this->assertFalse(A::isValidRegistration(['a']));
    }

    public function test_client_claimed_results_for_interactive_video_are_recognised(): void
    {
        $claim = ['object' => ['id' => 'interactive_video:4'], 'result' => ['success' => true]];
        $this->assertTrue(A::isClientResultForInteractiveVideo($claim));
        $this->assertTrue(A::isClientResultForInteractiveVideo(['object' => ['id' => 'https://x/h5p_interactive_video:4'], 'result' => ['score' => ['raw' => 1]]]));
        $this->assertTrue(A::isClientResultForInteractiveVideo(['object' => ['id' => 'x'], 'context' => ['extensions' => ['h5p_node_key' => 'interactive_video:4']], 'result' => ['completion' => true]]));
        $this->assertFalse(A::isClientResultForInteractiveVideo(['object' => ['id' => 'interactive_video:4']]), 'a launch with no claimed result is fine');
        $this->assertFalse(A::isClientResultForInteractiveVideo(['object' => ['id' => 'flashcard:4'], 'result' => ['success' => true]]), 'other H5P types are untouched');
    }
}
