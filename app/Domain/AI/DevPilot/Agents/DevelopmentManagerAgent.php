<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\DevPilot\Sandbox\PathGuard;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\AssignmentService;
use App\Domain\AI\DevPilot\Work\AwaitingPersonException;
use App\Domain\AI\DevPilot\Work\PriorityScorer;
use App\Domain\AI\DevPilot\Work\RequirementService;
use App\Domain\AI\DevPilot\Work\RequirementStatus;
use App\Domain\AI\DevPilot\Work\SeedPathGuard;
use App\Domain\AI\DevPilot\Work\TaskGraphService;
use App\Domain\AI\DevPilot\Work\TaskStatus;
use App\Domain\AI\DevPilot\Work\WorkApprovalService;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Domain\AI\Support\AiAuditLogger;
use App\Models\AutonomousDev\DevApproval;
use App\Models\AutonomousDev\DevRepository;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Models\AutonomousDev\DevUserStory;
use Closure;

/**
 * Development Manager. Coordinates one requirement; it never writes code. Three modes, chosen by `input.mode`:
 *
 *  - intake:   resolve the requirement's project and repository (within the caller's institute), check they can be
 *              worked on, and prepare the sandbox workspace from the repository's seed;
 *  - delegate: once the analysed plan is approved (it asks for that approval itself and pauses), create the tasks,
 *              score their priority, keep the dependency graph, assign each task to its development agent, and ask
 *              for approval of tasks that touch sensitive files;
 *  - status:   report where the requirement and its tasks stand.
 *
 * It makes no model calls: priorities and delegation follow fixed rules (PriorityScorer, TaskType's role map), so the
 * same plan is always delegated the same way and every decision can be explained.
 */
final class DevelopmentManagerAgent extends AbstractDevAgent
{
    public function __construct(
        DevPilotPolicy $policy,
        DevModel $model,
        private readonly RequirementService $requirements,
        private readonly TaskGraphService $graph,
        private readonly AssignmentService $assignments,
        private readonly WorkApprovalService $approvals,
        ?AiAuditLogger $auditLogger = null,
    ) {
        parent::__construct($policy, $model, $auditLogger);
    }

    public static function key(): string
    {
        return 'dev_manager';
    }

