<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Extraction\PdfEngine\PdfMarkdownPages;
use App\Services\Documents\Textbook\TextbookChapterMatcher;
use App\Services\Documents\Textbook\TextbookNames;
use App\Services\Documents\Textbook\TextbookReviewAssembler;
use PHPUnit\Framework\TestCase;

/** No database and no application boot: the assembler, matcher and page splitter are pure. */
class TextbookReviewAssemblerTest extends TestCase
{
    private function concept(string $key, string $name, array $extra = []): array
    {
        return $extra + ['key' => $key, 'name' => $name, 'description' => $name . ' is described here.', 'definition' => null, 'kind' => 'definition',
            'page' => 3, 'pages' => [3], 'evidence' => $name . ' is described here.', 'confidence' => 0.9, 'needs_review' => false, 'flags' => []];
    }

    private function topic(string $key, string $name, array $concepts = [], array $subtopics = [], array $extra = []): array
    {
        return $extra + ['key' => $key, 'name' => $name, 'page' => 3, 'evidence' => $name, 'flags' => [], 'needs_review' => false, 'concepts' => $concepts, 'subtopics' => $subtopics];
    }

    private function proposal(): array
    {
        return ['document' => ['page_count' => 40], 'chapters' => [
            ['key' => 'c1', 'printed_number' => '1', 'name' => 'Matter in Our Surroundings', 'page_from' => 3, 'page_to' => 12, 'warnings' => [], 'flagged' => [], 'pages_without_text' => [],
                'topics' => [
                    $this->topic('c1-t1', 'Physical nature of matter', [$this->concept('c1-t1-k1', 'Particles of matter'), $this->concept('c1-t1-k2', 'Diffusion', ['needs_review' => true])]),
                    $this->topic('c1-t2', 'States of matter', [$this->concept('c1-t2-k1', 'Solid')], [$this->topic('c1-t2-s1', 'Evaporation', [$this->concept('c1-t2-s1-k1', 'Latent heat')])]),
                ]],
            ['key' => 'c2', 'printed_number' => '2', 'name' => 'Is Matter Around Us Pure', 'page_from' => 13, 'page_to' => 20, 'warnings' => ['Low text quality'], 'flagged' => [['page' => 14, 'text' => 'orphan', 'reason' => 'no topic']], 'pages_without_text' => [15, 16, 17],
                'topics' => []],
        ]];
    }

    private function options(): array
    {
        return [['id' => 101, 'name' => 'Matter in Our Surroundings', 'sort_order' => 1, 'has_topics' => true], ['id' => 102, 'name' => 'Is Matter Around Us Pure?', 'sort_order' => 2, 'has_topics' => false]];
    }

    private function existing(): array
    {
        return [101 => ['topics' => [['id' => 9001, 'name' => 'Physical Nature of Matter', 'main_topic_id' => 0]], 'concepts' => [['id' => 7001, 'name' => 'Particles of matter', 'topic_id' => 9001]]], 102 => ['topics' => [], 'concepts' => []]];
    }

