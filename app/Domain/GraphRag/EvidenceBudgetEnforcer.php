<?php

namespace App\Domain\GraphRag;

/**
 * Pure trim-and-answer budget enforcement over an already-built evidence
 * list. No DB/graph dependencies on purpose: usable from both
 * EvidenceOrchestrator (retrieval-phase budgets) and a controller
 * (generation-phase escalation), and unit-testable against plain
 * RagEvidenceItem fixtures.
 *
 * relevanceScore is NOT comparable across evidence types here either:
 * document_chunk items from ContentEmbeddingService::searchChunks() carry a
 * real cosine score, while graph_fact items from the PAL coherence map
 * carry no comparable score at all (mastery/gate/depth describe the
 * blocking concept, not how relevant it is to the query) and are given a
 * constant 1.0 — a structural match for the named concept, not a ranked
 * one. Selection is per-evidenceType fair-share instead: each present type
 * gets a share of the cap, and only within a type does relevanceScore order
 * survivors.
 *
 * Selection never reorders the array it returns — it filters the original
 * list down to the chosen identity keys, preserving original relative
 * order. "Trim" means "choose a subset," never "re-rank."
 */
final class EvidenceBudgetEnforcer
{
    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @param  array<int, string>  $initialReasons  Reasons already known to the caller (e.g. a wall-clock budget already blown) that should be disclosed regardless of whether this pass drops anything.
     */
    public function apply(array $items, EvidenceBudget $budget, int $itemCap, array $initialReasons = []): EvidenceBudgetOutcome
    {
        $originalCount = count($items);
        $reasons = $initialReasons;
        $droppedIds = [];

        $afterCount = $items;

        if ($originalCount > $itemCap) {
            $reasons[] = 'max_items_exceeded';
            $survivorKeys = $this->selectByFairShare($items, max(0, $itemCap));
            $afterCount = [];

            foreach ($items as $item) {
                if (isset($survivorKeys[$item->identityKey()])) {
                    $afterCount[] = $item;
                } else {
                    $droppedIds[] = $item->evidenceId;
                }
            }
        }

        [$afterTokens, $estimatedTokens, $tokenDroppedIds] = $this->trimByTokenBudget($afterCount, $budget->maxTokens);

        if ($tokenDroppedIds !== []) {
            $reasons[] = 'token_budget_exceeded';
            $droppedIds = [...$droppedIds, ...$tokenDroppedIds];
        }

        return new EvidenceBudgetOutcome(
            items: $afterTokens,
            truncated: $reasons !== [],
            truncationReasons: array_values(array_unique($reasons)),
            droppedEvidenceIds: array_values(array_unique($droppedIds)),
            originalItemCount: $originalCount,
            estimatedTokens: $estimatedTokens,
        );
    }

    /**
     * Standard ~4-chars-per-token English heuristic. A pre-call ESTIMATE
     * only — never conflated with a provider's real, reported token counts.
     * No tokenizer utility exists in this codebase, so this stays
     * intentionally minimal rather than vendoring one for an estimate.
     */
    public static function estimateTokens(string $content): int
    {
        return (int) ceil(mb_strlen($content) / 4);
    }

    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @return array<string, bool> identityKey() => true for survivors
     */
    private function selectByFairShare(array $items, int $cap): array
    {
        [$buckets, $order] = $this->bucketByType($items);
        $sizes = array_map(static fn (array $bucket): int => count($bucket), $buckets);
        $alloc = $this->allocateCap($sizes, $cap, $order);

        $survivors = [];

        foreach ($order as $name) {
            $bucketItems = $buckets[$name];
            usort($bucketItems, static fn (RagEvidenceItem $a, RagEvidenceItem $b): int => $b->relevanceScore <=> $a->relevanceScore);

            foreach (array_slice($bucketItems, 0, $alloc[$name]) as $item) {
                $survivors[$item->identityKey()] = true;
            }
        }

        return $survivors;
    }

