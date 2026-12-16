<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookChapterMatcher;
use PHPUnit\Framework\TestCase;

class TextbookChapterMatcherReasonTest extends TestCase
{
    private function options(): array
    {
        return [
            ['id' => 1, 'name' => 'Oceans and Life', 'sort_order' => 1, 'vocab' => 'Explains landforms and their origin', 'outcome_count' => 2],
            ['id' => 2, 'name' => 'Smart Ways to Manage Your Finances', 'sort_order' => 2, 'vocab' => '', 'outcome_count' => 0],
            ['id' => 3, 'name' => 'Authority', 'sort_order' => 3, 'vocab' => 'Understands the Indian Constitution and fundamental rights', 'outcome_count' => 3],
        ];
    }

    public function test_a_chapter_with_no_close_title_says_so_and_names_the_curriculum_size(): void
    {
        $r = (new TextbookChapterMatcher())->match([['key' => 'c4', 'printed_number' => '4', 'name' => 'Governance and Public Policy', 'vocab' => 'Cabinet ministries budget']], $this->options());
        $this->assertNull($r['c4']['chapter_id']);
        $this->assertStringContainsString('No curriculum chapter has a title or outcome wording close to', $r['c4']['reason']);
        $this->assertStringContainsString('3 chapters', $r['c4']['reason']);
    }

    public function test_a_suggested_chapter_explains_the_threshold_and_that_the_curriculum_chapter_has_no_outcomes(): void
    {
        $r = (new TextbookChapterMatcher())->match([['key' => 'c5', 'printed_number' => '5', 'name' => 'Managing Your Personal Finances', 'vocab' => 'Budgeting Saving']], $this->options());
        $this->assertSame('suggested', $r['c5']['status']);
        $this->assertNull($r['c5']['chapter_id'], 'a suggestion is never linked on its own');
        $this->assertStringContainsString('only', $r['c5']['reason']);
        $this->assertStringContainsString('85%', $r['c5']['reason']);
        $this->assertStringContainsString('no learning outcomes', $r['c5']['reason']);
    }

    public function test_content_overlap_ranks_a_candidate_but_never_matches(): void
    {
        $r = (new TextbookChapterMatcher())->match([['key' => 'c9', 'printed_number' => '9', 'name' => 'Rights and Duties', 'vocab' => 'Indian Constitution fundamental rights duties']], $this->options());
        $this->assertNull($r['c9']['chapter_id']);
        $this->assertSame('Authority', $r['c9']['candidates'][0]['name']);
        $this->assertGreaterThanOrEqual(0.3, $r['c9']['candidates'][0]['content']);
    }

    public function test_a_matched_chapter_has_no_reason(): void
    {
        $r = (new TextbookChapterMatcher())->match([['key' => 'c1', 'printed_number' => '1', 'name' => 'Oceans and Life']], $this->options());
        $this->assertSame('matched', $r['c1']['status']);
        $this->assertNull($r['c1']['reason']);
    }
    public function test_a_suggestion_that_exists_only_because_the_chapter_number_agrees_says_so(): void
    {
        $r = (new TextbookChapterMatcher())->match([['key' => 'c3', 'printed_number' => '3', 'name' => 'Governance and Public Policy', 'vocab' => 'Cabinet budget']], $this->options());
        $this->assertSame('suggested', $r['c3']['status']);
        $this->assertNull($r['c3']['chapter_id']);
        $this->assertStringContainsString('Only the chapter number agrees', $r['c3']['reason']);
        $this->assertStringContainsString('Authority', $r['c3']['reason']);
    }
}
