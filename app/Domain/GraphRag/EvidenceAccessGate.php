<?php

namespace App\Domain\GraphRag;

/**
 * Lightweight role-category gate over already-retrieved evidence — NOT a
 * row-level ACL. config('graph_rag.access.min_role_category') maps a
 * sourceType OR an originating label (provenanceMetadata['original_type'])
 * to the minimum roleCategory (learner|staff|educator|admin — the same four
 * categories `App\Domain\SharedContext\ContextAssembler::normalizeRoleCategory()`
 * produces) allowed to see it. A key with no declared floor is never
 * denied, regardless of roleCategory.
 *
 * SHIPPED EMPTY BY DESIGN FOR K-12 TODAY: `ContentEmbeddingService::
 * searchChunks()` already excludes staff-authored content from a student
 * caller (`forStudent`, checking `user_profile_name`) before a row ever
 * reaches this layer, and `EvidenceOrchestrator` only ever asks
 * `GraphRagRetriever` for a student's coherence-map context after its own
 * self/admin/teacher-scope authorization check has already passed (see that
 * class's own docblock) — the result is a binary allowed/denied, not a
 * role-tiered visibility question this gate would add anything to. This is
 * a scaffold for a future rule, not evidence of one being silently skipped.
 *
 * FAIL CLOSED: a missing roleCategory is ranked as the lowest rank —
 * matching `ContextAssembler`'s own "enforcement point is inside context
 * assembly, not assumed from the caller" discipline, rather than treating
 * an absent caller identity as trusted.
 */
final class EvidenceAccessGate
{
    /**
     * Provisional ordering for this scaffold only — K-12's four categories
     * are not a natural total order (ContextAssembler::normalizeRoleCategory()
     * just lists a mapping, not a hierarchy). 'educator' ranks above generic
     * 'staff' here on the judgment that a teacher has more domain standing
     * over student-learning evidence than an unspecified staff profile; this
     * has no live consequence today since no rule is shipped.
     */
    private const RANK = [
        'learner' => 0,
        'staff' => 1,
        'educator' => 2,
        'admin' => 3,
    ];

    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @return array{items: array<int, RagEvidenceItem>, deniedEvidenceIds: array<int, string>}
     */
    public function apply(array $items, ?string $roleCategory): array
    {
        $floors = (array) config('graph_rag.access.min_role_category', []);

        if ($floors === []) {
            return ['items' => $items, 'deniedEvidenceIds' => []];
        }

        $callerRank = self::RANK[$roleCategory] ?? self::RANK['learner'];

        $kept = [];
        $deniedEvidenceIds = [];

        foreach ($items as $item) {
            $requiredRank = $this->requiredRank($item, $floors);

            if ($requiredRank !== null && $callerRank < $requiredRank) {
                $deniedEvidenceIds[] = $item->evidenceId;

                continue;
            }

            $kept[] = $item;
        }

        return ['items' => $kept, 'deniedEvidenceIds' => $deniedEvidenceIds];
    }

    /**
     * The stricter of the two floors that can apply to one item: its
     * sourceType, and (when present) its originating label.
     *
     * @param  array<string, string>  $floors
     */
    private function requiredRank(RagEvidenceItem $item, array $floors): ?int
    {
        $originalType = $item->provenanceMetadata['original_type'] ?? null;

        $candidates = array_filter([
            is_string($floors[$item->sourceType] ?? null) ? self::RANK[$floors[$item->sourceType]] ?? null : null,
            is_string($originalType) && is_string($floors[$originalType] ?? null) ? self::RANK[$floors[$originalType]] ?? null : null,
        ], static fn (?int $rank): bool => $rank !== null);

        return $candidates === [] ? null : max($candidates);
    }
}
