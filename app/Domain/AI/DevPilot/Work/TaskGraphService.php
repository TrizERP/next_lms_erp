<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Sandbox\PathGuard;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\Orchestration\GoalPlanner;
use App\Models\AutonomousDev\DevAgentAssignment;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Models\AutonomousDev\DevTaskDependency;
use App\Models\AutonomousDev\DevUserStory;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tasks, subtasks and the dependencies between them, for one requirement at a time.
 *
 * The rules that keep the graph sound live here and nowhere else:
 *  - subtasks are one level deep; a task with subtasks is a container: it is never assigned or run itself, and it
 *    completes when its subtasks have;
 *  - dependencies stay inside one requirement and never form a cycle;
 *  - a task becomes `ready` only once its requirement is approved and every task it (or its parent) depends on is
 *    settled (completed or cancelled);
 *  - when a task settles, its parent, its dependants and its requirement are brought up to date in the same call.
 */
class TaskGraphService
{
    /** Statuses a person may set by hand. Everything else is driven by assignment and execution. */
    private const MANUAL = [TaskStatus::Ready, TaskStatus::Pending, TaskStatus::Blocked, TaskStatus::Cancelled];

    private const SETTLED = [TaskStatus::Completed->value, TaskStatus::Cancelled->value];

    public function __construct(private readonly RequirementService $requirements, private readonly DevPilotPolicy $policy)
    {
    }

    public function find(McpRequestContext $scope, int $taskId): DevTask
    {
        $task = DevTask::forInstitute($scope->selectedInstituteId)->find($taskId);
        if ($task === null) {
            throw WorkException::notFound('The task');
        }

        return $task;
    }

    /**
     * Add one task (or, with `$parentTaskId`, one subtask) by hand.
     *
     * @param  array<string, mixed>  $spec
     */
    public function createTask(McpRequestContext $scope, int $requirementId, array $spec, ?int $parentTaskId = null): DevTask
    {
        $requirement = $this->requirements->find($scope, $requirementId);
        $this->assertOpen($requirement);

        $parent = null;
        if ($parentTaskId !== null) {
            $parent = $this->find($scope, $parentTaskId);
            if ($parent->requirement_id !== $requirement->id) {
                throw WorkException::invalid('A subtask must belong to the same requirement as its parent.');
            }
            if ($parent->parent_task_id !== null) {
                throw WorkException::invalid('Subtasks cannot have subtasks of their own.');
            }
            if (! TaskStatus::from($parent->status)->isEditable()) {
                throw WorkException::conflict('Subtasks can only be added to a task that has not started.');
            }
            if ($parent->subtasks()->count() >= $this->policy->maxSubtasksPerTask()) {
                throw WorkException::invalid(sprintf('A task may have at most %d subtasks.', $this->policy->maxSubtasksPerTask()));
            }
            if ($parent->assignments()->where('status', 'active')->exists()) {
                throw WorkException::conflict('Release the agent assigned to this task first: a task with subtasks is not run itself.');
            }
        } elseif ($this->topLevelCount($requirement) >= $this->policy->maxTasksPerRequirement()) {
            throw WorkException::invalid(sprintf('A requirement may have at most %d tasks.', $this->policy->maxTasksPerRequirement()));
        }

        $attributes = $this->normalise($spec, $requirement);
        $task = $this->insert($requirement, $attributes + ['parent_task_id' => $parent?->id]);
        $this->refreshReadiness($requirement);

        return $task->refresh();
    }

