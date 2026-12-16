<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookNameIndex;
use PHPUnit\Framework\TestCase;

class TextbookNameIndexTest extends TestCase
{
    public function test_names_that_differ_by_a_whole_word_are_not_the_same_concept(): void
    {
        $idx = new TextbookNameIndex([['id' => 1, 'name' => 'Eastern Region'], ['id' => 2, 'name' => 'Northern and Central Region']]);
        $this->assertNull($idx->find('Western Region'), '93 per cent alike as characters, but a different word');
        $this->assertSame(1, $idx->find('Eastern Region')['row']['id']);
    }

    public function test_a_plural_or_a_typo_is_still_the_same_concept(): void
    {
        $idx = new TextbookNameIndex([['id' => 7, 'name' => 'Continental Shelf'], ['id' => 8, 'name' => 'Ocean Trenches']]);
        $this->assertSame(8, $idx->find('Ocean Trench')['row']['id']);
        $this->assertSame(7, $idx->find('Continental Shelff')['row']['id']);
    }

    /** The "Oceans and Life" chapter: the curriculum lists compound topics, the textbook splits them into headings. */
    private function oceanTopics(): TextbookNameIndex
    {
        return new TextbookNameIndex([
            ['id' => 26367, 'name' => 'Introduction to ocean relief, movement of ocean water- waves, tides and currents'],
            ['id' => 26368, 'name' => 'Marine resources and their significance; open seas, navigation fishing, and livelihood concerns and challenges'],
            ['id' => 26369, 'name' => 'Cyclones and Tsunamis — early warning systems'],
            ['id' => 26370, 'name' => 'International maritime rules and regulations'],
        ]);
    }

    public function test_a_textbook_heading_inside_one_compound_curriculum_topic_is_that_topic(): void
    {
        $idx = $this->oceanTopics();
        $this->assertNull($idx->find('Ocean Relief'), 'whole-name similarity cannot see it');
        $this->assertSame(26367, $idx->findTopic('Ocean Relief')['row']['id']);
        $this->assertSame(26367, $idx->findTopic('Movement of Ocean Water—Waves, Tides, and Currents')['row']['id']);
        $this->assertSame(26368, $idx->findTopic('Marine Resources and Their Significance')['row']['id']);
        $this->assertSame(26370, $idx->findTopic('International Maritime Rules and Regulations')['row']['id'], 'an exact name still wins');
        $this->assertSame(26369, $idx->findTopic('Cyclones and Tsunamis')['row']['id']);
    }

    public function test_phrase_matching_never_guesses(): void
    {
        $idx = $this->oceanTopics();
        $this->assertNull($idx->findTopic('Maritime Zones'), 'a genuinely new topic stays new');
        $this->assertNull($idx->findTopic('Ocean'), 'one word is never enough');
        $this->assertNull($idx->findTopic('Ocean Currents'), 'not a part of the stored list: "ocean water", "waves", "tides and currents"');
        $this->assertNull($idx->findTopic('Tides and Ocean'), 'order matters');
        $this->assertNull($idx->findTopic('Water Waves'), 'a fragment spanning two parts is not a part');
        $this->assertNull($idx->findTopic('Ocean Relief and Movement of Ocean Water'), 'parts must be consecutive and complete');

        $two = new TextbookNameIndex([['id' => 1, 'name' => 'Ocean relief, landforms'], ['id' => 2, 'name' => 'Ocean relief; features']]);
        $this->assertNull($two->findTopic('Ocean Relief'), 'two stored lists both start with it: ambiguous, so not matched');
    }

    /** Pairs found by auditing every chapter of the live database: different topics that a plain "contains" test would merge. */
    public function test_distinct_legacy_topics_are_never_merged(): void
    {
        $pairs = [
            ['A Line Segment', 'A Line'],
            ['Principles of Management', 'Nature of Principles of Management'],
            ['Principles of Management', 'Fayols Principles of Management'],
            ['Business Environment', 'Importance of Business Environment'],
            ['Sexual reproduction', 'Sexual reproduction in human beings'],
            ['The Boot Shop Gessler Brothers', 'Gessler Brothers'],
            ['Food chain', 'Trophic levels Characteristics of food chain'],
            ['The Satluj Basin', 'Life in the Satluj Basin'],
        ];
        foreach ($pairs as [$stored, $incoming]) {
            $idx = new TextbookNameIndex([['id' => 1, 'name' => $stored]]);
            $this->assertNull($idx->findTopic($incoming), "'$incoming' must not become '$stored'");
            // and the other way round, a longer stored name never absorbs a shorter heading either
            $rev = new TextbookNameIndex([['id' => 1, 'name' => $incoming]]);
            $this->assertNull($rev->findTopic($stored), "'$stored' must not become '$incoming'");
        }
    }

    public function test_a_stored_list_of_parts_matches_one_part_or_several_consecutive_parts(): void
    {
        $idx = new TextbookNameIndex([['id' => 9, 'name' => 'Physical features of India; drainage - rivers and lakes; climate']]);
        $this->assertSame(9, $idx->findTopic('Physical Features of India')['row']['id']);
        $this->assertNull($idx->findTopic('Drainage'), 'one word is never enough');
        $this->assertSame(9, $idx->findTopic('Drainage: Rivers and Lakes')['row']['id']);
        $this->assertSame(9, $idx->findTopic('Drainage - Rivers and Lakes; Climate')['row']['id']);
        $this->assertNull($idx->findTopic('Features of India'), 'a fragment of a part is not a part');
    }

    public function test_concepts_do_not_use_the_phrase_rule(): void
    {
        $idx = new TextbookNameIndex([['id' => 5, 'name' => 'Force and laws of motion']]);
        $this->assertNull($idx->find('Laws of motion'), 'concept matching stays the strict 90 per cent rule');
        $this->assertNull($idx->findTopic('Laws of motion'), 'and a plain name never absorbs another topic either');
    }
}
