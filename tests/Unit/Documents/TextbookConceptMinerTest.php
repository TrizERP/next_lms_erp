<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookConceptMiner;
use App\Services\Documents\Textbook\TextbookStructureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Subject neutral: the sample text is about nothing the code knows. The rules may only use the text itself.
 */
class TextbookConceptMinerTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function sentences(array $texts, int $topic = 0): array
    {
        $out = [];
        foreach ($texts as $i => $t) {
            $out[] = ['page' => 1, 'text' => $t, 'next' => $texts[$i + 1] ?? null, 'topic' => $topic, 'sub' => -1, 'used' => false];
        }

        return $out;
    }

    public function test_a_recurring_term_gets_its_best_explaining_sentence_as_evidence(): void
    {
        $texts = [
            'The harvest cycle describes how a farm moves from sowing to reaping over one season.',
            'A long harvest cycle gives the soil time to recover because the land rests between crops.',
            'Farmers watch the harvest cycle closely when they plan the next sowing.',
            'The weather played a part in what happened in that year across the district.',
            'Some villages kept records of the harvest cycle for many generations.',
        ];
        $r = (new TextbookConceptMiner())->mine($this->sentences($texts));
        $names = array_map('mb_strtolower', array_column($r['concepts'], 'name'));
        $this->assertContains('harvest cycle', $names);
        foreach ($r['concepts'] as $c) {
            $this->assertContains($c['evidence'], $texts, 'evidence is always a real sentence');
            $this->assertNotSame('', $c['description']);
        }
    }

    public function test_text_without_a_supported_term_produces_nothing(): void
    {
        $texts = [
            'Read the passage and write your answer in the notebook.',
            'What do you think happened next?',
            'A short line.',
        ];
        $r = (new TextbookConceptMiner())->mine($this->sentences($texts));
        $this->assertSame([], $r['concepts']);
    }

    public function test_fragments_questions_and_noise_are_not_concepts(): void
    {
        $m = new TextbookConceptMiner();
        $this->assertFalse($m->substantive('shoes focus on comfort and quality, often using leather'));
        $this->assertFalse($m->substantive('Why does the farmer choose one crop over the other crop every season?'));
        $this->assertFalse($m->substantive('Society u p to 1000 C E and the u p land of the E W S N people today.'));
        $this->assertFalse($m->substantive('Research and Finance: education: Advising Studying investors economic on where to trends.'));
        $this->assertTrue($m->substantive('A river deposits silt on its banks because the water slows down as it spreads out.'));
    }

    public function test_hindi_and_gujarati_sentences_are_tokenised_and_mined(): void
    {
        $hi = [
            'जल चक्र वह प्रक्रिया है जिसमें पानी भाप बनकर ऊपर उठता है और फिर बारिश बनकर गिरता है।',
            'जल चक्र के कारण नदियों और झीलों में पानी की मात्रा बनी रहती है।',
            'किसान जल चक्र को समझकर अपनी फसल की योजना बनाते हैं।',
        ];
        $r = (new TextbookConceptMiner())->mine($this->sentences($hi));
        $this->assertNotEmpty($r['concepts']);
        $this->assertStringContainsString('जल चक्र', $r['concepts'][0]['name']);
    }

    public function test_generic_book_wide_words_are_damped(): void
    {
        $texts = [
            'The cooperative society owns the mill because its members pooled their savings.',
            'A cooperative society shares profit among its members each year.',
            'Every cooperative society keeps a register of members and accounts.',
        ];
        $plain = (new TextbookConceptMiner())->mine($this->sentences($texts));
        $damped = (new TextbookConceptMiner())->mine($this->sentences($texts), [], ['cooperative society' => 0.95, 'cooperative' => 0.95, 'society' => 0.95]);
        $this->assertNotEmpty($plain['concepts']);
        $this->assertLessThanOrEqual(count($plain['concepts']), count($damped['concepts']));
    }

    // ---- through the builder

    /** @return array<string,mixed> */
    private function engine(array $blocks): array
    {
        $pages = [];
        foreach ($blocks as $n => $bl) {
            $pages[] = ['pageNumber' => $n + 1, 'width' => 600, 'height' => 800, 'blocks' => array_map(fn ($b, $i) => ['type' => $b[0], 'text' => $b[1], 'bbox' => [70, 80 + $i * 30, 430, 100 + $i * 30], 'fontSize' => $b[0] === 'heading' ? 16 : null], $bl, array_keys($bl)), 'tables' => []];
        }

        return ['pages' => $pages, 'stats' => ['totalPages' => count($pages)]];
    }

    public function test_the_builder_reports_a_section_with_prose_and_no_concept_instead_of_calling_it_covered(): void
    {
        $prose = 'The long passage here talks about many things in general terms and moves from one remark to another without any particular idea. ' .
            'It goes on to mention more remarks about the same general matters in the same manner. ' .
            'Then it continues with yet another run of ordinary remarks about everyday matters of the place. ' .
            'Finally it closes with one more ordinary remark that adds nothing in particular to the rest.';
        $engine = $this->engine([[
            ['heading', 'Chapter 1 Plain talk'],
            ['heading', 'The first section'],
            ['paragraph', $prose],
        ]]);
        $p = (new TextbookStructureBuilder())->build($engine, ['hierarchy' => 'mined']);
        $cov = $p['chapters'][0]['coverage'];
        $this->assertNotSame('text_covered', $cov['status']);
        $this->assertGreaterThan(0, $cov['prose_words']);
    }

    public function test_every_mined_concept_carries_evidence_that_is_in_the_page_text(): void
    {
        $engine = $this->engine([[
            ['heading', 'Chapter 1 Soil'],
            ['heading', 'Soil layers'],
            ['paragraph', 'Topsoil is the upper layer of the ground and it holds most of the organic matter in the soil layers. '
                . 'Plants take nutrients from the topsoil because their roots stay close to the surface of the soil layers. '
                . 'The soil layers below the topsoil hold more water but fewer nutrients for plants.'],
        ]]);
        $p = (new TextbookStructureBuilder())->build($engine, ['hierarchy' => 'mined']);
        $pageText = TextbookStructureBuilder::pageTexts($engine);
        $seen = 0;
        foreach ($p['chapters'][0]['topics'] as $t) {
            foreach ($t['concepts'] as $c) {
                $seen++;
                $this->assertStringContainsString($c['evidence'], $pageText[$c['page']]);
                $this->assertNotEmpty($c['name']);
            }
            foreach ($t['subtopics'] as $s) {
                foreach ($s['concepts'] as $c) {
                    $seen++;
                    $this->assertStringContainsString($c['evidence'], $pageText[$c['page']]);
                }
            }
        }
        $this->assertGreaterThan(0, $seen);
    }
}
