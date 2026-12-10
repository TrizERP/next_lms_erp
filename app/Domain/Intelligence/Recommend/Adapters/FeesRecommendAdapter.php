<?php

namespace App\Domain\Intelligence\Recommend\Adapters;

use App\Domain\AI\Recommendations\FeesNextBestActionResolver;
use App\Domain\Intelligence\Recommend\RecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendRequest;
use App\Services\Mcp\McpRequestContext;

/** Fees: what /api/ai/fees/recommendation-intelligence/next-action ranks, through the same resolver. */
final class FeesRecommendAdapter implements RecommendAdapter
{
    public function __construct(private readonly FeesNextBestActionResolver $resolver)
    {
    }

    public function module(): string
    {
        return 'fees';
    }

    public function subjectEntities(): ?array
    {
        // The fees resolver filters on whatever entity key it is given (student, guardian, ...).
        return null;
    }

    public function filterRules(): array
    {
        return [];
    }

    public function topPick(RecommendRequest $request, McpRequestContext $scope): array
    {
        return $request->hasSubject()
            ? $this->resolver->topPickFor((string) $request->subjectEntity, (int) $request->subjectId, $scope)
            : $this->resolver->topPickForTenant($scope);
    }
}
