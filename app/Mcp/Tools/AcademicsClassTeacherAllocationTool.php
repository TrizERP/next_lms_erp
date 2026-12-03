<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\ClassTeacherService;
use App\Services\Mcp\McpRequestContext;

/**
 * Which classes have a class teacher, and which do not.
 *
 * `academics.class_teachers` answers a different question: who TEACHES a class, from the timetable. A class teacher is the one
 * person responsible for a class, recorded in `class_teacher`, and the two are not the same list. This reads the class teacher
 * records against the classes that have students this year, so a class with students and no class teacher can be named.
 * Changes nothing.
 */
class AcademicsClassTeacherAllocationTool extends AbstractMcpTool
{
    public function __construct(private readonly ClassTeacherService $service)
    {
    }

    public function name(): string
    {
        return 'academics.class_teacher_allocation';
    }

    public function description(): string
    {
        return 'Every class (standard and division) that has students this academic year, with its class teacher or teachers, '
            . 'and the classes that have none. Not the same as academics.class_teachers, which lists who teaches a class from '
            . 'the timetable. Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300, 'default' => 200],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'teacher.read'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->allocation($context, $arguments);
    }
}
