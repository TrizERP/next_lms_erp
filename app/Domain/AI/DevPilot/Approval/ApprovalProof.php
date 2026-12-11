<?php

namespace App\Domain\AI\DevPilot\Approval;

/**
 * Evidence that a person approved one exact thing. Handed out only by DevApprovalGate after it has read an approved
 * record, and checked again by whatever performs the action (file write, commit, push/PR), which recomputes the hash of
 * what it is about to do. A proof for different content is worthless.
 */
final class ApprovalProof
{
    private function __construct(
        public readonly string $kind,
        public readonly string $artifactHash,
        public readonly string $approvalId,
    ) {
    }

    /** @internal Issued by DevApprovalGate only. */
    public static function issue(string $kind, string $artifactHash, string $approvalId): self
    {
        return new self($kind, $artifactHash, $approvalId);
    }

    public function covers(string $kind, string $artifactHash): bool
    {
        return $this->kind === $kind && hash_equals($this->artifactHash, $artifactHash);
    }
}
