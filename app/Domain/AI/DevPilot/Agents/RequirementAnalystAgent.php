<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\AnalysisValidator;
use App\Domain\AI\DevPilot\Work\AwaitingPersonException;
use App\Domain\AI\DevPilot\Work\RequirementService;
use App\Domain\AI\DevPilot\Work\RequirementStatus;
use App\Domain\AI\DevPilot\Work\TaskInputBuilder;
use App\Domain\AI\DevPilot\Work\TaskType;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Domain\AI\Support\AiAuditLogger;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use App\Models\AutonomousDev\DevUserStory;
use Illuminate\Support\Facades\DB;

/**
 * Requirement Analyst. Reads one stored requirement (by id, within the caller's institute) against the real files of its
 * repository and produces functional and technical requirements, user stories with acceptance criteria, implementation
 * steps and a structured task plan. The answer goes through AnalysisValidator before anything is stored.
 *
 * It stores the analysis and the user stories; it does not create tasks. Turning the plan into tasks, priorities and
 * assignments is the Development Manager's job, after a person has approved the plan.
 *
 * If the requirement cannot be implemented without answers, it records the questions and pauses the run; resuming
 * after the questions are answered runs the analysis again with the answers included.
 */
final class RequirementAnalystAgent extends AbstractDevAgent
{
    public function __construct(
        DevPilotPolicy $policy,
        DevModel $model,
        private readonly RequirementService $requirements,
        ?AiAuditLogger $auditLogger = null,
    ) {
        parent::__construct($policy, $model, $auditLogger);
    }

