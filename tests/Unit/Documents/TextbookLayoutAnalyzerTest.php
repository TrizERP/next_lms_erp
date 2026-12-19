<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookLayoutAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * Synthetic pages only: the rules must work from geometry and font data, not from any particular book.
 */
class TextbookLayoutAnalyzerTest extends TestCase
{
    private function block(string $type, string $text, array $bbox, array $extra = []): array
    {
        return ['type' => $type, 'text' => $text, 'bbox' => $bbox] + $extra;
    }

    /** A page with a body column (x 70-430) and a margin column (x 458-540). */
    private function page(array $blocks, array $tables = [], array $items = []): array
    {
        return ['pageNumber' => 1, 'width' => 600, 'height' => 800, 'blocks' => $blocks, 'tables' => $tables, 'textItems' => $items];
    }

    /** @return list<array<string,mixed>> */
    private function pagesWithMargin(int $n = 6): array
    {
        $pages = [];
        for ($i = 1; $i <= $n; $i++) {
            $pages[] = ['pageNumber' => $i, 'width' => 600, 'height' => 800, 'blocks' => [
                $this->block('paragraph', 'Body text of the page that goes on for a while in the main column.', [70, 100, 430, 140]),
                $this->block('paragraph', 'side note', [458, 100, 540, 120]),
            ]];
        }

        return $pages;
    }

    public function test_margin_column_is_found_from_recurring_narrow_blocks(): void
    {
        $a = new TextbookLayoutAnalyzer($this->pagesWithMargin());
        $this->assertNotNull($a->marginX());
        $this->assertEqualsWithDelta(452, $a->marginX(), 8);
    }

    public function test_no_margin_is_assumed_when_nothing_recurs(): void
    {
        $pages = $this->pagesWithMargin(2);
        $a = new TextbookLayoutAnalyzer($pages);
        $this->assertNull($a->marginX());
    }

    public function test_margin_fragments_become_a_term_with_a_definition_and_leave_the_body(): void
    {
        $pages = $this->pagesWithMargin();
        $page = $this->page([
            $this->block('paragraph', 'The body keeps going here and carries the idea of the section forward.', [70, 100, 430, 130]),
            $this->block('heading', 'Gross', [458, 200, 500, 212], ['bold' => true]),
            $this->block('heading', 'output:', [458, 214, 500, 226], ['bold' => true]),
            $this->block('paragraph', 'The total value of goods', [458, 228, 540, 240]),
            $this->block('paragraph', 'made in a year.', [458, 242, 540, 254]),
            $this->block('paragraph', 'More body text that continues the discussion on the same page.', [70, 140, 430, 170]),
        ]);
        $a = new TextbookLayoutAnalyzer($pages);
        $r = $a->analyze($page);
        $this->assertCount(1, $r['margin']);
        $this->assertSame('Gross output', $r['margin'][0]['term']);
        $this->assertSame('The total value of goods made in a year.', $r['margin'][0]['definition']);
        $this->assertStringContainsString('Gross output: The total value', $r['margin'][0]['evidence']);
        $this->assertCount(2, $r['blocks']);
        $this->assertContains($r['margin'][0]['evidence'], $r['margin_text']);
    }

    public function test_a_table_with_margin_cells_is_returned_to_the_body(): void
    {
        $pages = $this->pagesWithMargin();
        $cells = [
            ['row' => 0, 'col' => 0, 'bbox' => [70, 100, 450, 114], 'text' => 'Section Title'],
            ['row' => 0, 'col' => 1, 'bbox' => [458, 100, 540, 114], 'text' => 'Key term:'],
            ['row' => 1, 'col' => 0, 'bbox' => [70, 116, 450, 130], 'text' => 'The first line of the real paragraph is here and'],
            ['row' => 1, 'col' => 1, 'bbox' => [458, 116, 540, 130], 'text' => 'meaning of the term'],
            ['row' => 2, 'col' => 0, 'bbox' => [70, 132, 450, 146], 'text' => 'continues on the second line of the paragraph.'],
        ];
        $page = $this->page([
            ['type' => 'table', 'text' => 'ignored', 'bbox' => [70, 100, 540, 146], 'tableId' => 't1'],
        ], [['id' => 't1', 'cells' => $cells]]);
        $r = (new TextbookLayoutAnalyzer($pages))->analyze($page);
        $types = array_column($r['blocks'], 'type');
        $this->assertSame(['heading', 'paragraph', 'paragraph'], $types);
        $this->assertSame('Key term', $r['margin'][0]['term']);
    }

