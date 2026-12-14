<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Curriculum\CurriculumStructureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * NO DATABASE: the builder only reads the engine's JSON.
 * (Plain PHPUnit TestCase on purpose: Tests\TestCase boots the app, and phpunit.xml points at the shared database.)
 */
class CurriculumStructureBuilderTest extends TestCase
{
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/curriculum/social_science_ix_engine.json'), true);
    }

    public function test_class_nine_social_science_yields_sixteen_chapters_in_two_parts(): void
    {
        $r = (new CurriculumStructureBuilder())->build($this->fixture(), 'SocialScience_SecP1IX_2026-27.pdf');

        $this->assertCount(16, $r['chapters']);
        $this->assertSame(9, count(array_filter($r['chapters'], fn ($c) => $c['part'] === 'Part 1')));
        $this->assertSame(7, count(array_filter($r['chapters'], fn ($c) => $c['part'] === 'Part 2')));
        $this->assertTrue($r['validation']['ok']);
        $this->assertSame([], $r['validation']['gaps']);
        $this->assertSame(range(1, 16), array_column($r['chapters'], 'sequence'));
        $this->assertSame(['Understanding Social Science', 'Oceans and Life', 'Smart Ways to Manage Your Finances'], [
            $r['chapters'][0]['name'], $r['chapters'][9]['name'], $r['chapters'][15]['name'],
        ]);
        $this->assertSame(4, $r['chapters'][0]['periods']);
        $this->assertSame(['standard_number' => 9, 'subject_hint' => 'Social Science', 'syear' => 2026], [
            'standard_number' => $r['document']['standard_number'], 'subject_hint' => $r['document']['subject_hint'], 'syear' => $r['document']['syear'],
        ]);
    }

    public function test_a_serial_row_the_table_detector_missed_is_rebuilt_from_text_positions_and_flagged(): void
    {
        $r = (new CurriculumStructureBuilder())->build($this->fixture());
        $ch = $r['chapters'][7];

        $this->assertSame('Building Blocks in Economics', $ch['name']);
        $this->assertSame('recovered_row', $ch['source']);
        $this->assertSame(7, $ch['periods']);
        $this->assertNotEmpty($ch['warnings']);
        $this->assertSame(1, $r['validation']['recovered_rows']);
    }

    public function test_the_textbook_list_after_the_course_outline_is_not_read_as_chapters(): void
    {
        $r = (new CurriculumStructureBuilder())->build($this->fixture());

        $this->assertCount(2, $r['validation']['ignored_rows']);
        $this->assertNotContains('Social Science-Part 1', array_column($r['chapters'], 'name'));
    }

    public function test_split_words_and_hour_markers_are_cleaned_but_other_brackets_are_kept(): void
    {
        $r = (new CurriculumStructureBuilder())->build($this->fixture());
        $names = array_column($r['chapters'], 'name');

        $this->assertContains('Authority', $names);                 // "Authorit y (10 Hours)"
        $this->assertContains('Understanding Social Science', $names); // "Understandin g Social Science (4 Hours)"
        $this->assertContains('Resistance and Resilience (1000 CE – 1700 CE)', $names);
    }

    public function test_outline_bullets_become_topics_and_codes_are_normalised(): void
    {
        $r = (new CurriculumStructureBuilder())->build($this->fixture());
        $elections = $r['chapters'][6];

        $this->assertSame('Elections', $elections['name']);
        $this->assertCount(6, $elections['topics']);
        $this->assertContains('C5.2', $elections['competency_codes']);
        $this->assertSame(9, count($r['goals']));
        $this->assertSame('CG1', $r['goals'][0]['code']);
        $this->assertNotEmpty($r['competencies']);
    }

    public function test_a_gap_in_the_numbering_is_reported_not_filled_in(): void
    {
        $doc = $this->tableDoc([['1.', 'Alpha Unit', 'one', ''], ['2.', 'Beta Unit', 'two', ''], ['4.', 'Delta Unit', 'four', '']], ['S.No.', 'Chapter', 'Outline', 'Learning outcomes']);
        $r = (new CurriculumStructureBuilder())->build($doc);

        $this->assertCount(3, $r['chapters']);
        $this->assertFalse($r['validation']['ok']);
        $this->assertSame([['part' => null, 'missing_number' => 3]], $r['validation']['gaps']);
    }

    public function test_a_different_layout_with_other_header_words_and_column_order_is_read_from_the_header(): void
    {
        // Columns: Sr. No. | Learning outcomes | Module | Contents  (a different order and different words)
        $doc = $this->tableDoc(
            [['1', 'o1', 'Number Systems', '• Integers • Fractions'], ['2', 'o2', 'Algebra Basics', '• Variables']],
            ['Sr. No.', 'Learning outcomes', 'Module', 'Contents'],
        );
        $r = (new CurriculumStructureBuilder())->build($doc);

        $this->assertSame(['Number Systems', 'Algebra Basics'], array_column($r['chapters'], 'name'));
        $this->assertSame(['Integers', 'Fractions'], array_column($r['chapters'][0]['topics'], 'name'));
    }

    public function test_a_document_without_a_table_falls_back_to_heading_lines(): void
    {
        $doc = ['pages' => [['pageNumber' => 1, 'blocks' => [
            ['type' => 'paragraph', 'text' => "Chapter 1: Real Numbers\nChapter 2: Polynomials\nChapter 3: Linear Equations", 'bbox' => [0, 0, 1, 1]],
        ], 'tables' => [], 'textItems' => []]]];
        $r = (new CurriculumStructureBuilder())->build($doc);

        $this->assertSame('headings', $r['method']);
        $this->assertSame(['Real Numbers', 'Polynomials', 'Linear Equations'], array_column($r['chapters'], 'name'));
    }

    public function test_a_document_with_nothing_recognisable_has_no_chapters_and_is_not_ok(): void
    {
        $r = (new CurriculumStructureBuilder())->build(['pages' => [['pageNumber' => 1, 'blocks' => [['type' => 'paragraph', 'text' => 'Welcome', 'bbox' => [0, 0, 1, 1]]], 'tables' => [], 'textItems' => []]]]);

        $this->assertSame([], $r['chapters']);
        $this->assertFalse($r['validation']['ok']);
    }

    /** @param list<list<string>> $rows */
    private function tableDoc(array $rows, array $header): array
    {
        $all = array_merge([$header], $rows);

        return ['pages' => [['pageNumber' => 1, 'blocks' => [], 'textItems' => [], 'tables' => [[
            'id' => 'p1-t1', 'page' => 1, 'bbox' => [0, 0, 500, 500], 'rows' => $all, 'cells' => [],
        ]]]]];
    }
}
