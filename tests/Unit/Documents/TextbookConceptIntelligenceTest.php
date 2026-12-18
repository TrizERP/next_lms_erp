<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookConceptIntelligence;
use PHPUnit\Framework\TestCase;

class TextbookConceptIntelligenceTest extends TestCase
{
    private function concept(?string $content, array $extra = []): array
    {
        return $extra + [
            'name' => 'Waves', 'content' => $content, 'description' => $content, 'pages' => [28, 29], 'printed_pages' => [4, 5], 'page' => 28, 'evidence' => 'Waves',
        ];
    }

    private function ctx(array $extra = []): array
    {
        return $extra + ['chapter' => 'Oceans', 'topic' => 'Ocean movements', 'siblings' => [['name' => 'Tides', 'topic' => 'Ocean movements']], 'previous' => null, 'outcome' => null, 'competencies' => [], 'curriculum_reason' => 'Not mapped.'];
    }

    public function test_all_eighteen_sections_are_present_in_the_screens_order_with_a_status(): void
    {
        $r = (new TextbookConceptIntelligence())->build($this->concept('Waves are the up and down movement of water. For example, wind makes waves on a lake.'), $this->ctx());
        $this->assertSame(array_keys(TextbookConceptIntelligence::SECTIONS), array_keys($r['sections']));
        $this->assertCount(18, $r['sections']);
        foreach ($r['sections'] as $s) {
            $this->assertNotSame('', $s['status']);
            $this->assertSame($s['count'], count($s['items']));
            if ($s['count'] === 0) {
                $this->assertNotEmpty($s['reason'], $s['key'] . ' is pending and must say why');
            }
        }
    }

    public function test_sections_with_nothing_to_derive_from_stay_pending_with_a_reason(): void
    {
        $r = (new TextbookConceptIntelligence())->build($this->concept('Waves move water.'), $this->ctx());
        foreach (['objectives', 'rubrics', 'reasoning'] as $k) {
            $this->assertSame(0, $r['sections'][$k]['count'], $k);
            $this->assertNotEmpty($r['sections'][$k]['reason']);
        }
        $this->assertSame('needs_ai', $r['sections']['rubrics']['status']);
    }

    public function test_skills_bloom_dok_and_blueprint_come_from_task_verbs_and_stated_definitions(): void
    {
        $text = 'Waves are defined as the up and down movement of surface water. Observe Fig. 1.3 and note the crests. Compare the two waves.';
        $r = (new TextbookConceptIntelligence())->build($this->concept($text), $this->ctx())['sections'];
        $this->assertContains('Observation', array_column($r['skills']['items'], 'skill'));
        $this->assertContains('Comparison', array_column($r['skills']['items'], 'skill'));
        $levels = array_column($r['blooms']['items'], 'level');
        $this->assertContains('Remember', $levels);
        $this->assertContains('Understand', $levels);
        $this->assertSame('rule_derived', $r['blooms']['status']);
        // DOK is the plain digit the screen prints ("Level 2 of 4"), set from the Bloom levels above.
        $this->assertSame(['1', '2'], array_column($r['dok']['items'], 'level'));
        $this->assertCount(count($levels), $r['blueprint']['items']);
        $this->assertNotEmpty($r['blueprint']['items'][0]['recommended_question']);
        $this->assertNull($r['blueprint']['items'][0]['marks']);
        $this->assertSame('Observe Fig. 1.3 and note the crests.', $r['abilities']['items'][0]['ability']);
    }

    public function test_a_statement_that_merely_starts_with_a_verb_word_is_not_a_task(): void
    {
        $r = (new TextbookConceptIntelligence())->build($this->concept('Name of the river is Ganga and it flows east.'), $this->ctx())['sections'];
        $this->assertSame(0, $r['skills']['count']);
        $this->assertSame(0, $r['abilities']['count']);
    }

