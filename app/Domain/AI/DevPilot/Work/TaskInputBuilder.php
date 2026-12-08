<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Models\AutonomousDev\DevExecutionRecord;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;

/**
 * The task-scoped mode of the existing development agents. Rather than teach each agent about tasks, this builds the
 * input each one already understands from one task's row, so a task can only reach what it names:
 *  - coding: a one-step plan whose only files are the task's `affected_files` (CodeDevelopmentAgent refuses any other path);
 *  - testing: the repository's own test command, still run through the sandbox allowlist;
 *  - review: the requirement, which CodeReviewAgent checks the staged change against;
 *  - integration: the plan of the requirement's coding tasks and the latest approving review, which GitHubIntegrationAgent
 *    insists on before it commits anything.
 * Analysis tasks are the Requirement Analyst's and take the requirement id.
 */
class TaskInputBuilder
{
    /** @return array<string, mixed> */
    public function build(DevTask $task, string $workspaceKey): array
    {
        $requirement = $task->requirement;
        if ($requirement === null) {
            throw WorkException::notFound('The task\'s requirement');
        }
        $input = [
            'workspace' => $workspaceKey,
            'requirement' => self::requirementText($requirement),
            'requirement_id' => $requirement->id,
            'task_id' => $task->id,
            'task_reference' => $task->reference,
        ];

        return $input + match (TaskType::from($task->task_type)) {
            TaskType::Coding => $this->coding($task, $requirement),
            TaskType::Testing => $this->testing($requirement),
            TaskType::Review, TaskType::Analysis => [],
            TaskType::Integration => $this->integration($requirement),
        };
    }

    /** The requirement as the agents read it: title, body and any clarifications, within their 4000-character limit. */
    public static function requirementText(DevRequirement $requirement): string
    {
        $text = $requirement->title . "\n\n" . $requirement->body;
        foreach ((array) ($requirement->clarification_questions ?? []) as $i => $q) {
            $answer = ((array) ($requirement->clarification_answers ?? []))[$i] ?? null;
            if ($answer !== null) {
                $text .= "\n\nQ: {$q}\nA: {$answer}";
            }
        }

        return mb_substr($text, 0, 4000);
    }

    /** @return array<string, mixed> */
    private function coding(DevTask $task, DevRequirement $requirement): array
    {
        $files = (array) ($task->affected_files ?? []);
        if ($files === []) {
            throw WorkException::invalid("Coding task {$task->reference} names no files; add the files it may change first.");
        }
        $title = $task->title . ($task->implementation_steps ? ': ' . implode('; ', (array) $task->implementation_steps) : '');

        return [
            'plan' => ['steps' => [['id' => $task->reference, 'title' => mb_substr($title, 0, 1000), 'files' => array_values($files), 'depends_on' => []]]],
            'analysis' => array_diff_key((array) ($requirement->analysis ?? []), ['tasks' => true]),
        ];
    }

    /** @return array<string, mixed> */
    private function testing(DevRequirement $requirement): array
    {
        $command = $requirement->repository?->test_command;

        return is_array($command) && $command !== [] ? ['test_command' => $command] : [];
    }

    /** @return array<string, mixed> */
    private function integration(DevRequirement $requirement): array
    {
        $taskIds = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id);
        $review = DevExecutionRecord::forInstitute($requirement->sub_institute_id)
            ->whereIn('task_id', (clone $taskIds)->where('task_type', TaskType::Review->value)->select('id'))
            ->where('status', 'completed')->latest('id')->first();
        if ($review === null) {
            throw WorkException::conflict('Nothing to integrate yet: no review of this requirement has completed.');
        }
        $steps = (clone $taskIds)->where('task_type', TaskType::Coding->value)->where('status', TaskStatus::Completed->value)
            ->orderBy('sort_order')->get()
            ->map(static fn (DevTask $t) => ['id' => $t->reference, 'title' => $t->title, 'files' => (array) $t->affected_files, 'depends_on' => []])
            ->all();

        return ['plan' => ['steps' => $steps], 'review' => (array) $review->output];
    }
}