    /**
     * Create a whole plan at once: tasks, their subtasks and their dependencies, all or nothing. Items name each other
     * by a local `ref`; `depends_on` lists refs. Used by the Development Manager after an analysis, and by anyone
     * importing a plan.
     *
     * @param  array<int, array<string, mixed>>  $plan
     * @param  array<string, int>  $storyIds  story ref => dev_user_stories.id, for items that name a `story_ref`
     * @param  bool  $replace  drop the requirement's existing (not yet started) tasks first
     * @return array<string, DevTask> ref => task
     */
    public function createFromPlan(McpRequestContext $scope, int $requirementId, array $plan, array $storyIds = [], bool $replace = false): array
    {
        $requirement = $this->requirements->find($scope, $requirementId);
        $this->assertOpen($requirement);

        if (count($plan) === 0) {
            throw WorkException::invalid('The plan has no tasks.');
        }
        if (count($plan) > $this->policy->maxTasksPerRequirement()) {
            throw WorkException::invalid(sprintf('A requirement may have at most %d tasks.', $this->policy->maxTasksPerRequirement()));
        }

        // Validate everything before writing anything.
        $nodes = [];
        $flat = [];
        foreach (array_values($plan) as $i => $item) {
            $ref = $this->ref($item, 't' . ($i + 1));
            $subtasks = (array) ($item['subtasks'] ?? []);
            if (count($subtasks) > $this->policy->maxSubtasksPerTask()) {
                throw WorkException::invalid(sprintf('Task %s has more than %d subtasks.', $ref, $this->policy->maxSubtasksPerTask()));
            }
            $flat[$ref] = ['parent' => null, 'item' => $item];
            foreach (array_values($subtasks) as $j => $sub) {
                $flat[$this->ref($sub, $ref . '_' . ($j + 1))] = ['parent' => $ref, 'item' => $sub];
            }
        }
        if (count($flat) !== count($plan) + array_sum(array_map(static fn ($p) => count((array) ($p['subtasks'] ?? [])), $plan))) {
            throw WorkException::invalid('Every task and subtask in a plan needs a unique ref.');
        }
        foreach ($flat as $ref => $entry) {
            $item = $entry['item'];
            $storyRef = $item['story_ref'] ?? null;
            if ($storyRef !== null && ! isset($storyIds[(string) $storyRef])) {
                throw WorkException::invalid("Task {$ref} names an unknown story {$storyRef}.");
            }
            $attrs = $this->normalise(['story_id' => $storyRef !== null ? $storyIds[(string) $storyRef] : null] + $item, $requirement);
            $deps = array_values(array_unique(array_map('strval', (array) ($item['depends_on'] ?? []))));
            foreach ($deps as $d) {
                if (! isset($flat[$d])) {
                    throw WorkException::invalid("Task {$ref} depends on an unknown task {$d}.");
                }
                if ($d === $ref || $d === $entry['parent']) {
                    throw WorkException::invalid("Task {$ref} cannot depend on itself or on its own parent.");
                }
            }
            $nodes[$ref] = ['attrs' => $attrs, 'parent' => $entry['parent'], 'deps' => $deps];
        }
        if (GoalPlanner::hasCycle(array_map(static fn (string $ref, array $n) => ['task_id' => $ref, 'depends_on' => $n['deps']], array_keys($nodes), $nodes))) {
            throw WorkException::invalid('The plan has a dependency cycle.');
        }

        return DB::transaction(function () use ($requirement, $nodes, $replace): array {
            if ($replace) {
                $this->clear($requirement);
            } elseif ($this->topLevelCount($requirement) > 0) {
                throw WorkException::conflict('This requirement already has tasks. Replace them or add tasks one by one.');
            }

            $created = [];
            $order = 0;
            foreach ($nodes as $ref => $node) {   // parents always precede their subtasks in $nodes
                ++$order;
                $created[$ref] = $this->insert($requirement, array_merge($node['attrs'], [
                    'parent_task_id' => $node['parent'] !== null ? $created[$node['parent']]->id : null,
                    'sort_order' => $node['attrs']['sort_order'] ?: $order,
                ]));
            }
            foreach ($nodes as $ref => $node) {
                foreach ($node['deps'] as $d) {
                    DevTaskDependency::create([
                        'sub_institute_id' => $requirement->sub_institute_id, 'task_id' => $created[$ref]->id,
                        'depends_on_task_id' => $created[$d]->id, 'type' => 'finish_to_start',
                    ]);
                }
            }
            $this->refreshReadiness($requirement);

            return array_map(static fn (DevTask $t) => $t->refresh(), $created);
        });
    }

