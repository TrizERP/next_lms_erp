<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Models\AutonomousDev\DevApproval;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Approvals for the work model, in the database, so "what is waiting for a person" is one query.
 *
 * Subjects: `requirement` and `task_plan` (both point at a requirement: approving lets its tasks start), `task`
 * (one task before it runs), and `file_change` / `commit` / `pull_request` (mirrors of the sandbox gate, which stays
 * the check that actually stops the agent; `external_reference` holds the sandbox approval id).
 */
class WorkApprovalService
{
    public const SUBJECTS = ['requirement', 'task_plan', 'task', 'file_change', 'commit', 'pull_request'];

    public function __construct(private readonly RequirementService $requirements, private readonly TaskGraphService $tasks)
    {
    }

    /**
     * Ask for a decision. Asking again for the same subject, kind and artifact returns the pending request instead of
     * creating a second one.
     *
     * @param  array<string, mixed>  $details
     */
    public function request(
        int $subInstituteId,
        string $subjectType,
        int $subjectId,
        string $kind,
        string $summary,
        array $details = [],
        ?string $requestedByAgent = null,
        ?string $artifactHash = null,
        ?string $externalReference = null,
        ?string $workspaceKey = null,
    ): DevApproval {
        if (! in_array($subjectType, self::SUBJECTS, true)) {
            throw WorkException::invalid("Unknown approval subject {$subjectType}.");
        }
        $this->subject($subInstituteId, $subjectType, $subjectId);

        return DB::transaction(function () use ($subInstituteId, $subjectType, $subjectId, $kind, $summary, $details, $requestedByAgent, $artifactHash, $externalReference, $workspaceKey): DevApproval {
            $existing = DevApproval::forInstitute($subInstituteId)->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->where('kind', $kind)->where('status', 'pending')
                ->when($artifactHash !== null, static fn ($q) => $q->where('artifact_hash', $artifactHash))
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            $approval = DevApproval::create([
                'sub_institute_id' => $subInstituteId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'kind' => mb_substr($kind, 0, 32),
                'status' => 'pending',
                'summary' => mb_substr(trim($summary), 0, 500),
                'details' => \App\Domain\AI\DevPilot\Sandbox\SecretScrubber::scrubArray($details),
                'requested_by_agent' => $requestedByAgent,
                'artifact_hash' => $artifactHash,
                'external_reference' => $externalReference,
                'workspace_key' => $workspaceKey,
            ]);

            if ($subjectType === 'task') {
                DevTask::whereKey($subjectId)->update(['approval_status' => 'pending', 'updated_at' => now()]);
            } elseif (in_array($subjectType, ['requirement', 'task_plan'], true)) {
                $this->requirements->move(DevRequirement::findOrFail($subjectId), RequirementStatus::AwaitingApproval);
            }

            return $approval;
        });
    }

    /** Record a person's decision. Administrators only; a decision is final. */
    public function decide(McpRequestContext $scope, int $approvalId, bool $approve, bool $isAdministrator, ?string $note = null): DevApproval
    {
        if (! $isAdministrator) {
            throw WorkException::forbidden('Only an administrator can decide on autonomous development approvals.');
        }
        $approval = $this->find($scope, $approvalId);
        if ($approval->status !== 'pending') {
            throw WorkException::conflict("This approval was already {$approval->status}.");
        }

        DB::transaction(function () use ($scope, $approval, $approve, $note): void {
            // Re-read under a row lock: two administrators deciding at once must not both win (approve then reject).
            $current = DevApproval::whereKey($approval->getKey())->lockForUpdate()->first();
            if ($current === null || $current->status !== 'pending') {
                throw WorkException::conflict('This approval was already ' . ($current->status ?? 'decided') . '.');
            }
            $approval->forceFill([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $scope->userId,
                'decided_at' => now(),
                'note' => $note === null ? null : mb_substr(trim($note), 0, 300),
            ])->save();

            if ($approval->subject_type === 'task') {
                DevTask::whereKey($approval->subject_id)->update(['approval_status' => $approval->status, 'updated_at' => now()]);
            } elseif (in_array($approval->subject_type, ['requirement', 'task_plan'], true)) {
                $requirement = DevRequirement::findOrFail($approval->subject_id);
                $this->requirements->move($requirement, $approve ? RequirementStatus::Approved : RequirementStatus::Rejected);
                if ($approve) {
                    $this->tasks->refreshReadiness($requirement);
                }
            }
        });

        return $approval->refresh();
    }

    public function find(McpRequestContext $scope, int $approvalId): DevApproval
    {
        $approval = DevApproval::forInstitute($scope->selectedInstituteId)->find($approvalId);
        if ($approval === null) {
            throw WorkException::notFound('The approval');
        }

        return $approval;
    }

    /** @param array{status?: string|null, subject_type?: string|null} $filters */
    public function list(McpRequestContext $scope, array $filters = [], int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $q = DevApproval::forInstitute($scope->selectedInstituteId)->orderByDesc('id');
        foreach (['status', 'subject_type'] as $col) {
            if (! empty($filters[$col])) {
                $q->where($col, (string) $filters[$col]);
            }
        }

        return $q->paginate(max(1, min(100, $perPage)), ['*'], 'page', max(1, $page));
    }

    /** The subject must exist in the same institute; nothing can be approved across tenants. */
    private function subject(int $subInstituteId, string $type, int $id): void
    {
        $exists = match ($type) {
            'requirement', 'task_plan' => DevRequirement::forInstitute($subInstituteId)->whereKey($id)->exists(),
            default => DevTask::forInstitute($subInstituteId)->whereKey($id)->exists(),
        };
        if (! $exists) {
            throw WorkException::notFound('The approval subject');
        }
    }
}
