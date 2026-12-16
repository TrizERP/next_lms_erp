<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\Agents\DevelopmentManagerAgent;
use App\Domain\AI\DevPilot\Agents\RequirementAnalystAgent;
use App\Domain\AI\DevPilot\Approval\DevApprovalService;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Models\AutonomousDev\DevApproval;
use App\Models\AutonomousDev\DevExecutionRecord;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Services\Mcp\McpRequestContext;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Requirement-to-task: one requirement, from intake to its last task, as ONE orchestration run.
 *
 * The run opens with three planning steps: the Development Manager prepares the workspace (intake), the Requirement
 * Analyst plans the work (analyse), and the Development Manager turns the approved plan into tasks and assignments
 * (delegate). After that this class adds the tasks to the same run one at a time, most urgent first, as their
 * dependencies settle. One at a time on purpose: every task of a requirement works in the same sandbox, and the
 * orchestrator would otherwise run independent tasks of a wave in parallel.
 *
 * The orchestrator runs agents; the work model (tasks, assignments, execution records, approvals) is kept in step here:
 * an execution record is opened before a task's agent runs and settled from the run's outcome after it. A failing test
 * run or a review asking for changes fails its task even though the agent itself finished.
 *
 * The run stops, resumably, whenever it needs a person: clarification questions, the plan approval, a task marked for
 * approval, or a sandbox approval (a sensitive file, a commit, a pull request). Sandbox approvals are mirrored into
 * `dev_approvals`, which is where people decide them (`decide()` settles the sandbox record too). `advance()` continues
 * the same run after a decision, and also retries the tasks that failed in it.
 *
 * Only one call works on a requirement at a time (a cache lock), and one call runs for at most the policy's run timeout.
 */
final class RequirementToTaskWorkflow
{
    public const PRODUCT = 'autonomous_dev';

    public const MODULE = 'autonomous_development';

    /** The sandbox gate's approval kinds; each is mirrored into dev_approvals with the kind as its subject type. */
    public const SANDBOX_KINDS = ['file_change', 'commit', 'pull_request'];

    /** Upper bound on tasks one call adds, whatever the timeout; a requirement holds at most 100 tasks with 50 subtasks each. */
    private const MAX_TASKS_PER_CALL = 250;

    /** The message ApprovalPendingException and AwaitingPersonException both use. */
    private const WAIT = '/^Awaiting human approval \[([a-z_]+-[a-f0-9]{16})\] \(([a-z_]+)\): ?(.*)$/s';

    private const ENTRY = '/^dev_task_(\d+)_\d+$/';

    public function __construct(
        private readonly DevPilotPolicy $policy,
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationRunStore $store,
        private readonly RequirementService $requirements,
        private readonly TaskGraphService $tasks,
        private readonly AssignmentService $assignments,
        private readonly ExecutionRecorder $executions,
        private readonly WorkApprovalService $approvals,
        private readonly TaskInputBuilder $inputs,
        private readonly AgentDirectory $agents,
        private readonly DevApprovalService $sandboxApprovals,
    ) {
    }