    public function test_a_real_data_table_stays_a_table(): void
    {
        $pages = $this->pagesWithMargin();
        $cells = [
            ['row' => 0, 'col' => 0, 'bbox' => [70, 100, 200, 114], 'text' => 'Year'],
            ['row' => 0, 'col' => 1, 'bbox' => [200, 100, 300, 114], 'text' => 'Output'],
            ['row' => 1, 'col' => 0, 'bbox' => [70, 116, 200, 130], 'text' => '2020'],
            ['row' => 1, 'col' => 1, 'bbox' => [200, 116, 300, 130], 'text' => '450'],
        ];
        $page = $this->page([['type' => 'table', 'text' => 'Year | Output 2020 | 450', 'bbox' => [70, 100, 300, 130], 'tableId' => 't1']], [['id' => 't1', 'cells' => $cells]]);
        $r = (new TextbookLayoutAnalyzer($pages))->analyze($page);
        $this->assertSame(['table'], array_column($r['blocks'], 'type'));
    }

    public function test_a_cell_with_a_long_passage_is_prose_not_a_table(): void
    {
        $long = trim(str_repeat('This sentence belongs to a long explanation printed inside a ruled box. ', 6));
        $cells = [['row' => 0, 'col' => 0, 'bbox' => [70, 100, 430, 400], 'text' => $long]];
        $page = $this->page([['type' => 'table', 'text' => $long, 'bbox' => [70, 100, 430, 400], 'tableId' => 't1']], [['id' => 't1', 'cells' => $cells]]);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $this->assertSame('paragraph', $r['blocks'][0]['type']);
        $this->assertSame($long, $r['blocks'][0]['text']);
    }

    public function test_chart_labels_leave_the_body_but_stay_in_the_page_text(): void
    {
        $page = $this->page([
            $this->block('heading', 'y-axis120', [80, 300, 110, 312]),
            $this->block('heading', '100₁₀₀', [80, 320, 110, 332]),
            $this->block('paragraph', 'A', [120, 340, 126, 350]),
            $this->block('paragraph', 'The curve shows the trade off between the two goods that the farmer grows.', [70, 400, 430, 430]),
        ]);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $this->assertCount(1, $r['blocks']);
        $this->assertCount(3, $r['chart']);
        $this->assertContains('y-axis120', $r['text_parts']);
    }

    public function test_short_superscript_runs_in_running_text_are_moved_out_of_the_sentence(): void
    {
        $page = $this->page([$this->block('paragraph', 'As the farmer^{produced} moves along the curve they make more of one crop.', [70, 100, 430, 130])]);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $this->assertSame('As the farmer moves along the curve they make more of one crop.', $r['blocks'][0]['text']);
        $this->assertContains('^{produced}', $r['chart']);
    }

    public function test_a_heading_that_is_a_broken_line_of_text_is_demoted_and_a_split_heading_is_joined(): void
    {
        $page = $this->page([
            $this->block('heading', 'School shoes are produced for students and are usually simple', [70, 100, 430, 114], ['fontSize' => 15]),
            $this->block('paragraph', 'in design and durable.', [70, 116, 430, 130]),
            $this->block('heading', 'How the market', [70, 200, 300, 216], ['fontSize' => 14, 'bold' => true]),
            $this->block('heading', 'sets a price', [70, 218, 300, 234], ['fontSize' => 14, 'bold' => true]),
            $this->block('paragraph', 'Prices move when demand changes.', [70, 240, 430, 255]),
        ]);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $this->assertSame(['paragraph', 'paragraph', 'heading', 'paragraph'], array_column($r['blocks'], 'type'));
        $this->assertSame('How the market sets a price', $r['blocks'][2]['text']);
    }

