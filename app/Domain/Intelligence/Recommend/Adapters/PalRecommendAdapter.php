<?php

namespace App\Domain\Intelligence\Recommend\Adapters;

use App\Domain\AI\Recommendations\PalNextBestActionResolver;
use App\Domain\Intelligence\Recommend\RecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendRequest;
use App\Services\Mcp\McpRequestContext;

/** Teach/Learn (PAL): what /api/ai/pal/recommendation-intelligence ranks for a learner, through the same resolver. */
final class PalRecommendAdapter implements RecommendAdapter
{
    public function __construct(private readonly PalNextBestActionResolver $resolver)
    {
    }

    public function module(): string
    {
        return 'pal';
    }

    public function subjectEntities(): ?array
    {
        return ['student'];
    }

    public function filterRules(): array
    {
        // Together they let the resolver fall back to a real-time coherence-map suggestion for the learner.
        return ['standard_id' => 'integer|min:1', 'subject_id' => 'integer|min:1'];
    }

    public function topPick(RecommendRequest $request, McpRequestContext $scope): array
    {
        if (! $request->hasSubject()) {
            return $this->resolver->topPickForTenant($scope);
        }

        $standard = $request->filters['standard_id'] ?? null;
        $subject = $request->filters['subject_id'] ?? null;

        return $this->resolver->topPickFor(
            (int) $request->subjectId,
            $scope,
            $standard === null ? null : (int) $standard,
            $subject === null ? null : (int) $subject,
        );
    }
}