    /** @param array<string, mixed> $data */
    public function update(McpRequestContext $scope, int $taskId, array $data): DevTask
    {
        $task = $this->find($scope, $taskId);
        if (! TaskStatus::from($task->status)->isEditable()) {
            throw WorkException::conflict('A task that is running, waiting for approval or finished cannot be edited.');
        }
        $editable = ['title', 'description', 'priority', 'priority_score', 'estimate', 'implementation_steps', 'affected_files', 'requires_approval', 'story_id', 'sort_order'];
        $present = array_intersect_key($data, array_flip($editable));
        if ($present === []) {
            return $task;
        }
        $merged = $this->normalise($present + $task->only(array_merge($editable, ['task_type'])), $task->requirement);
        $changes = array_intersect_key($merged, $present);
        // A new file list may now touch a sensitive file, which always needs approval.
        if (array_key_exists('affected_files', $present)) {
            $changes['requires_approval'] = $merged['requires_approval'];
        }
        $task->fill($changes)->save();

        return $task;
    }

    public function addDependency(McpRequestContext $scope, int $taskId, int $dependsOnTaskId, string $type = 'finish_to_start'): DevTaskDependency
    {
        $task = $this->find($scope, $taskId);
        $other = $this->find($scope, $dependsOnTaskId);
        if ($task->id === $other->id || $task->parent_task_id === $other->id || $other->parent_task_id === $task->id) {
            throw WorkException::invalid('A task cannot depend on itself, its parent or its own subtask.');
        }
        if ($task->requirement_id !== $other->requirement_id) {
            throw WorkException::invalid('Dependencies must stay within one requirement.');
        }
        if (! in_array(TaskStatus::from($task->status), [TaskStatus::Pending, TaskStatus::Ready, TaskStatus::Blocked], true)) {
            throw WorkException::conflict('Dependencies can only be added to a task that has not been assigned or started.');
        }
        if (! in_array($type, ['finish_to_start', 'blocks'], true)) {
            throw WorkException::invalid('The dependency type must be finish_to_start or blocks.');
        }
        if (DevTaskDependency::where('task_id', $task->id)->where('depends_on_task_id', $other->id)->exists()) {
            throw WorkException::conflict('That dependency already exists.');
        }

        $edges = $this->edges($task->requirement_id, $task->sub_institute_id);
        $edges[(string) $task->id][] = (string) $other->id;
        if (GoalPlanner::hasCycle(array_map(static fn ($id, $deps) => ['task_id' => (string) $id, 'depends_on' => $deps], array_keys($edges), $edges))) {
            throw WorkException::invalid('That dependency would create a cycle.');
        }

        $dep = DevTaskDependency::create(['sub_institute_id' => $task->sub_institute_id, 'task_id' => $task->id, 'depends_on_task_id' => $other->id, 'type' => $type]);
        // A ready task that now waits on unfinished work goes back to pending.
        if ($task->status === TaskStatus::Ready->value && ! in_array($other->status, self::SETTLED, true)) {
            $this->move($task, TaskStatus::Pending);
        }

        return $dep;
    }

    public function removeDependency(McpRequestContext $scope, int $taskId, int $dependsOnTaskId): void
    {
        $task = $this->find($scope, $taskId);
        $deleted = DevTaskDependency::forInstitute($task->sub_institute_id)->where('task_id', $task->id)->where('depends_on_task_id', $dependsOnTaskId)->delete();
        if ($deleted === 0) {
            throw WorkException::notFound('That dependency');
        }
        $this->refreshReadiness($task->requirement);
    }

    /** A status change asked for by a person. Only a few targets are allowed by hand; see MANUAL. */
    public function transition(McpRequestContext $scope, int $taskId, TaskStatus $to): DevTask
    {
        if (! in_array($to, self::MANUAL, true)) {
            throw WorkException::invalid("A task cannot be set to {$to->value} by hand.");
        }
        $task = $this->find($scope, $taskId);
        if ($to === TaskStatus::Ready && ! $this->canBeReady($task)) {
            throw WorkException::conflict('This task cannot be ready yet: its requirement is not approved, it has subtasks, or it waits on unfinished work.');
        }

        return $this->move($task, $to);
    }

