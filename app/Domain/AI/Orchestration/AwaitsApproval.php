<?php

namespace App\Domain\AI\Orchestration;

/**
 * Marks an exception that means "paused until a person decides", not "failed".
 *
 * AgentRunner records such a run as `awaiting_approval` (never `failed`), the task keeps that status, the run is
 * `awaiting_approval` rather than `failed`/`partial`, and resuming after the decision re-runs the task. It is also a
 * NonRetryableFailure: an approval does not appear by retrying.
 */
interface AwaitsApproval extends NonRetryableFailure
{
}
