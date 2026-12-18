<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookCardGrids;
use PHPUnit\Framework\TestCase;

class TextbookCardGridsTest extends TestCase
{
    private function item(string $t, float $x, float $y, bool $bold, float $w = 90.0): array
    {
        return ['text' => $t, 'bbox' => [$x, $y, $x + $w, $y + 11], 'fontSize' => 11, 'font' => $bold ? 'NotoSans-Bold' : 'NotoSans-Regular'];
    }

    private function page(array $items, array $blocks = []): array
    {
        return ['width' => 600, 'height' => 800, 'textItems' => $items, 'blocks' => $blocks];
    }

    public function test_a_row_of_bold_terms_keeps_each_definition_with_its_own_term(): void
    {
        $page = $this->page([
            $this->item('Continental Shelf', 110, 370, true), $this->item('Continental Slope', 300, 370, true),
            $this->item('The submerged, shallow edge', 84, 391, false, 160), $this->item('of a continent.', 84, 406, false, 100),
            $this->item('The steep slope marking the', 273, 391, false, 150), $this->item('true edge of a continent.', 283, 406, false, 130),
            $this->item('Abyssal Plain', 126, 480, true), $this->item('Mid-Ocean Ridge', 300, 480, true),
            $this->item('The vast, flat, and deep', 102, 505, false, 120), $this->item('ocean floor.', 132, 520, false, 60),
            $this->item('An immense underwater', 283, 505, false, 130), $this->item('mountain range.', 300, 520, false, 90),
        ], [['type' => 'heading', 'text' => 'Important relief features', 'bbox' => [140, 343, 368, 355], 'fontSize' => 12]]);
        $grids = TextbookCardGrids::find($page, fn () => false, 700);
        $this->assertCount(1, $grids);
        $by = [];
        foreach ($grids[0]['cards'] as $c) {
            $by[$c['term']] = $c['text'];
        }
        $this->assertSame(['Continental Shelf', 'Continental Slope', 'Abyssal Plain', 'Mid-Ocean Ridge'], array_keys($by));
        $this->assertSame('The submerged, shallow edge of a continent.', $by['Continental Shelf']);
        $this->assertSame('The steep slope marking the true edge of a continent.', $by['Continental Slope']);
        $this->assertSame('An immense underwater mountain range.', $by['Mid-Ocean Ridge']);
        $this->assertSame('Important relief features', $grids[0]['title']['text']);
    }

    public function test_a_single_bold_heading_and_a_bold_word_in_a_sentence_are_not_cards(): void
    {
        $page = $this->page([
            $this->item('Waves', 84, 300, true, 40), $this->item('When the sea rises and falls it is called a wave.', 84, 320, false, 300),
            $this->item('Seamounts', 84, 400, true, 60), $this->item('are often volcanic,', 148, 400, false, 100),
            $this->item('and flattened by waves over time.', 84, 415, false, 200),
        ]);
        $this->assertSame([], TextbookCardGrids::find($page, fn () => false, 700));
    }

    public function test_lines_that_start_in_lower_case_or_end_in_a_question_mark_are_not_terms(): void
    {
        $page = $this->page([
            $this->item('be addressed on', 84, 300, true), $this->item('are to be addressed?', 250, 300, true),
            $this->item('priority basis.', 84, 315, false), $this->item('The policy process', 250, 315, false),
        ]);
        $this->assertSame([], TextbookCardGrids::find($page, fn () => false, 700));
    }

    public function test_the_layout_analyzer_replaces_the_glued_engine_blocks_with_one_heading_and_paragraph_per_card(): void
    {
        $items = [
            $this->item("Abyssal Plain", 126, 480, true), $this->item("Mid-Ocean Ridge", 300, 480, true),
            $this->item("The vast, flat, and deep", 102, 505, false, 120), $this->item("ocean floor.", 132, 520, false, 60),
            $this->item("An immense underwater", 283, 505, false, 130), $this->item("mountain range.", 300, 520, false, 90),
        ];
        $blocks = [
            ["type" => "heading", "text" => "Abyssal Plain Mid-Ocean Ridge", "bbox" => [126, 479, 394, 491], "fontSize" => 11, "bold" => true],
            ["type" => "heading", "text" => "An immense underwater The vast, flat, and deep ocean floor. mountain range.", "bbox" => [102, 502, 418, 531], "fontSize" => 11],
        ];
        $page = ["pageNumber" => 5, "width" => 600, "height" => 800, "textItems" => $items, "blocks" => $blocks];
        $a = (new \App\Services\Documents\Textbook\TextbookLayoutAnalyzer([$page]))->analyze($page);
        $texts = array_column($a["blocks"], "text");
        $this->assertSame(["Abyssal Plain", "The vast, flat, and deep ocean floor.", "Mid-Ocean Ridge", "An immense underwater mountain range."], $texts);
        $this->assertSame(["heading", "paragraph", "heading", "paragraph"], array_column($a["blocks"], "type"));
    }
}
