<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookStructureService;
use PHPUnit\Framework\TestCase;

class TextbookCarryEditsTest extends TestCase
{
    private function proposal(array $chapters): array
    {
        return ['chapters' => $chapters];
    }

    private function concept(string $key, string $name): array
    {
        return ['key' => $key, 'name' => $name];
    }

    public function test_edits_follow_the_name_when_keys_change_and_vanished_items_are_dropped_and_counted(): void
    {
        $old = $this->proposal([['key' => 'c1', 'name' => 'Oceans and Life', 'topics' => [
            ['key' => 'c1-t1', 'name' => 'Ocean Relief', 'concepts' => [$this->concept('c1-t1-k1', 'Abyssal Plain'), $this->concept('c1-t1-k2', 'Gone Concept')], 'subtopics' => []],
        ]]]);
        $new = $this->proposal([['key' => 'c1', 'name' => 'Oceans and Life', 'topics' => [
            ['key' => 'c1-t1', 'name' => 'Introduction', 'concepts' => [], 'subtopics' => []],
            ['key' => 'c1-t2', 'name' => 'Ocean Relief', 'concepts' => [$this->concept('c1-t2-k1', 'Abyssal Plain'), $this->concept('c1-t2-k2', 'Brand New')], 'subtopics' => []],
        ]]]);
        $edits = ['chapters' => [['key' => 'c1', 'chapter_id' => 47140, 'topics' => [
            ['key' => 'c1-t1', 'approved' => true, 'concepts' => [
                ['key' => 'c1-t1-k1', 'approved' => true, 'description' => 'Teacher wording'],
                ['key' => 'c1-t1-k2', 'approved' => true],
            ], 'subtopics' => []],
        ]]]];

        [$carried, $report] = (new TextbookStructureService())->carryEdits($old, $edits, $new);

        $ch = $carried['chapters'][0];
        $this->assertSame(47140, $ch['chapter_id']);
        $topic = $ch['topics'][0];
        $this->assertSame('c1-t2', $topic['key'], 'the topic is found again by name under its new key');
        $this->assertTrue($topic['approved']);
        $this->assertSame('c1-t2-k1', $topic['concepts'][0]['key']);
        $this->assertSame('Teacher wording', $topic['concepts'][0]['description']);
        $this->assertCount(1, $topic['concepts'], 'the concept that no longer exists is not guessed onto another');
        $this->assertSame(1, $report['edits_dropped']);
        $this->assertSame(['Brand New'], $report['added']);
        $this->assertSame(['Gone Concept'], $report['removed']);
    }

    public function test_an_edit_on_a_chapter_that_is_gone_is_dropped(): void
    {
        $old = $this->proposal([['key' => 'c1', 'name' => 'Old chapter', 'topics' => []]]);
        $new = $this->proposal([['key' => 'c1', 'name' => 'Another chapter', 'topics' => []]]);
        [$carried, $report] = (new TextbookStructureService())->carryEdits($old, ['chapters' => [['key' => 'c1', 'skip' => true, 'topics' => []]]], $new);
        $this->assertSame([], $carried['chapters']);
        $this->assertSame(1, $report['edits_dropped']);
    }
}