    /**
     * Move a task along its status machine and bring everything that depends on it up to date. Used by the
     * assignment and execution services; people go through `transition()`.
     */
    public function move(DevTask $task, TaskStatus $to): DevTask
    {
        $from = TaskStatus::from($task->status);
        if ($from === $to) {
            return $task;
        }
        if (! $from->canMoveTo($to)) {
            throw WorkException::conflict("A task cannot move from {$from->value} to {$to->value}.");
        }

        DB::transaction(function () use ($task, $to): void {
            // A reason for being blocked only describes the blocked state.
            $task->forceFill(['status' => $to->value] + ($to !== TaskStatus::Blocked ? ['blocked_reason' => null] : []))->save();

            // An assignment only means something while that agent can still run the task.
            if ($to->isTerminal() || $to === TaskStatus::Pending) {
                DevAgentAssignment::where('task_id', $task->id)->where('status', 'active')->update(['status' => 'released', 'released_at' => now(), 'updated_at' => now()]);
            }
            if ($to === TaskStatus::Cancelled) {
                foreach ($task->subtasks()->whereNotIn('status', self::SETTLED)->get() as $sub) {
                    $this->move($sub, TaskStatus::Cancelled);
                }
            }

            $requirement = $task->requirement;
            if ($to === TaskStatus::Running && $requirement->status === RequirementStatus::Approved->value) {
                $this->requirements->move($requirement, RequirementStatus::InProgress);
            }
            if ($to->isTerminal()) {
                $this->rollUp($task);
                $this->refreshReadiness($requirement->refresh());
                $this->settleRequirement($requirement);
            }
        });

        return $task->refresh();
    }

    /**
     * Promote every pending leaf task whose requirement is approved and whose dependencies (and its parent's) are
     * settled. Returns how many were promoted.
     */
    public function refreshReadiness(DevRequirement $requirement): int
    {
        if (! in_array($requirement->status, [RequirementStatus::Approved->value, RequirementStatus::InProgress->value], true)) {
            return 0;
        }
        $promoted = 0;
        $pending = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->where('status', TaskStatus::Pending->value)->get();
        foreach ($pending as $task) {
            if ($this->canBeReady($task)) {
                $task->forceFill(['status' => TaskStatus::Ready->value])->save();
                $promoted++;
            }
        }

        return $promoted;
    }

    /** Ready leaf tasks, most urgent first: highest score, then highest priority, then plan order. */
    public function readyTasks(McpRequestContext $scope, int $requirementId): Collection
    {
        $requirement = $this->requirements->find($scope, $requirementId);

        return DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->where('status', TaskStatus::Ready->value)
            ->orderByDesc('priority_score')->orderBy('priority')->orderBy('sort_order')->orderBy('id')
            ->get();
    }