    public function test_an_earlier_concept_named_in_the_text_is_a_prerequisite_and_the_definition_on_the_concept_is_knowledge(): void
    {
        $ctx = $this->ctx(['siblings' => [['name' => 'Tides', 'topic' => 'T'], ['name' => 'Waves', 'topic' => 'T']]]);
        $r = (new TextbookConceptIntelligence())->build($this->concept('Waves and tides both move the sea.', ['definition' => 'Waves are moving water.']), $ctx)['sections'];
        $this->assertSame('earlier_concept_named_in_text', $r['prerequisites']['items'][0]['prerequisite_type']);
        $this->assertContains('Tides', array_column($r['prerequisites']['items'], 'concept_name'));
        $this->assertSame('Waves are moving water.', $r['knowledge']['items'][0]['knowledge']);
    }

    public function test_a_linked_outcome_becomes_the_objective(): void
    {
        $outcome = ['status' => 'linked', 'score' => 0.5, 'outcome' => ['id' => 1, 'code' => 'LO-1', 'type' => 'learning_outcome', 'description' => 'Describes how waves are formed', 'competency_code' => null]];
        $r = (new TextbookConceptIntelligence())->build($this->concept('Waves move water.'), $this->ctx(['outcome' => $outcome, 'curriculum_reason' => null]))['sections'];
        $this->assertSame('Describes how waves are formed', $r['objectives']['items'][0]['objective']);
        $this->assertSame('curriculum_mapped', $r['objectives']['status']);
    }

    public function test_text_sections_are_taken_from_the_passage_and_nothing_is_made_up(): void
    {
        $text = 'Waves are defined as the up and down movement of surface water. For example, wind makes waves on a lake. '
            . 'Many people think waves carry water across the sea. Observe a floating cork in a tub of water. '
            . 'Recall that you have already studied tides in the earlier chapter.';
        $r = (new TextbookConceptIntelligence())->build($this->concept($text), $this->ctx())['sections'];
        $this->assertStringContainsString('defined as', $r['knowledge']['items'][0]['knowledge']);
        $this->assertStringContainsString('For example', $r['realworld']['items'][0]['example']);
        $this->assertStringContainsString('Many people think', $r['misconceptions']['items'][0]['misconception']);
        $this->assertSame('Observation', $r['pedagogy']['items'][0]['strategy']);
        $this->assertContains('named_in_textbook', array_column($r['prerequisites']['items'], 'prerequisite_type'));
        $this->assertContains('Tides', array_column($r['prerequisites']['items'], 'concept_name'));
        $this->assertSame('extracted', $r['overview']['status']);
        // A passage with none of the cues leaves those sections pending.
        $bare = (new TextbookConceptIntelligence())->build($this->concept('Waves move water along the surface of the sea.'), $this->ctx())['sections'];
        foreach (['realworld', 'misconceptions', 'pedagogy', 'prerequisites'] as $k) {
            $this->assertSame(0, $bare[$k]['count'], $k);
            $this->assertSame('needs_manual', $bare[$k]['status']);
        }
    }

    public function test_evidence_and_relationships_carry_pages_and_structure(): void
    {
        $r = (new TextbookConceptIntelligence())->build($this->concept('Waves and Tides both move the sea.'), $this->ctx(['previous' => 'Ocean basins']))['sections'];
        $this->assertSame(28, $r['evidence']['items'][0]['page']);
        $this->assertSame(4, $r['evidence']['items'][0]['printed_page']);
        $types = array_column($r['relationships']['items'], 'relation_type');
        $this->assertContains('part_of_topic', $types);
        $this->assertContains('follows_in_textbook', $types);
        $this->assertContains('mentions', $types);
    }

    public function test_a_linked_outcome_fills_outcomes_ability_competency_and_a_bloom_level_from_its_verb(): void
    {
        $outcome = ['status' => 'linked', 'score' => 0.5, 'outcome' => ['id' => 1, 'code' => 'LO-1', 'type' => 'learning_outcome', 'description' => 'Describes how waves are formed by wind', 'competency_code' => 'C-1']];
        $r = (new TextbookConceptIntelligence())->build($this->concept('Waves move water.'), $this->ctx(['outcome' => $outcome, 'competencies' => ['C-1' => 'Understands ocean dynamics'], 'curriculum_reason' => null]))['sections'];
        $this->assertSame('curriculum_mapped', $r['outcomes']['status']);
        $this->assertSame('LO-1', $r['outcomes']['items'][0]['code']);
        $this->assertSame('describe', $r['abilities']['items'][0]['verb']);
        $this->assertSame('Understand', $r['blooms']['items'][0]['level']);
        $this->assertSame('Understands ocean dynamics', $r['competencies']['items'][0]['competency']);
        $this->assertFalse($r['outcomes']['needs_review']);
    }

