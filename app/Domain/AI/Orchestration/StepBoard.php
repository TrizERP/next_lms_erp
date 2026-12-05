<?php

namespace App\Domain\AI\Orchestration;

/**
 * The shared "board" of task steps that parallel workers and their dispatcher coordinate through. The database
 * (workflow_steps) is the only real implementation; the interface exists so the waiting and timeout rules can be
 * tested without one.
 */
interface StepBoard
{
    /** Atomically take a pending step; true for exactly one caller. */
    public function claimStep(int $stepId): bool;

    /**
     * @param  array<int, int>  $stepIds
     * @return array<int, object{id:int, status:string, output:?string, error_message:?string, duration_ms:?int}> keyed by id
     */
    public function readSteps(array $stepIds): array;

    /** @param array<int, int> $stepIds */
    public function timeOutSteps(array $stepIds, string $reason): void;

    /** @param array<string, mixed> $outcome */
    public function finishStep(int $stepId, array $outcome, int $durationMs): bool;
}