    /**
     * The planning steps every run opens with. This is the graph the orchestration engine is given, so it is also the
     * contract the workflow publishes.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function planningTasks(): array
    {
        return [
            [
                'task_id' => 'intake', 'agent_key' => DevelopmentManagerAgent::key(), 'execution_mode' => 'sequential',
                'input' => ['mode' => 'intake'], 'max_retries' => 0,
                'reason' => 'Identify the project and repository and prepare the sandbox workspace.',
            ],
            [
                'task_id' => 'analyse', 'agent_key' => RequirementAnalystAgent::key(), 'execution_mode' => 'sequential',
                'depends_on' => ['intake'],
                'reason' => 'Write user stories, acceptance criteria, implementation steps and the task plan.',
            ],
            [
                'task_id' => 'delegate', 'agent_key' => DevelopmentManagerAgent::key(), 'execution_mode' => 'sequential',
                'depends_on' => ['analyse'], 'input' => ['mode' => 'delegate'], 'max_retries' => 0,
                'reason' => 'Once the plan is approved: create the tasks, set priorities and dependencies, assign agents.',
            ],
        ];
    }

    /**
     * Plan a requirement (again): open a new run and take it as far as it goes without a person. Allowed from draft,
     * needs_clarification, analysed and rejected; the requirement keeps its workspace across runs.
     *
     * @param  callable(string, array<string, mixed>): void|null  $onEvent
     * @return array{run: array<string, mixed>, progress: array<string, mixed>}
     */
    public function start(McpRequestContext $scope, int $requirementId, ?callable $onEvent = null): array
    {
        $this->ensureEnabled();

        return $this->locked($scope, $requirementId, function () use ($scope, $requirementId, $onEvent): array {
            $requirement = $this->requirements->find($scope, $requirementId);
            // A request killed mid-analysis (server restart, timeout) leaves the requirement 'analysing' for ever; after the
            // run's own time limit plus a margin nothing can still be working on it, so let it be started again.
            if ($requirement->status === RequirementStatus::Analysing->value
                && $requirement->updated_at !== null
                && $requirement->updated_at->lt(now()->subSeconds($this->policy->runTimeout() + 180))) {
                $requirement->forceFill(['status' => RequirementStatus::Draft->value])->save();
            }
            if (! RequirementStatus::from($requirement->status)->canStartAnalysis()) {
                throw WorkException::conflict("Requirement {$requirement->reference} is {$requirement->status}; continue its run instead of starting a new one.");
            }

            $workspace = $requirement->workspace_key ?: 'dp-' . bin2hex(random_bytes(8));
            $emit = $this->emitter($onEvent);
            $startedAt = microtime(true);
            try {
                $state = $this->orchestrator->open(
                    sprintf('Plan and deliver %s: %s', $requirement->reference, $requirement->title),
                    $scope,
                    ['product' => self::PRODUCT, 'tasks' => self::planningTasks(), 'input' => ['workspace' => $workspace, 'requirement_id' => $requirement->id]],
                    $emit
                );
            } catch (InvalidArgumentException $e) {
                // Unknown, unavailable or forbidden agent: the development agents are not registered for this institute or role.
                throw WorkException::conflict($e->getMessage());
            }
            $requirement->forceFill(['workflow_run_reference' => $state['run_reference'], 'workspace_key' => $workspace])->save();

            return $this->run($state, $scope, $requirement, $emit, $startedAt, 0);
        });
    }

    /**
     * Continue the requirement's run: re-run what paused or failed, then keep adding tasks until nothing more can run
     * without a person, the run's time is up, or the requirement is done.
     *
     * @param  callable(string, array<string, mixed>): void|null  $onEvent
     * @return array{run: array<string, mixed>, progress: array<string, mixed>}
     */
    public function advance(McpRequestContext $scope, int $requirementId, ?callable $onEvent = null): array
    {
        $this->ensureEnabled();

        return $this->locked($scope, $requirementId, function () use ($scope, $requirementId, $onEvent): array {
            $requirement = $this->requirements->find($scope, $requirementId);
            $reference = (string) $requirement->workflow_run_reference;
            if ($reference === '') {
                throw WorkException::conflict("Requirement {$requirement->reference} has no run yet; start it first.");
            }
            if (RequirementStatus::from($requirement->status)->isTerminal()) {
                throw WorkException::conflict("Requirement {$requirement->reference} is {$requirement->status}; there is nothing left to run.");
            }

            $emit = $this->emitter($onEvent);
            $startedAt = microtime(true);
            try {
                $state = $this->orchestrator->reopen($reference, $scope, $emit);
            } catch (InvalidArgumentException) {
                throw WorkException::conflict("The run {$reference} has no checkpoint to continue from; start the requirement again.");
            }
            if ($state === null) {
                // Every step of it finished, but its requirement still has work (a task approved since, say): reopen it anyway.
                $saved = $this->store->loadCheckpoint($reference, $scope->selectedInstituteId);
                [$state] = $this->store->prepareResume((array) $saved, $scope);
                $emit('orchestration.resumed', ['run_reference' => $reference, 'rerun' => [], 'resumes' => $state['resumes']]);
            }
            $this->supersede($state, $scope);
            $this->retryFailed($state, $scope, $requirement);

            return $this->run($state, $scope, $requirement, $emit, $startedAt, (int) ($state['duration_ms'] ?? 0));
        });
    }

