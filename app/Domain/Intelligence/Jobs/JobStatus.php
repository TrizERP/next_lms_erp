<?php

namespace App\Domain\Intelligence\Jobs;

/**
 * The API's job statuses (openapi JobStatus) and the one place each engine's own status is translated to them.
 * Anything an engine reports that is not listed here is `running`: a caller is never shown an engine's private state.
 */
final class JobStatus
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const AWAITING_APPROVAL = 'awaiting_approval';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    /** workflow_runs.status (WorkflowEngine) to a job status. */
    public static function fromWorkflowRun(string $status): string
    {
        return match ($status) {
            'pending' => self::QUEUED,
            'awaiting_approval' => self::AWAITING_APPROVAL,
            'completed' => self::COMPLETED,
            // A rejected approval ends the run on purpose; to a caller it is a job that did not complete.
            'failed', 'timed_out', 'rejected' => self::FAILED,
            'cancelled' => self::CANCELLED,
            default => self::RUNNING,
        };
    }

    /** OrchestrationQueue entry status to a job status. */
    public static function fromQueue(string $status): string
    {
        return match ($status) {
            'queued' => self::QUEUED,
            'completed' => self::COMPLETED,
            'failed' => self::FAILED,
            'cancelled' => self::CANCELLED,
            default => self::RUNNING,
        };
    }

    public static function isTerminal(string $status): bool
    {
        return in_array($status, [self::COMPLETED, self::FAILED, self::CANCELLED], true);
    }
}
