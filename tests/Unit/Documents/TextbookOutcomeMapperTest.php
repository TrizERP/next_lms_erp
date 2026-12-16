<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookOutcomeMapper;
use PHPUnit\Framework\TestCase;

class TextbookOutcomeMapperTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function outcomes(): array
    {
        return [
            ['id' => 1, 'code' => 'LO-1', 'type' => 'learning_outcome', 'description' => 'Explain the law of buoyancy and why objects float or sink in a liquid.'],
            ['id' => 2, 'code' => 'LO-2', 'type' => 'learning_outcome', 'description' => 'Interpret how temperature changes the rate at which a gas expands.'],
            ['id' => 3, 'code' => 'C-9', 'type' => 'competency', 'description' => 'Understands the structure of a plant cell and the function of its organelles.'],
        ];
    }

    public function test_a_concept_whose_name_and_text_match_one_outcome_is_linked(): void
    {
        $m = new TextbookOutcomeMapper($this->outcomes());
        $r = $m->map('Law of buoyancy', 'Law of buoyancy: an object floats or sinks in a liquid depending on the upward force of the liquid.');
        $this->assertSame('linked', $r['status']);
        $this->assertSame('LO-1', $r['outcome']['code']);
    }

    public function test_a_competency_can_be_the_match(): void
    {
        $m = new TextbookOutcomeMapper($this->outcomes());
        $r = $m->map('Plant cell organelles', 'The plant cell has organelles and each organelle has a function in the cell structure.');
        $this->assertSame('competency', $r['outcome']['type']);
        $this->assertSame('C-9', $r['outcome']['code']);
        $this->assertContains($r['status'], ['linked', 'suggested']);
    }

    public function test_an_unrelated_concept_is_not_linked(): void
    {
        $m = new TextbookOutcomeMapper($this->outcomes());
        $r = $m->map('Trade routes', 'Merchants carried goods along trade routes between the ports of the coast.');
        $this->assertSame('none', $r['status']);
    }

    public function test_a_weak_overlap_is_only_a_suggestion(): void
    {
        $m = new TextbookOutcomeMapper($this->outcomes());
        $r = $m->map('Temperature', 'Temperature is measured in degrees.');
        $this->assertNotSame('linked', $r['status']);
    }

    public function test_generic_teaching_words_alone_never_match(): void
    {
        $m = new TextbookOutcomeMapper($this->outcomes());
        $r = $m->map('Understands explain describe', 'Students understand and explain and describe different important concepts.');
        $this->assertSame('none', $r['status']);
    }

    public function test_two_equally_good_outcomes_are_not_linked_to_either(): void
    {
        $m = new TextbookOutcomeMapper([
            ['id' => 1, 'code' => 'A', 'type' => 'learning_outcome', 'description' => 'Explain how rivers erode valleys and deposit sediment.'],
            ['id' => 2, 'code' => 'B', 'type' => 'learning_outcome', 'description' => 'Describe how rivers erode valleys and deposit sediment.'],
        ]);
        $r = $m->map('River erosion', 'Rivers erode valleys and deposit sediment.');
        $this->assertNotSame('linked', $r['status']);
    }

    public function test_hindi_text_is_matched_by_shared_words(): void
    {
        $m = new TextbookOutcomeMapper([
            ['id' => 1, 'code' => 'H1', 'type' => 'learning_outcome', 'description' => 'विद्यार्थी जल चक्र की प्रक्रिया और वाष्पीकरण को समझते हैं।'],
        ]);
        $r = $m->map('जल चक्र', 'जल चक्र वह प्रक्रिया है जिसमें वाष्पीकरण से पानी ऊपर उठता है।');
        $this->assertNotSame('none', $r['status']);
    }
    public function test_a_long_competency_is_linked_by_a_two_word_concept_but_not_by_one_common_word(): void
    {
        $comp = [
            ['id' => 1, 'code' => 'C-8', 'type' => 'competency', 'description' => 'Analyses how different economic systems answer the basic questions of production and distribution, and compares planned, market and mixed approaches in a country over time.'],
            ['id' => 2, 'code' => 'C-9', 'type' => 'competency', 'description' => 'Appreciates the geography of rivers and how settlements grew along them across regions.'],
        ];
        $m = new TextbookOutcomeMapper($comp);
        $r = $m->map('Economic systems', 'An economic system decides how goods are produced and shared in a country.');
        $this->assertSame('C-8', $r['outcome']['code']);
        $this->assertSame('linked', $r['status']);
        $single = $m->map('country', 'The country has many regions and a long history.');
        $this->assertNotSame('linked', $single['status']);
    }
}