    /** Intake prepares the workspace (from the repository seed) when it does not exist yet; other modes only open it. */
    protected function workspace(AgentContext $context, int $instituteId, ?Closure $mirror): SandboxWorkspace
    {
        $key = (string) ($context->input['workspace'] ?? '');
        if (($context->input['mode'] ?? '') !== 'intake') {
            return parent::workspace($context, $instituteId, $mirror);
        }
        try {
            return SandboxWorkspace::open($this->policy, $instituteId, $key, $mirror);
        } catch (SandboxViolation) {
            // Not there yet: create it below.
        }
        try {
            $repository = $this->repository($this->loadRequirement($context));
            $seed = (new SeedPathGuard($this->policy))->resolve((string) $repository->seed_path);
        } catch (WorkException $e) {
            throw new SandboxViolation($e->getMessage());
        }

        return SandboxWorkspace::create($this->policy, $instituteId, $key, $seed, $mirror);
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        try {
            return match ($context->input['mode'] ?? null) {
                'intake' => $this->intake($context, $workspace),
                'delegate' => $this->delegate($context),
                'status' => $this->status($context),
                default => throw new SandboxViolation('The Development Manager needs a mode: intake, delegate or status.'),
            };
        } catch (WorkException $e) {
            throw new SandboxViolation($e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function intake(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->loadRequirement($context);
        $repository = $this->repository($requirement);
        $project = $requirement->project;
        if ($requirement->repository_id === null) {
            $requirement->forceFill(['repository_id' => $repository->id])->save();
        }

        return [
            'summary' => sprintf('%s in %s / %s: workspace ready with %d file(s).', $requirement->reference, $project->name, $repository->name, count($workspace->tree())),
            'workspace' => $workspace->runKey,
            'requirement' => ['id' => $requirement->id, 'reference' => $requirement->reference, 'title' => $requirement->title,
                'type' => $requirement->type, 'priority' => $requirement->priority, 'status' => $requirement->status],
            'project' => ['id' => $project->id, 'key' => $project->project_key, 'name' => $project->name],
            'repository' => ['id' => $repository->id, 'name' => $repository->name, 'provider' => $repository->provider,
                'default_branch' => $repository->default_branch, 'stack' => $repository->stack ?? []],
            'files' => count($workspace->tree()),
        ];
    }

    /** @return array<string, mixed> */
    private function delegate(AgentContext $context): array
    {
        $scope = $context->scope;
        $requirement = $this->loadRequirement($context);
        $this->gate($requirement);

        $analysis = (array) $requirement->analysis;
        $plan = (array) ($analysis['tasks'] ?? []);
        if ($plan === []) {
            throw new SandboxViolation("Requirement {$requirement->reference} has no analysed task plan to delegate.");
        }

        // Re-running delegate (a retry, or a resume after a task approval) must not rebuild the same plan.
        $existing = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->count();
        $created = 0;
        if ($existing === 0 || ($analysis['delegated_plan_hash'] ?? null) !== ($analysis['plan_hash'] ?? null)) {
            $guard = new PathGuard('', $this->policy);
            $sensitive = static fn (array $n): bool => array_filter((array) ($n['affected_files'] ?? []), static fn ($f) => $guard->isSensitive((string) $f)) !== [];
            $scores = PriorityScorer::score($plan, $sensitive);
            $withScores = array_map(static function (array $t) use ($scores): array {
                $t['priority_score'] = $scores[$t['ref']] ?? 0;
                $t['subtasks'] = array_map(static fn (array $s) => $s + ['priority_score' => $scores[$s['ref']] ?? 0], (array) ($t['subtasks'] ?? []));

                return $t;
            }, $plan);
            $storyIds = DevUserStory::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->pluck('id', 'reference')->all();

            $created = count($this->graph->createFromPlan($scope, $requirement->id, $withScores, $storyIds, $existing > 0));
            $requirement->refresh();
            $requirement->forceFill(['analysis' => ['delegated_plan_hash' => $analysis['plan_hash'] ?? null] + (array) $requirement->analysis])->save();
        }

        $tasks = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->orderByDesc('priority_score')->orderBy('sort_order')->get();
        $assigned = [];
        $unassigned = [];
        $approvalsRequested = 0;
        foreach ($tasks as $task) {
            if (TaskStatus::from($task->status)->isTerminal() || $this->graph->isContainer($task)) {
                continue;
            }
            if ($this->assignments->active($task) === null) {
                try {
                    $a = $this->assignments->assign($scope, $task->id, null, 'dev_manager', "Default {$task->task_type} agent; score {$task->priority_score}.");
                    $assigned[$task->reference] = $a->agent_key;
                } catch (WorkException $e) {
                    $unassigned[$task->reference] = $e->getMessage();
                }
            }
            if ($task->requires_approval && $task->approval_status === null) {
                $files = implode(', ', (array) $task->affected_files);
                $this->approvals->request($task->sub_institute_id, 'task', $task->id, 'task', "Run {$task->reference} ({$task->title}): it changes sensitive files: {$files}", ['files' => (array) $task->affected_files], self::key());
                $approvalsRequested++;
            }
        }

        // Startable: ready or already assigned, and not waiting for a person. Highest score first.
        $startable = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Assigned->value])
            ->where(static fn ($q) => $q->where('requires_approval', false)->orWhere('approval_status', 'approved'))
            ->orderByDesc('priority_score')->orderBy('sort_order')->pluck('reference')->all();
        $order = $tasks->reject(fn (DevTask $t) => $this->graph->isContainer($t))->pluck('reference')->all();

        return [
            'summary' => sprintf('%s: %d task(s) planned, %d assigned now%s%s; %d can start.', $requirement->reference, $tasks->count(), count($assigned),
                $unassigned ? ', ' . count($unassigned) . ' could not be assigned' : '', $approvalsRequested ? ", {$approvalsRequested} waiting for approval" : '',
                count($startable)),
            'requirement_id' => $requirement->id,
            'tasks_created' => $created,
            'assigned' => $assigned,
            'unassigned' => $unassigned,
            'approvals_requested' => $approvalsRequested,
            'startable' => $startable,
            'order' => $order,
        ];
    }

    /** @return array<string, mixed> */
    private function status(AgentContext $context): array
    {
        $requirement = $this->loadRequirement($context);
        $counts = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(static fn ($n) => (int) $n)->all();
        $pending = DevApproval::forInstitute($requirement->sub_institute_id)->where('status', 'pending')
            ->where(static fn ($q) => $q->whereIn('subject_type', ['requirement', 'task_plan'])->where('subject_id', $requirement->id)
                ->orWhere(static fn ($q) => $q->where('subject_type', 'task')->whereIn('subject_id', DevTask::where('requirement_id', $requirement->id)->select('id'))))
            ->count();

        return [
            'summary' => sprintf('%s is %s: %s.', $requirement->reference, $requirement->status,
                $counts ? implode(', ', array_map(static fn ($s, $n) => "{$n} {$s}", array_keys($counts), $counts)) : 'no tasks yet'),
            'requirement_id' => $requirement->id,
            'status' => $requirement->status,
            'tasks' => $counts,
            'pending_approvals' => $pending,
        ];
    }

    /**
     * Delegation waits for an approved plan. With approval required (the default) an analysed requirement gets a
     * task-plan approval request and the run pauses; resuming before the decision pauses again; a rejection stops.
     */
    private function gate(DevRequirement $requirement): void
    {
        $status = RequirementStatus::from($requirement->status);
        if (in_array($status, [RequirementStatus::Approved, RequirementStatus::InProgress], true)) {
            return;
        }
        if ($status === RequirementStatus::Analysed && ! $this->policy->requiresPlanApproval()) {
            $this->requirements->move($requirement, RequirementStatus::Approved);

            return;
        }
        if ($status === RequirementStatus::Analysed || $status === RequirementStatus::AwaitingApproval) {
            $tasks = count((array) ($requirement->analysis['tasks'] ?? []));
            $approval = $this->approvals->request($requirement->sub_institute_id, 'task_plan', $requirement->id, 'task_plan',
                "Approve the plan for {$requirement->reference} ({$requirement->title}): {$tasks} task(s).",
                ['summary' => $requirement->analysis['summary'] ?? '', 'tasks' => $tasks, 'warnings' => $requirement->analysis['warnings'] ?? []],
                self::key(), $requirement->analysis['plan_hash'] ?? null);
            throw AwaitingPersonException::planApproval($approval->id, $requirement->reference);
        }
        if ($status === RequirementStatus::Rejected) {
            throw new SandboxViolation("The plan for {$requirement->reference} was rejected. Change the requirement and analyse it again.");
        }

        throw new SandboxViolation("Requirement {$requirement->reference} is {$status->value}; it must be analysed before work is delegated.");
    }

    private function loadRequirement(AgentContext $context): DevRequirement
    {
        return $this->requirements->find($context->scope, (int) ($context->input['requirement_id'] ?? 0));
    }

    /** The repository the requirement is worked in: its own, or its project's default. Must be active and seeded. */
    private function repository(DevRequirement $requirement): DevRepository
    {
        if (RequirementStatus::from($requirement->status)->isTerminal()) {
            throw WorkException::conflict("Requirement {$requirement->reference} is {$requirement->status}.");
        }
        $project = $requirement->project;
        if ($project === null || $project->status !== 'active') {
            throw WorkException::conflict('The requirement\'s project is not active.');
        }
        $repository = $requirement->repository ?? $project->defaultRepository;
        if ($repository === null || $repository->sub_institute_id !== $requirement->sub_institute_id) {
            throw WorkException::conflict('The project has no repository to work in. Add one first.');
        }
        if ($repository->status !== 'active' || ! $repository->seed_path) {
            throw WorkException::conflict("Repository {$repository->name} is inactive or has no seed folder.");
        }

        return $repository;
    }
}
