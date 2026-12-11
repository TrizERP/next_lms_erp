<?php

namespace App\Domain\AI\DevPilot\Approval;

use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;

/**
 * Thrown when an agent reaches a step that needs a person's approval and does not have it yet. The orchestrator marks the
 * task failed WITHOUT retrying (an approval does not appear by retrying), blocks what depends on it, and the run is resumable:
 * once a person approves, resuming re-runs this task and the ones after it.
 */
final class ApprovalPendingException extends SandboxViolation implements \App\Domain\AI\Orchestration\AwaitsApproval
{
    public function __construct(public readonly string $approvalId, public readonly string $kind, string $summary)
    {
        parent::__construct(sprintf('Awaiting human approval [%s] (%s): %s', $approvalId, $kind, $summary));
    }
}
