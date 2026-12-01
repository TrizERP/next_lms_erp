<?php

namespace App\Services\ImageLibrary\Review;

/**
 * Anything that can grade a picture for a topic. PictureJudge is the real one (a vision model); a test or a dry run can supply
 * another, so the harvest logic that depends on a verdict can be exercised without a provider.
 */
interface JudgesPictures
{
    /** True when a verdict can be obtained right now. */
    public function isAvailable(): bool;

    /** Which provider and model the next verdict would come from, for a run's own log. */
    public function describe(): string;

    /**
     * @param array{standard?:string,board?:string,subject?:string,topic?:string,concepts?:string|array<int,string>} $context
     *
     * @throws PictureJudgeException
     */
    public function judge(string $bytes, array $context): PictureVerdict;
}
