<?php

namespace App\Domain\Intelligence\Recommend\Adapters;

use App\Domain\AI\Recommendations\EngagementNextBestActionResolver;
use App\Domain\Intelligence\Recommend\RecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendRequest;
use App\Services\Mcp\McpRequestContext;

/** Engagement: what /api/ai/engagement/recommendation-intelligence ranks for a student, through the same resolver. */
final class EngagementRecommendAdapter implements RecommendAdapter
{
    public function __construct(private readonly EngagementNextBestActionResolver $resolver)
    {
    }

    public function module(): string
    {
        return 'engagement';
    }

    public function subjectEntities(): ?array
    {
        return ['student'];
    }

    public function filterRules(): array
    {
        return [];
    }

    public function topPick(RecommendRequest $request, McpRequestContext $scope): array
    {
        return $request->hasSubject()
            ? $this->resolver->topPickFor((int) $request->subjectId, $scope)
            : $this->resolver->topPickForTenant($scope);
    }
}
