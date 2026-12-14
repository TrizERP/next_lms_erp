<?php

namespace App\Domain\Intelligence\Recommend\Adapters;

use App\Domain\AI\Recommendations\ExamAssessmentNextBestActionResolver;
use App\Domain\Intelligence\Recommend\RecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendRequest;
use App\Services\Mcp\McpRequestContext;

/** Exam and assessment: what /api/ai/exam-assessment/recommendation-intelligence ranks for a student, through the same resolver. */
final class ExamAssessmentRecommendAdapter implements RecommendAdapter
{
    public function __construct(private readonly ExamAssessmentNextBestActionResolver $resolver)
    {
    }

    public function module(): string
    {
        return 'exam_assessment';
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
