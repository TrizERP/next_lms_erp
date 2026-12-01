<?php

namespace Tests\Unit;

use App\Mcp\Tools\FeesCollectionReportTool;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\FeesCollectionReportService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/**
 * `tbluser.is_admin` is empty for every user, so the MCP context calls a real school administrator
 * "staff". The admin-only tools (fees, payroll, leave, writes) used to refuse them with "You do not
 * have permission to use this MCP tool", which is what made the dashboard assistant answer
 * "I could not answer that" to "What are the three most important things I should do today?".
 */
class McpAdminToolAuthorizeTest extends TestCase
{
    private function context(string $role, ?int $profileId, bool $isAdmin = false): McpRequestContext
    {
        return new McpRequestContext(
            userId: 1,
            role: $role,
            selectedInstituteId: 1,
            allowedInstituteIds: [1],
            userProfileId: $profileId,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: $isAdmin,
            isStudent: false,
        );
    }

    private function authorize(McpRequestContext $context): void
    {
        $tool = new FeesCollectionReportTool(Mockery::mock(FeesCollectionReportService::class));
        $method = new ReflectionMethod($tool, 'authorize');
        $method->setAccessible(true);
        $method->invoke($tool, $context);
    }

    public function test_a_real_administrator_whose_token_has_no_is_admin_flag_may_use_a_fees_tool(): void
    {
        // Profile 1 chains to itself, so no database lookup is needed.
        $this->authorize($this->context('staff', 1));

        $this->addToAssertionCount(1);
    }

    public function test_a_teacher_is_still_refused_a_fees_tool(): void
    {
        $this->app->instance(AdministratorCheck::class, new class extends AdministratorCheck {
            protected function chainsToProfileOne(int $profileId): bool
            {
                return false;
            }
        });

        $this->expectException(AuthorizationException::class);
        $this->authorize($this->context('staff', 7));
    }
}
