<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\AcademicStructureService;
use App\Services\Mcp\McpRequestContext;

class AcademicsSubjectsTool extends AbstractMcpTool
{
    public function __construct(private readonly AcademicStructureService $service)
    {
    }

    public function name(): string
    {
        return 'academics.subjects';
    }

    public function description(): string
    {
        return 'List the subjects taught at this institute, optionally matching a search term or limited to one '
            . 'standard (class) with standard_id. Use it for "which subjects / how many subjects are taught in standard 6?" '
            . '(find the standard id with academics.structure first) and to resolve a subject named in a question into the '
            . 'id other tools need.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'Match on subject name, code or short name.'],
                'standard_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only the subjects taught in this standard (class).'],
                'active_only' => ['type' => 'boolean', 'default' => false],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 100],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'academics.read'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->subjects($context, $arguments);
    }
}
