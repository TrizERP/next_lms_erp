<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\McpRequestContext;
use App\Services\Mcp\ResultReportService;

/**
 * How each class, or each subject, did in the current term: average, how many scored low, how many were absent.
 *
 * Read-only and anonymous: it returns counts and averages, never a child's name or mark. The school, year and term come
 * from the caller's login and the exams on record, not from an argument.
 */
class ExamsPerformanceTool extends AbstractMcpTool
{
    public function __construct(private readonly ResultReportService $service)
    {
    }

    public function name(): string
    {
        return 'exams.performance';
    }

    public function description(): string
    {
        return 'Class-wise or subject-wise exam performance for the current term: the average mark, how many entries '
            . 'scored low and how many were absent. Figures only, no child is named. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'group_by' => ['type' => 'string', 'enum' => ['class', 'subject'], 'default' => 'class'],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'result.read'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->performance($context, $arguments);
    }
}
