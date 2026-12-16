<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookConceptIntelligence;
use App\Services\Documents\Textbook\TextbookContextDerivation;
use App\Services\Documents\Textbook\TextbookStructureService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class TextbookIntelligenceDecisionsTest extends TestCase
{
    /** @return array<string,mixed> */
    private function intel(): array
    {
        $flat = [
            ['name' => 'Continental Shelf', 'topic' => 'Ocean floor', 'kind' => 'term', 'content' => 'The continental shelf is the gently sloping seaward extension of a continent.', 'pages' => [26], 'printed_pages' => [2]],
            ['name' => 'Abyssal Plain', 'topic' => 'Ocean floor', 'kind' => 'term', 'content' => 'Abyssal plains are flat areas of the deep ocean floor.', 'pages' => [26], 'printed_pages' => [2]],
            ['name' => 'Seamounts and Guyots', 'topic' => 'Ocean floor', 'kind' => 'term', 'content' => 'Seamounts are often volcanic, with some flattened by wave action over millennia to form guyots.', 'pages' => [27], 'printed_pages' => [3]],
        ];
        $d = new TextbookContextDerivation();
        $c = $flat[2];
        $ctx = ['chapter' => 'Oceans', 'topic' => 'Ocean floor', 'siblings' => array_map(fn ($x) => ['name' => $x['name'], 'topic' => $x['topic']], $flat), 'previous' => null, 'outcome' => null,
            'competencies' => [], 'curriculum_reason' => 'Not mapped.', 'pos' => 2, 'kind' => 'term', 'concepts' => $flat,
            'topics' => [['name' => 'Ocean floor', 'pos' => 0]], 'index' => $d->indexChapter($flat), 'existing' => null];

        return (new TextbookConceptIntelligence())->build($c + ['description' => $c['content'], 'page' => 27, 'evidence' => 'x', 'definition' => $c['content']], $ctx);
    }

    public function test_approving_a_review_item_makes_it_storable_and_rejecting_removes_it(): void
    {
        $rules = new TextbookConceptIntelligence();
        $intel = $this->intel();
        $items = $intel['sections']['misconceptions']['items'];
        $this->assertGreaterThanOrEqual(2, count($items));
        $this->assertTrue($intel['sections']['misconceptions']['needs_review']);
        $this->assertNotEmpty($items[0]['ref']);

        $out = $rules->applyDecisions($intel, ['misconceptions' => [
            $items[0]['ref'] => ['decision' => 'approve', 'fields' => ['correction' => 'Separate the two features first.']],
            $items[1]['ref'] => ['decision' => 'reject'],
        ]]);
        $m = $out['sections']['misconceptions'];
        $this->assertFalse($m['items'][0]['review']);
        $this->assertSame('teacher_approved', $m['items'][0]['provenance']);
        $this->assertSame('Separate the two features first.', $m['items'][0]['correction']);
        $this->assertTrue($m['items'][1]['rejected']);
        $this->assertSame(count($items) - 1, $m['count']);
        // Others stay review-only; the section is no longer "all to confirm" because one item is approved.
        $this->assertFalse($m['needs_review']);
    }

    public function test_rewording_alone_does_not_approve_and_unknown_fields_are_ignored(): void
    {
        $rules = new TextbookConceptIntelligence();
        $intel = $this->intel();
        $first = $intel['sections']['misconceptions']['items'][0];
        $out = $rules->applyDecisions($intel, ['misconceptions' => [$first['ref'] => ['fields' => ['correction' => 'My wording.', 'ref' => 'hacked', 'provenance' => 'extracted']]]]);
        $i = $out['sections']['misconceptions']['items'][0];
        $this->assertTrue($i['review']);
        $this->assertTrue($i['edited']);
        $this->assertSame($first['ref'], $i['ref']);
        $this->assertSame($first['provenance'], $i['provenance']);
    }

    public function test_every_item_rejected_leaves_a_reason_and_nothing_to_store(): void
    {
        $rules = new TextbookConceptIntelligence();
        $intel = $this->intel();
        $edits = [];
        foreach ($intel['sections']['rubrics']['items'] as $i) {
            $edits[$i['ref']] = ['decision' => 'reject'];
        }
        $out = $rules->applyDecisions($intel, ['rubrics' => $edits]);
        $this->assertSame(0, $out['sections']['rubrics']['count']);
        $this->assertStringContainsString('rejected', $out['sections']['rubrics']['reason']);
    }

    public function test_decisions_are_sanitised_and_laid_over_earlier_saves(): void
    {
        $svc = (new \ReflectionClass(TextbookStructureService::class))->newInstanceWithoutConstructor();
        $ref = 'abcdef012345';
        $c = fn (array $over) => ['chapters' => [['key' => 'c1', 'topics' => [['key' => 't1', 'concepts' => [['key' => 'k1'] + $over]]]]]];
        $one = $svc->sanitizeEdits($c(['intelligence' => ['rubrics' => [$ref => ['decision' => 'approve', 'fields' => ['question' => 'Q?', 'evil' => 'x']]], 'nope' => [$ref => ['decision' => 'approve']], 'misconceptions' => ['bad ref' => ['decision' => 'approve']]]]));
        $stored = $one['chapters'][0]['topics'][0]['concepts'][0]['intelligence'];
        $this->assertSame(['rubrics'], array_keys($stored));
        $this->assertSame(['question' => 'Q?'], $stored['rubrics'][$ref]['fields']);

        // A later save for another concept and another item must not drop the first save.
        $two = $svc->sanitizeEdits(['chapters' => [['key' => 'c1', 'topics' => [['key' => 't1', 'concepts' => [['key' => 'k2', 'approved' => true], ['key' => 'k1', 'intelligence' => ['rubrics' => ['111111111111' => ['decision' => 'reject']]]]]]]]]]);
        $merged = $svc->mergeEdits($one, $two);
        $concepts = array_column($merged['chapters'][0]['topics'][0]['concepts'], null, 'key');
        $this->assertSame(['k1', 'k2'], array_keys($concepts));
        $this->assertSame('approve', $concepts['k1']['intelligence']['rubrics'][$ref]['decision']);
        $this->assertSame('reject', $concepts['k1']['intelligence']['rubrics']['111111111111']['decision']);
        $this->assertTrue($concepts['k2']['approved']);

        // A later value for the same field wins.
        $three = $svc->mergeEdits($merged, $svc->sanitizeEdits($c(['approved' => false, 'intelligence' => ['rubrics' => [$ref => ['decision' => 'reject']]]])));
        $k1 = array_column($three['chapters'][0]['topics'][0]['concepts'], null, 'key')['k1'];
        $this->assertSame('reject', $k1['intelligence']['rubrics'][$ref]['decision']);
        $this->assertFalse($k1['approved']);
    }
}