    public function test_a_bold_larger_run_inside_a_paragraph_becomes_a_heading_without_changing_the_words(): void
    {
        $body = [];
        for ($i = 0; $i < 3; $i++) {
            $body[] = ['text' => 'Ordinary words of the body text', 'bbox' => [70, 300 + $i * 14, 300, 312 + $i * 14], 'fontSize' => 11, 'font' => 'Serif'];
        }
        $items = array_merge([
            ['text' => 'The Early Kingdoms', 'bbox' => [70, 100, 250, 118], 'fontSize' => 17, 'font' => 'Sans-Bold'],
            ['text' => 'Whenever large groups of people live together, certain rules and', 'bbox' => [70, 120, 430, 132], 'fontSize' => 11, 'font' => 'Serif'],
            ['text' => 'shared norms evolve over time to maintain order and harmony.', 'bbox' => [70, 134, 430, 146], 'fontSize' => 11, 'font' => 'Serif'],
        ], $body);
        $text = 'The Early Kingdoms Whenever large groups of people live together, certain rules and shared norms evolve over time to maintain order and harmony.';
        $page = $this->page([$this->block('paragraph', $text, [70, 100, 430, 146])], [], $items);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $this->assertSame(['heading', 'paragraph'], array_column($r['blocks'], 'type'));
        $this->assertSame('The Early Kingdoms', $r['blocks'][0]['text']);
        $this->assertSame(17.0, $r['blocks'][0]['fontSize']);
        $this->assertSame($text, $r['blocks'][0]['text'] . ' ' . $r['blocks'][1]['text']);
    }
    /** Facing pages mirror the margin: the glossary sits left of the body and the engine merged both into one line. */
    public function test_left_margin_words_merged_into_a_body_line_are_split_out(): void
    {
        $item = static fn (string $t, array $bb) => ['text' => $t, 'bbox' => $bb, 'fontSize' => 10, 'font' => 'Regular'];
        $page = $this->page(
            [$this->block('paragraph', 'of how much The quantity of a product that people are willing to buy at a particular price is called demand.', [62, 150, 520, 190])],
            [],
            [
                $item('The quantity of a product that people are willing to buy', [161, 150, 521, 161]),
                $item('at a particular price is called demand.', [161, 165, 521, 176]),
                $item('of how much', [73, 151, 134, 161]),
                $item('one unit of', [83, 163, 134, 173]),
                $item('a particular', [80, 175, 134, 185]),
            ]
        );
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $body = implode(' ', array_column($r['blocks'], 'text'));
        $this->assertStringNotContainsString('of how much', $body);
        $this->assertStringContainsString('The quantity of a product that people are willing to buy at a particular price is called demand.', $body);
        $this->assertStringContainsString('of how much', implode(' ', $r['margin_text']) . implode(' ', array_column($r['margin'], 'text')) . implode(' ', $r['text_parts']));
    }

    public function test_side_by_side_text_columns_are_read_column_by_column_with_the_bold_lead_as_heading(): void
    {
        $it = static fn (string $t, array $bb, bool $bold = false) => ['text' => $t, 'bbox' => $bb, 'fontSize' => 10, 'font' => $bold ? 'Noto-Bold' : 'Noto-Regular'];
        $rows = [
            // left column x 90-170, right column x 300-380, four lines each
            [$it('Livelihood and', [90, 100, 170, 110], true), $it('Forest', [300, 100, 336, 110], true), $it('P', [340, 100, 346, 110], true), $it('rotection:', [346, 100, 380, 110], true)],
            [$it('Income: They are', [90, 112, 170, 122], true), $it('They have been at the', [300, 112, 380, 122])],
            [$it('actively engaged in', [90, 124, 170, 134]), $it('forefront of forest', [300, 124, 380, 134])],
            [$it('gathering and processing', [90, 136, 170, 146]), $it('protection movements in', [300, 136, 380, 146])],
            [$it('forest products that give', [90, 148, 170, 158]), $it('many regions of the country', [300, 148, 380, 158])],
            [$it('income to households and', [90, 160, 170, 170]), $it('and led by village women', [300, 160, 380, 170])],
            [$it('support local markets too', [90, 172, 170, 182]), $it('who hugged the trees there', [300, 172, 380, 182])],
        ];
        $items = array_merge(...$rows);
        $page = $this->page([
            $this->block('paragraph', 'Livelihood and Forest P rotection: They have Income: They are been at the actively engaged in forefront of forest gathering and processing protection movements in forest products that give many regions of the country', [90, 100, 380, 182]),
        ], [], $items);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $heads = array_values(array_filter($r['blocks'], static fn ($b) => $b['type'] === 'heading'));
        $this->assertSame(['Livelihood and Income', 'Forest Protection'], array_column($heads, 'text'));
        $body = array_column(array_values(array_filter($r['blocks'], static fn ($b) => $b['type'] === 'paragraph')), 'text');
        $this->assertStringStartsWith('They are actively engaged in gathering and processing forest products', $body[0]);
        $this->assertStringStartsWith('They have been at the forefront of forest protection movements', $body[1]);
    }

