<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\ModuleAutomation\ModuleAutomationAdvisor;
use App\Services\Mcp\McpRequestContext;
use PHPUnit\Framework\TestCase;

/** The advisor reads a fixture analysis and a scripted model. No database, no network, no real model call. */
final class ModuleAutomationAdvisorInMemoryTest extends TestCase
{
    private function analysis(array $tables = null): array
    {
        return [
            'module' => 'hostel', 'routes_found' => 3, 'controllers' => ['App\\Http\\Controllers\\HostelController'],
            'manual_workflow' => ['views' => 2, 'mutations' => 1, 'endpoints' => [['method' => 'GET', 'uri' => 'hostel/rooms', 'action' => 'x'], ['method' => 'POST', 'uri' => 'hostel/allocate', 'action' => 'y']]],
            'tables' => $tables ?? [
                ['name' => 'hostel_rooms', 'columns' => ['id', 'sub_institute_id', 'room_no', 'status'], 'tenant_column' => 'sub_institute_id', 'access' => 'read'],
                ['name' => 'hostel_allocations', 'columns' => ['id', 'sub_institute_id', 'student_id', 'room_id'], 'tenant_column' => 'sub_institute_id', 'access' => 'read_write'],
            ],
            'unresolved_tables' => [], 'tenant_isolated' => true, 'existing_agents' => [],
        ];
    }

    private function scope(): McpRequestContext
    {
        return (new \ReflectionClass(McpRequestContext::class))->newInstanceWithoutConstructor();
    }

    private function model(?array $reply, ?array &$seen = null): DevModel
    {
        return new class($reply, $seen) implements DevModel {
            public function __construct(private ?array $reply, private ?array &$seen) {}
            public function json(McpRequestContext $scope, string $system, string $user, int $maxTokens = 3000): ?array { $this->seen = ['system' => $system, 'user' => $user]; return $this->reply; }
        };
    }

    public function test_the_model_describes_the_work_and_only_sees_real_facts(): void
    {
        $seen = null;
        $out = (new ModuleAutomationAdvisor($this->model([
            'summary' => 'Staff allocate rooms by hand.', 'manual_steps' => ['Open rooms', 'Allocate a student'],
            'suggestions' => [['title' => 'Room use', 'why' => 'See free rooms', 'prompt' => 'Read hostel_rooms and count rooms by status, then draft a report.']],
        ], $seen)))->advise($this->scope(), $this->analysis());

        $this->assertTrue($out['ai_used']);
        $this->assertSame('Staff allocate rooms by hand.', $out['summary']);
        $this->assertSame(['hostel_rooms', 'hostel_allocations'], array_column($out['data'], 'name'));
        $this->assertSame(1, count($out['suggestions']));
        $facts = json_decode($seen['user'], true);
        $this->assertSame('hostel', $facts['module']);
        $this->assertSame(['hostel_rooms', 'hostel_allocations'], array_column($facts['tables'], 'name'));
        $this->assertStringContainsString('Never invent', $seen['system']);
    }

    public function test_an_unavailable_or_unusable_model_falls_back_to_rules_and_says_so(): void
    {
        foreach ([null, ['summary' => '', 'manual_steps' => [], 'suggestions' => []], ['suggestions' => [['prompt' => 'short']]]] as $reply) {
            $out = (new ModuleAutomationAdvisor($this->model($reply)))->advise($this->scope(), $this->analysis());
            $this->assertFalse($out['ai_used']);
            $this->assertNotEmpty($out['suggestions']);
            $this->assertStringContainsString('hostel_rooms', $out['suggestions'][0]['prompt']);
            $this->assertStringContainsString('status', $out['suggestions'][0]['prompt']);
            $this->assertGreaterThanOrEqual(10, mb_strlen($out['suggestions'][0]['prompt']));
        }
        $this->assertFalse((new ModuleAutomationAdvisor(null))->advise($this->scope(), $this->analysis())['ai_used']);
    }

    public function test_a_module_with_no_resolvable_table_is_not_buildable_and_the_model_is_not_asked(): void
    {
        $seen = null;
        $out = (new ModuleAutomationAdvisor($this->model(['summary' => 'x'], $seen)))->advise($this->scope(), $this->analysis([]));
        $this->assertFalse($out['buildable']);
        $this->assertNull($seen, 'nothing real to describe, so the model is not called');
        $this->assertNotNull($out['note']);
        $this->assertSame([], $out['suggestions']);
    }
}
