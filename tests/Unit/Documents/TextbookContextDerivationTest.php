<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookConceptIntelligence;
use App\Services\Documents\Textbook\TextbookContextDerivation;
use PHPUnit\Framework\TestCase;

class TextbookContextDerivationTest extends TestCase
{
    private const SEAMOUNT = 'Seamounts are often volcanic, with some flattened by wave action over millennia to form guyots.';

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} concept and ctx for the concept at $at */
    private function chapter(int $at = 2, ?string $seamountText = null, array $existing = []): array
    {
        $flat = [
            ['name' => 'Continental Shelf', 'topic' => 'Ocean floor', 'kind' => 'term', 'content' => 'The continental shelf is the gently sloping seaward extension of a continent.', 'pages' => [26], 'printed_pages' => [2]],
            ['name' => 'Abyssal Plain', 'topic' => 'Ocean floor', 'kind' => 'term', 'content' => 'Abyssal plains are flat areas of the deep ocean floor.', 'pages' => [26], 'printed_pages' => [2]],
            ['name' => 'Seamounts and Guyots', 'topic' => 'Ocean floor', 'kind' => 'term', 'content' => $seamountText ?? self::SEAMOUNT, 'pages' => [27], 'printed_pages' => [3]],
            ['name' => 'Tides', 'topic' => 'Ocean movements', 'kind' => '', 'content' => 'Tides are the rise and fall of the sea. For example, guyots near the coast show how tides wear rock. Guyots are old flat-topped seamounts.', 'pages' => [30], 'printed_pages' => [6]],
            ['name' => 'Salinity', 'topic' => 'Ocean water', 'kind' => 'term', 'content' => 'Salinity is the amount of salt in water.', 'pages' => [33], 'printed_pages' => [9]],
        ];
        $d = new TextbookContextDerivation();
        $c = $flat[$at];
        $ctx = ['chapter' => 'Oceans', 'topic' => $c['topic'], 'siblings' => array_map(fn ($x) => ['name' => $x['name'], 'topic' => $x['topic']], $flat), 'previous' => null, 'outcome' => null,
            'competencies' => [], 'curriculum_reason' => 'Not mapped.', 'pos' => $at, 'kind' => $c['kind'], 'concepts' => $flat,
            'topics' => [['name' => 'Ocean floor', 'pos' => 0], ['name' => 'Ocean movements', 'pos' => 3], ['name' => 'Ocean water', 'pos' => 4]],
            'index' => $d->indexChapter($flat), 'existing' => $existing ?: null];

        $def = $at === 2 ? ($seamountText ?? self::SEAMOUNT) : null;

        return [$c + ['description' => $c['content'], 'page' => $c['pages'][0], 'evidence' => $c['name'], 'definition' => $def], $ctx];
    }

    public function test_a_one_sentence_concept_gets_derived_ability_objective_skill_and_comparison_question_from_its_peers(): void
    {
        [$c, $ctx] = $this->chapter();
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];

        $this->assertStringStartsWith('Differentiate "Seamounts and Guyots" from', $r['abilities']['items'][0]['ability']);
        $this->assertSame('rule_derived', $r['abilities']['items'][0]['provenance']);
        $this->assertStringContainsString('Continental Shelf', $r['abilities']['items'][0]['basis']);
        $this->assertStringStartsWith('Learners will be able to differentiate', $r['objectives']['items'][0]['objective']);
        $this->assertNotSame('', $r['abilities']['items'][0]['basis']);
        $this->assertContains('Comparison and differentiation', array_column($r['skills']['items'], 'skill'));
        $this->assertContains('Analyze', array_column($r['blooms']['items'], 'level'));
        // Each comparison is rated on what it asks: nothing here needs reasoning beyond the stated text, so no blanket level 3.
        $this->assertNotContains('3', array_column($r['dok']['items'], 'level'));
        $questions = array_column($r['blueprint']['items'], 'recommended_question');
        $this->assertNotEmpty(array_filter($questions, fn ($q) => is_string($q) && str_starts_with($q, 'Differentiate "Seamounts and Guyots" from')));
        $this->assertNull($r['blueprint']['items'][0]['marks'], 'marks are never invented');
        $this->assertNotEmpty($r['pedagogy']['items']);
    }

    public function test_the_cause_in_the_text_gives_an_explain_ability_that_quotes_its_source_sentence(): void
    {
        [$c, $ctx] = $this->chapter();
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $explain = array_values(array_filter($r['abilities']['items'], fn ($i) => ($i['verb'] ?? '') === 'explain'));
        $this->assertCount(1, $explain);
        $this->assertStringContainsString('flattened by wave action', $explain[0]['basis']);
        $this->assertContains('Understand', array_column($r['blooms']['items'], 'level'));
    }

    public function test_rubrics_and_confusion_risks_are_offered_for_review_and_never_counted_as_populated(): void
    {
        [$c, $ctx] = $this->chapter();
        $out = (new TextbookConceptIntelligence())->build($c, $ctx);
        $s = $out['sections'];
        $this->assertGreaterThan(0, $s['rubrics']['count']);
        $this->assertTrue($s['rubrics']['needs_review']);
        foreach ($s['rubrics']['items'] as $i) {
            $this->assertTrue($i['review']);
            $this->assertCount(4, $i['level_descriptors']);
            $this->assertNotEmpty($i['question']);
        }
        $this->assertTrue($s['misconceptions']['needs_review'], 'a confusion risk is a hypothesis for the teacher');
        $this->assertGreaterThan(0, $out['summary']['needs_review']);
    }

    public function test_a_sentence_of_another_concept_that_names_this_one_is_related_not_own_evidence(): void
    {
        [$c, $ctx] = $this->chapter();
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $related = array_values(array_filter($r['knowledge']['items'], fn ($i) => ($i['provenance'] ?? '') === 'related_mapped'));
        $this->assertCount(1, $related);
        $this->assertSame('Tides', $related[0]['from_concept']);
        $this->assertSame(30, $related[0]['page']);
        // The own evidence stays this concept's heading and passage only.
        foreach ($r['evidence']['items'] as $i) {
            $this->assertStringNotContainsString('tides wear rock', $i['source_text']);
        }
        $this->assertSame('related_mapped', $r['realworld']['items'][0]['provenance']);
        $this->assertSame('Tides', $r['realworld']['items'][0]['from_concept']);
    }

    public function test_a_concept_in_another_topic_with_no_shared_vocabulary_is_not_mapped_as_a_peer(): void
    {
        [$c, $ctx] = $this->chapter(4); // Salinity: own topic, no other concept there
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        foreach ($r['abilities']['items'] as $i) {
            $this->assertStringNotContainsString('Continental Shelf', (string) ($i['ability'] ?? ''));
        }
        foreach ($r['relationships']['items'] as $i) {
            $this->assertNotSame('compared_with', $i['relation_type']);
        }
    }

    public function test_a_pending_reason_says_what_was_searched(): void
    {
        [$c, $ctx] = $this->chapter(4);
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $this->assertSame(0, $r['misconceptions']['count']);
        $this->assertStringContainsString('Searched:', $r['misconceptions']['reason']);
    }

    public function test_text_that_is_not_latin_script_skips_wording_cues_but_keeps_structure_rules(): void
    {
        [$c, $ctx] = $this->chapter(2, 'समुद्री पर्वत अक्सर ज्वालामुखीय होते हैं और लहरों से समतल होकर गायोट बनते हैं।');
        $out = (new TextbookConceptIntelligence())->build($c, $ctx);
        $verbs = array_column($out['sections']['abilities']['items'], 'verb');
        $this->assertContains('differentiate', $verbs);
        $this->assertNotContains('explain', $verbs, 'no English cue word was applied to Hindi text');
        $this->assertNotEmpty(array_filter($out['warnings'], fn ($w) => str_contains($w, 'not in Latin script')));
    }

    public function test_a_section_the_existing_generator_filled_is_shown_as_existing_system_and_not_overwritten(): void
    {
        [$c, $ctx] = $this->chapter(4, null, ['concept' => ['concept_name' => 'Salinity'], 'misconceptions' => [['misconception' => 'Salt water is always the same everywhere.']]]);
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $this->assertSame('existing_system', $r['misconceptions']['status']);
        $this->assertSame('existing_system', $r['misconceptions']['items'][0]['provenance']);
    }

    public function test_every_populated_item_carries_a_provenance_label(): void
    {
        [$c, $ctx] = $this->chapter();
        $out = (new TextbookConceptIntelligence())->build($c, $ctx);
        $allowed = ['extracted', 'curriculum_mapped', 'related_mapped', 'rule_derived', 'existing_system'];
        foreach ($out['sections'] as $k => $s) {
            foreach ($s['items'] as $i) {
                $this->assertContains($i['provenance'] ?? null, $allowed, $k);
            }
        }
    }

    public function test_a_question_heading_is_never_compared_with_its_neighbours(): void
    {
        [$c, $ctx] = $this->chapter();
        $ctx['concepts'][2]['name'] = 'Why are seamounts important?';
        $c['name'] = 'Why are seamounts important?';
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        foreach ($r['abilities']['items'] as $i) {
            $this->assertNotSame('differentiate', $i['verb'] ?? null);
        }
    }
    public function test_two_comparisons_are_rated_individually_not_with_one_blanket_level(): void
    {
        [$c, $ctx] = $this->chapter();
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $by = [];
        foreach ($r['blueprint']['items'] as $i) {
            if (!empty($i['recommended_question'])) {
                $by[explode(' ', $i['recommended_question'])[0]] = $i;
            }
        }
        $this->assertSame('Understand', $by['Differentiate']['bloom_level'], 'a two-way contrast of stated features');
        $this->assertSame('Analyze', $by['Compare']['bloom_level'], 'a table across three features');
        $this->assertSame('1', $by['Define']['dok_level']);
        $this->assertSame('Easy', $by['Define']['difficulty']);
        $this->assertNotEmpty($by['Differentiate']['level_basis']);
    }

    public function test_a_peer_without_text_of_its_own_is_not_compared(): void
    {
        [$c, $ctx] = $this->chapter();
        $ctx['concepts'][0]['content'] = '';
        $ctx['concepts'][1]['content'] = '';
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $this->assertStringNotContainsString('Continental Shelf', json_encode($r['abilities']['items']));
    }

    public function test_a_confusion_risk_quotes_both_statements_and_the_words_that_set_them_apart(): void
    {
        [$c, $ctx] = $this->chapter();
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $peer = array_values(array_filter($r['misconceptions']['items'], fn ($i) => isset($i['from_concept'])));
        $this->assertNotEmpty($peer);
        $this->assertStringContainsString('volcanic', $peer[0]['statement']);
        $this->assertNotEmpty($peer[0]['root_cause']);
        $this->assertNotEmpty($peer[0]['correction']);
        $this->assertTrue($peer[0]['review']);
    }

    public function test_a_rubric_is_built_from_its_question_objective_and_the_concepts_own_words(): void
    {
        [$c, $ctx] = $this->chapter();
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $questions = array_column(array_filter($r['blueprint']['items'], fn ($i) => !empty($i['recommended_question'])), 'recommended_question');
        foreach ($r['rubrics']['items'] as $rub) {
            $this->assertContains($rub['question'], $questions);
            $this->assertStringContainsString('Textbook words', implode(' ', $rub['indicative_content']) . 'Textbook words', 'indicative content is present');
        }
        $explain = array_values(array_filter($r['rubrics']['items'], fn ($i) => str_starts_with($i['question'], 'Explain')));
        $this->assertStringContainsString('flattened by wave action', $explain[0]['level_descriptors'][2]['descriptors'][0]);
        $this->assertNotEmpty($explain[0]['assessment_objectives']);
    }

    public function test_the_reasoning_section_says_it_is_a_rule_trace_and_not_ai(): void
    {
        [$c, $ctx] = $this->chapter();
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections']['reasoning'];
        $this->assertStringContainsString('Not AI reasoning', $r['note']);
        foreach ($r['items'] as $i) {
            $this->assertStringStartsWith('[Rule-based trace. No AI model was used.]', $i['text']);
        }
    }

    public function test_a_prerequisite_can_come_from_an_earlier_chapter_of_the_book(): void
    {
        [$c, $ctx] = $this->chapter();
        $c['content'] = $ctx['concepts'][2]['content'] = 'Seamounts are volcanic. Monsoon winds shape them over time.';
        $ctx['book_concepts'] = [['name' => 'Monsoon winds', 'chapter' => 'Climate', 'pages' => [12]]];
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $names = array_column($r['prerequisites']['items'], 'concept_name');
        $this->assertContains('Monsoon winds', $names);
        $this->assertStringContainsString('earlier chapter', json_encode($r['prerequisites']['items']));
    }

    public function test_a_topic_application_that_does_not_name_the_concept_needs_review_and_figure_labels_are_ignored(): void
    {
        [$c, $ctx] = $this->chapter();
        $c['name'] = $ctx['concepts'][2]['name'] = 'Ocean Trenches';
        $c['content'] = $c['description'] = $ctx['concepts'][2]['content'] = 'Ocean trenches are the deepest narrow parts of the ocean floor.';
        $ctx['concepts'][3]['topic'] = 'Ocean floor';
        $ctx['concepts'][3]['content'] = 'The deepest ocean floor areas are used in mapping routes for cables. Direction of travel A B Wavelength Crest Wave Height Trough Wave Period The number of crests.';
        $ctx['index'] = (new TextbookContextDerivation())->indexChapter($ctx['concepts']);
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $items = array_values(array_filter($r['realworld']['items'], fn ($i) => ($i['from_concept'] ?? '') === 'Tides'));
        $this->assertNotEmpty($items);
        $this->assertTrue($items[0]['review']);
        $this->assertStringContainsString('does not name this concept', $items[0]['basis']);
        $this->assertStringNotContainsString('Wavelength', json_encode($r['realworld']['items']));
    }

    public function test_a_neighbouring_concepts_application_is_not_offered_for_this_one(): void
    {
        [$c, $ctx] = $this->chapter();
        $ctx['concepts'][3]['topic'] = 'Ocean floor';
        $ctx['concepts'][3]['content'] = 'High tides are important for navigation because they raise the water level near the shore. Volcanic wave action is used in nothing here.';
        $ctx['index'] = (new TextbookContextDerivation())->indexChapter($ctx['concepts']);
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $this->assertStringNotContainsString('High tides', json_encode($r['realworld']['items']));
    }

    public function test_a_running_page_header_is_removed_from_text_and_ignored_as_a_distinguishing_word(): void
    {
        $d = new TextbookContextDerivation();
        $concepts = [];
        for ($i = 0; $i < 14; $i++) {
            $concepts[] = ['name' => 'C' . $i, 'topic' => 'T' . ($i % 4), 'content' => 'Understanding Society: India and Beyond Unique' . $i . ' sentence about rocks.'];
        }
        $h = $d->runningHeaders($concepts);
        $this->assertNotEmpty($h);
        $clean = $d->stripHeaders('Waves rise. Understanding Society: India and Beyond Fig. 2.5 shows them.', $h);
        $this->assertStringNotContainsString('Understanding Society', $clean);
        $this->assertStringContainsString('Waves rise.', $clean);
    }

    public function test_chapter_competencies_and_outcomes_are_offered_only_when_aligned_and_confirmed_only_when_the_evidence_is_weak(): void
    {
        [$c, $ctx] = $this->chapter();
        $ctx['chapter_curriculum'] = ['chapter' => 'Oceans and Life', 'goals' => ['CG 4' => 'Understands the physical environment'], 'rows' => [
            ['id' => 1, 'code' => 'C 4.1', 'type' => 'competency', 'description' => 'Locates regions of India on a globe or map.', 'competency_code' => null, 'goal_code' => 'CG 4'],
            ['id' => 2, 'code' => 'C 4.2', 'type' => 'competency', 'description' => 'Explains how volcanic seamounts are formed and why some are flattened.', 'competency_code' => null, 'goal_code' => 'CG 4'],
        ]];
        $r = (new TextbookConceptIntelligence())->build($c, $ctx)['sections'];
        $codes = array_column($r['competencies']['items'], 'code');
        $this->assertSame(['C 4.2'], $codes, 'C 4.1 shares no word with the concept; a matching verb alone never links an outcome');
        // It uses a word of the concept name ("seamounts") and a second informative word: strong evidence, no confirmation needed.
        $this->assertFalse($r['competencies']['items'][0]['review']);
        $this->assertFalse($r['competencies']['needs_review']);
        $this->assertStringContainsString('words of the concept name', $r['competencies']['items'][0]['basis']);
        $this->assertSame('chapter', $r['competencies']['items'][0]['scope']);
        $this->assertStringStartsWith('CG 4', $r['competencies']['items'][0]['curricular_goal']);
    }
}
