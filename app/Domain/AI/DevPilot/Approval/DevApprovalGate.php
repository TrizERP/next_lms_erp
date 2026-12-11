<?php

namespace App\Domain\AI\DevPilot\Approval;

use App\Domain\AI\DevPilot\Audit\DevAuditTrail;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;

/**
 * The agents' side of human approval: they can ASK, and they can check whether a person has said yes to exactly this.
 * They cannot say yes. Approvals are files in the workspace's control directory, which no agent-facing API can write;
 * `DevApprovalService::decide()` (a controller action behind administrator authorization) is the only writer of a decision.
 */
final class DevApprovalGate
{
    public function __construct(private readonly string $controlPath, private readonly DevAuditTrail $audit)
    {
    }

    /**
     * @param  array<string, mixed>  $details  what the person needs to see to decide (paths, a diff, a title...)
     */
    public function require(string $kind, string $artifactHash, string $summary, array $details = []): ApprovalProof
    {
        $id = $kind . '-' . substr($artifactHash, 0, 16);
        $file = $this->file($id);
        $record = $this->read($file);

        if ($record === null) {
            $record = [
                'id' => $id,
                'kind' => $kind,
                'artifact_hash' => $artifactHash,
                'summary' => SecretScrubber::scrub($summary),
                'details' => SecretScrubber::scrubArray($details),
                'status' => 'pending',
                'requested_at' => gmdate('c'),
                'decided_by' => null,
                'decided_at' => null,
                'note' => null,
            ];
            $this->write($file, $record);
            $this->audit->record('dev_pilot.approval.requested', ['id' => $id, 'kind' => $kind, 'summary' => $summary]);
        }

        // The record must be for this exact artifact; a hand-edited or swapped file is not an approval.
        if (! hash_equals((string) ($record['artifact_hash'] ?? ''), $artifactHash)) {
            throw new SandboxViolation("Approval record {$id} does not match the requested change.");
        }

        return match ($record['status'] ?? 'pending') {
            'approved' => $this->granted($record),
            'rejected' => throw new SandboxViolation(sprintf('A person rejected this %s [%s]%s.', $kind, $id, ! empty($record['note']) ? ': ' . $record['note'] : '')),
            default => throw new ApprovalPendingException($id, $kind, (string) $record['summary']),
        };
    }

    /** @param array<string, mixed> $record */
    private function granted(array $record): ApprovalProof
    {
        $this->audit->record('dev_pilot.approval.used', ['id' => $record['id'], 'kind' => $record['kind'], 'approved_by' => $record['decided_by'] ?? null]);

        return ApprovalProof::issue((string) $record['kind'], (string) $record['artifact_hash'], (string) $record['id']);
    }

    public function file(string $id): string
    {
        if (preg_match('/^[a-z_]+-[a-f0-9]{16}$/', $id) !== 1) {
            throw new SandboxViolation('Invalid approval id.');
        }
        $dir = $this->controlPath . DIRECTORY_SEPARATOR . 'approvals';
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir . DIRECTORY_SEPARATOR . $id . '.json';
    }

    /** @return array<string, mixed>|null */
    public function read(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $record */
    public function write(string $file, array $record): void
    {
        file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}
