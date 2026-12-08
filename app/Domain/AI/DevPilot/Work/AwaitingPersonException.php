<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\Orchestration\AwaitsApproval;

/**
 * The work model's pause: a requirement needs a person (answers to the analyst's questions, or a decision on the task
 * plan) before the run can go on. Like the sandbox's ApprovalPendingException it is never retried; the orchestrator
 * records the task as awaiting approval and `resume` re-runs it once the person has acted.
 *
 * The message keeps the format the console already reads: "Awaiting human approval [<kind>-<16 hex>] (<kind>): ...".
 * The hex is the dev_approvals id (or the requirement id for a clarification), so the screen can find the record.
 */
final class AwaitingPersonException extends SandboxViolation implements AwaitsApproval
{
    public function __construct(public readonly string $kind, public readonly int $recordId, string $summary)
    {
        parent::__construct(sprintf('Awaiting human approval [%s-%016x] (%s): %s', $kind, $recordId, $kind, mb_substr($summary, 0, 400)));
    }

    public static function clarification(int $requirementId, array $questions): self
    {
        return new self('clarification', $requirementId, 'Answer the analyst\'s question(s): ' . implode(' | ', array_map('strval', $questions)));
    }

    public static function planApproval(int $approvalId, string $reference): self
    {
        return new self('task_plan', $approvalId, "Approve the task plan for {$reference} before work is delegated.");
    }
}
