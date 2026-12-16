<?php

namespace Tests\Feature\GraphRag;

use App\Domain\GraphRag\EvidenceBudget;
use App\Domain\GraphRag\EvidenceBudgetEnforcer;
use App\Domain\GraphRag\RagEvidenceItem;
use Tests\TestCase;

/**
 * Pure, fixture-only coverage of EvidenceBudgetEnforcer — no DB, no graph,
 * no HTTP, so none of this repo's shared-dev-database caveats apply.
 * "Trim and still answer": selection always returns a SUBSET of the
 * original array in its ORIGINAL relative order, never a re-ranked one.
 */
class EvidenceBudgetEnforcerTest extends TestCase
{
    private function enforcer(): EvidenceBudgetEnforcer
    {
        return new EvidenceBudgetEnforcer();
    }

    private function budget(int $maxItems = 20, int $maxTokens = 4000, int $degradedItems = 8): EvidenceBudget
    {
        return new EvidenceBudget(
            maxItems: $maxItems,
            maxTokens: $maxTokens,
            maxRetrievalWallClockMs: 4000,
            maxRoundTripWallClockMs: 15000,
            degradedItems: $degradedItems,
        );
    }

    private function item(string $id, string $type, float $score, string $content = 'x'): RagEvidenceItem
    {
        return new RagEvidenceItem(
            evidenceId: $id,
            evidenceType: $type,
            productId: 'k12',
            tenantId: 1,
            sourceType: 'test-fixture',
            evidenceContent: $content,
            relevanceScore: $score,
        );
    }

    public function test_under_budget_is_a_no_op(): void
    {
        $items = [
            $this->item('a', 'document_chunk', 0.9),
            $this->item('b', 'graph_fact', 1.0),
        ];

        $outcome = $this->enforcer()->apply($items, $this->budget(), 20);

        $this->assertFalse($outcome->truncated);
        $this->assertSame([], $outcome->truncationReasons);
        $this->assertSame([], $outcome->droppedEvidenceIds);
        $this->assertSame($items, $outcome->items);
    }

    public function test_item_count_trim_preserves_original_relative_order(): void
    {
        $a = $this->item('a', 'document_chunk', 0.5);
        $b = $this->item('b', 'graph_fact', 1.0);
        $c = $this->item('c', 'document_chunk', 0.9);
        $d = $this->item('d', 'graph_fact', 1.0);

        $outcome = $this->enforcer()->apply([$a, $b, $c, $d], $this->budget(), 3);

        $this->assertTrue($outcome->truncated);
        $this->assertSame(['max_items_exceeded'], $outcome->truncationReasons);
        $this->assertSame(['d'], $outcome->droppedEvidenceIds);
        $this->assertSame(['a', 'b', 'c'], array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items));
    }

    public function test_fair_share_protects_a_small_bucket_from_being_starved_by_a_large_one(): void
    {
        $small = $this->item('solo', 'graph_fact', 1.0);
        $large = [];

        for ($i = 0; $i < 10; $i++) {
            $large[] = $this->item('g' . $i, 'document_chunk', (float) (10 - $i));
        }

        $outcome = $this->enforcer()->apply([$small, ...$large], $this->budget(), 5);
        $ids = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items);

        $this->assertContains('solo', $ids);
        $this->assertCount(5, $ids);
        $this->assertSame(['solo', 'g0', 'g1', 'g2', 'g3'], $ids);
    }

    public function test_token_budget_stops_before_exceeding_the_cap(): void
    {
        $content40Chars = str_repeat('x', 40); // estimateTokens => ceil(40/4) = 10

        $x = $this->item('x', 'document_chunk', 0.9, $content40Chars);
        $y = $this->item('y', 'document_chunk', 0.8, $content40Chars);
        $z = $this->item('z', 'document_chunk', 0.7, $content40Chars);

        $outcome = $this->enforcer()->apply([$x, $y, $z], $this->budget(maxTokens: 25), 20);

        $this->assertTrue($outcome->truncated);
        $this->assertSame(['token_budget_exceeded'], $outcome->truncationReasons);
        $this->assertSame(['z'], $outcome->droppedEvidenceIds);
        $this->assertSame(['x', 'y'], array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items));
        $this->assertSame(20, $outcome->estimatedTokens);
    }

    public function test_initial_reasons_from_the_caller_are_always_disclosed(): void
    {
        $items = [$this->item('a', 'document_chunk', 0.9)];

        $outcome = $this->enforcer()->apply($items, $this->budget(), 20, ['retrieval_wall_clock_exceeded']);

        $this->assertTrue($outcome->truncated);
        $this->assertSame(['retrieval_wall_clock_exceeded'], $outcome->truncationReasons);
        $this->assertSame([], $outcome->droppedEvidenceIds);
        $this->assertSame($items, $outcome->items);
    }

    public function test_estimate_tokens_uses_the_four_chars_per_token_heuristic(): void
    {
        $this->assertSame(1, EvidenceBudgetEnforcer::estimateTokens('abcd'));
        $this->assertSame(2, EvidenceBudgetEnforcer::estimateTokens('abcdefgh'));
        $this->assertSame(3, EvidenceBudgetEnforcer::estimateTokens('abcdefghij'));
        $this->assertSame(0, EvidenceBudgetEnforcer::estimateTokens(''));
    }
}