    /**
     * Stop work on a requirement: the requirement and every task not yet finished are cancelled, and approvals still
     * waiting on it are rejected so nobody is asked to decide something that no longer matters. Refused while a call is
     * running on it. The requirement is cancelled first so that cancelling its last task cannot mark it done.
     */
    public function cancel(McpRequestContext $scope, int $requirementId): DevRequirement
    {
        return $this->locked($scope, $requirementId, function () use ($scope, $requirementId): DevRequirement {
            $requirement = $this->requirements->find($scope, $requirementId);
            if (RequirementStatus::from($requirement->status)->isTerminal()) {
                throw WorkException::conflict("Requirement {$requirement->reference} is already {$requirement->status}.");
            }

            DB::transaction(function () use ($requirement): void {
                $this->requirements->move($requirement, RequirementStatus::Cancelled);
                $open = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
                    ->whereNotIn('status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])->orderBy('id')->get();
                foreach ($open as $task) {
                    // A parent's cancellation already took its subtasks.
                    if (! TaskStatus::from($task->refresh()->status)->isTerminal()) {
                        $this->tasks->move($task, TaskStatus::Cancelled);
                    }
                }
                $taskIds = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->pluck('id')->all();
                DevApproval::forInstitute($requirement->sub_institute_id)->where('status', 'pending')
                    ->where(static function ($q) use ($requirement, $taskIds): void {
                        $q->where(static fn ($w) => $w->whereIn('subject_type', ['requirement', 'task_plan'])->where('subject_id', $requirement->id))
                            ->orWhere(static fn ($w) => $w->whereNotIn('subject_type', ['requirement', 'task_plan'])->whereIn('subject_id', $taskIds === [] ? [0] : $taskIds));
                    })
                    ->update(['status' => 'rejected', 'note' => 'Requirement cancelled.', 'decided_at' => now(), 'updated_at' => now()]);
            });

            return $requirement->refresh();
        });
    }

    /**
     * Decide an approval. For a mirrored sandbox approval the sandbox record is decided first, because that is what the
     * paused agent checks when it runs again; the database row follows.
     */
    public function decide(McpRequestContext $scope, int $approvalId, bool $approve, bool $isAdministrator, ?string $note = null): DevApproval
    {
        if (! $isAdministrator) {
            throw WorkException::forbidden('Only an administrator can decide on autonomous development approvals.');
        }
        $approval = $this->approvals->find($scope, $approvalId);
        if ($approval->status === 'pending' && $approval->external_reference && in_array($approval->subject_type, self::SANDBOX_KINDS, true)) {
            try {
                $workspace = SandboxWorkspace::open($this->policy, $scope->selectedInstituteId, (string) $approval->workspace_key);
                $this->sandboxApprovals->decide($workspace, (string) $approval->external_reference, $approve, $scope, $isAdministrator, $note);
            } catch (SandboxViolation $e) {
                throw WorkException::conflict($e->getMessage());
            }
        }

        return $this->approvals->decide($scope, $approvalId, $approve, $isAdministrator, $note);
    }

    /**
     * Where a requirement stands: its status, a phase a person can read, task counts, what waits for a person, what can
     * run next and what is stuck.
     *
     * @return array<string, mixed>
     */
    public function progress(McpRequestContext $scope, int $requirementId): array
    {
        $requirement = $this->requirements->find($scope, $requirementId);
        $tasks = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'reference', 'title', 'task_type', 'status', 'requires_approval', 'approval_status', 'blocked_reason', 'parent_task_id']);
        $ids = $tasks->pluck('id')->all();

        $pending = DevApproval::forInstitute($requirement->sub_institute_id)->where('status', 'pending')
            ->where(static function ($q) use ($requirement, $ids): void {
                $q->where(static fn ($w) => $w->whereIn('subject_type', ['requirement', 'task_plan'])->where('subject_id', $requirement->id))
                    ->orWhere(static fn ($w) => $w->whereNotIn('subject_type', ['requirement', 'task_plan'])->whereIn('subject_id', $ids === [] ? [0] : $ids));
            })
            ->orderBy('id')->get(['id', 'subject_type', 'subject_id', 'kind', 'summary', 'created_at']);

        $startable = $tasks->filter(fn (DevTask $t) => in_array($t->status, [TaskStatus::Ready->value, TaskStatus::Assigned->value], true) && ! $this->gated($t))
            ->pluck('reference')->values()->all();
        $stuck = $tasks->filter(static fn (DevTask $t) => in_array($t->status, [TaskStatus::Blocked->value, TaskStatus::Failed->value], true))
            ->map(static fn (DevTask $t) => ['reference' => $t->reference, 'title' => $t->title, 'status' => $t->status, 'reason' => $t->blocked_reason])
            ->values()->all();
        $working = $tasks->contains(static fn (DevTask $t) => in_array($t->status, [TaskStatus::Running->value, TaskStatus::AwaitingApproval->value], true));

