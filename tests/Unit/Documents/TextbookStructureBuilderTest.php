<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookStructureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * NO DATABASE, NO NETWORK: the builder only reads the engine's JSON.
 * (Plain PHPUnit TestCase on purpose: Tests\TestCase boots the app, and phpunit.xml points at the shared database.)
 */
class TextbookStructureBuilderTest extends TestCase
{
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/textbook/' . $name . '_engine.json'), true);
    }

    /** @param list<array{0:string,1:string}> $blocks */
    private function page(int $n, array $blocks): array
    {
        $b = [];
        foreach ($blocks as $i => [$type, $text]) {
            $b[] = ['id' => "p$n-b" . ($i + 1), 'type' => $type, 'text' => $text, 'bbox' => [50, 60 + $i * 20, 500, 71 + $i * 20], 'page' => $n];
        }

        return ['pageNumber' => $n, 'blocks' => $b, 'tables' => []];
    }

    /** The older concept-mining mode, kept so its rules stay tested; the service uses the heading mode. */
    private function mined(array $engine, array $options = []): array
    {
        return (new TextbookStructureBuilder())->build($engine, ['hierarchy' => 'mined'] + $options);
    }

    private function engine(array $pages): array
    {
        return ['schema' => ['name' => 'scholar.pdf-extraction', 'version' => '1.2.0'], 'source' => ['fileName' => 'x.pdf'], 'pages' => array_values($pages)];
    }

    /** @return list<array<string,mixed>> every topic, subtopic and concept in the result */
    private function allItems(array $r): array
    {
        $out = [];
        foreach ($r['chapters'] as $c) {
            foreach ($c['topics'] as $t) {
                $out[] = ['level' => 'topic'] + $t;
                foreach ($t['concepts'] as $k) {
                    $out[] = ['level' => 'concept'] + $k;
                }
                foreach ($t['subtopics'] as $s) {
                    $out[] = ['level' => 'subtopic'] + $s;
                    foreach ($s['concepts'] as $k) {
                        $out[] = ['level' => 'concept'] + $k;
                    }
                }
            }
        }

        return $out;
    }

    private function concepts(array $r, ?string $kind = null): array
    {
        return array_values(array_filter($this->allItems($r), static fn ($i) => $i['level'] === 'concept' && ($kind === null || $i['kind'] === $kind)));
    }

    private function assertEvidenceInvariant(array $engine, array $r): void
    {
        $texts = TextbookStructureBuilder::pageTexts($engine);
        $items = $this->allItems($r);
        $this->assertNotEmpty($items);
        foreach ($items as $it) {
            $this->assertIsString($it['evidence'], 'evidence missing on ' . $it['key']);
            $this->assertNotSame('', $it['evidence'], 'empty evidence on ' . $it['key']);
            $this->assertIsInt($it['page'], 'page missing on ' . $it['key']);
            $this->assertArrayHasKey($it['page'], $texts);
            $this->assertStringContainsString($it['evidence'], $texts[$it['page']], 'evidence is not a verbatim quote: ' . $it['key']);
            if ($it['level'] === 'concept') {
                if ($it['description'] !== null && $it['kind'] !== 'table') {
                    $this->assertStringContainsString($it['description'], $texts[$it['page']], 'description is not from the text: ' . $it['key']);
                }
                $this->assertGreaterThanOrEqual(0.0, $it['confidence']);
                $this->assertLessThanOrEqual(1.0, $it['confidence']);
                $this->assertContains($it['page'], $it['pages']);
                $this->assertContains($it['kind'], ['definition', 'principle', 'formula', 'example', 'activity', 'term', 'table', 'summary_point', 'explanation']);
            }
        }
    }

    public function test_chapters_are_found_from_the_contents_page_with_full_page_ranges(): void
    {
        $e = $this->fixture('science_toc');
        $r = $this->mined($e);

        $this->assertSame('textbook-rules-v1', $r['method']);
        $this->assertSame(10, $r['document']['page_count']);
        $this->assertSame('en', $r['document']['language']);
        $this->assertCount(3, $r['chapters']);
        $this->assertSame(['toc', 'toc', 'toc'], array_column($r['chapters'], 'source'));
        $this->assertSame(['Matter in Our Surroundings', 'Force and Laws of Motion', 'Work and Energy'], array_column($r['chapters'], 'name'));
        $this->assertSame(['1', '2', '3'], array_column($r['chapters'], 'printed_number'));
        $this->assertSame(['c1', 'c2', 'c3'], array_column($r['chapters'], 'key'));
        // Contiguous ranges; the contents page and cover are front matter.
        $this->assertSame([[3, 5], [6, 8], [9, 10]], array_map(fn ($c) => [$c['page_from'], $c['page_to']], $r['chapters']));
        $this->assertTrue($r['validation']['ok']);
        $this->assertSame([], $r['validation']['gaps']);
        $this->assertEvidenceInvariant($e, $r);
    }

    public function test_reader_prompts_and_exercise_sets_are_not_extracted_as_topics(): void
    {
        $engine = $this->engine([$this->page(1, [
            ['heading', 'Chapter 9 - Propositions and their Converses'],
            ['heading', 'Propositions and Implications'],
            ['paragraph', 'A proposition is a declarative sentence that is either true or false, but not both.'],
            ['heading', 'Discussion'],
            ['paragraph', 'Discuss the statement with a partner and compare your answers.'],
            ['heading', 'A Note'],
            ['paragraph', 'Remember this note while solving the questions below.'],
            ['heading', 'Exercise Set 9.1'],
            ['paragraph', 'Solve the following problems and show all working.'],
            ['heading', 'Converse of a Proposition'],
            ['paragraph', 'The converse of an if-then proposition is formed by interchanging its hypothesis and conclusion.'],
        ])]);

        $result = (new TextbookStructureBuilder())->build($engine);
        $topicNames = array_column($result['chapters'][0]['topics'], 'name');

        $this->assertContains('Propositions and Implications', $topicNames);
        $this->assertContains('Converse of a Proposition', $topicNames);
        foreach (['Discussion', 'A Note', 'Exercise Set 9.1'] as $nonTopic) {
            $this->assertNotContains($nonTopic, $topicNames);
        }
        $this->assertEvidenceInvariant($engine, $result);
    }

    public function test_selected_chapter_mode_keeps_one_scoped_chapter_and_preserves_grounded_concepts(): void
    {
        $engine = $this->engine([
            $this->page(1, [
                ['heading', 'Chapter 8 - Managing Personal Finances'],
                ['heading', 'Pillars of Personal Finance'],
                ['paragraph', 'Financial planning compares income, expenses and savings so households can make informed decisions about their money.'],
                ['heading', 'Risk and Return'],
                ['paragraph', 'Risk measures uncertainty in an investment while return measures the gain or loss over time.'],
                ['heading', 'Taxes'],
                ['paragraph', 'Taxes are compulsory payments that fund public services and are calculated according to taxable income.'],
            ]),
            $this->page(2, [
                ['heading', 'Chapter 9 - Public Policy'],
                ['heading', 'Government Spending'],
                ['paragraph', 'Government spending provides schools, roads and health services for the public.'],
            ]),
        ]);
        $result = (new TextbookStructureBuilder())->build($engine, ['single_chapter_id' => 47443, 'single_chapter_name' => 'Managing Your Personal Finances']);

        $this->assertCount(1, $result['chapters']);
        $this->assertSame(47443, $result['chapters'][0]['selected_chapter_id']);
        $this->assertSame('Managing Your Personal Finances', $result['chapters'][0]['name']);
        $this->assertNotEmpty($result['chapters'][0]['topics']);
        $names = array_column($result['chapters'][0]['topics'], 'name');
        $this->assertContains('Pillars of Personal Finance', $names);
        $this->assertContains('Risk and Return', $names);
        $this->assertNotContains('Government Spending', $names);
        $this->assertEvidenceInvariant($engine, $result);
    }

    public function test_chapters_are_found_from_chapter_headings_with_a_separate_title_block(): void
    {
        $r = $this->mined($this->fixture('maths_headings'));

        $this->assertSame(['Real Numbers', 'Polynomials'], array_column($r['chapters'], 'name'));
        $this->assertSame(['heading', 'heading'], array_column($r['chapters'], 'source'));
        $this->assertSame([[3, 3], [4, 4]], array_map(fn ($c) => [$c['page_from'], $c['page_to']], $r['chapters']));
        // The "Chapter 1" and title blocks are not turned into topics.
        $this->assertSame(["Euclid's division lemma", 'Fundamental theorem'], array_column($r['chapters'][0]['topics'], 'name'));
    }

    public function test_reader_prompt_boxes_are_not_topics_and_odd_headings_are_never_validated(): void
    {
        $r = $this->mined($this->engine([
            $this->page(1, [
                ['heading', 'Chapter 1'], ['heading', 'Democracy'],
                ['heading', 'Rule of Law'], ['paragraph', 'The rule of law means that every person is subject to the same laws.'],
                ['heading', 'LET’S RECALL'], ['paragraph', 'Which institution makes the laws in India today?'],
                ['heading', 'THINK ABOUT IT'], ['paragraph', 'Is every election in a democracy free and fair?'],
                ['heading', 'established'], ['paragraph', 'Procedure established by law is a safeguard against arbitrary action.'],
                ['heading', 'Separation of Powers'], ['paragraph', 'Separation of powers means the organs of government work independently.'],
            ]),
        ]));
        $names = array_column($r['chapters'][0]['topics'] ?? [], 'name');
        $this->assertNotContains('LET’S RECALL', $names);
        $this->assertNotContains('THINK ABOUT IT', $names);
        $this->assertContains('Rule of Law', $names);
        foreach ($r['chapters'][0]['topics'] as $t) {
            if ($t['name'] === 'established') {
                $this->assertTrue($t['needs_review']);
            }
        }
    }

    public function test_numbered_title_headings_are_used_when_there_is_no_contents_or_chapter_word(): void
    {
        $pages = [
            $this->page(1, [['heading', '1. Light'], ['heading', 'Reflection of light'], ['paragraph', 'Reflection is the bouncing back of light from a surface.']]),
            $this->page(2, [['paragraph', 'More text about mirrors in the same chapter.']]),
            $this->page(3, [['heading', '2. Sound'], ['heading', 'Vibrations'], ['paragraph', 'Sound is produced by vibrating objects.']]),
        ];
        $r = $this->mined($this->engine($pages));

        $this->assertSame(['Light', 'Sound'], array_column($r['chapters'], 'name'));
        $this->assertSame(['numbered', 'numbered'], array_column($r['chapters'], 'source'));
        $this->assertSame([[1, 2], [3, 3]], array_map(fn ($c) => [$c['page_from'], $c['page_to']], $r['chapters']));
    }

    public function test_topics_subtopics_and_numbered_sections_nest(): void
    {
        $r = $this->mined($this->fixture('science_toc'));
        $c1 = $r['chapters'][0];

        $this->assertSame(['Physical nature of matter', 'States of matter'], array_column($c1['topics'], 'name'));
        $this->assertSame('c1-t1', $c1['topics'][0]['key']);
        $this->assertSame(['Characteristics of particles'], array_column($c1['topics'][0]['subtopics'], 'name'));
        $this->assertSame('c1-t1-s1', $c1['topics'][0]['subtopics'][0]['key']);
        $this->assertSame('1.1 Physical nature of matter', $c1['topics'][0]['evidence']);
        $this->assertSame(3, $c1['topics'][0]['page']);

        $m = $this->mined($this->fixture('maths_headings'));
        $this->assertSame(['Proof'], array_column($m['chapters'][0]['topics'][1]['subtopics'], 'name'));
    }

    public function test_every_concept_kind_is_extracted_from_paragraph_text(): void
    {
        $sci = $this->mined($this->fixture('science_toc'));
        $maths = $this->mined($this->fixture('maths_headings'));
        $all = array_merge($this->concepts($sci), $this->concepts($maths));
        $kinds = array_unique(array_column($all, 'kind'));
        foreach (['definition', 'principle', 'formula', 'example', 'activity', 'term', 'table', 'summary_point', 'explanation'] as $k) {
            $this->assertContains($k, $kinds, "kind $k was not produced");
        }

        $byName = [];
        foreach ($this->concepts($sci) as $c) {
            $byName[$c['name']] = $c;
        }
        // Definition from "X is defined as", with the sentence itself as definition and evidence.
        $this->assertSame('definition', $byName['Density']['kind']);
        $this->assertSame('Density is defined as mass per unit volume.', $byName['Density']['definition']);
        $this->assertSame('Density is defined as mass per unit volume.', $byName['Density']['evidence']);
        // "is called": the term is the object, not the long subject.
        $this->assertSame('definition', $byName['melting']['kind']);
        $this->assertSame('principle', $byName["Newton's second law of motion"]['kind']);
        $this->assertSame('formula', $byName['F = m × a']['kind']);
        $this->assertStringContainsString('The formula for force is', (string) $byName['F = m × a']['description']);
        $this->assertSame('example', $byName['Example 1.1']['kind']);
        $this->assertSame('activity', $byName['Activity 1.1']['kind']);
        $this->assertSame('table', $byName['Table 1.1 Melting points of some substances']['kind']);
        $this->assertSame('term', $byName['Evaporation']['kind']);
        $this->assertSame(5, $byName['Evaporation']['page']);
    }

    public function test_summary_points_reinforce_existing_concepts_instead_of_duplicating(): void
    {
        $r = $this->mined($this->fixture('science_toc'));
        $density = array_values(array_filter($this->concepts($r, 'definition'), fn ($c) => $c['name'] === 'Density'));
        $this->assertCount(1, $density);
        $this->assertContains('in_summary', $density[0]['flags']);
        $this->assertContains('in_glossary', $density[0]['flags']);
        $this->assertContains(5, $density[0]['pages']);
        $this->assertSame(1.0, $density[0]['confidence']); // 0.85 + summary 0.10 + glossary 0.10, capped

        $points = array_column($this->concepts($r, 'summary_point'), 'name');
        $this->assertContains('Evaporation causes cooling.', $points);
        $this->assertNotContains('Density is mass per unit volume.', $points);
    }

    public function test_weak_rules_set_needs_review_and_strong_rules_do_not(): void
    {
        $r = $this->mined($this->fixture('science_toc'));
        foreach ($this->concepts($r) as $c) {
            $this->assertSame($c['confidence'] < 0.6, $c['needs_review'], $c['key']);
        }
        $expl = $this->concepts($r, 'explanation');
        $this->assertNotEmpty($expl);
        $this->assertNotEmpty(array_filter($expl, fn ($c) => $c['needs_review']));
        $princ = $this->concepts($r, 'principle');
        $this->assertFalse($princ[0]['needs_review']);
    }

    public function test_content_before_the_first_topic_and_short_orphans_are_flagged_not_dropped(): void
    {
        $sci = $this->mined($this->fixture('science_toc'));
        $flagged = $sci['chapters'][0]['flagged'];
        $this->assertSame(3, $flagged[0]['page']);
        $this->assertStringContainsString('Everything around us is made of matter', $flagged[0]['text']);
        $this->assertSame('Text before the first topic', $flagged[0]['reason']);

        $maths = $this->mined($this->fixture('maths_headings'));
        $reasons = array_column($maths['chapters'][0]['flagged'], 'reason', 'text');
        $this->assertArrayHasKey('A short orphan', $reasons);
        $this->assertStringContainsString('may be a heading', $reasons['A short orphan']);
        // The table has a caption, so no "without a caption" flag for it.
        $this->assertNotContains('Table without a caption; not turned into a concept', array_column($maths['chapters'][0]['flagged'], 'reason'));
        foreach ($maths['chapters'][0]['flagged'] as $f) {
            $this->assertIsInt($f['page']);
            $this->assertNotSame('', $f['text']);
        }
    }

    public function test_a_chapter_without_topic_headings_uses_its_name_as_the_single_flagged_topic(): void
    {
        $pages = [
            $this->page(1, [['heading', 'Chapter 1'], ['heading', 'Plants'], ['paragraph', 'Photosynthesis is defined as the process by which green plants make food.']]),
            $this->page(2, [['heading', 'Chapter 2'], ['heading', 'Animals'], ['paragraph', 'A habitat refers to the place where an organism lives.']]),
        ];
        $e = $this->engine($pages);
        $r = $this->mined($e);
        $t = $r['chapters'][0]['topics'];
        $this->assertCount(1, $t);
        $this->assertSame('Plants', $t[0]['name']);
        $this->assertContains('no_topic_headings_chapter_name_used', $t[0]['flags']);
        $this->assertSame('Photosynthesis', $t[0]['concepts'][0]['name']);
        $this->assertEvidenceInvariant($e, $r);
    }

    public function test_pages_without_text_are_listed_per_chapter(): void
    {
        $r = $this->mined($this->fixture('science_toc'));
        $this->assertSame([], $r['chapters'][0]['pages_without_text']);
        $this->assertSame([7], $r['chapters'][1]['pages_without_text']);
        $this->assertContains('Page 7 has no extracted text', $r['chapters'][1]['warnings']);
        $this->assertNotEmpty(array_filter($r['validation']['warnings'], fn ($w) => str_contains($w, '7')));
    }

    public function test_running_headers_footers_and_page_numbers_are_not_analysed(): void
    {
        $e = $this->fixture('science_toc');
        $r = $this->mined($e);
        $blob = json_encode($r, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Rationalised 2026', (string) $blob);
        foreach ($r['chapters'] as $c) {
            foreach ($c['flagged'] as $f) {
                $this->assertStringNotContainsString('Rationalised', $f['text']);
            }
        }
        // Page numbers typed as page_number or as bare digits never become concepts or flags.
        foreach ($this->allItems($r) as $it) {
            $this->assertDoesNotMatchRegularExpression('/^\d{1,3}$/', $it['name']);
        }
    }

    public function test_hindi_and_gujarati_headings_and_definitions(): void
    {
        $e = $this->fixture('hindi_gujarati');
        $r = $this->mined($e);

        $this->assertSame(['बल और गति', 'ઊર્જા'], array_column($r['chapters'], 'name'));
        $this->assertSame(['1', '2'], array_column($r['chapters'], 'printed_number'));
        $hi = $r['chapters'][0]['topics'][0]['concepts'][0];
        $this->assertSame('बल', $hi['name']);
        $this->assertSame('definition', $hi['kind']);
        $gu = $r['chapters'][1]['topics'][0]['concepts'][0];
        $this->assertSame('કાર્ય', $gu['name']);
        $this->assertEvidenceInvariant($e, $r);
    }

    public function test_invariants_hold_over_every_emitted_item_in_every_fixture(): void
    {
        foreach (['science_toc', 'maths_headings', 'hindi_gujarati'] as $name) {
            $e = $this->fixture($name);
            $r = $this->mined($e);
            $this->assertEvidenceInvariant($e, $r);
            $keys = array_column($this->allItems($r), 'key');
            $this->assertSame(count($keys), count(array_unique($keys)), "duplicate keys in $name");
        }
    }

    public function test_an_item_whose_quote_cannot_be_verified_is_never_emitted(): void
    {
        // Evidence is checked against the page text; nothing in the output may lack it.
        $e = $this->fixture('science_toc');
        $r = $this->mined($e);
        foreach ($this->concepts($r) as $c) {
            $this->assertNotEmpty($c['evidence']);
            $this->assertNotNull($c['page']);
        }
        // A document with no extractable sentences yields no concepts at all, rather than invented ones.
        $empty = $this->engine([
            $this->page(1, [['heading', 'Chapter 1'], ['heading', 'Empty'], ['heading', '1.1 Nothing here']]),
            $this->page(2, [['heading', 'Chapter 2'], ['heading', 'Other'], ['heading', '2.1 Also nothing']]),
        ]);
        $r2 = $this->mined($empty);
        $this->assertSame([], $this->concepts($r2));
        $this->assertTrue($r2['chapters'][0]['topics'][0]['needs_review']);
        $this->assertContains('no_concepts_found', $r2['chapters'][0]['topics'][0]['flags']);
    }

    public function test_output_is_deterministic(): void
    {
        $e = $this->fixture('science_toc');
        $a = json_encode($this->mined($e));
        $b = json_encode($this->mined($e));
        $builder = new TextbookStructureBuilder();
        $c = json_encode($builder->build($e, ['hierarchy' => 'mined']));
        $d = json_encode($builder->build($e, ['hierarchy' => 'mined'])); // same instance twice: no state leaks between runs
        $this->assertSame($a, $b);
        $this->assertSame($a, $c);
        $this->assertSame($a, $d);
    }

    public function test_a_document_with_no_chapter_markers_becomes_one_chapter_with_a_gap_warning(): void
    {
        $e = $this->engine([$this->page(1, [['heading', 'Introduction'], ['paragraph', 'Energy refers to the capacity to do work.']])]);
        $r = $this->mined($e);
        $this->assertCount(1, $r['chapters']);
        $this->assertNotEmpty($r['chapters'][0]['warnings']);
        $this->assertNotEmpty($r['validation']['warnings']);
        $this->assertSame('Energy', $r['chapters'][0]['topics'][0]['concepts'][0]['name']);
    }

    public function test_empty_and_malformed_input_does_not_throw(): void
    {
        $b = new TextbookStructureBuilder();
        $r = $b->build([]);
        $this->assertSame([], $r['chapters']);
        $this->assertFalse($r['validation']['ok']);
        $r = $b->build(['pages' => [['pageNumber' => 1], 'junk', ['pageNumber' => 2, 'blocks' => [['text' => null], 'x', ['type' => 'paragraph', 'text' => "bad \xB1 utf8"]]]]]);
        $this->assertIsArray($r['chapters']);
    }

    public function test_a_500_page_textbook_is_processed_in_a_few_seconds(): void
    {
        $pages = [];
        $chapters = 25;
        $perChapter = 20;
        $pn = 0;
        for ($c = 1; $c <= $chapters; $c++) {
            for ($k = 0; $k < $perChapter; $k++) {
                $pn++;
                $blocks = [['paragraph', 'Physics Class IX running header'], ];
                if ($k === 0) {
                    $blocks[] = ['heading', "Chapter $c"];
                    $blocks[] = ['heading', "Topic Area Number $c"];
                }
                for ($s = 1; $s <= 3; $s++) {
                    $blocks[] = ['heading', "$c.$s Section $s of chapter $c page $pn"];
                    for ($q = 1; $q <= 4; $q++) {
                        $blocks[] = ['paragraph', "Term{$c}x{$pn}x{$s}x{$q} is defined as the quantity number $q measured in section $s. It is used widely in many places. Some more explanatory text follows here for realism."];
                    }
                    $blocks[] = ['paragraph', "V = I × R"];
                }
                $blocks[] = ['paragraph', "Activity $c.$k: Observe the setup carefully and note your readings in the table."];
                $blocks[] = ['page_number', (string) $pn];
                $pages[] = $this->page($pn, $blocks);
            }
        }
        $e = $this->engine($pages);
        $t0 = microtime(true);
        $r = $this->mined($e);
        $elapsed = microtime(true) - $t0;

        $this->assertSame(500, $r['document']['page_count']);
        $this->assertCount($chapters, $r['chapters']);
        $this->assertSame(1, $r['chapters'][0]['page_from']);
        $this->assertSame(500, $r['chapters'][$chapters - 1]['page_to']);
        $this->assertGreaterThan(5000, count($this->concepts($r)));
        $this->assertLessThan(8.0, $elapsed, 'builder took ' . round($elapsed, 2) . ' s');
        $this->assertLessThan(256 * 1024 * 1024, memory_get_peak_usage(true));
        // The running header never leaks into the output.
        $this->assertStringNotContainsString('running header', (string) json_encode($r));
    }

    public function test_on_phase_is_called_once_per_phase_in_order_and_does_not_change_output(): void
    {
        $e = $this->fixture('science_toc');
        $seen = [];
        $with = $this->mined($e, ['on_phase' => function (string $p) use (&$seen): void {
            $seen[] = $p;
        }]);
        $this->assertSame(['chapters', 'topics', 'concepts'], $seen);
        $this->assertSame(json_encode($this->mined($e)), json_encode($with));
        // A non-callable option is ignored.
        $this->assertSame(json_encode($with), json_encode($this->mined($e, ['on_phase' => 'nope'])));
    }

    public function test_real_dompdf_engine_output_yields_the_expected_concepts(): void
    {
        $e = $this->fixture('dompdf_science');
        $r = $this->mined($e);

        $this->assertSame(['Matter in Our Surroundings', 'Is Matter Around Us Pure', 'Atoms and Molecules'], array_column($r['chapters'], 'name'));
        $this->assertEvidenceInvariant($e, $r);

        $names = function (int $ch, ?string $kind = null) use ($r): array {
            $out = [];
            foreach ($r['chapters'][$ch]['topics'] as $t) {
                $lists = [$t['concepts']];
                foreach ($t['subtopics'] as $s) {
                    $lists[] = $s['concepts'];
                }
                foreach ($lists as $l) {
                    foreach ($l as $c) {
                        if ($kind === null || $c['kind'] === $kind) {
                            $out[] = $c['name'];
                        }
                    }
                }
            }

            return $out;
        };
        foreach (['Matter', 'Diffusion', 'liquid', 'Evaporation'] as $n) {
            $this->assertContains($n, $names(0, 'definition'));
        }
        $this->assertContains('solid', $names(0));
        $this->assertSame(['Activity 1.1', 'Activity 1.2'], $names(0, 'activity'));
        $this->assertSame(['Table 1.1 Properties of states'], $names(0, 'table'));
        foreach (['mixture', 'solution', 'element'] as $n) {
            $this->assertContains($n, $names(1, 'definition'));
        }
        $this->assertContains('pure substance', $names(1));
        $this->assertSame(['Activity 1.1', 'Activity 1.2'], $names(1, 'activity'));
        $this->assertContains('Law of conservation of mass', $names(2, 'principle'));
        foreach (['molecule', 'mole', 'molar mass'] as $n) {
            $this->assertContains($n, $names(2, 'definition'));
        }
        $this->assertSame(['Activity 1.1', 'Activity 1.2'], $names(2, 'activity'));

        // The caption printed below the table is paired with it; nothing is flagged as uncaptioned.
        foreach ($r['chapters'] as $c) {
            $this->assertNotContains('Table without a caption; not turned into a concept', array_column($c['flagged'], 'reason'));
            // No topic ends up empty when its page text holds a definition sentence.
            foreach ($c['topics'] as $t) {
                $n = count($t['concepts']);
                foreach ($t['subtopics'] as $s) {
                    $n += count($s['concepts']);
                }
                $this->assertGreaterThan(0, $n, 'empty topic ' . $t['name']);
            }
        }
        // Sentence-initial articles are stripped and the term keeps the page casing.
        $all = array_column($this->concepts($r), 'evidence', 'name');
        $this->assertStringStartsWith('A mixture is a combination', $all['mixture']);
        $this->assertStringStartsWith('Matter is anything that', $all['Matter']);
    }

    /** @param list<array{0:string,1:string,2:float}> $blocks type, text, font size */
    private function sizedPage(int $n, array $blocks): array
    {
        $b = [];
        foreach ($blocks as $i => [$type, $text, $size]) {
            $b[] = ['id' => "p$n-b" . ($i + 1), 'type' => $type, 'text' => $text, 'fontSize' => $size, 'bbox' => [50, 60 + $i * 20, 500, 71 + $i * 20], 'page' => $n];
        }

        return ['pageNumber' => $n, 'blocks' => $b, 'tables' => []];
    }

    private function body(string $seed): string
    {
        return "$seed is explained in this paragraph with enough words to count as running body text for the page, and it keeps going so that it is clearly a paragraph and not a caption.";
    }

    public function test_chapters_are_found_from_large_titles_when_the_book_has_no_chapter_labels(): void
    {
        $pages = [];
        $titles = [1 => 'Matter Around Us', 5 => 'Living Things and Cells', 9 => 'Motion and Forces'];
        for ($p = 1; $p <= 12; $p++) {
            $blocks = [];
            if (isset($titles[$p])) {
                $blocks[] = ['heading', $titles[$p], 26.0];
            }
            $blocks[] = ['paragraph', $this->body("Part $p one"), 11.0];
            $blocks[] = ['paragraph', $this->body("Part $p two"), 11.0];
            $pages[] = $this->sizedPage($p, $blocks);
        }
        $r = (new TextbookStructureBuilder())->build($this->engine($pages));
        $names = array_column($r['chapters'], 'name');
        $this->assertSame(['Matter Around Us', 'Living Things and Cells', 'Motion and Forces'], $names);
    }

    public function test_large_headings_on_nearly_every_page_are_sections_not_chapters(): void
    {
        $pages = [];
        for ($p = 1; $p <= 8; $p++) {
            $pages[] = $this->sizedPage($p, [['heading', "Section number $p title", 26.0], ['paragraph', $this->body("Part $p one"), 11.0], ['paragraph', $this->body("Part $p two"), 11.0]]);
        }
        $r = (new TextbookStructureBuilder())->build($this->engine($pages));
        $this->assertCount(1, $r['chapters']);
    }

    public function test_contents_lines_joined_into_one_paragraph_still_give_one_chapter_each(): void
    {
        // Real NCERT layout: the reader joins consecutive contents lines and "Economics" (a section label) trails a page number.
        $pages = [$this->page(1, [
            ['heading', 'Contents'],
            ['heading', 'Geography'],
            ['paragraph', 'Chapter 1 Oceans and Life 3 Chapter 2 Life on Earth 5'],
            ['heading', 'History'],
            ['paragraph', 'Chapter 3 Resistance and Resilience (1000–1700 CE) 7'],
            ['heading', 'Political Science'],
            ['paragraph', 'Chapter 4 Governance and Public Policy 9 Economics Chapter 5 Managing Your Personal Finances 11 Chapter 6 From Ideas to Startups 13'],
        ])];
        $titles = [3 => ['1', 'Oceans and Life'], 5 => ['2', 'Life on Earth'], 7 => ['3', 'Resistance and Resilience (1000–1700 CE)'],
            9 => ['4', 'Governance and Public Policy'], 11 => ['5', 'Managing Your Personal Finances'], 13 => ['6', 'From Ideas to Startups']];
        for ($p = 2; $p <= 14; $p++) {
            $blocks = [];
            if (isset($titles[$p])) {
                $blocks[] = ['heading', 'Chapter ' . $titles[$p][0]];
                $blocks[] = ['heading', $titles[$p][1]];
            }
            $blocks[] = ['paragraph', $this->body("Page $p topic")];
            $pages[] = $this->page($p, $blocks);
        }
        $r = (new TextbookStructureBuilder())->build($this->engine($pages));

        $this->assertSame(['1', '2', '3', '4', '5', '6'], array_column($r['chapters'], 'printed_number'));
        $this->assertSame(['Oceans and Life', 'Life on Earth', 'Resistance and Resilience (1000–1700 CE)', 'Governance and Public Policy', 'Managing Your Personal Finances', 'From Ideas to Startups'], array_column($r['chapters'], 'name'));
    }

    public function test_numbered_question_lists_and_fragments_are_not_topics(): void
    {
        $pages = [$this->page(1, [
            ['heading', 'Chapter 1'], ['heading', 'Oceans and Life'],
            ['heading', 'The Big Questions'],
            ['heading', '1. What is the importance of ocean relief?'],
            ['heading', 'a'],
            ['heading', 'and resources like oil and gas'],
            ['heading', 'Ocean Relief'],
            ['paragraph', $this->body('Ocean relief')],
        ])];
        $r = (new TextbookStructureBuilder())->build($this->engine($pages));
        $names = array_map(fn ($t) => $t['name'], $r['chapters'][0]['topics']);
        $this->assertSame(['Ocean Relief'], $names);
    }

    /** @return list<array<string,mixed>> two chapters; topics are 17 pt headings, sub headings 15 pt, body 11 pt */
    private function headingBook(): array
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $this->body($t), 11.0];
        $pages = [
            $this->sizedPage(1, [$h('Chapter 1', 24.0), $h('Oceans and Life', 28.0), $p('Intro')]),
            $this->sizedPage(2, [$h('Ocean Relief', 17.0), $p('Relief'), $h('Submarine Features', 15.0), $p('Features text'), $h('Continental Shelf', 15.0), $p('Shelf text')]),
            $this->sizedPage(3, [$h('Movement of Water', 17.0), $p('Water'), $h("LET'S EXPLORE 8", 12.0), $p('Explore box'), $h('Waves', 15.0), $p('Waves text')]),
            $this->sizedPage(4, [$h('Tides', 15.0), $p('Tides text'), $h('Questions and activities', 15.0), $p('Q'), $h('10. Design a model.', 14.0)]),
            $this->sizedPage(5, [$h('Chapter 2', 24.0), $h('Life on Earth', 28.0), $p('Intro two')]),
            $this->sizedPage(6, [$h('Biomes', 17.0), $p('Biomes'), $h('Forest Biome', 15.0), $p('Forest text')]),
            $this->sizedPage(7, [$h('Biodiversity', 17.0), $p('Only topic text, no sub headings')]),
        ];

        return $pages;
    }

    public function test_heading_mode_gives_chapter_topic_concept_with_subheadings_as_concepts(): void
    {
        $r = (new TextbookStructureBuilder())->build($this->engine($this->headingBook()));

        $this->assertSame('textbook-headings-v1', $r['method']);
        $this->assertSame(['Oceans and Life', 'Life on Earth'], array_column($r['chapters'], 'name'));
        $c1 = $r['chapters'][0];
        $this->assertSame(['Ocean Relief', 'Movement of Water'], array_column($c1['topics'], 'name'));
        // Concepts are the sub headings, in textbook order; each is listed once, in textbook order.
        $this->assertSame(['Submarine Features', 'Continental Shelf'], array_column($c1['topics'][0]['concepts'], 'name'));
        $this->assertSame(['Waves', 'Tides'], array_column($c1['topics'][1]['concepts'], 'name'));
        // Nothing is invented and there is no separate sub topic level.
        foreach ($r['chapters'] as $c) {
            $this->assertSame(0, $c['stats']['subtopics']);
            foreach ($c['topics'] as $t) {
                $this->assertSame([], $t['subtopics']);
                foreach ($t['concepts'] as $k) {
                    // A topic with no sub headings is one teaching unit: its own text is its single concept.
                    $this->assertSame($t['name'] === 'Biodiversity' ? 'explanation' : 'heading', $k['kind']);
                }
            }
        }
        $last = $r['chapters'][1]['topics'];
        $this->assertSame(['Biomes', 'Biodiversity'], array_column($last, 'name'));
        $this->assertSame(['Forest Biome'], array_column($last[0]['concepts'], 'name'));
        // A topic with no sub headings keeps zero concepts and retains its prose on topic.content.
        $this->assertSame([], $last[1]['concepts']);
        $this->assertStringContainsString('Only topic text', (string) $last[1]['content']);
        $this->assertTrue($r['validation']['ok']);
    }

    public function test_heading_mode_keeps_the_text_under_a_heading_and_its_pages_and_skips_exercise_boxes(): void
    {
        $r = (new TextbookStructureBuilder())->build($this->engine($this->headingBook()));
        $feat = $r['chapters'][0]['topics'][1]['concepts'][0];

        $this->assertSame(3, $feat['page']);
        $this->assertSame([3], $feat['pages']);
        $this->assertStringContainsString('Waves text is explained', (string) $feat['description']);
        // Evidence is the heading itself, verbatim.
        $this->assertSame('Waves', $feat['evidence']);
        // "LET'S EXPLORE 8" is a reader box, never a topic or a concept; neither is the exercise item.
        $names = [];
        foreach ($r['chapters'] as $c) {
            foreach ($c['topics'] as $t) {
                $names[] = $t['name'];
                foreach ($t['concepts'] as $k) {
                    $names[] = $k['name'];
                }
            }
        }
        $this->assertNotContains("LET'S EXPLORE 8", $names);
        $this->assertNotContains('Explore box', $names);
        $this->assertNotContains('Questions and activities', $names);
    }

    public function test_heading_mode_drops_diagram_text_and_sub_markup_and_credits_end_matter(): void
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $this->body($t), 11.0];
        $pages = $this->headingBook();
        // A flow-chart label set far larger than the topic size, a fragment and a glued superscript label.
        $pages[1] = $this->sizedPage(2, [$h('Ocean Relief', 17.0), $p('Relief'), $h('Submarine Features', 15.0), $p('Features text'),
            $h('Policy Adoption', 25.0), $h('and resources like oil and gas.', 11.0), $h('Continental ShelfCENTRAL GOVERNMENT', 15.0), $p('Shelf text')]);
        $r = (new TextbookStructureBuilder())->build($this->engine($pages));
        $this->assertSame(['Submarine Features', 'Continental Shelf'], array_column($r['chapters'][0]['topics'][0]['concepts'], 'name'));
        $this->assertSame(['Ocean Relief', 'Movement of Water'], array_column($r['chapters'][0]['topics'], 'name'));
    }

    public function test_back_matter_listed_in_the_contents_ends_the_last_chapter(): void
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $this->body($t), 11.0];
        $pages = [$this->sizedPage(1, [$h('Contents', 20.0), ['paragraph', 'Chapter 1 Alpha Theory 2 Chapter 2 Beta Practice 4', 11.0], ['paragraph', 'Image Credits 6', 11.0]])];
        $body = [
            2 => [$h('Chapter 1', 24.0), $h('Alpha Theory', 28.0), $p('One')],
            3 => [$h('Part A', 17.0), $p('A'), $h('Detail A', 15.0), $p('Detail text')],
            4 => [$h('Chapter 2', 24.0), $h('Beta Practice', 28.0), $p('Two')],
            5 => [$h('Part B', 17.0), $p('B'), $h('Detail B', 15.0), $p('Detail B text')],
            6 => [$h('Pictures used', 17.0), $p('Credits one'), $h('Photo from archive', 15.0), $p('Credit line')],
        ];
        foreach ($body as $n => $blocks) {
            $pages[] = $this->sizedPage($n, $blocks);
        }
        $r = (new TextbookStructureBuilder())->build($this->engine($pages));
        $this->assertSame([2, 3], [$r['chapters'][0]['page_from'], $r['chapters'][0]['page_to']]);
        $last = $r['chapters'][1];
        $this->assertSame(5, $last['page_to']);
        $names = [];
        foreach ($last['topics'] as $t) {
            $names[] = $t['name'];
            foreach ($t['concepts'] as $k) {
                $names[] = $k['name'];
            }
        }
        $this->assertNotContains('Photo from archive', $names);
        $this->assertNotContains('Pictures used', $names);
    }

    public function test_a_repeated_large_running_header_is_not_a_chapter_title(): void
    {
        $pages = [];
        for ($p = 1; $p <= 12; $p++) {
            $pages[] = $this->sizedPage($p, [['heading', $p % 4 === 1 ? 'Book Name' : 'Book Name', 26.0], ['paragraph', $this->body("Part $p one"), 11.0], ['paragraph', $this->body("Part $p two"), 11.0]]);
        }
        $r = (new TextbookStructureBuilder())->build($this->engine($pages));
        $this->assertCount(1, $r['chapters']);
    }

    /** @return list<array<string,mixed>> sub headings set at body size (term cards), one with text that starts mid-sentence */
    private function bodySizeBook(): array
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $this->body($t), 11.0];

        return [
            $this->sizedPage(1, [$h('Chapter 1', 24.0), $h('Oceans and Life', 28.0), $p('Intro')]),
            $this->sizedPage(2, [
                $h('Ocean Relief', 17.0),
                ['paragraph', 'The ocean floor has several landforms, together known as submarine relief, and this opening passage explains why they matter to people who live near the coast and to ships that cross the sea.', 11.0],
                $h('Abyssal Plain', 11.0), $p('The vast flat deep ocean floor'),
                $h('Mid-Ocean Ridge', 11.0), ['paragraph', 'practices that were handed down, and this passage starts in the middle of a sentence because its first words sit on the page before.', 11.0],
                $h('Ocean Trenches', 11.0),
            ]),
            $this->sizedPage(3, [$h('Waves', 17.0), $p('Waves'), $h('Run up', 15.0), $p('Run up text')]),
        ];
    }

    public function test_a_body_size_heading_with_its_own_text_is_ready_and_only_real_doubts_stay_flagged(): void
    {
        $r = (new TextbookStructureBuilder())->build($this->engine($this->bodySizeBook()));
        $byName = [];
        foreach ($r['chapters'][0]['topics'][0]['concepts'] as $k) {
            $byName[$k['name']] = $k;
        }
        $this->assertFalse($byName['Abyssal Plain']['needs_review'], 'same size as the body is only a hint when the heading is confirmed and has its own text');
        $this->assertNotContains('heading_at_body_size', $byName['Abyssal Plain']['flags']);
        $this->assertTrue($byName['Mid-Ocean Ridge']['needs_review'], 'text that starts mid-sentence is a real doubt');
        $this->assertTrue($byName['Ocean Trenches']['needs_review'], 'no text under the heading is a real doubt');
    }

    public function test_text_between_a_topic_heading_and_its_first_sub_heading_is_kept_as_topic_content(): void
    {
        $r = (new TextbookStructureBuilder())->build($this->engine($this->bodySizeBook()));
        $topic = $r['chapters'][0]['topics'][0];
        $this->assertStringContainsString('submarine relief', (string) $topic['content']);
        $this->assertNotContains('Ocean Relief', array_column($topic['concepts'], 'name'), 'a topic that has sub headings does not also become a concept');
    }

    public function test_a_question_heading_is_a_heading_and_a_heading_that_only_groups_others_is_not_a_concept(): void
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $long = fn (string $t) => ['paragraph', $t . ' This passage goes on to explain the idea in full sentences so that it is clearly teaching text and not a label.', 11.0];
        $book = [
            $this->sizedPage(1, [$h('Chapter 1', 24.0), $h('Rules at Sea', 28.0), ['paragraph', $this->body('Intro'), 11.0]]),
            $this->sizedPage(2, [
                $h('Maritime Rules', 17.0),
                $h('Why are Maritime Rules Important?', 13.0), $long('International rules keep the oceans safe.'),
                $h('Two Questions? Really?', 13.0), $long('Another passage about the same subject area.'),
                $h('Group Heading', 15.0),
                $h('First Stage', 13.0), $long('First stage explains the first thing about the topic.'),
            ]),
        ];
        $r = (new TextbookStructureBuilder())->build($this->engine($book));
        $byName = [];
        foreach ($r['chapters'][0]['topics'][0]['concepts'] as $k) {
            $byName[$k['name']] = $k;
        }
        $this->assertNotContains('heading_looks_like_a_sentence', $byName['Why are Maritime Rules Important?']['flags'], 'one short question is a normal heading');
        $this->assertContains('heading_looks_like_a_sentence', $byName['Two Questions? Really?']['flags'], 'two sentences are running text');
        $this->assertArrayNotHasKey('Group Heading', $byName, 'a heading with no text that only introduces the next heading is not a concept');
        $this->assertArrayHasKey('First Stage', $byName);
    }

    public function test_lettered_subheadings_on_next_page_close_open_callout_boxes(): void
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $t . ' This section explains the financial concept clearly with concrete details for learners.', 11.0];
        $book = [
            $this->sizedPage(1, [$h('Chapter 1', 24.0), $h('Personal Finances', 28.0), ['paragraph', $this->body('Intro'), 11.0]]),
            $this->sizedPage(2, [
                $h('Investing', 15.0), $p('Investing puts savings into productive assets.'),
                $h("LET'S EXPLORE", 12.0), $p('Talk to elders about local deposit rates.'),
            ]),
            $this->sizedPage(3, [
                $h('a) Fixed Deposits (FDs)', 12.0), $p('Fixed deposits pay assured interest over a fixed tenure.'),
                $h('b) Bonds', 12.0), $p('Bonds represent fixed-period loans to governments or firms.'),
            ]),
        ];
        $r = (new TextbookStructureBuilder())->build($this->engine($book), ['hierarchy' => 'headings']);
        $concepts = array_column($r['chapters'][0]['topics'][0]['concepts'], 'name');
        $this->assertSame(['Fixed Deposits (FDs)', 'Bonds'], $concepts);
    }

    public function test_single_chapter_pdf_ignores_book_codes_and_extracts_topics_and_concepts(): void
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $t, 11.0];
        $book = [
            $this->sizedPage(1, [
                $h('0962CH01', 10.0),
                $h('1', 26.0),
                $h('Number Systems', 24.0),
                $h('1.1 Introduction', 14.0),
                $p('Natural numbers, whole numbers and integers can be represented cleanly on a number line. A number is called a rational number if it can be written in the form p/q where p and q are integers and q != 0.'),
            ]),
            $this->sizedPage(2, [
                $h('1.2 Irrational Numbers', 14.0),
                $h('Pythagorean Discovery of Irrationals', 12.0),
                $p('A number s is called an irrational number if it cannot be written in the form p/q, where p and q are integers and q != 0. Examples include sqrt(2) and pi.'),
            ]),
        ];
        $r = (new TextbookStructureBuilder())->build($this->engine($book));
        $this->assertCount(1, $r['chapters']);
        $this->assertSame('Number Systems', $r['chapters'][0]['name']);
        $topicNames = array_column($r['chapters'][0]['topics'], 'name');
        $this->assertNotContains('Number Systems', $topicNames);
        $this->assertNotContains('0962CH01', $topicNames);
        $this->assertContains('Introduction', $topicNames);
        $this->assertContains('Irrational Numbers', $topicNames);

        $firstConcept = $r['chapters'][0]['topics'][1]['concepts'][0] ?? null;
        $this->assertNotNull($firstConcept);
        $intel = (new \App\Services\Documents\Textbook\TextbookConceptIntelligence())->build($firstConcept, [
            'chapter' => 'Number Systems',
            'topic' => '1.2 Irrational Numbers',
        ]);
        $this->assertCount(18, $intel['sections']);
    }

    public function test_single_chapter_pdf_combines_split_display_opener_and_strips_book_codes(): void
    {
        $engine = [
            'schema' => ['name' => 'scholar.pdf-extraction', 'version' => '1.2.0'],
            'source' => ['fileName' => 'iemh201.pdf'],
            'pages' => [[
                'pageNumber' => 1,
                'blocks' => [
                    ['id' => 'p1-b1', 'type' => 'paragraph', 'text' => 'Propositions and', 'fontSize' => 16.0, 'bbox' => [50, 60, 300, 78], 'page' => 1],
                    ['id' => 'p1-b2', 'type' => 'paragraph', 'text' => '9 their Converses_{0905CH09}', 'fontSize' => 23.6, 'bbox' => [50, 90, 400, 120], 'page' => 1],
                    ['id' => 'p1-b3', 'type' => 'paragraph', 'text' => 'A statement that is either true or false is called a proposition. Consider two related mathematical statements carefully.', 'bbox' => [50, 140, 500, 180], 'page' => 1],
                    ['id' => 'p1-b4', 'type' => 'heading', 'text' => 'Discussion', 'fontSize' => 14.0, 'bbox' => [50, 200, 250, 220], 'page' => 1],
                    ['id' => 'p1-b5', 'type' => 'paragraph', 'text' => 'If a proposition is true, its converse is formed by swapping the condition and the conclusion cleanly.', 'bbox' => [50, 230, 500, 270], 'page' => 1],
                ],
                'tables' => [],
            ]],
        ];

        $r = (new TextbookStructureBuilder())->build($engine);
        $this->assertCount(1, $r['chapters']);
        $this->assertSame('Propositions and their Converses', $r['chapters'][0]['name']);
        $topicNames = array_column($r['chapters'][0]['topics'], 'name');
        $this->assertNotContains('Propositions and', $topicNames);
        $this->assertNotContains('Discussion', $topicNames);
    }

    public function test_single_chapter_title_mismatch_preserves_all_pages_and_keeps_warning(): void
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $this->body($t), 11.0];
        $pages = [
            $this->sizedPage(1, [$h('Chapter 5', 24.0), $h('Managing Your Personal Finances', 28.0), $p('Chapter introduction')]),
            $this->sizedPage(2, [$h('Pillars of Finance', 17.0), $p('Pillars overview'), $h('Income', 15.0), $p('Income details')]),
            $this->sizedPage(3, [$h('Budgeting', 15.0), $p('Budgeting details')]),
            $this->sizedPage(4, [$h('Risk and Return', 17.0), $p('Risk and return details')]),
        ];

        $r = (new TextbookStructureBuilder())->build($this->engine($pages), [
            'single_chapter_id' => 999,
            'single_chapter_name' => 'Smart Ways to Manage Your Finances',
        ]);

        $this->assertCount(1, $r['chapters']);
        $ch = $r['chapters'][0];
        $this->assertSame(999, $ch['selected_chapter_id']);
        $this->assertSame('Smart Ways to Manage Your Finances', $ch['name']);
        $this->assertSame(1, $ch['page_from']);
        $this->assertSame(4, $ch['page_to']);
        $this->assertSame(['Pillars of Finance', 'Risk and Return'], array_column($ch['topics'], 'name'));
        $this->assertSame(['Income', 'Budgeting'], array_column($ch['topics'][0]['concepts'], 'name'));
        $this->assertStringContainsString('does not match', implode(' ', $ch['warnings']));
    }

    public function test_single_outlier_ocr_paragraph_font_size_does_not_suppress_boxed_headings(): void
    {
        $makePage = function (int $num, array $blocks, array $textItems = []): array {
            return ['pageNumber' => $num, 'width' => 600, 'height' => 800, 'blocks' => $blocks, 'tables' => [], 'textItems' => $textItems];
        };
        $bodyText = $this->body('Regular textbook body text describing the lesson thoroughly');
        $pages = [
            $makePage(1, [
                ['type' => 'heading', 'text' => 'Chapter 2', 'fontSize' => 24.0, 'bbox' => [75, 80, 200, 104]],
                ['type' => 'heading', 'text' => 'Resource Planning', 'fontSize' => 28.0, 'bbox' => [75, 110, 420, 140]],
                ['type' => 'paragraph', 'text' => $bodyText, 'bbox' => [75, 160, 500, 220]],
            ], [
                ['text' => $bodyText, 'bbox' => [75, 160, 500, 220], 'fontSize' => 11.0, 'font' => 'NotoSerif'],
            ]),
            $makePage(2, [
                ['type' => 'heading', 'text' => 'Main Topic', 'fontSize' => 17.0, 'bbox' => [75, 80, 300, 100]],
                ['type' => 'paragraph', 'text' => $bodyText . ' Additional OCR sentence on the same page.', 'fontSize' => 24.2, 'bbox' => [75, 110, 500, 170]],
                ['type' => 'heading', 'text' => 'Boxed Subheading', 'fontSize' => 15.0, 'boxed' => true, 'bbox' => [75, 190, 320, 210]],
                ['type' => 'paragraph', 'text' => $bodyText, 'bbox' => [75, 220, 500, 280]],
            ], [
                ['text' => $bodyText, 'bbox' => [75, 220, 500, 280], 'fontSize' => 11.0, 'font' => 'NotoSerif'],
                ['text' => 'Boxed Subheading', 'bbox' => [75, 190, 320, 210], 'fontSize' => 15.0, 'font' => 'NotoSans-Bold'],
            ]),
        ];

        $r = (new TextbookStructureBuilder())->build($this->engine($pages));
        $concepts = array_column($r['chapters'][0]['topics'][0]['concepts'], 'name');
        $this->assertSame(['Boxed Subheading'], $concepts);
    }

    public function test_lettered_groups_promote_to_topics_strip_prefixes_and_fold_nested_subsections(): void
    {
        $h = fn (string $t, float $s) => ['heading', $t, $s];
        $p = fn (string $t) => ['paragraph', $this->body($t), 11.0];
        $pages = [
            $this->sizedPage(1, [$h('Chapter 1', 24.0), $h('Core Systems', 28.0), $p('Core systems are defined as interconnected parts working together for a goal.')]),
            $this->sizedPage(2, [
                $h('Major Area', 17.0), $p('Overview of major area'),
                $h('Subtopic One', 15.0), $p('Subtopic one explanation'),
                $h('Steps in Subtopic One', 14.0), $p('Procedural steps belong inside subtopic one'),
                $h('Subtopic Two', 15.0), $p('Subtopic two explanation'),
            ]),
            $this->sizedPage(3, [
                $h('Grouped Options', 13.0),
                $h('a) Option Alpha', 12.0), $p('Alpha option explanation'),
                $h('b) Option Beta', 12.0), $p('Beta option explanation'),
                $h('Subtopic Three', 15.0), $p('Subtopic three returns to enclosing major topic'),
            ]),
            $this->sizedPage(4, [
                $h('Standalone Section', 17.0), $p('Standalone prose with no subheadings'),
            ]),
        ];

        $r = (new TextbookStructureBuilder())->build($this->engine($pages), ['hierarchy' => 'headings']);
        $topics = $r['chapters'][0]['topics'];
        $this->assertSame(['Major Area', 'Grouped Options', 'Standalone Section'], array_column($topics, 'name'));
        $this->assertSame(['Subtopic One', 'Subtopic Two', 'Subtopic Three'], array_column($topics[0]['concepts'], 'name'));
        $this->assertStringContainsString('Procedural steps belong inside subtopic one', (string) $topics[0]['concepts'][0]['content']);
        $this->assertSame(['Option Alpha', 'Option Beta'], array_column($topics[1]['concepts'], 'name'));
        $this->assertSame([], $topics[2]['concepts']);
        $this->assertStringContainsString('Standalone prose', (string) $topics[2]['content']);
    }
}
