<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Curriculum\CurriculumStructureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The structure builder must read different curriculum layouts without being told the subject, the standard or the
 * number of chapters. The fixtures are engine output for PDFs made from the HTML in Fixtures/curriculum/formats/source
 * (printed with Edge, then read by the offline PDF engine): English, Gujarati and Hindi; text and scanned; Part -> Theme,
 * Unit -> Chapter and plain chapter lists. No database, no network.
 */
class CurriculumFormatsTest extends TestCase
{
    private function build(string $name): array
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/curriculum/formats/' . $name . '.json'), true);

        return (new CurriculumStructureBuilder())->build($doc, $name . '.pdf');
    }

    /** @return list<string> */
    private function names(array $p): array
    {
        return array_column($p['chapters'], 'name');
    }

    public function test_unit_to_chapter_table_keeps_the_unit_of_every_chapter(): void
    {
        $p = $this->build('a_math6_unit_chapter');

        $this->assertSame('table', $p['method']);
        $this->assertSame(7, $p['validation']['chapter_count']);
        $this->assertTrue($p['validation']['ok']);
        $this->assertSame(6, $p['document']['standard_number']);
        $this->assertSame(['Knowing Our Numbers', 'Whole Numbers', 'Playing with Numbers', 'Basic Geometrical Ideas', 'Understanding Elementary Shapes', 'Integers', 'Introduction to Algebra'], $this->names($p));
        $this->assertSame(['Number Systems', 'Number Systems', 'Number Systems', 'Geometry', 'Geometry', 'Algebra', 'Algebra'], array_column($p['chapters'], 'unit_name'));
        $this->assertSame([12, 10, 14, 9, 12, 11, 10], array_column($p['chapters'], 'periods'));
        $this->assertSame([1, 1, 1, 2, 2, 3, 3], array_column($p['chapters'], 'unit_number'));
    }

    public function test_part_to_theme_tables_restart_numbering_in_each_part(): void
    {
        $p = $this->build('b_science8_part_theme');

        $this->assertSame(5, $p['validation']['chapter_count']);
        $this->assertTrue($p['validation']['ok']);
        $this->assertSame(['Part 1', 'Part 1', 'Part 1', 'Part 2', 'Part 2'], array_column($p['chapters'], 'part'));
        $this->assertSame([1, 2, 3, 1, 2], array_column($p['chapters'], 'printed_number'));
        $this->assertSame([10, 9, 8, 11, 9], array_column($p['chapters'], 'periods'));
        $this->assertSame(8, $p['document']['standard_number']);
    }

    public function test_a_gujarati_table_is_read_by_its_gujarati_headers(): void
    {
        $p = $this->build('c_gujarati7_table');

        $this->assertSame(5, $p['validation']['chapter_count']);
        $this->assertTrue($p['validation']['ok']);
        $this->assertSame('આપણો ભારત દેશ', $p['chapters'][0]['name']);
        $this->assertSame([8, 9, 10, 7, 6], array_column($p['chapters'], 'periods'), 'hours come from the hours column');
        $this->assertSame(7, $p['document']['standard_number'], 'the standard follows the Gujarati word for standard');
    }

    public function test_a_hindi_chapter_list_without_a_table_is_read_from_its_headings_and_a_misread_number_is_flagged(): void
    {
        $p = $this->build('d_hindi10_list');

        $this->assertSame('headings', $p['method']);
        $this->assertSame(5, $p['validation']['chapter_count']);
        $this->assertSame(['गद्य', 'गद्य', 'गद्य', 'कविता', 'कविता'], array_column($p['chapters'], 'unit_name'));
        $this->assertSame([8, 9, 7, 6, 6], array_column($p['chapters'], 'periods'));
        // The OCR read chapter 1 as 7; the numbering check reports the hole instead of hiding it.
        $this->assertFalse($p['validation']['ok']);
        $this->assertNotEmpty($p['validation']['gaps']);
    }

    public function test_an_english_chapter_list_keeps_its_units(): void
    {
        $p = $this->build('f_english_list');

        $this->assertSame(4, $p['validation']['chapter_count']);
        $this->assertTrue($p['validation']['ok']);
        $this->assertSame(['Prose', 'Prose', 'Poetry', 'Poetry'], array_column($p['chapters'], 'unit_name'));
        $this->assertSame([8, 8, 6, 6], array_column($p['chapters'], 'periods'));
    }

    public function test_scanned_pages_with_misread_serials_still_give_every_chapter_and_say_which_numbers_were_inferred(): void
    {
        $p = $this->build('e_scanned_a_math6_unit_chapter');

        $this->assertSame(7, $p['validation']['chapter_count']);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], array_column($p['chapters'], 'printed_number'));
        $inferred = array_filter($p['chapters'], fn ($c) => $c['warnings'] !== []);
        $this->assertNotEmpty($inferred, 'a chapter numbered from its position carries a warning');
        $this->assertStringContainsString('could not be read', $inferred[array_key_first($inferred)]['warnings'][0]);

        $g = $this->build('e_scanned_c_gujarati7_table');
        $this->assertSame(5, $g['validation']['chapter_count']);
        $this->assertSame([1, 2, 3, 4, 5], array_column($g['chapters'], 'printed_number'));
    }

    public function test_pages_the_engine_marks_for_review_are_carried_to_the_chapters_on_them(): void
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/curriculum/social_science_ix_engine.json'), true);
        $doc['integrity'] = ['pages' => ['review_required' => [11]]];

        $p = (new CurriculumStructureBuilder())->build($doc, 'x.pdf');

        $flagged = array_values(array_filter($p['chapters'], fn ($c) => ($c['review_pages'] ?? []) !== []));
        $this->assertNotEmpty($flagged);
        foreach ($flagged as $c) {
            $this->assertContains(11, $c['pages']);
            $this->assertStringContainsString('Page 11', implode(' ', $c['warnings']));
        }
        $this->assertSame([11], $p['validation']['review_pages']);
        $this->assertSame(16, $p['validation']['chapter_count'], 'the flag does not change what was read');
    }

    public function test_the_recovered_row_warning_says_what_was_found_and_where(): void
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/curriculum/social_science_ix_engine.json'), true);
        $p = (new CurriculumStructureBuilder())->build($doc, 'x.pdf');
        $row = array_values(array_filter($p['chapters'], fn ($c) => $c['source'] === 'recovered_row'))[0];

        $this->assertSame('Building Blocks in Economics', $row['name'], 'the name is as printed, not borrowed from another record');
        $this->assertStringContainsString('Page ' . $row['pages'][0], $row['warnings'][0]);
        $this->assertStringContainsString('Number 8', $row['warnings'][0]);
    }
}