    public function test_a_caption_beside_a_paragraph_is_not_split_into_columns(): void
    {
        $it = static fn (string $t, array $bb) => ['text' => $t, 'bbox' => $bb, 'fontSize' => 10, 'font' => 'Noto-Regular'];
        $items = [$it('Fig. 1.8. Tides at the temple', [90, 100, 170, 110]), $it('The temple is situated on a small hillock', [300, 100, 380, 110]), $it('in the sea and visitors can reach it', [300, 112, 380, 122])];
        $page = $this->page([$this->block('paragraph', 'Fig. 1.8. Tides at the temple The temple is situated on a small hillock in the sea and visitors can reach it', [90, 100, 380, 122])], [], $items);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $this->assertCount(1, $r['blocks']);
        $this->assertStringStartsWith('Fig. 1.8.', $r['blocks'][0]['text']);
    }

    public function test_bold_lettered_subheadings_in_list_or_paragraph_blocks_are_promoted_to_headings(): void
    {
        $it = static fn (string $t, array $bb, bool $bold = false, float $fs = 10.5) => [
            'text' => $t, 'bbox' => $bb, 'fontSize' => $fs, 'font' => $bold ? 'Noto-Bold' : 'Noto-Regular',
        ];
        $bodyIntro = 'Body paragraph introducing multiple common options available to long term savers across regions and banks today.';
        $items = [
            $it($bodyIntro, [75, 80, 500, 95], false, 10.5),
            $it('a) Fixed Deposits (FDs)', [75, 110, 220, 124], true, 12.0),
            $it('b) Bonds', [75, 180, 140, 194], true, 12.0),
        ];
        $page = $this->page([
            $this->block('paragraph', $bodyIntro, [75, 80, 500, 95]),
            $this->block('list', 'a) Fixed Deposits (FDs)', [75, 110, 220, 124]),
            $this->block('paragraph', 'b) Bonds', [75, 180, 140, 194]),
        ], [], $items);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $heads = array_values(array_filter($r['blocks'], static fn ($b) => $b['type'] === 'heading'));
        $this->assertSame(['a) Fixed Deposits (FDs)', 'b) Bonds'], array_column($heads, 'text'));
    }

    public function test_bold_larger_paragraph_and_corrupted_ocr_heading_recover_clean_headings(): void
    {
        $body = 'This regular paragraph explains core concepts clearly so that the analyzer measures the true document body font size.';
        $items = [
            ['text' => $body, 'bbox' => [75, 150, 500, 175], 'fontSize' => 11.0, 'font' => 'NotoSerif'],
            ['text' => 'Risk and Return', 'bbox' => [75, 220, 220, 238], 'fontSize' => 17.0, 'font' => 'NotoSans-Bold'],
            ['text' => 'Budgeting (Planning Expenses)', 'bbox' => [75, 80, 340, 97], 'fontSize' => 15.0, 'font' => 'NotoSans-Bold'],
            ['text' => 'Budgeting means planning income and spending ahead.', 'bbox' => [75, 104, 430, 118], 'fontSize' => 11.0, 'font' => 'NotoSerif'],
        ];
        $page = $this->page([
            $this->block('heading', '⁼& Budgeting^{Budgeting} means^{(Planning} planning', [75, 80, 435, 120]),
            $this->block('paragraph', $body, [75, 150, 500, 175]),
            ['type' => 'paragraph', 'text' => 'Risk and Return', 'bbox' => [75, 220, 220, 238], 'bold' => true, 'fontSize' => 17.0],
        ], [], $items);
        $r = (new TextbookLayoutAnalyzer([$page]))->analyze($page);
        $heads = array_column(array_values(array_filter($r['blocks'], static fn ($b) => $b['type'] === 'heading')), 'text');
        $this->assertSame(['Budgeting (Planning Expenses)', 'Risk and Return'], $heads);
    }
}