    public function test_a_weak_outcome_match_is_only_a_suggestion_for_review(): void
    {
        $outcome = ['status' => 'suggested', 'score' => 0.2, 'outcome' => ['id' => 1, 'code' => 'LO-1', 'type' => 'learning_outcome', 'description' => 'Analyses ocean currents', 'competency_code' => null]];
        $r = (new TextbookConceptIntelligence())->build($this->concept('Waves move water.'), $this->ctx(['outcome' => $outcome]));
        $this->assertTrue($r['sections']['outcomes']['needs_review']);
        $this->assertSame('Analyze', $r['sections']['blooms']['items'][0]['level']);
        $this->assertSame(0, $r['summary']['items'] > 0 ? 0 : 1);
    }

    public function test_a_heading_without_text_does_not_get_text_sections(): void
    {
        $r = (new TextbookConceptIntelligence())->build($this->concept(null, ['printed_pages' => null]), $this->ctx());
        $this->assertSame(0, $r['sections']['overview']['count']);
        $this->assertSame(0, $r['sections']['knowledge']['count']);
        $this->assertSame(1, $r['sections']['evidence']['count']);
        $this->assertNotEmpty(array_filter($r['warnings'], fn ($w) => str_contains($w, 'No text under this heading')));
        $this->assertNotEmpty(array_filter($r['warnings'], fn ($w) => str_contains($w, 'Printed page numbers')));
    }

    public function test_bound_vocabulary_process_knowledge_and_strict_curriculum_or_misconception_rules(): void
    {
        $c1 = $this->concept(
            'Ahom naval warfare operated on great rivers because fast mobility enabled ambushes against Mughal fleets.',
            ['name' => 'Ahom Naval Warfare', 'key_terms' => [['term' => 'Bāchārī', 'definition' => 'A type of fast war boat used on rivers.', 'page' => 79]]]
        );
        $c2 = $this->concept(
            'The Paik system organised able adult men into obligatory state and military service across the Ahom kingdom.',
            ['name' => 'Paik System and Military Organisation']
        );
        $ctx = $this->ctx([
            'topic' => 'The Ahom Kingdom',
            'pos' => 0,
            'concepts' => [
                ['name' => 'Ahom Naval Warfare', 'topic' => 'The Ahom Kingdom', 'kind' => 'explanation', 'content' => $c1['content'], 'pages' => [79]],
                ['name' => 'Paik System and Military Organisation', 'topic' => 'The Ahom Kingdom', 'kind' => 'explanation', 'content' => $c2['content'], 'pages' => [79]],
            ],
            'chapter_curriculum' => [
                'chapter' => 'Resistance and Resilience',
                'goals' => [],
                'rows' => [
                    ['code' => 'LO-FALSE', 'type' => 'learning_outcome', 'description' => 'Describes modern banking system in India today', 'goal_code' => null],
                    ['code' => 'LO-REAL', 'type' => 'learning_outcome', 'description' => 'Analyses naval warfare and river fleet strategies against Mughal forces', 'goal_code' => null],
                ],
            ],
        ]);
        $r = (new TextbookConceptIntelligence())->build($c1, $ctx)['sections'];
        $kinds = array_column($r['knowledge']['items'], 'kind');
        $this->assertContains('definition', $kinds);
        $this->assertContains('process', $kinds);
        $this->assertStringContainsString('Bāchārī', implode(' ', array_column($r['knowledge']['items'], 'knowledge')));
        $this->assertSame(0, $r['misconceptions']['count'], 'Non-taxonomic history concepts must not fabricate peer-confusion misconceptions');
        $this->assertSame('needs_manual', $r['misconceptions']['status']);
        $this->assertSame(['LO-REAL'], array_column($r['outcomes']['items'], 'code'));
    }
}
