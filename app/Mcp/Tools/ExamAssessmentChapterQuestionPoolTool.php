<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\McpRequestContext;
use App\Services\Mcp\QuestionPaperAssemblyService;

/**
 * The questions of one chapter that can be chosen for a Question Paper, read from the Question Master, and whether the chapter is ready
 * for one (the Teach/Learn agent has brought it to its target of valid questions). Reads only.
 */
class ExamAssessmentChapterQuestionPoolTool extends AbstractMcpTool
{
    public function __construct(private readonly QuestionPaperAssemblyService $service)
    {
    }

    public function name(): string
    {
        return QuestionPaperAssemblyService::TOOL_POOL;
    }

    public function description(): string
    {
        return 'List the valid questions in the Question Master for one chapter (id, text, format, marks, Bloom level, difficulty, concept) '
            . 'so some can be chosen for a Question Paper, and say whether the chapter has reached its target number of valid questions.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'chapter_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The chapter whose questions to list. It must belong to the signed-in school.'],
            ],
            'required' => ['chapter_id'],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'exam_assessment.read'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->pool($context, $arguments);
    }
}
