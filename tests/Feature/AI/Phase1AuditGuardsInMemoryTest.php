<?php

namespace Tests\Feature\AI;

use PHPUnit\Framework\TestCase;

/** Source-level guards for the Phase 1 fixes; no DB, no network. */
final class Phase1AuditGuardsInMemoryTest extends TestCase
{
    private function src(string $path): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__, 3).'/'.$path));
    }

    public function test_policy_update_and_destroy_require_an_administrator(): void
    {
        $s = $this->src('app/Http/Controllers/AI/AiPolicyController.php');
        foreach (['public function update(', 'public function destroy('] as $sig) {
            $body = substr($s, strpos($s, $sig), 400);
            $this->assertStringContainsString('! $scope->isAdmin', $body, $sig);
            $this->assertStringContainsString('403', $body, $sig);
        }
    }

    public function test_audit_redacts_common_secret_keys(): void
    {
        $s = $this->src('app/Services/Mcp/McpAuditService.php');
        foreach (['secret', 'api_key', 'otp', 'authorization'] as $k) {
            $this->assertStringContainsString("'$k'", $s);
        }
    }
}