    /**
     * Equal base share per present evidenceType bucket, with any leftover
     * capacity (remainder, or slots a smaller bucket couldn't use) handed
     * round-robin to buckets that still have spare items — so the whole cap
     * is used whenever enough items exist, rather than wasted on an empty
     * share for a small bucket.
     *
     * @param  array<string, int>  $bucketSizes
     * @param  array<int, string>  $order
     * @return array<string, int>
     */
    private function allocateCap(array $bucketSizes, int $cap, array $order): array
    {
        $n = count($order);

        if ($n === 0 || $cap <= 0) {
            return array_fill_keys($order, 0);
        }

        $base = intdiv($cap, $n);
        $alloc = [];

        foreach ($order as $name) {
            $alloc[$name] = min($bucketSizes[$name], $base);
        }

        $remaining = $cap - array_sum($alloc);

        while ($remaining > 0) {
            $progressed = false;

            foreach ($order as $name) {
                if ($remaining <= 0) {
                    break;
                }

                if ($alloc[$name] < $bucketSizes[$name]) {
                    $alloc[$name]++;
                    $remaining--;
                    $progressed = true;
                }
            }

            if (! $progressed) {
                break; // no bucket has spare items left; remaining cap goes unused
            }
        }

        return $alloc;
    }

    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @return array{0: array<string, array<int, RagEvidenceItem>>, 1: array<int, string>}
     */
    private function bucketByType(array $items): array
    {
        $buckets = [];
        $order = [];

        foreach ($items as $item) {
            if (! isset($buckets[$item->evidenceType])) {
                $buckets[$item->evidenceType] = [];
                $order[] = $item->evidenceType;
            }

            $buckets[$item->evidenceType][] = $item;
        }

        return [$buckets, $order];
    }

    /**
     * Round-robin across the same per-type, score-sorted buckets the item-
     * count pass uses, so no single evidenceType can monopolize the token
     * budget either.
     *
     * @param  array<int, RagEvidenceItem>  $items
     * @return array<int, RagEvidenceItem>
     */
    private function tokenPriorityOrder(array $items): array
    {
        [$buckets, $order] = $this->bucketByType($items);

        foreach ($buckets as $name => $bucketItems) {
            usort($bucketItems, static fn (RagEvidenceItem $a, RagEvidenceItem $b): int => $b->relevanceScore <=> $a->relevanceScore);
            $buckets[$name] = $bucketItems;
        }

        $priority = [];
        $cursor = array_fill_keys($order, 0);
        $remaining = count($items);

        while ($remaining > 0) {
            foreach ($order as $name) {
                if ($cursor[$name] < count($buckets[$name])) {
                    $priority[] = $buckets[$name][$cursor[$name]];
                    $cursor[$name]++;
                    $remaining--;
                }
            }
        }

        return $priority;
    }

    /**
     * Greedy stop-at-first-overflow: once the next item in priority order
     * would exceed the token budget, it and every later item are dropped.
     * Never a best-fit pack of smaller later items around a larger earlier
     * one — a simple, predictable rule over a cleverer one.
     *
     * @param  array<int, RagEvidenceItem>  $items
     * @return array{0: array<int, RagEvidenceItem>, 1: int, 2: array<int, string>}
     */
    private function trimByTokenBudget(array $items, int $maxTokens): array
    {
        if ($items === []) {
            return [[], 0, []];
        }

        $priority = $this->tokenPriorityOrder($items);

        $keptKeys = [];
        $dropped = [];
        $runningTokens = 0;
        $overflowed = false;

        foreach ($priority as $item) {
            $cost = self::estimateTokens($item->evidenceContent);

            if ($overflowed || $runningTokens + $cost > $maxTokens) {
                $overflowed = true;
                $dropped[] = $item->evidenceId;

                continue;
            }

            $runningTokens += $cost;
            $keptKeys[$item->identityKey()] = true;
        }

        $survivors = array_values(array_filter(
            $items,
            static fn (RagEvidenceItem $i): bool => isset($keptKeys[$i->identityKey()]),
        ));

        return [$survivors, $runningTokens, $dropped];
    }
}
