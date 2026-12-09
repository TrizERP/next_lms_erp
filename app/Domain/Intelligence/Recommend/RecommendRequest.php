<?php

namespace App\Domain\Intelligence\Recommend;

/**
 * The validated `input` of POST /v1/recommend. Built only by RecommendInputRules, so an adapter can trust it.
 */
final class RecommendRequest
{
    /**
     * @param  array<string, mixed>  $filters  Already validated against the adapter's own filter rules.
     */
    public function __construct(
        public readonly ?string $subjectEntity,
        public readonly ?int $subjectId,
        public readonly ?string $syear,
        public readonly int $limit,
        public readonly array $filters,
    ) {
    }

    public function hasSubject(): bool
    {
        return $this->subjectEntity !== null && $this->subjectId !== null;
    }
}
