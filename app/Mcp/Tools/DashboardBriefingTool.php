<?php

namespace App\Mcp\Tools;

use App\Mcp\AbstractMcpTool;
use App\Services\Mcp\DashboardBriefingService;
use App\Services\Mcp\McpRequestContext;

/**
 * What needs a school leader today, which classes and departments need a look, and what changed since yesterday,
 * ranked from the same figures the leadership dashboards show.
 *
 * Read-only. It takes no school, year or person: those come from the caller's login, never from an argument.
 */
class DashboardBriefingTool extends AbstractMcpTool
{
    public function __construct(private readonly DashboardBriefingService $service)
    {
    }

    public function name(): string
    {
        return 'dashboard.briefing';
    }

    public function description(): string
    {
        return 'The answer to a question the caller\'s own dashboard suggests, from the dashboard\'s own figures: what to do '
            . 'today, what needs attention, what is waiting, what changed. The topics offered depend on the caller\'s role. '
            . 'Changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'topic' => [
                    'type' => 'string',
                    'enum' => DashboardBriefingService::TOPICS,
                    'description' => 'The question being asked. priorities, attention, changes (school leaders); decisions, health, fees (trustee); and the role-specific ones such as today, waiting, support_students, overdue_books, learn_today. A topic the role does not have gets that role\'s overview.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Staff and students alike: a student's briefing is about their own homework and mastery, and the service reads
     * every figure for the caller's own login. The role it builds for is decided there, not by this list.
     */
    protected function allowedRoles(): array
    {
        return ['admin', 'staff', 'student'];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'dashboard.read'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        return $this->service->briefing($context, $arguments);
    }
}
