<?php

namespace Tests\Unit\H5P;

use App\Services\lms\H5P\ScenarioAssessment as S;
use PHPUnit\Framework\TestCase;

/** NO DATABASE, no framework (phpunit.xml points at the live shared DB): plain PHPUnit on a pure class. */
class ScenarioAssessmentTest extends TestCase
{
    private function info(int $id, bool $required = true): array
    {
        return ['id' => $id, 'block_type' => 'info', 'question' => '<p>x</p>', 'is_required' => $required];
    }

    private function mc(int $id, string $correct = '2', bool $required = true): array
    {
        return ['id' => $id, 'block_type' => 'multiple_choice', 'question' => 'q', 'options' => '{"1":"A","2":"B"}', 'correct_answer' => $correct, 'is_required' => $required, 'feedback_correct' => 'Yes', 'feedback_incorrect' => 'No', 'hint' => 'h'];
    }

    public function test_the_learner_copy_of_a_block_has_no_answer_key_or_feedback(): void
    {
        $learner = S::blockForLearner($this->mc(1));
        $this->assertArrayNotHasKey('correct_answer', $learner);
        $this->assertArrayNotHasKey('feedback_correct', $learner);
        $this->assertArrayNotHasKey('feedback_incorrect', $learner);
        $this->assertSame('h', $learner['hint']);
        $this->assertSame('q', $learner['question']);
        $this->assertTrue($learner['is_scored']);
        $this->assertFalse(S::blockForLearner($this->info(2))['is_scored']);
    }

    public function test_a_hotspot_with_no_blocks_is_complete_once_opened(): void
    {
        $legacy = ['id' => 5, 'blocks' => []];
        $this->assertFalse(S::pointComplete($legacy, [], [], false));
        $this->assertTrue(S::pointComplete($legacy, [], [], true));
    }

    public function test_required_blocks_decide_completion(): void
    {
        $point = ['id' => 1, 'blocks' => [$this->info(10), $this->mc(11), $this->info(12, false)]];
        $this->assertFalse(S::pointComplete($point, [10], [], true), 'question not answered');
        $this->assertFalse(S::pointComplete($point, [], [11], true), 'info not viewed');
        $this->assertTrue(S::pointComplete($point, [10], [11], true), 'optional block 12 is not needed');
    }

    public function test_an_unscored_question_counts_as_content(): void
    {
        $point = ['id' => 1, 'blocks' => [$this->mc(11, '')]];
        $this->assertFalse(S::pointComplete($point, [], [], true));
        $this->assertTrue(S::pointComplete($point, [11], [], true));
    }

    public function test_assessment_score_comes_from_question_blocks_and_exploration_is_separate(): void
    {
        $points = [
            ['id' => 1, 'blocks' => [$this->info(10), $this->mc(11, '2')]],
            ['id' => 2, 'blocks' => [$this->mc(21, '1')]],
            ['id' => 3, 'blocks' => [$this->info(30)]],
        ];
        $s = S::summarise($points, [11 => true, 21 => false], [10], [1, 2], 50);

        $this->assertSame('questions', $s['assessment']['basis']);
        $this->assertSame(2, $s['assessment']['scored']);
        $this->assertSame(1, $s['assessment']['correct']);
        $this->assertSame(50, $s['assessment']['percent']);
        $this->assertTrue($s['assessment']['passed']);
        $this->assertFalse($s['assessment']['complete'], 'hotspot 3 was never viewed');

        $this->assertSame(2, $s['exploration']['done']);
        $this->assertSame(3, $s['exploration']['total']);
        $this->assertSame(67, $s['exploration']['percent']);
        $this->assertSame([1 => true, 2 => true, 3 => false], $s['exploration']['points']);
    }

    public function test_complete_needs_every_question_answered_and_every_hotspot_done(): void
    {
        $points = [['id' => 1, 'blocks' => [$this->mc(11, '2')]], ['id' => 2, 'blocks' => [$this->info(20)]]];
        $s = S::summarise($points, [11 => true], [20], [1, 2], 0);
        $this->assertTrue($s['assessment']['complete']);
        $this->assertSame(100, $s['assessment']['percent']);

        $partial = S::summarise($points, [], [20], [2], 0);
        $this->assertFalse($partial['assessment']['complete']);
        $this->assertSame([11], $partial['assessment']['missing']);
    }

    public function test_without_questions_the_score_is_hotspot_coverage(): void
    {
        $points = [['id' => 1, 'blocks' => [$this->info(10)]], ['id' => 2, 'blocks' => []], ['id' => 3, 'blocks' => []], ['id' => 4, 'blocks' => []]];
        $s = S::summarise($points, [], [10], [1, 2], 50);

        $this->assertSame('coverage', $s['assessment']['basis']);
        $this->assertSame(50, $s['assessment']['percent']);
        $this->assertTrue($s['assessment']['passed']);
        $this->assertFalse($s['assessment']['complete']);
        $this->assertSame(50, $s['exploration']['percent']);
    }

    public function test_an_empty_scenario_has_no_score(): void
    {
        $s = S::summarise([], [], [], [], 0);
        $this->assertNull($s['assessment']['percent']);
        $this->assertFalse($s['assessment']['complete']);
    }

    public function test_attempt_limits_apply_only_to_assessments(): void
    {
        $this->assertTrue(S::mayStartAttempt('exploration', 1, 5, false));
        $this->assertTrue(S::mayStartAttempt('assessment', 0, 99, false), '0 = unlimited');
        $this->assertTrue(S::mayStartAttempt('assessment', 2, 1, false));
        $this->assertFalse(S::mayStartAttempt('assessment', 2, 2, false));
        $this->assertTrue(S::mayStartAttempt('assessment', 2, 2, true), 'an attempt already under way may continue');
    }

    public function test_assessment_hides_the_key_until_the_attempt_is_complete(): void
    {
        $this->assertTrue(S::revealPolicy('exploration', false)['reveal_key']);
        $this->assertFalse(S::revealPolicy('assessment', false)['reveal_key']);
        $this->assertTrue(S::revealPolicy('assessment', true)['reveal_key']);
        $this->assertSame('exploration', S::mode('nonsense'));
    }

    public function test_typed_answers_are_marked_per_blank(): void
    {
        $block = ['id' => 7, 'block_type' => 'fill_blanks', 'question' => 'The ___ and the ___.', 'options' => null, 'correct_answer' => '[["Sun"],["Moon","moon"]]'];
        $this->assertSame([true, false], S::details($block, '["sun","star"]'));
        $this->assertNull(S::details($this->mc(1), '2'));
        $this->assertTrue(\App\Services\lms\H5P\InteractiveVideoAssessment::grade(S::asInteraction($block), '["SUN","Moon"]'));
    }
}