        $phase = match (RequirementStatus::from($requirement->status)) {
            RequirementStatus::Draft => 'draft',
            RequirementStatus::Analysing => 'analysing',
            RequirementStatus::NeedsClarification => 'awaiting_clarification',
            RequirementStatus::Analysed => 'analysed',
            RequirementStatus::AwaitingApproval => 'awaiting_plan_approval',
            RequirementStatus::Rejected => 'plan_rejected',
            RequirementStatus::Approved, RequirementStatus::InProgress => match (true) {
                $pending->isNotEmpty() => 'awaiting_approval',
                $startable !== [] || $working => 'executing',
                $stuck !== [] => 'blocked',
                default => 'executing',
            },
            RequirementStatus::Done => 'done',
            RequirementStatus::Cancelled => 'cancelled',
        };

        return [
            'requirement' => [
                'id' => $requirement->id,
                'reference' => $requirement->reference,
                'title' => $requirement->title,
                'status' => $requirement->status,
                'workflow_run_reference' => $requirement->workflow_run_reference,
                'workspace_key' => $requirement->workspace_key,
            ],
            'phase' => $phase,
            'questions' => $requirement->status === RequirementStatus::NeedsClarification->value ? array_values((array) $requirement->clarification_questions) : [],
            'tasks' => ['total' => $tasks->count(), 'by_status' => $tasks->countBy('status')->all()],
            'pending_approvals' => $pending->map(static function (DevApproval $a): array {
                $row = $a->only(['id', 'subject_type', 'subject_id', 'kind', 'summary']);
                // The change itself, so the approver decides on the actual code and not on a one-line summary.
                $details = (array) ($a->details ?? []);
                $diff = '';
                foreach ((array) ($details['diffs'] ?? []) as $path => $text) {
                    $diff .= (string) $text . "\n";
                }
                if ($diff === '' && is_string($details['diff'] ?? null)) {
                    $diff = $details['diff'];
                }
                if ($diff !== '') {
                    $row['diff'] = mb_substr($diff, 0, 30000);
                }

                return $row;
            })->all(),
            'startable' => $startable,
            'stuck' => $stuck,
        ];
    }

    // --- the run loop ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $state
     * @return array{run: array<string, mixed>, progress: array<string, mixed>}
     */
    private function run(array $state, McpRequestContext $scope, DevRequirement $requirement, callable $emit, float $startedAt, int $carriedMs): array
    {
        @set_time_limit($this->policy->runTimeout() + 60);
        $deadline = time() + $this->policy->runTimeout();

        // Whatever the run already holds: the planning steps, or the steps reopened above.
        $this->orchestrator->execute($state, $scope, $emit, max(1, $deadline - time()));
        $this->reconcile($state, $scope, $emit);

        for ($added = 0; $added < self::MAX_TASKS_PER_CALL && $this->planned($state) && time() < $deadline; $added++) {
            $entry = $this->launchNext($state, $scope, $requirement->refresh(), $emit);
            if ($entry === null) {
                break;
            }
            $this->store->addTasks($state, [$entry], $scope);
            $this->orchestrator->execute($state, $scope, $emit, max(1, $deadline - time()));
            $this->reconcile($state, $scope, $emit);
        }

        $final = $this->orchestrator->finalize($state, $scope, $emit, $startedAt);
        $final['duration_ms'] = $carriedMs + (int) ($final['duration_ms'] ?? 0);

        return ['run' => self::summarise($final), 'progress' => $this->progress($scope, $requirement->id)];
    }

    /** @param array<string, mixed> $state */
    private function planned(array $state): bool
    {
        return ($state['tasks']['delegate']['status'] ?? null) === 'completed';
    }

    /**
     * Pick the next task to run, open its execution record and return the orchestrator task for it; null when nothing
     * can run now. A paused attempt whose approval has been decided comes first, then ready work by priority.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>|null
     */
    private function launchNext(array &$state, McpRequestContext $scope, DevRequirement $requirement, callable $emit): ?array
    {
        if (! in_array($requirement->status, [RequirementStatus::Approved->value, RequirementStatus::InProgress->value], true)) {
            return null;
        }
        foreach ($state['tasks'] as $entry) {
            if (($entry['origin'] ?? '') === 'dev_fix' && ($entry['status'] ?? '') === 'awaiting_approval') {
                return null;
            }
        }
        $workspace = (string) $requirement->workspace_key;
        $this->syncSandboxDecisions($scope, $requirement);

        $paused = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->where('status', TaskStatus::AwaitingApproval->value)->orderBy('id')->get();
        foreach ($paused as $task) {
            $record = $this->executions->open($task);
            if ($record === null || $record->status !== 'awaiting_approval') {
                continue;
            }
            $approval = $this->blockingApproval($task);
            // No row means the request could not be mirrored (see the run log): waiting is safe, re-running it is not,
            // because it would only pause again, in a loop.
            if ($approval === null || $approval->status === 'pending') {
                continue;
            }
            if ($approval->status === 'rejected') {
                $this->executions->reject($scope, $record->id, $approval->note);
                $task->refresh()->forceFill(['blocked_reason' => mb_substr('A person rejected the ' . str_replace('_', ' ', $approval->kind) . ($approval->note ? ': ' . $approval->note : '.'), 0, 300)])->save();
                $this->note($state, $emit, 'warning', 'dev.task.rejected', "{$task->reference} was rejected by a person and is blocked.", $task);

                continue;
            }
            try {
                $input = $this->inputs->build($task->refresh(), $workspace);
            } catch (WorkException $e) {
                $this->executions->fail($scope, $record->id, 'input_unavailable', $e->getMessage());

                continue;
            }
            $this->executions->resume($scope, $record->id);

            return $this->entry($state, $task, $record->agent_key, $input, $emit);
        }

        $this->tasks->refreshReadiness($requirement);
        $candidates = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Assigned->value])
            ->orderByDesc('priority_score')->orderBy('priority')->orderBy('sort_order')->orderBy('id')->get();
        foreach ($candidates as $task) {
            if ($this->gated($task)) {
                if ($task->approval_status === 'rejected') {
                    $this->park($state, $emit, $task, 'A person rejected this task.');
                }

                continue;   // waits for its approval
            }
            try {
                $input = $this->inputs->build($task, $workspace);
                $current = $this->assignments->active($task);
                $assignment = $this->assignments->assign($scope, $task->id, $current?->agent_key, 'dev_manager', 'Picked up by the requirement-to-task workflow.');
                $this->executions->start($scope, $task->id, $input, (string) $state['run_reference'], $workspace);
            } catch (WorkException $e) {
                // It cannot run as it stands (no files named, nothing to integrate, agent not registered...): park it with the reason.
                $this->park($state, $emit, $task->refresh(), $e->getMessage());

                continue;
            }

            return $this->entry($state, $task, $assignment->agent_key, $input, $emit);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function entry(array &$state, DevTask $task, string $agentKey, array $input, callable $emit): array
    {
        $descriptor = $this->agents->find($agentKey, $task->sub_institute_id);
        $id = sprintf('dev_task_%d_%d', $task->id, count($state['tasks']) + 1);
        $this->note($state, $emit, 'info', 'dev.task.launched', "{$task->reference} goes to {$agentKey}.", $task, ['orchestration_task_id' => $id]);

        return [
            'task_id' => $id,
            'agent_key' => $agentKey,
            'agent_name' => $descriptor?->name ?? $agentKey,
            'product' => self::PRODUCT,
            'module' => self::MODULE,
            'execution_mode' => 'sequential',
            'depends_on' => [],
            'input' => $input,
            // Integration commits and pushes: never repeated automatically.
            'max_retries' => $task->task_type === TaskType::Integration->value ? 0 : null,
            'origin' => 'dev_task',
            'reason' => mb_substr("{$task->reference}: {$task->title}", 0, 240),
        ];
    }

    /**
     * Settle the execution record of every task the orchestrator has finished with since the last call.
     *
     * @param  array<string, mixed>  $state
     */
    private function reconcile(array &$state, McpRequestContext $scope, callable $emit): void
    {
        foreach ($state['tasks'] as $tid => $entry) {
            if (! empty($entry['dev_reconciled']) || ! in_array($entry['status'], OrchestrationRunStore::TERMINAL, true)) {
                continue;
            }
            if (($entry['origin'] ?? '') === 'dev_fix') {
                if ($entry['status'] === 'completed') {
                    $this->store->appendLog($state, 'info', 'dev.task.fixed', (string) ($entry['summary'] ?? 'Error fixing finished.'), ['task_id' => $tid]);
                    $this->store->updateTask($state, (string) $tid, ['dev_reconciled' => true], $scope);
                } elseif ($entry['status'] !== 'awaiting_approval') {
                    $this->store->appendLog($state, 'warning', 'dev.task.fix_skipped', (string) ($entry['error'] ?? $entry['summary'] ?? 'Error fixing did not complete.'), ['task_id' => $tid]);
                    $this->store->updateTask($state, (string) $tid, ['status' => 'skipped', 'dev_reconciled' => true], $scope);
                }
                continue;
            }
            if (($entry['origin'] ?? '') !== 'dev_task') {
                continue;
            }
            $task = $this->taskOf($scope, (string) $tid);
            $record = $task !== null ? $this->executions->open($task) : null;
            if ($task !== null && $record !== null) {
                try {
                    $this->settle($state, $scope, $emit, $task, $record, $entry);
                } catch (WorkException $e) {
                    // Someone changed the task meanwhile (cancelled it, say); the run log keeps the mismatch.
                    $this->store->appendLog($state, 'warning', 'dev.task.unsettled', $e->getMessage(), ['task_id' => $tid]);
                }
            }
            $this->store->updateTask($state, (string) $tid, ['dev_reconciled' => true], $scope);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $entry
     */
    private function settle(array &$state, McpRequestContext $scope, callable $emit, DevTask $task, DevExecutionRecord $record, array $entry): void
    {
        $status = (string) $entry['status'];
        $error = (string) ($entry['error'] ?? $entry['summary'] ?? '');

        if ($status === 'completed') {
            $result = (array) ($entry['result'] ?? []);
            $verdict = self::verdict($record->agent_key, $result);
            if ($verdict !== null) {
                $this->executions->fail($scope, $record->id, $verdict[0], $verdict[1], $result);
                $this->note($state, $emit, 'warning', 'dev.task.failed', "{$task->reference}: {$verdict[1]}", $task);

                return;
            }
            $this->executions->complete($scope, $record->id, $result, (array) ($entry['counters'] ?? []));
            $this->note($state, $emit, 'info', 'dev.task.completed', "{$task->reference} completed.", $task);

            return;
        }

        if ($status === 'awaiting_approval') {
            $this->executions->awaitApproval($scope, $record->id);
            $approval = $this->mirror($task, $record, $error);
            $this->note($state, $emit, 'info', 'dev.task.awaiting_approval', "{$task->reference} waits for a person.", $task,
                $approval !== null ? ['approval_id' => $approval->id] : []);

            return;
        }

        $this->executions->fail($scope, $record->id, $status, $error !== '' ? $error : "The agent run ended {$status}.");
        $this->note($state, $emit, 'warning', 'dev.task.failed', "{$task->reference} {$status}.", $task);
    }

    /**
     * An agent that finished can still have failed its task: tests that do not pass, or a review that asks for changes.
     *
     * @param  array<string, mixed>  $result
     * @return array{0: string, 1: string}|null
     */
    public static function verdict(string $agentKey, array $result): ?array
    {
        if ($agentKey === 'dev_testing' && ($result['passed'] ?? null) !== true) {
            return ['tests_failed', 'The tests did not pass' . (isset($result['summary']) ? ': ' . mb_substr((string) $result['summary'], 0, 300) : '.')];
        }
        if ($agentKey === 'dev_code_review' && ($result['verdict'] ?? null) !== 'approve') {
            return ['changes_requested', 'The review asked for changes' . (isset($result['summary']) ? ': ' . mb_substr((string) $result['summary'], 0, 300) : '.')];
        }

        return null;
    }

    /**
     * Copy a sandbox approval request into dev_approvals, so it is listed and decided with the others. Our own pauses
     * (clarification, plan approval) already have their rows and are not mirrored.
     */
    private function mirror(DevTask $task, DevExecutionRecord $record, string $message): ?DevApproval
    {
        if (preg_match(self::WAIT, $message, $m) !== 1 || ! in_array($m[2], self::SANDBOX_KINDS, true)) {
            return null;
        }
        [, $sandboxId, $kind, $summary] = $m;
        $sandbox = $this->sandboxRecord($task->sub_institute_id, (string) $record->workspace_key, $sandboxId);

        return $this->approvals->request(
            $task->sub_institute_id, $kind, $task->id, $kind,
            (string) ($sandbox['summary'] ?? ($summary !== '' ? $summary : "Approve the {$kind} of {$task->reference}.")),
            (array) ($sandbox['details'] ?? []),
            $record->agent_key,
            isset($sandbox['artifact_hash']) ? (string) $sandbox['artifact_hash'] : null,
            $sandboxId,
            $record->workspace_key,
        );
    }

    /**
     * A sandbox approval decided outside dev_approvals (the original Dev Pilot console) is copied back, so the task it
     * paused is not left waiting on a row nobody will decide.
     */
    private function syncSandboxDecisions(McpRequestContext $scope, DevRequirement $requirement): void
    {
        $taskIds = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->where('status', TaskStatus::AwaitingApproval->value)->pluck('id');
        if ($taskIds->isEmpty()) {
            return;
        }
        $pending = DevApproval::forInstitute($requirement->sub_institute_id)->where('status', 'pending')
            ->whereIn('subject_type', self::SANDBOX_KINDS)->whereIn('subject_id', $taskIds)->whereNotNull('external_reference')->get();
        foreach ($pending as $approval) {
            $sandbox = $this->sandboxRecord($approval->sub_institute_id, (string) $approval->workspace_key, (string) $approval->external_reference);
            $decided = (string) ($sandbox['status'] ?? 'pending');
            if (in_array($decided, ['approved', 'rejected'], true)) {
                $approval->forceFill([
                    'status' => $decided,
                    'decided_by' => isset($sandbox['decided_by']) ? (int) $sandbox['decided_by'] : null,
                    'decided_at' => now(),
                    'note' => isset($sandbox['note']) ? mb_substr((string) $sandbox['note'], 0, 300) : null,
                ])->save();
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function sandboxRecord(int $instituteId, string $workspaceKey, string $approvalId): ?array
    {
        try {
            $workspace = SandboxWorkspace::open($this->policy, $instituteId, $workspaceKey);
        } catch (SandboxViolation) {
            return null;
        }
        foreach ($this->sandboxApprovals->list($workspace) as $record) {
            if (($record['id'] ?? null) === $approvalId) {
                return $record;
            }
        }

        return null;
    }

    /** The latest sandbox approval a paused task asked for. */
    private function blockingApproval(DevTask $task): ?DevApproval
    {
        return DevApproval::forInstitute($task->sub_institute_id)->whereIn('subject_type', self::SANDBOX_KINDS)
            ->where('subject_id', $task->id)->latest('id')->first();
    }

    /**
     * After a reopen, task steps of the earlier pass are pending again. They are not re-run as they are: the task is
     * brought back to a state `launchNext()` picks up (an attempt cut short is failed, a failed task is made ready to
     * retry) and the old step is closed as superseded.
     *
     * @param  array<string, mixed>  $state
     */
    private function supersede(array &$state, McpRequestContext $scope): void
    {
        foreach ($state['tasks'] as $tid => $entry) {
            if (! in_array($entry['origin'] ?? '', ['dev_task', 'dev_fix'], true) || $entry['status'] !== 'pending') {
                continue;
            }
            $task = $this->taskOf($scope, (string) $tid);
            if ($task !== null) {
                try {
                    $record = $this->executions->open($task);
                    if ($record !== null && $record->status === 'running') {
                        $this->executions->fail($scope, $record->id, 'interrupted', 'The run stopped before this attempt finished.');
                    }
                    if ($task->refresh()->status === TaskStatus::Failed->value) {
                        $this->tasks->move($task, TaskStatus::Ready);
                    }
                } catch (WorkException $e) {
                    $this->store->appendLog($state, 'warning', 'dev.task.unsettled', $e->getMessage(), ['task_id' => $tid]);
                }
            }
            $this->store->updateTask($state, (string) $tid, [
                'status' => 'skipped',
                'summary' => 'Superseded: the workflow picks this task up again.',
                'dev_reconciled' => true,
                'finished_at' => now()->toIso8601String(),
            ], $scope);
        }
    }

    /**
     * A task that failed (tests that do not pass, a review asking for changes, an agent error) is tried again when a person
     * advances the requirement. Only here, once per call: inside a call a failure must not be retried in a loop. The
     * orchestrator counts such a step as completed when the agent itself finished, so it cannot be left to a rerun.
     *
     * @param  array<string, mixed>  $state
     */
    private function retryFailed(array &$state, McpRequestContext $scope, DevRequirement $requirement): void
    {
        $failed = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->where('status', TaskStatus::Failed->value)->orderBy('id')->get();
        foreach ($failed as $task) {
            if ($task->task_type === TaskType::Testing->value) {
                $this->queueFixForFailedTests($state, $scope, $requirement, $task);
            }
            $this->tasks->move($task, TaskStatus::Ready);
            $this->store->appendLog($state, 'info', 'dev.task.retry', "{$task->reference} is tried again.", ['dev_task_id' => $task->id]);
        }
    }

    /**
     * When a testing task failed because tests or TypeScript checks failed, run the error-fixing agent in the same
     * sandbox before re-running the tests; otherwise retrying tests on unchanged code would fail identically forever.
     *
     * @param  array<string, mixed>  $state
     */
    private function queueFixForFailedTests(array &$state, McpRequestContext $scope, DevRequirement $requirement, DevTask $task): void
    {
        $latest = DevExecutionRecord::forInstitute($requirement->sub_institute_id)
            ->where('task_id', $task->id)->latest('id')->first();
        if ($latest === null || $latest->error_code !== 'tests_failed') {
            return;
        }
        $descriptor = $this->agents->find('dev_error_fixing', $requirement->sub_institute_id);
        if ($descriptor === null) {
            return;
        }
        $testResult = is_array($latest->output) && $latest->output !== []
            ? $latest->output
            : [
                'passed' => false,
                'command' => $requirement->repository?->test_command ?: $this->policy->testCommand(),
                'output' => (string) ($latest->safe_error ?? ''),
            ];
        $this->store->addTasks($state, [[
            'task_id' => sprintf('dev_fix_%d_%d', $task->id, count($state['tasks']) + 1),
            'agent_key' => 'dev_error_fixing',
            'agent_name' => $descriptor->name,
            'product' => self::PRODUCT,
            'module' => self::MODULE,
            'execution_mode' => 'sequential',
            'depends_on' => [],
            'input' => [
                'workspace' => (string) $requirement->workspace_key,
                'requirement' => TaskInputBuilder::requirementText($requirement),
                'requirement_id' => $requirement->id,
                'task_id' => $task->id,
                'task_reference' => $task->reference,
                'test_result' => $testResult,
            ],
            'max_retries' => 0,
            'origin' => 'dev_fix',
            'reason' => mb_substr("Fix test/compile failures before retrying {$task->reference}", 0, 240),
        ]], $scope);
    }

    // --- helpers -----------------------------------------------------------------------------------------------------

    private function gated(DevTask $task): bool
    {
        return (bool) $task->requires_approval && $task->approval_status !== 'approved';
    }

    /** @param array<string, mixed> $state */
    private function park(array &$state, callable $emit, DevTask $task, string $reason): void
    {
        if (! TaskStatus::from($task->status)->canMoveTo(TaskStatus::Blocked)) {
            return;
        }
        $this->tasks->move($task, TaskStatus::Blocked);
        $task->forceFill(['blocked_reason' => mb_substr($reason, 0, 300)])->save();
        $this->note($state, $emit, 'warning', 'dev.task.blocked', "{$task->reference} is blocked: {$reason}", $task);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $extra
     */
    private function note(array &$state, callable $emit, string $level, string $event, string $message, DevTask $task, array $extra = []): void
    {
        $meta = ['dev_task_id' => $task->id, 'reference' => $task->reference] + $extra;
        $this->store->appendLog($state, $level, $event, $message, $meta);
        $emit($event, $meta + ['message' => $message]);
    }

    private function taskOf(McpRequestContext $scope, string $orchestrationTaskId): ?DevTask
    {
        if (preg_match(self::ENTRY, $orchestrationTaskId, $m) !== 1) {
            return null;
        }

        return DevTask::forInstitute($scope->selectedInstituteId)->find((int) $m[1]);
    }

    private function ensureEnabled(): void
    {
        if (! $this->policy->enabled()) {
            throw WorkException::forbidden('Autonomous development is turned off for this environment.');
        }
    }

    /**
     * One call per requirement at a time: two would run agents in the same sandbox.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function locked(McpRequestContext $scope, int $requirementId, Closure $work): mixed
    {
        $lock = Cache::lock("dev-pilot:requirement:{$scope->selectedInstituteId}:{$requirementId}", $this->policy->runTimeout() + 300);
        if (! $lock->get()) {
            throw WorkException::conflict('This requirement is already being worked on; try again when that finishes.');
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /** @return callable(string, array<string, mixed>): void */
    private function emitter(?callable $onEvent): callable
    {
        return static function (string $event, array $payload) use ($onEvent): void {
            if ($onEvent !== null) {
                $onEvent($event, $payload);
            }
        };
    }

    /**
     * The run as a caller needs it: status, summary and each step's outcome, without agent results (those are in the
     * execution records, scrubbed).
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private static function summarise(array $state): array
    {
        return [
            'run_reference' => $state['run_reference'],
            'status' => $state['status'],
            'summary' => $state['summary'],
            'duration_ms' => $state['duration_ms'],
            'resumes' => (int) ($state['resumes'] ?? 0),
            'steps' => array_values(array_map(static fn (array $t) => [
                'task_id' => $t['task_id'],
                'agent_key' => $t['agent_key'],
                'status' => $t['status'],
                'summary' => $t['summary'],
                'error' => $t['error'],
            ], $state['tasks'])),
        ];
    }
}
