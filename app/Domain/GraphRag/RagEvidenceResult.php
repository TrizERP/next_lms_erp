<?php

namespace App\Domain\GraphRag;

final class RagEvidenceResult
{
    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @param  array<int, RagEvidenceConflict>  $conflicts
     * @param  array<int, string>  $truncationReasons
     */
    public function __construct(
        public readonly array $items,
        public readonly array $conflicts,
        public readonly string $retrievalTraceId,
        public readonly bool $truncated = false,
        public readonly array $truncationReasons = [],
    ) {
    }

    /** @return array<int, string> */
    public function evidenceIds(): array
    {
        return array_map(static fn (RagEvidenceItem $item): string => $item->evidenceId, $this->items);
    }

    public function findByEvidenceId(string $evidenceId): ?RagEvidenceItem
    {
        foreach ($this->items as $item) {
            if ($item->evidenceId === $evidenceId) {
                return $item;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (RagEvidenceItem $i): array => $i->toArray(), $this->items),
            'conflicts' => array_map(static fn (RagEvidenceConflict $c): array => $c->toArray(), $this->conflicts),
            'retrieval_trace_id' => $this->retrievalTraceId,
            'truncated' => $this->truncated,
            'truncation_reasons' => $this->truncationReasons,
        ];
    }
}
