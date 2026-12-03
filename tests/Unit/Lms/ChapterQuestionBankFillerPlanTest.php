<?php

namespace Tests\Unit\Lms;

use App\Services\Lms\ChapterQuestionBankFiller;
use PHPUnit\Framework\TestCase;

/** The planning half of the Assessment Agent's Question Master top-up: how many questions each concept is given. Pure, no database. */
class ChapterQuestionBankFillerPlanTest extends TestCase
{
    /** @return array<int,int> a chapter of $concepts concepts holding $have valid questions, spread evenly */
    private function counts(int $have, int $concepts = 10): array
    {
        $per = intdiv($have, $concepts);

        return array_fill(1, $concepts, $per);
    }

    public function test_an_empty_chapter_gets_the_whole_target(): void
    {
        $plan = ChapterQuestionBankFiller::plan($this->counts(0), 0, 100, 1);

        $this->assertSame(100, array_sum($plan));
    }

    public function test_only_the_shortfall_is_generated(): void
    {
        $this->assertSame(60, array_sum(ChapterQuestionBankFiller::plan($this->counts(40), 40, 100, 1)));
        $this->assertSame(25, array_sum(ChapterQuestionBankFiller::plan($this->counts(70), 75, 100, 1)));
    }

    public function test_a_chapter_at_or_above_the_target_gets_nothing(): void
    {
        $this->assertSame([], ChapterQuestionBankFiller::plan($this->counts(100), 100, 100, 1));
        $this->assertSame([], ChapterQuestionBankFiller::plan($this->counts(130), 130, 100, 1));
    }

    public function test_the_shortfall_goes_to_the_least_covered_concepts_first(): void
    {
        $plan = ChapterQuestionBankFiller::plan([1 => 0, 2 => 9, 3 => 3], 12, 20, 1);

        $this->assertSame(8, array_sum($plan));
        $this->assertGreaterThan($plan[3], $plan[1]);
        $this->assertArrayNotHasKey(2, $plan);
    }

    public function test_the_coverage_floor_adds_questions_even_when_the_total_is_met(): void
    {
        $this->assertSame([3 => 1, 4 => 1], ChapterQuestionBankFiller::plan([1 => 50, 2 => 50, 3 => 0, 4 => 0], 100, 100, 1));
        $this->assertSame([], ChapterQuestionBankFiller::plan([1 => 50, 2 => 50, 3 => 0, 4 => 0], 100, 100, 0));
    }

    public function test_a_chapter_without_concepts_is_not_planned(): void
    {
        $this->assertSame([], ChapterQuestionBankFiller::plan([], 0, 100, 1));
    }
}
