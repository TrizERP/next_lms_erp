<?php

namespace App\Domain\Intelligence\Jobs;

/** A validated POST /v1/workflows request: exactly one of a named workflow or a goal. */
final class WorkflowStart
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public readonly ?string $workflowKey,
        public readonly ?string $goal,
        public readonly ?string $subjectEntity,
        public readonly ?int $subjectId,
        public readonly array $input,
        public readonly ?int $maxAgents,
    ) {
    }

    public function isGoal(): bool
    {
        return $this->goal !== null;
    }
}