    /**
     * The requirement's tasks as a tree, each with the ids it depends on.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tree(McpRequestContext $scope, int $requirementId): array
    {
        $requirement = $this->requirements->find($scope, $requirementId);
        $tasks = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->orderBy('sort_order')->orderBy('id')->get();
        $edges = $this->edges($requirement->id, $requirement->sub_institute_id);
        $active = DevAgentAssignment::forInstitute($requirement->sub_institute_id)->whereIn('task_id', $tasks->pluck('id'))->where('status', 'active')
            ->get(['task_id', 'agent_key', 'role'])->keyBy('task_id');

        $shape = static fn (DevTask $t): array => $t->toArray() + [
            'depends_on' => array_map('intval', $edges[(string) $t->id] ?? []),
            'assignment' => isset($active[$t->id]) ? ['agent_key' => $active[$t->id]->agent_key, 'role' => $active[$t->id]->role] : null,
        ];
        $children = $tasks->whereNotNull('parent_task_id')->groupBy('parent_task_id');

        return $tasks->whereNull('parent_task_id')->values()->map(static fn (DevTask $t) => $shape($t) + [
            'subtasks' => ($children[$t->id] ?? collect())->values()->map($shape)->all(),
        ])->all();
    }

    public function isContainer(DevTask $task): bool
    {
        return $task->parent_task_id === null && $task->subtasks()->exists();
    }

    private function canBeReady(DevTask $task): bool
    {
        $requirement = $task->requirement;
        if (! in_array($requirement->status, [RequirementStatus::Approved->value, RequirementStatus::InProgress->value], true) || $this->isContainer($task)) {
            return false;
        }
        $waitingOn = [$task->id];
        if ($task->parent_task_id !== null) {
            $waitingOn[] = $task->parent_task_id;
        }
        $deps = DevTaskDependency::whereIn('task_id', $waitingOn)->pluck('depends_on_task_id');
        if ($deps->isEmpty()) {
            return true;
        }

        return ! DevTask::whereIn('id', $deps)->whereNotIn('status', self::SETTLED)->exists();
    }

    /**
     * A container settles when its subtasks have: completed if any of them completed, otherwise cancelled. It is set
     * directly because a container never passes through assigned/running itself.
     */
    private function rollUp(DevTask $task): void
    {
        if ($task->parent_task_id === null) {
            return;
        }
        $parent = $task->parent;
        if ($parent === null || in_array($parent->status, self::SETTLED, true)) {
            return;
        }
        $statuses = $parent->subtasks()->pluck('status')->all();
        if (array_diff($statuses, self::SETTLED) !== []) {
            return;
        }
        $parent->forceFill(['status' => in_array(TaskStatus::Completed->value, $statuses, true) ? TaskStatus::Completed->value : TaskStatus::Cancelled->value])->save();
    }

    /** An in-progress requirement is done once every top-level task has settled and at least one completed. */
    private function settleRequirement(DevRequirement $requirement): void
    {
        if ($requirement->status !== RequirementStatus::InProgress->value) {
            return;
        }
        $statuses = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->whereNull('parent_task_id')->pluck('status')->all();
        if ($statuses !== [] && array_diff($statuses, self::SETTLED) === [] && in_array(TaskStatus::Completed->value, $statuses, true)) {
            $this->requirements->move($requirement, RequirementStatus::Done);
        }
    }

    /** Soft-delete a requirement's tasks before a replacement plan; refused once any work has started. */
    private function clear(DevRequirement $requirement): void
    {
        $tasks = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->get();
        $started = $tasks->first(fn (DevTask $t) => ! in_array($t->status, [TaskStatus::Pending->value, TaskStatus::Ready->value, TaskStatus::Blocked->value, TaskStatus::Assigned->value], true));
        if ($started !== null) {
            throw WorkException::conflict('Work on this requirement has started, so its tasks cannot be replaced.');
        }
        $ids = $tasks->pluck('id');
        DevAgentAssignment::whereIn('task_id', $ids)->where('status', 'active')->update(['status' => 'released', 'released_at' => now(), 'updated_at' => now()]);
        DevTaskDependency::whereIn('task_id', $ids)->orWhereIn('depends_on_task_id', $ids)->delete();
        DevTask::whereIn('id', $ids)->delete();
    }

    /** @param array<string, mixed> $attributes */
    private function insert(DevRequirement $requirement, array $attributes): DevTask
    {
        return ReferenceGenerator::insertWithReference('dev_tasks', 'TSK', $requirement->sub_institute_id, static fn (string $ref) => DevTask::create($attributes + [
            'sub_institute_id' => $requirement->sub_institute_id,
            'project_id' => $requirement->project_id,
            'requirement_id' => $requirement->id,
            'reference' => $ref,
            'status' => TaskStatus::Pending->value,
        ]));
    }