    public function test_chapters_are_matched_and_existing_items_reused_by_name(): void
    {
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), [], $this->options(), $this->existing());
        $c1 = $r['chapters'][0];
        $this->assertSame(101, $c1['mapping']['chapter_id']);
        $this->assertSame('matched', $c1['mapping']['status']);
        $this->assertSame('matched', $c1['topics'][0]['match']['status']);
        $this->assertSame(9001, $c1['topics'][0]['match']['existing_topic_id']);
        $this->assertSame('Physical Nature of Matter', $c1['topics'][0]['match']['existing_name']);
        $this->assertSame(7001, $c1['topics'][0]['concepts'][0]['match']['existing_concept_id']);
        $this->assertSame('Particles of matter', $c1['topics'][0]['concepts'][0]['match']['existing_name']);
        $this->assertSame('new', $c1['topics'][0]['concepts'][1]['match']['status']);
        $this->assertSame('new', $c1['topics'][1]['match']['status']);
    }

    public function test_counts_come_from_the_data_and_separate_matched_from_new(): void
    {
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), [], $this->options(), $this->existing());
        $cov = $r['chapters'][0]['coverage'];
        $this->assertSame(10, $cov['pages']);
        $this->assertSame(2, $cov['topics']);
        $this->assertSame(1, $cov['subtopics']);
        $this->assertSame(4, $cov['concepts']);
        $this->assertSame(1, $cov['matched_concepts']);
        $this->assertSame(3, $cov['new_concepts']);
        $this->assertSame(1, $cov['review_items'], 'one concept needs review and is not approved');
        $this->assertSame(0, $cov['approved']);
        $this->assertSame(0, $cov['stored']);
    }

    public function test_a_chapter_with_problems_is_never_reported_as_covered(): void
    {
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), [], $this->options(), $this->existing());
        $this->assertSame('partial', $r['chapters'][0]['coverage']['status'], 'a concept still needs review');
        $c2 = $r['chapters'][1]['coverage'];
        $this->assertSame('not_extracted', $c2['status']);
        $this->assertNotEmpty(array_filter($c2['flags'], fn ($f) => str_contains($f, '15-17')));
        $this->assertSame(0, $r['totals']['chapters_unmatched'], 'chapter 2 matches "Is Matter Around Us Pure?" despite the question mark');
    }

    public function test_a_clean_mapped_chapter_is_covered(): void
    {
        $p = $this->proposal();
        $p['chapters'] = [$p['chapters'][0]];
        $p['chapters'][0]['topics'][0]['concepts'][1]['needs_review'] = false;
        $r = (new TextbookReviewAssembler())->assemble($p, [], $this->options(), $this->existing());
        $this->assertSame('covered', $r['chapters'][0]['coverage']['status']);
    }

    public function test_a_stored_chapter_shows_its_stored_records_as_approved(): void
    {
        $p = $this->proposal();
        $p['chapters'] = [$p['chapters'][0]];
        $r = (new TextbookReviewAssembler())->assemble($p, [], $this->options(), $this->existing(), ['c1' => ['topics' => 2, 'subtopics' => 0, 'concepts' => 3]]);
        $cov = $r['chapters'][0]['coverage'];
        $this->assertSame(5, $cov['stored']);
        $this->assertSame(5, $cov['approved'], 'approvals made in one step are not in the saved edits but the records are stored');
        $this->assertNotContains('Not every approved record is stored yet.', $cov['flags']);
    }

    public function test_unprocessed_sections_keep_a_chapter_from_being_called_covered(): void
    {
        $p = $this->proposal();
        $p['chapters'] = [$p['chapters'][0]];
        $p['chapters'][0]['topics'][0]['concepts'][1]['needs_review'] = false;
        $p['chapters'][0]['coverage'] = ['status' => 'partial', 'prose_words' => 900, 'represented_words' => 100, 'unprocessed_section_count' => 1, 'unprocessed_words' => 260,
            'unprocessed_sections' => [['section' => 'A section with prose', 'page' => 5, 'prose_words' => 260]], 'thin_sections' => [], 'untouched_pages' => [6, 7], 'ocr_review_pages' => [], 'mapping_issues' => 0, 'unverified_dropped' => 0];
        $r = (new TextbookReviewAssembler())->assemble($p, [], $this->options(), $this->existing());
        $cov = $r['chapters'][0]['coverage'];
        $this->assertNotSame('covered', $cov['status']);
        $this->assertNotEmpty(array_filter($cov['flags'], fn ($f) => str_contains($f, 'A section with prose')));
        $this->assertNotEmpty(array_filter($cov['flags'], fn ($f) => str_contains($f, '6-7')));
    }

    public function test_edits_rename_exclude_approve_move_and_merge_without_touching_evidence(): void
    {
        $edits = ['chapters' => [['key' => 'c1', 'topics' => [
            ['key' => 'c1-t1', 'name' => 'Physical nature', 'approved' => true, 'concepts' => [
                ['key' => 'c1-t1-k1', 'approved' => true, 'name' => 'Particles'],
                ['key' => 'c1-t1-k2', 'move_to_topic_key' => 'c1-t2'],
            ]],
            ['key' => 'c1-t2', 'approved' => true, 'concepts' => [['key' => 'c1-t2-k1', 'included' => false]]],
        ]]]];
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), $edits, $this->options(), $this->existing());
        $t1 = $r['chapters'][0]['topics'][0];
        $this->assertSame('Physical nature', $t1['name']);
        $this->assertTrue($t1['approved']);
        $this->assertSame('Particles', $t1['concepts'][0]['name']);
        $this->assertSame('Particles of matter is described here.', $t1['concepts'][0]['evidence'], 'evidence is never editable');
        $this->assertCount(1, $t1['concepts'], 'Diffusion moved out');
        $t2 = $r['chapters'][0]['topics'][1];
        $keys = array_column($t2['concepts'], 'key');
        $this->assertContains('c1-t1-k2', $keys);
        $this->assertFalse($t2['concepts'][0]['included']);
    }

    public function test_topic_merge_moves_concepts_and_drops_the_source_topic(): void
    {
        $edits = ['chapters' => [['key' => 'c1', 'topics' => [['key' => 'c1-t2', 'merge_into' => 'c1-t1']]]]];
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), $edits, $this->options(), $this->existing());
        $topics = $r['chapters'][0]['topics'];
        $this->assertCount(1, $topics);
        $this->assertSame('c1-t1', $topics[0]['key']);
        $this->assertContains('c1-t2-k1', array_column($topics[0]['concepts'], 'key'));
        $this->assertCount(1, $topics[0]['subtopics']);
    }

    public function test_manual_mapping_and_skip(): void
    {
        $edits = ['chapters' => [['key' => 'c2', 'chapter_id' => 101], ['key' => 'c1', 'skip' => true]]];
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), $edits, $this->options(), $this->existing());
        $this->assertSame('skipped', $r['chapters'][0]['mapping']['status']);
        $this->assertSame('manual', $r['chapters'][1]['mapping']['status']);
        $this->assertSame(1, $r['totals']['chapters_skipped']);
    }

    public function test_an_unknown_manual_chapter_is_ignored(): void
    {
        $edits = ['chapters' => [['key' => 'c2', 'chapter_id' => 99999]]];
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), $edits, $this->options(), $this->existing());
        $this->assertNotSame('manual', $r['chapters'][1]['mapping']['status']);
    }

    public function test_matcher_never_claims_one_chapter_twice_and_never_creates_one(): void
    {
        $m = (new TextbookChapterMatcher())->match(
            [['key' => 'a', 'printed_number' => '1', 'name' => 'Motion'], ['key' => 'b', 'printed_number' => '2', 'name' => 'Motion in a straight line']],
            [['id' => 1, 'name' => 'Motion', 'sort_order' => 1], ['id' => 2, 'name' => 'Force', 'sort_order' => 2]]
        );
        $ids = array_filter(array_column($m, 'chapter_id'));
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertSame(1, $m['a']['chapter_id']);
        $this->assertNull($m['b']['chapter_id'], 'a different chapter is not force-matched');
    }

    public function test_names_are_matched_strictly(): void
    {
        $this->assertTrue(TextbookNames::same('Physical Nature of Matter', 'physical nature of matter!'));
        $this->assertFalse(TextbookNames::same('Force', 'Force and laws of motion'));
        $this->assertSame(0.0, TextbookNames::similarity('', 'x'));
    }

    public function test_markdown_is_split_exactly_at_page_markers(): void
    {
        $md = "<!-- page 1 -->\n\n# Title\n\nText one\n\n<!-- page 2 -->\n\n> **Page 2 was not processed**\n\n<!-- page 3 -->\n\n| a | b |\n| --- | --- |\n| 1 | 2 |\n";
        $pages = PdfMarkdownPages::split($md);
        $this->assertSame([1, 2, 3], array_keys($pages));
        $this->assertStringContainsString('# Title', $pages[1]);
        $this->assertStringNotContainsString('Page 2', $pages[1]);
        $this->assertStringContainsString('| 1 | 2 |', $pages[3]);
        $this->assertSame([], PdfMarkdownPages::split(null));
    }

    public function test_a_repeated_marker_inside_page_text_does_not_move_the_boundary(): void
    {
        $md = "<!-- page 1 -->\n\nbefore\n\n<!-- page 2 -->\n\nmiddle\n\n<!-- page 1 -->\n\nstill page two\n";
        $pages = PdfMarkdownPages::split($md);
        $this->assertSame([1, 2], array_keys($pages));
        $this->assertStringContainsString('still page two', $pages[2]);
    }

    public function test_chapter_storage_status_and_dirty_detection_from_actual_db_rows(): void
    {
        $actualStored = [
            'c1' => [
                'chapter_id' => 101,
                'topics' => [
                    'c1-t1' => ['id' => 501, 'chapter_id' => 101, 'main_topic_id' => 0, 'name' => 'Physical nature of matter', 'textbook_parent_key' => null, 'textbook_order' => 0],
                ],
                'concepts' => [
                    'c1-t1-k1' => ['id' => 601, 'chapter_id' => 101, 'topic_id' => 501, 'name' => 'Particles of matter', 'description' => 'Particles of matter is described here.', 'definition' => null, 'textbook_parent_key' => 'c1-t1', 'textbook_order' => 0],
                ],
            ],
        ];
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), [], $this->options(), $this->existing(), [], [], $actualStored);
        $c1 = $r['chapters'][0];
        $c2 = $r['chapters'][1];
        $this->assertSame('partially_stored', $c1['coverage']['storage_status']);
        $this->assertSame(1, $c1['coverage']['stored_topics']);
        $this->assertSame(1, $c1['coverage']['stored_concepts']);
        $this->assertSame(2, $c1['coverage']['remaining_unstored_topics']);
        $this->assertSame(3, $c1['coverage']['remaining_unstored_concepts']);
        $this->assertSame(0, $c1['coverage']['pending_updates']);
        $this->assertTrue($c1['topics'][0]['stored']);
        $this->assertSame(501, $c1['topics'][0]['stored_id']);
        $this->assertSame('not_stored', $c2['coverage']['storage_status']);

        // Renaming a stored concept marks dirty_vs_db and increments pending_updates.
        $edits = ['chapters' => [['key' => 'c1', 'topics' => [['key' => 'c1-t1', 'concepts' => [['key' => 'c1-t1-k1', 'name' => 'Updated particles']]]]]]];
        $r2 = (new TextbookReviewAssembler())->assemble($this->proposal(), $edits, $this->options(), $this->existing(), [], [], $actualStored);
        $this->assertTrue($r2['chapters'][0]['topics'][0]['concepts'][0]['dirty_vs_db']);
        $this->assertSame(1, $r2['chapters'][0]['coverage']['pending_updates']);
    }

    public function test_reordering_and_editing_moved_concept_are_preserved(): void
    {
        $edits = [
            'chapters' => [[
                'key' => 'c1',
                'topic_order' => ['c1-t2', 'c1-t1'],
                'topics' => [
                    ['key' => 'c1-t1', 'concepts' => [['key' => 'c1-t1-k1', 'move_to_topic_key' => 'c1-t2']]],
                    ['key' => 'c1-t2', 'concept_order' => ['c1-t1-k1', 'c1-t2-k1'], 'concepts' => [['key' => 'c1-t1-k1', 'name' => 'Moved & Renamed']]],
                ],
            ]],
        ];
        $r = (new TextbookReviewAssembler())->assemble($this->proposal(), $edits, $this->options(), $this->existing());
        $topics = $r['chapters'][0]['topics'];
        $this->assertSame(['c1-t2', 'c1-t1'], array_column($topics, 'key'));
        $this->assertSame('c1-t1-k1', $topics[0]['concepts'][0]['key']);
        $this->assertSame('Moved & Renamed', $topics[0]['concepts'][0]['name']);
    }
}
