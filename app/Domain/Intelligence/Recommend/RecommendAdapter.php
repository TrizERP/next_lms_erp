<?php

namespace App\Domain\Intelligence\Recommend;

use App\Services\Mcp\McpRequestContext;

/**
 * One product module's way of answering /v1/recommend: it calls the SAME next-best-action resolver the module's
 * own screen calls and returns that resolver's array untouched. The gateway never ranks, drafts or invents a
 * recommendation; it only reshapes what the governed resolver already produced (see RecommendationShaper).
 */
interface RecommendAdapter
{
    /** The envelope `module` this adapter answers for. */
    public function module(): string;

    /**
     * The `input.subject.entity` values the module's resolver understands, or null when it takes any entity key.
     *
     * @return array<int, string>|null
     */
    public function subjectEntities(): ?array;

    /**
     * Module-specific `input.filters`: filter key => Laravel validation rule. Anything not listed is refused.
     *
     * @return array<string, string>
     */
    public function filterRules(): array;

    /**
     * @return array{available: bool, reason: ?string, top_pick: ?array<string, mixed>}
     */
    public function topPick(RecommendRequest $request, McpRequestContext $scope): array;
}