    /** @return array<string, array<int, string>> task id => ids it depends on */
    private function edges(int $requirementId, int $subInstituteId): array
    {
        $ids = DevTask::forInstitute($subInstituteId)->where('requirement_id', $requirementId)->pluck('id');
        $edges = [];
        foreach ($ids as $id) {
            $edges[(string) $id] = [];
        }
        foreach (DevTaskDependency::whereIn('task_id', $ids)->get(['task_id', 'depends_on_task_id']) as $d) {
            $edges[(string) $d->task_id][] = (string) $d->depends_on_task_id;
        }

        return $edges;
    }

    private function topLevelCount(DevRequirement $requirement): int
    {
        return DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->whereNull('parent_task_id')->count();
    }

    private function assertOpen(DevRequirement $requirement): void
    {
        if (RequirementStatus::from($requirement->status)->isTerminal()) {
            throw WorkException::conflict('This requirement is closed; its tasks can no longer change.');
        }
    }

    /** @param array<string, mixed> $item */
    private function ref(array $item, string $fallback): string
    {
        $ref = (string) ($item['ref'] ?? $fallback);
        if (preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $ref) !== 1) {
            throw WorkException::invalid("Task ref {$ref} must be 1-40 letters, digits, dots, dashes or underscores.");
        }

        return $ref;
    }

    /**
     * Validated column values for a task.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function normalise(array $spec, DevRequirement $requirement): array
    {
        $title = trim((string) ($spec['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            throw WorkException::invalid('A task title must be 1-200 characters.');
        }
        $type = TaskType::tryFrom((string) ($spec['task_type'] ?? ''));
        if ($type === null) {
            throw WorkException::invalid('The task type must be one of: ' . implode(', ', TaskType::values()) . '.');
        }
        $description = isset($spec['description']) ? trim((string) $spec['description']) : null;
        if ($description !== null && mb_strlen($description) > 4000) {
            throw WorkException::invalid('A task description must be at most 4000 characters.');
        }
        $score = (float) ($spec['priority_score'] ?? 0);
        if ($score < 0 || $score > 1000) {
            throw WorkException::invalid('The priority score must be between 0 and 1000.');
        }
        $estimate = isset($spec['estimate']) ? mb_substr(trim((string) $spec['estimate']), 0, 40) : null;

        $steps = [];
        foreach ((array) ($spec['implementation_steps'] ?? []) as $step) {
            $step = trim((string) $step);
            if ($step !== '') {
                $steps[] = mb_substr($step, 0, 500);
            }
        }
        if (count($steps) > 20) {
            throw WorkException::invalid('A task may list at most 20 implementation steps.');
        }

        $guard = new PathGuard('', $this->policy);   // clean()/isSensitive() never touch the filesystem
        $files = [];
        foreach ((array) ($spec['affected_files'] ?? []) as $path) {
            try {
                $files[] = $guard->clean((string) $path);
            } catch (SandboxViolation $e) {
                throw WorkException::invalid($e->getMessage());
            }
        }
        $files = array_values(array_unique($files));
        if (count($files) > 50) {
            throw WorkException::invalid('A task may name at most 50 files.');
        }
        $sensitive = array_filter($files, static fn (string $f) => $guard->isSensitive($f)) !== [];

        $storyId = isset($spec['story_id']) ? (int) $spec['story_id'] : null;
        if ($storyId !== null && ! DevUserStory::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->whereKey($storyId)->exists()) {
            throw WorkException::invalid('The user story must belong to this requirement.');
        }

        return [
            'title' => $title,
            'task_type' => $type->value,
            'description' => $description === '' ? null : $description,
            'priority' => RequirementService::priority($spec['priority'] ?? $requirement->priority),
            'priority_score' => round($score, 3),
            'estimate' => $estimate === '' ? null : $estimate,
            'implementation_steps' => $steps,
            'affected_files' => $files,
            // A sensitive file always needs approval; a person may ask for approval on anything else too.
            'requires_approval' => $sensitive || (bool) ($spec['requires_approval'] ?? false),
            'story_id' => $storyId,
            'sort_order' => max(0, (int) ($spec['sort_order'] ?? 0)),
        ];
    }
}
