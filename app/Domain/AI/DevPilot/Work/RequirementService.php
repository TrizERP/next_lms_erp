<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Models\AutonomousDev\DevRepository;
use App\Models\AutonomousDev\DevRequirement;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Development requirements: intake, their status machine, and the clarification loop. */
class RequirementService
{
    private const TYPES = ['functional', 'technical'];

    public function __construct(private readonly ProjectService $projects)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(McpRequestContext $scope, int $projectId, array $data): DevRequirement
    {
        $project = $this->projects->find($scope, $projectId);
        if ($project->status !== 'active') {
            throw WorkException::conflict('Requirements can only be added to an active project.');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            throw WorkException::invalid('The title must be 1-200 characters.');
        }
        $body = trim((string) ($data['body'] ?? ''));
        if (mb_strlen($body) < 5 || mb_strlen($body) > 4000) {
            throw WorkException::invalid('The requirement must be 5-4000 characters.');
        }
        $type = (string) ($data['type'] ?? 'functional');
        if (! in_array($type, self::TYPES, true)) {
            throw WorkException::invalid('The type must be functional or technical.');
        }

        $repositoryId = isset($data['repository_id']) ? (int) $data['repository_id'] : $project->default_repository_id;
        if ($repositoryId !== null) {
            $ok = DevRepository::forInstitute($project->sub_institute_id)->where('project_id', $project->id)->whereKey($repositoryId)->exists();
            if (! $ok) {
                throw WorkException::invalid('The repository must belong to this project.');
            }
        }

        return ReferenceGenerator::insertWithReference('dev_requirements', 'REQ', $project->sub_institute_id, fn (string $ref) => DevRequirement::create([
            'sub_institute_id' => $project->sub_institute_id,
            'project_id' => $project->id,
            'repository_id' => $repositoryId,
            'reference' => $ref,
            'title' => $title,
            'body' => $body,
            'type' => $type,
            'priority' => self::priority($data['priority'] ?? 3),
            'status' => RequirementStatus::Draft->value,
            'created_by' => $scope->userId,
        ]));
    }

    public function find(McpRequestContext $scope, int $requirementId): DevRequirement
    {
        $requirement = DevRequirement::forInstitute($scope->selectedInstituteId)->find($requirementId);
        if ($requirement === null) {
            throw WorkException::notFound('The requirement');
        }

        return $requirement;
    }

    /** @param array{project_id?: int|null, status?: string|null} $filters */
    public function list(McpRequestContext $scope, array $filters = [], int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $q = DevRequirement::forInstitute($scope->selectedInstituteId)->orderByDesc('id');
        if (! empty($filters['project_id'])) {
            $q->where('project_id', (int) $filters['project_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', (string) $filters['status']);
        }

        return $q->paginate(max(1, min(100, $perPage)), ['*'], 'page', max(1, $page));
    }

    /** Move along the status machine; anything off its edges is a conflict. */
    public function transition(McpRequestContext $scope, int $requirementId, RequirementStatus $to): DevRequirement
    {
        return $this->move($this->find($scope, $requirementId), $to);
    }

    public function move(DevRequirement $requirement, RequirementStatus $to): DevRequirement
    {
        $from = RequirementStatus::from($requirement->status);
        if ($from === $to) {
            return $requirement;
        }
        if (! $from->canMoveTo($to)) {
            throw WorkException::conflict("A requirement cannot move from {$from->value} to {$to->value}.");
        }
        $requirement->forceFill(['status' => $to->value])->save();

        return $requirement;
    }

    /**
     * The analyst asked questions: keep them and park the requirement until someone answers.
     *
     * @param  array<int, string>  $questions
     */
    public function askForClarification(DevRequirement $requirement, array $questions): DevRequirement
    {
        $questions = array_values(array_slice(array_filter(array_map(static fn ($q) => mb_substr(trim((string) $q), 0, 300), $questions)), 0, 5));
        if ($questions === []) {
            throw WorkException::invalid('A clarification request needs at least one question.');
        }
        $requirement->forceFill(['clarification_questions' => $questions, 'clarification_answers' => null]);

        return $this->move($requirement, RequirementStatus::NeedsClarification);
    }

    /**
     * Record answers to the analyst's questions, one per question. The requirement stays where it is; starting the
     * analysis again is a separate, explicit step.
     *
     * @param  array<int, string>  $answers
     */
    public function answerClarifications(McpRequestContext $scope, int $requirementId, array $answers): DevRequirement
    {
        $requirement = $this->find($scope, $requirementId);
        if ($requirement->status !== RequirementStatus::NeedsClarification->value) {
            throw WorkException::conflict('This requirement is not waiting for clarification.');
        }
        $questions = (array) ($requirement->clarification_questions ?? []);
        $answers = array_values($answers);
        if (count($answers) !== count($questions)) {
            throw WorkException::invalid(sprintf('Answer each of the %d question(s).', count($questions)));
        }
        foreach ($answers as $i => $answer) {
            $answer = trim((string) $answer);
            if ($answer === '' || mb_strlen($answer) > 1000) {
                throw WorkException::invalid('Each answer must be 1-1000 characters.');
            }
            $answers[$i] = $answer;
        }
        $requirement->forceFill(['clarification_answers' => $answers])->save();

        return $requirement;
    }

    public static function priority(mixed $value): int
    {
        $p = (int) $value;
        if ($p < 1 || $p > 4) {
            throw WorkException::invalid('Priority must be 1 (highest) to 4 (lowest).');
        }

        return $p;
    }
}
