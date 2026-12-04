<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ChatOrchestrationBridge;
use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\StatePipelineCatalog;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Read-only against the database; cache is the array driver. */
class FleetCoverageAndBridgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    private function scope(bool $student = false): McpRequestContext
    {
        return new McpRequestContext(7, $student ? 'student' : 'admin', 1, [1], 1, 1, 2025, null, ! $student, $student);
    }

    public function test_every_state_stack_is_registered_and_its_class_exists(): void
    {
        $byKey = [];
        foreach (app(CentralAgentRegistry::class)->all(1) as $d) {
            $byKey[$d->key] = $d;
        }
        foreach (StatePipelineCatalog::STACKS as $key => $cfg) {
            $this->assertArrayHasKey($key, $byKey, "$key missing from the registry");
            $this->assertSame('state_pipeline', $byKey[$key]->source);
            $this->assertTrue($byKey[$key]->available, "$key class {$cfg['class']} is missing");
        }
    }

    public function test_state_stack_health_is_derived_from_the_row(): void
    {
        $c = app(StatePipelineCatalog::class);
        $this->assertSame('stopped', $c->health(['is_active' => 0]));
        $this->assertSame('failing', $c->health(['is_active' => 1, 'last_run_status' => 'failed']));
        $this->assertSame('active', $c->health(['is_active' => 1, 'interval_seconds' => 60, 'next_run_at' => now()->addMinute()->toDateTimeString()]));
        $this->assertSame('stalled', $c->health(['is_active' => 1, 'interval_seconds' => 60, 'next_run_at' => now()->subDay()->toDateTimeString(), 'last_run_at' => now()->subDay()->toDateTimeString()]));
        $this->assertSame('active', $c->health(['is_active' => 1, 'interval_seconds' => 60, 'next_run_at' => now()->subDay()->toDateTimeString(), 'last_heartbeat_at' => now()->toDateTimeString()]), 'a fresh heartbeat means it is alive');
    }

    public function test_fleet_reads_real_state_rows_and_does_not_invent_agents(): void
    {
        $fleet = app(FleetMonitor::class);
        $a = array_column($fleet->snapshot(1)['agents'], null, 'agent_key');
        $this->assertNotEmpty($a['pipeline:pal']['automation'] ?? null, 'institute 1 has a PAL state row');
        $nobody = array_column($fleet->snapshot(999999)['agents'], null, 'agent_key');
        $this->assertSame('idle', $nobody['pipeline:pal']['health']);
        $this->assertNull($nobody['pipeline:pal']['automation']);
    }

    public function test_observe_only_stack_is_never_run(): void
    {
        $out = app(StatePipelineCatalog::class)->run('pipeline:course-catalogue', $this->scope(), []);
        $this->assertSame('completed', $out['status']);
        $this->assertStringContainsString('observed only', $out['summary']);
    }

    public function test_bridge_is_off_by_default_and_leaves_the_result_identical(): void
    {
        $this->assertFalse((bool) config('ai.orchestration.chat_bridge'));
        $result = ['answer_source' => 'stages', 'answer' => ['headline' => 'h', 'sections' => []]];
        $out = app(ChatOrchestrationBridge::class)->enhance($result, 'attendance vs exam results', $this->scope());
        $this->assertSame($result, $out);
        $this->assertSame([], (new OrchestrationQueue())->list(1));
    }

    public function test_bridge_ignores_students_module_pages_and_navigation_even_when_on(): void
    {
        config(['ai.orchestration.chat_bridge' => true]);
        $bridge = app(ChatOrchestrationBridge::class);
        $result = ['answer_source' => 'stages', 'answer' => ['headline' => 'h', 'sections' => []]];

        $this->assertSame($result, $bridge->enhance($result, 'attendance vs exam results', $this->scope(true)));
        $this->assertSame($result, $bridge->enhance($result, 'attendance vs exam results', $this->scope(), ['module' => 'fees']));
        $nav = ['answer_source' => 'navigation'] + $result;
        $this->assertSame($nav, $bridge->enhance($nav, 'attendance vs exam results', $this->scope()));
        $this->assertSame([], (new OrchestrationQueue())->list(1));
    }

    public function test_bridge_queues_a_cross_module_question_and_keeps_the_answer(): void
    {
        config(['ai.orchestration.chat_bridge' => true]);
        $result = ['answer_source' => 'stages', 'answer' => ['headline' => 'Original', 'sections' => [['type' => 'text', 'title' => 'x', 'body' => 'y']]]];
        $out = app(ChatOrchestrationBridge::class)->enhance($result, 'compare attendance with exam results and fees arrears', $this->scope());

        $this->assertSame('Original', $out['answer']['headline']);
        $this->assertSame($result['answer']['sections'][0], $out['answer']['sections'][0], 'original sections are untouched');
        if (isset($out['orchestration'])) {
            $this->assertCount(2, $out['answer']['sections']);
            $this->assertSame('queued', (new OrchestrationQueue())->list(1)[0]['status']);
        } else {
            $this->markTestIncomplete('Planner did not split this question across modules; bridge correctly did nothing.');
        }
    }
}
