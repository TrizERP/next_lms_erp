<?php

namespace App\Domain\AI\DevPilot\Approval;

use App\Domain\AI\DevPilot\Audit\DevAuditTrail;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Services\Mcp\McpRequestContext;

/**
 * The human's side: list what is waiting, and record approve/reject. Only the controller calls `decide()`, and only after
 * it has confirmed the caller is an administrator of this institute. Agents are never given this class.
 */
final class DevApprovalService
{
    /** @return array<int, array<string, mixed>> */
    public function list(SandboxWorkspace $workspace): array
    {
        $dir = $workspace->controlPath() . DIRECTORY_SEPARATOR . 'approvals';
        $out = [];
        foreach (is_dir($dir) ? (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: []) : [] as $file) {
            $record = json_decode((string) file_get_contents($file), true);
            if (is_array($record)) {
                $out[] = $record;
            }
        }
        usort($out, static fn ($a, $b) => strcmp((string) ($a['requested_at'] ?? ''), (string) ($b['requested_at'] ?? '')));

        return $out;
    }

    /** @return array<string, mixed> the updated record */
    public function decide(SandboxWorkspace $workspace, string $approvalId, bool $approve, McpRequestContext $scope, bool $callerIsAdministrator, ?string $note = null): array
    {
        if ($scope->isStudent || ! $callerIsAdministrator) {
            throw new SandboxViolation('Only an administrator can approve or reject autonomous development changes.');
        }
        if ($scope->selectedInstituteId !== $workspace->instituteId) {
            throw new SandboxViolation('This workspace belongs to another institute.');
        }

        // One decision at a time per workspace: the read-check-write below is not atomic on its own.
        $lock = fopen($workspace->controlPath() . DIRECTORY_SEPARATOR . 'approvals.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            return $this->decideLocked($workspace, $approvalId, $approve, $scope, $note);
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** @return array<string, mixed> */
    private function decideLocked(SandboxWorkspace $workspace, string $approvalId, bool $approve, McpRequestContext $scope, ?string $note): array
    {
        $gate = new DevApprovalGate($workspace->controlPath(), $workspace->audit());
        $file = $gate->file($approvalId);
        $record = $gate->read($file);
        if ($record === null) {
            throw new SandboxViolation('No such approval request.');
        }
        if (($record['status'] ?? '') !== 'pending') {
            throw new SandboxViolation('This request has already been decided.');
        }

        $record['status'] = $approve ? 'approved' : 'rejected';
        $record['decided_by'] = $scope->userId;
        $record['decided_at'] = gmdate('c');
        $record['note'] = $note !== null ? mb_substr($note, 0, 300) : null;
        $gate->write($file, $record);

        $workspace->audit()->record($approve ? 'dev_pilot.approval.approved' : 'dev_pilot.approval.rejected', [
            'id' => $approvalId, 'kind' => $record['kind'], 'decided_by' => $scope->userId,
        ]);

        return $record;
    }
}
