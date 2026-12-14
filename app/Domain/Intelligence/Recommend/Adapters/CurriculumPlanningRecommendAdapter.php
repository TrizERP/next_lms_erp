<?php

namespace App\Domain\Intelligence\Recommend\Adapters;

use App\Domain\AI\Recommendations\CurriculumPlanningNextBestActionResolver;
use App\Domain\Intelligence\Recommend\RecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendRequest;
use App\Services\Mcp\McpRequestContext;

/** Curriculum planning: what /api/ai/curriculum-planning/recommendation-intelligence ranks for a curriculum, through the same resolver. */
final class CurriculumPlanningRecommendAdapter implements RecommendAdapter
{
    public function __construct(private readonly CurriculumPlanningNextBestActionResolver $resolver)
    {
    }

    public function module(): string
    {
        return 'curriculum_planning';
    }

    public function subjectEntities(): ?array
    {
        return ['curriculum'];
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
