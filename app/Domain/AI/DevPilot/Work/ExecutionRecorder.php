<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;
use App\Models\AutonomousDev\DevExecutionRecord;
use App\Models\AutonomousDev\DevTask;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One row per agent attempt at a task, and the task's status kept in step with it. Output and errors are scrubbed of
 * anything credential-shaped before they are stored, because agents read files and command output.
 *
 * The orchestration engine reports progress through OrchestrationEventSink; the workflow (phase 4) translates those
 * events into the calls below. This class does not know about the engine.
 */
class ExecutionRecorder
{
    public function __construct(private readonly TaskGraphService $tasks, private readonly AssignmentService $assignments)
    {
    }

    /** @param array<string, mixed> $input */
    public function start(McpRequestContext $scope, int $taskId, array $input = [], ?string $runReference = null, ?string $workspaceKey = null): DevExecutionRecord
    {
        $task = $this->tasks->find($scope, $taskId);
        $assignment = $this->assignments->active($task);
        if ($assignment === null) {
            throw WorkException::conflict('Assign an agent to this task before running it.');
        }
        if ($task->status !== TaskStatus::Assigned->value) {
            throw WorkException::conflict("Only an assigned task can start; this one is {$task->status}.");
        }
        if ($task->requires_approval && $task->approval_status !== 'approved') {
            throw WorkException::conflict('This task needs an administrator\'s approval before it can run.');
        }

        return DB::transaction(function () use ($task, $assignment, $input, $runReference, $workspaceKey): DevExecutionRecord {
            $attempt = (int) DevExecutionRecord::where('task_id', $task->id)->max('attempt') + 1;
            $record = DevExecutionRecord::create([
                'sub_institute_id' => $task->sub_institute_id,
                'task_id' => $task->id,
                'assignment_id' => $assignment->id,
                'agent_key' => $assignment->agent_key,
                'run_reference' => $runReference,
                'attempt' => $attempt,
                'status' => 'running',
                'started_at' => now(),
                'input_hash' => hash('sha256', (string) json_encode($input)),
                'workspace_key' => $workspaceKey,
            ]);
            $task->forceFill(['attempts' => $attempt] + ($runReference !== null ? ['workflow_run_reference' => $runReference] : []))->save();
            $this->tasks->move($task, TaskStatus::Running);

            return $record;
        });
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $usage
     */
    public function complete(McpRequestContext $scope, int $recordId, array $output = [], array $usage = []): DevExecutionRecord
    {
        return $this->finish($scope, $recordId, 'completed', TaskStatus::Completed, ['output' => SecretScrubber::scrubArray($output), 'usage' => $usage]);
    }

    /** @param array<string, mixed> $output */
    public function fail(McpRequestContext $scope, int $recordId, string $errorCode, string $safeMessage, array $output = []): DevExecutionRecord
    {
        $columns = [
            'error_code' => mb_substr(preg_replace('/[^a-z0-9_.-]/i', '_', $errorCode) ?? 'error', 0, 60),
            'safe_error' => mb_substr(SecretScrubber::scrub($safeMessage), 0, 500),
        ];
        if ($output !== []) {
            $columns['output'] = SecretScrubber::scrubArray($output);
        }

        return $this->finish($scope, $recordId, 'failed', TaskStatus::Failed, $columns);
    }

    /** The agent stopped at an approval gate; the same attempt continues once a person decides. */
    public function awaitApproval(McpRequestContext $scope, int $recordId): DevExecutionRecord
    {
        $record = $this->record($scope, $recordId, ['running']);
        DB::transaction(function () use ($record): void {
            $record->forceFill(['status' => 'awaiting_approval'])->save();
            $this->tasks->move($record->task, TaskStatus::AwaitingApproval);
        });

        return $record;
    }

    /** A person rejected what the paused attempt wanted to do: the attempt ends and the task is blocked until someone replans it. */
    public function reject(McpRequestContext $scope, int $recordId, ?string $note = null): DevExecutionRecord
    {
        $record = $this->record($scope, $recordId, ['awaiting_approval']);

        return $this->finish($scope, $record->id, 'failed', TaskStatus::Blocked, [
            'error_code' => 'approval_rejected',
            'safe_error' => mb_substr(SecretScrubber::scrub('A person rejected this change' . ($note ? ': ' . $note : '.')), 0, 500),
        ]);
    }

    /** An approval was given: the paused attempt runs again. */
    public function resume(McpRequestContext $scope, int $recordId): DevExecutionRecord
    {
        $record = $this->record($scope, $recordId, ['awaiting_approval']);
        DB::transaction(function () use ($record): void {
            $record->forceFill(['status' => 'running'])->save();
            $this->tasks->move($record->task, TaskStatus::Running);
        });

        return $record;
    }

    /** @return Collection<int, DevExecutionRecord> */
    public function forTask(McpRequestContext $scope, int $taskId): Collection
    {
        $task = $this->tasks->find($scope, $taskId);

        return DevExecutionRecord::forInstitute($task->sub_institute_id)->where('task_id', $task->id)->orderByDesc('attempt')->limit(50)->get();
    }

    /** The latest unfinished attempt at a task, if any. */
    public function open(DevTask $task): ?DevExecutionRecord
    {
        return DevExecutionRecord::forInstitute($task->sub_institute_id)->where('task_id', $task->id)
            ->whereIn('status', ['running', 'awaiting_approval'])->latest('id')->first();
    }

    /** @param array<string, mixed> $columns */
    private function finish(McpRequestContext $scope, int $recordId, string $status, TaskStatus $taskStatus, array $columns): DevExecutionRecord
    {
        $record = $this->record($scope, $recordId, ['running', 'awaiting_approval']);
        DB::transaction(function () use ($record, $status, $taskStatus, $columns): void {
            $finished = now();
            $record->forceFill($columns + [
                'status' => $status,
                'finished_at' => $finished,
                'duration_ms' => $record->started_at ? max(0, (int) $record->started_at->diffInMilliseconds($finished, true)) : null,
            ])->save();
            $this->tasks->move($record->task, $taskStatus);
        });

        return $record->refresh();
    }

    /** @param array<int, string> $allowed */
    private function record(McpRequestContext $scope, int $recordId, array $allowed): DevExecutionRecord
    {
        $record = DevExecutionRecord::forInstitute($scope->selectedInstituteId)->find($recordId);
        if ($record === null) {
            throw WorkException::notFound('The execution record');
        }
        if (! in_array($record->status, $allowed, true)) {
            throw WorkException::conflict("This attempt is already {$record->status}.");
        }

        return $record;
    }
}
