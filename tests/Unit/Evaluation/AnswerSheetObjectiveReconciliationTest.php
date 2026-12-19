<?php

namespace Tests\Unit\Evaluation;

use App\Services\Evaluation\AnswerKeyService;
use App\Services\Evaluation\AnswerSheetScoringService;
use App\Services\Homework\GeminiClient;
use Mockery;
use Tests\TestCase;

class AnswerSheetObjectiveReconciliationTest extends TestCase
{
    private function scorer(): AnswerSheetScoringService
    {
        return new AnswerSheetScoringService(Mockery::mock(GeminiClient::class));
    }

    private function booleanMcqQuestion(): array
    {
        return [
            'question_no' => 5,
            'question_id' => 1001,
            'question_type' => 'multiple',
            'question_title' => 'State True or False.',
            'kind' => AnswerKeyService::KIND_OBJECTIVE,
            'max_marks' => 1.0,
            'multiple_answer' => false,
            'options' => [
                ['id' => 1, 'letter' => 'A', 'text' => 'False', 'is_correct' => true],
                ['id' => 2, 'letter' => 'B', 'text' => 'True', 'is_correct' => false],
            ],
            'correct_letters' => ['A'],
            'model_answer' => '',
            'rubric' => null,
        ];
    }

    public function test_reconciles_conflicting_selected_option_when_written_answer_matches_option_text(): void
    {
        $result = $this->scorer()->score(
            [$this->booleanMcqQuestion()],
            [[
                'question_no' => 5,
                'question_label' => 'Q.1(A)',
                'attempted' => true,
                'selected_options' => ['B'],
                'answer_text' => '(A) False',
                'page' => 1,
                'box_2d' => null,
            ]]
        );

        $answer = $result['answers'][0];
        $this->assertSame('correct', $answer['status']);
        $this->assertSame(1.0, $answer['ai_marks']);
        $this->assertSame(['A'], $answer['selected_options']);
        $this->assertSame(100.0, $answer['ai_confidence']);
        $this->assertStringContainsString('Reconciled option A', $answer['ai_remark']);
    }

    public function test_infers_option_letter_when_selected_options_is_empty(): void
    {
        $result = $this->scorer()->score(
            [$this->booleanMcqQuestion()],
            [[
                'question_no' => 5,
                'attempted' => true,
                'selected_options' => [],
                'answer_text' => 'Answer: (A) False',
                'page' => 1,
                'box_2d' => null,
            ]]
        );

        $answer = $result['answers'][0];
        $this->assertSame('correct', $answer['status']);
        $this->assertSame(1.0, $answer['ai_marks']);
        $this->assertSame(['A'], $answer['selected_options']);
    }

    public function test_flags_conflict_for_review_when_option_text_does_not_confirm_letter(): void
    {
        $result = $this->scorer()->score(
            [$this->booleanMcqQuestion()],
            [[
                'question_no' => 5,
                'attempted' => true,
                'selected_options' => ['B'],
                'answer_text' => '(A) Something ambiguous',
                'page' => 1,
                'box_2d' => null,
            ]]
        );

        $answer = $result['answers'][0];
        $this->assertSame('wrong', $answer['status']);
        $this->assertSame(0.0, $answer['ai_marks']);
        $this->assertLessThan(AnswerSheetScoringService::CONFIDENCE_REVIEW_THRESHOLD, $answer['ai_confidence']);
        $this->assertStringContainsString('conflicts with the detected option letter', $answer['ai_remark']);
    }

    public function test_does_not_treat_plain_english_sentence_starting_with_a_as_option_a(): void
    {
        $result = $this->scorer()->score(
            [$this->booleanMcqQuestion()],
            [[
                'question_no' => 5,
                'attempted' => true,
                'selected_options' => ['B'],
                'answer_text' => 'A statement that looks true',
                'page' => 1,
                'box_2d' => null,
            ]]
        );

        $answer = $result['answers'][0];
        $this->assertSame('wrong', $answer['status']);
        $this->assertSame(['B'], $answer['selected_options']);
        $this->assertSame(100.0, $answer['ai_confidence']);
    }
}