    public static function key(): string
    {
        return 'dev_requirement_analyst';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        try {
            // With a task id it works one analysis task of an approved plan; without one it analyses the whole requirement.
            return isset($context->input['task_id']) ? $this->investigate($context, $workspace) : $this->analyse($context, $workspace);
        } catch (WorkException $e) {
            // A refusal from the work model is final for this run: retrying would only be refused again.
            throw new SandboxViolation($e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function analyse(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirements->find($context->scope, (int) ($context->input['requirement_id'] ?? 0));
        $status = RequirementStatus::from($requirement->status);

        if ($status === RequirementStatus::NeedsClarification && count((array) $requirement->clarification_answers) < count((array) $requirement->clarification_questions)) {
            throw AwaitingPersonException::clarification($requirement->id, (array) $requirement->clarification_questions);
        }
        if ($status !== RequirementStatus::Analysing && ! $status->canStartAnalysis()) {
            throw new SandboxViolation("Requirement {$requirement->reference} is {$status->value} and cannot be analysed now.");
        }
        $this->requirements->move($requirement, RequirementStatus::Analysing);

        try {
            $validator = new AnalysisValidator($workspace->guard(), $this->policy->maxTasksPerRequirement(), $this->policy->maxSubtasksPerTask());
            $analysis = $validator->validate($this->ask($context, $this->instructions(), $this->brief($requirement, $workspace), 6000));
        } catch (\Throwable $e) {
            if ($requirement->refresh()->status === RequirementStatus::Analysing->value) {
                $this->requirements->move($requirement, RequirementStatus::Draft);
            }
            throw $e;
        }

        if ($analysis['needs_clarification']) {
            $this->requirements->askForClarification($requirement, $analysis['questions']);
            throw AwaitingPersonException::clarification($requirement->id, $analysis['questions']);
        }
        if ($analysis['tasks'] === []) {
            $this->requirements->move($requirement, RequirementStatus::Draft);
            throw new SandboxViolation('The analysis produced no usable tasks: ' . (implode(' ', $analysis['warnings']) ?: 'make the requirement more specific') . '.');
        }

        $analysis['plan_hash'] = hash('sha256', (string) json_encode($analysis['tasks']));
        $analysis['analysed_at'] = now()->toIso8601String();

        DB::transaction(function () use ($requirement, $analysis): void {
            // A new analysis replaces the previous stories; the old ones stay soft-deleted for the record.
            DevUserStory::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)->delete();
            foreach ($analysis['user_stories'] as $story) {
                DevUserStory::create(['sub_institute_id' => $requirement->sub_institute_id, 'requirement_id' => $requirement->id, 'reference' => $story['ref']] + $story);
            }
            $requirement->forceFill(['analysis' => $analysis])->save();
            $this->requirements->move($requirement, RequirementStatus::Analysed);
        });

        $subtasks = array_sum(array_map(static fn ($t) => count($t['subtasks']), $analysis['tasks']));

        return [
            'summary' => sprintf('%s: %d user stor%s, %d task(s)%s%s.', $requirement->reference, count($analysis['user_stories']),
                count($analysis['user_stories']) === 1 ? 'y' : 'ies', count($analysis['tasks']), $subtasks ? " and {$subtasks} subtask(s)" : '',
                $analysis['warnings'] ? ', ' . count($analysis['warnings']) . ' correction(s) to review' : ''),
            'requirement_id' => $requirement->id,
            'requirement_reference' => $requirement->reference,
            'user_stories' => count($analysis['user_stories']),
            'tasks' => count($analysis['tasks']),
            'subtasks' => $subtasks,
            'plan_hash' => $analysis['plan_hash'],
            'warnings' => $analysis['warnings'],
        ];
    }

    /**
     * One analysis task of an approved plan (for example "find where fees are rounded"). Reads the repository and reports
     * findings; it changes no files and leaves the requirement and its plan as they are.
     *
     * @return array<string, mixed>
     */
    private function investigate(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirements->find($context->scope, (int) ($context->input['requirement_id'] ?? 0));
        $task = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->find((int) ($context->input['task_id'] ?? 0));
        if ($task === null || $task->task_type !== TaskType::Analysis->value) {
            throw new SandboxViolation('The Requirement Analyst only takes analysis tasks of the requirement it was given.');
        }

        $answer = $this->ask($context,
            "You investigate one analysis task of a planned software change, using the repository files given. You change nothing.\n"
            . 'Reply with JSON only: {"summary":string,"findings":[string],"recommendations":[string],"open_questions":[string]}. '
            . 'At most 10 items per list; name files by their repo-relative path.',
            sprintf("Requirement %s:\n%s\n\nTask %s: %s\n%s\n\nSteps: %s\n\n%s",
                $requirement->reference, TaskInputBuilder::requirementText($requirement), $task->reference, $task->title,
                (string) $task->description, implode('; ', (array) $task->implementation_steps), $this->digest($workspace, 10000)),
            2500);
        $list = static fn (mixed $v): array => array_values(array_slice(array_filter(array_map(
            static fn ($s) => is_scalar($s) ? mb_substr(trim((string) $s), 0, 500) : '', (array) $v), 'strlen'), 0, 10));
        $summary = mb_substr(trim((string) ($answer['summary'] ?? '')), 0, 500);
        if ($summary === '') {
            throw new SandboxViolation('The investigation came back without a summary.');
        }

        return [
            'summary' => "{$task->reference}: {$summary}",
            'task_reference' => $task->reference,
            'findings' => $list($answer['findings'] ?? []),
            'recommendations' => $list($answer['recommendations'] ?? []),
            'open_questions' => $list($answer['open_questions'] ?? []),
        ];
    }

    private function instructions(): string
    {
        return "You analyse a software requirement for an existing project and plan the work.\n"
            . 'Reply with JSON only: {"summary":string,"functional_requirements":[string],"technical_requirements":[string],'
            . '"user_stories":[{"ref":string,"as_a":string,"i_want":string,"so_that":string,"priority":1-4,'
            . '"acceptance_criteria":[{"given":string,"when":string,"then":string}]}],'
            . '"implementation_steps":[string],'
            . '"tasks":[{"ref":string,"title":string,"task_type":"analysis|coding|testing|review|integration","description":string,'
            . '"story_ref":string,"depends_on":[ref],"affected_files":[string],"implementation_steps":[string],"estimate":string,"priority":1-4,'
            . '"subtasks":[same shape, without subtasks]}],'
            . '"risks":[string],"needs_clarification":bool,"questions":[string]}. '
            . "At most {$this->policy->maxTasksPerRequirement()} tasks and {$this->policy->maxSubtasksPerTask()} subtasks per task. "
            . 'affected_files are repo-relative paths a coding task will create or change. Every coding task names its files. '
            . 'Plan a testing task after the coding it tests and a review task after that. Acceptance criteria must be testable. '
            . 'Set needs_clarification true only if the requirement cannot be implemented without an answer, and ask at most 5 questions.';
    }

    private function brief(DevRequirement $requirement, SandboxWorkspace $workspace): string
    {
        $project = $requirement->project;
        $repository = $requirement->repository;

        return sprintf("Requirement %s (%s, priority %d):\n%s\n\nProject: %s\nRepository: %s%s\n\n%s",
            $requirement->reference, $requirement->type, $requirement->priority, TaskInputBuilder::requirementText($requirement),
            $project?->name ?? '-', $repository?->name ?? '-',
            $repository?->stack ? ' (' . implode(', ', (array) $repository->stack) . ')' : '',
            $this->digest($workspace, 10000));
    }
}
