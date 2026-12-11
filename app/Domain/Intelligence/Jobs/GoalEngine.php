<?php

namespace App\Domain\Intelligence\Jobs;

use App\Services\Mcp\McpRequestContext;
use InvalidArgumentException;

/**
 * What the gateway needs from the orchestration queue, and no more. The queue and the orchestrator are final classes
 * of their own; this seam lets JobService be tested without them and keeps their types out of the job logic.
 */
interface GoalEngine
{
    /**
     * Refuses a goal no agent could carry out now, while the caller can still fix it.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws InvalidArgumentException with a message written for the caller
     */
    public function validate(string $goal, McpRequestContext $scope, array $options): void;

    /**
     * Queues the goal for the supervisor and returns the engine's reference for it.
     *
     * @param  array<string, mixed>  $options
     */
    public function submit(string $goal, McpRequestContext $scope, array $options): string;

    /** @return array{status: string, summary: ?string}|null null when the reference is not in this tenant */
    public function find(string $reference, int $tenant): ?array;

    /** The queue entry's status after the attempt, or null when the reference is not in this tenant. */
    public function cancel(string $reference, int $tenant): ?string;
}
