<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Mcp\ConfirmableMcpToolInterface;
use App\Services\Mcp\McpRequestContext;
use App\Services\Mcp\QuestionPaperAssemblyService;

/**
 * Creates a Question Paper in the Exam module from questions chosen out of a chapter's Question Master, after explicit approval.
 *
 * Two calls by design, like every confirmable tool here: the first checks the selection against the database and returns what would be
 * created (name, question count, marks, time, spread by Bloom level and difficulty, and any identical paper that already exists) and
 * creates nothing; the second spends the single-use confirmation and creates the paper, and only if the selection is still the one that
 * was approved. Staff (admin or teacher) may use it, as they may create papers by hand in the Exam module.
 */
class ExamAssessmentCreateQuestionPaperTool extends AbstractMcpTool implements ConfirmableMcpToolInterface
{
    public function __construct(private readonly QuestionPaperAssemblyService $service)
    {
    }

    public function name(): string
    {
        return QuestionPaperAssemblyService::TOOL_CREATE;
    }

    public function description(): string
    {
        return 'Create a Question Paper from questions selected out of one chapter\'s Question Master. Previews first (counts, marks, time, '
            . 'spread, any identical paper that already exists) and creates the paper only after explicit confirmation of that selection. '
            . 'Needs the chapter to have reached its target of valid questions. Never creates a second copy of an identical paper.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'chapter_id' => ['type' => 'integer', 'minimum' => 1],
                'question_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1, 'maxItems' => 500, 'description' => 'Question Master ids, all from this chapter.'],
                'paper_name' => ['type' => 'string', 'maxLength' => 250],
                'paper_desc' => ['type' => 'string', 'maxLength' => 250],
                'exam_type' => ['type' => 'string', 'maxLength' => 50, 'description' => 'The paper type. Defaults to "offline" (a printed paper), which students are not shown.'],
                'time_allowed' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'description' => 'Minutes. Defaults to a time worked out from the total marks.'],
            ],
            'required' => ['chapter_id', 'question_ids'],
            'additionalProperties' => false,
        ];
    }

    protected function isReadOnly(): bool
    {
        return false;
    }

    /** Teachers make papers by hand in the Exam module, so they may here; a student may not (the service refuses a student login too). */
    protected function allowedRoles(): array
    {
        return ['admin', 'staff'];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'approval', 'required_permission' => 'exam_assessment.create_paper', 'requires_confirmation' => true];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        return $this->preview($arguments, $context);
    }

    public function preview(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->preview($context, $arguments);
    }

    public function executeConfirmed(array $arguments, McpRequestContext $context, array $confirmation): array
    {
        $this->authorize($context);

        // What was previewed is what is created: the arguments come from the stored confirmation, not from this request.
        $payload = is_array($confirmation['arguments'] ?? null) ? $confirmation['arguments'] : $arguments;
        $fingerprint = $confirmation['preview']['data']['fingerprint'] ?? null;

        return $this->service->create($context, $payload, is_string($fingerprint) ? $fingerprint : null);
    }
}
