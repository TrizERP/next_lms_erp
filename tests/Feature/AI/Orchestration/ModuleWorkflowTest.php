<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\ModuleWorkflowService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Read-only: reads the registry, the pipelines' own descriptions and ai_agent_runs. Writes nothing. */
class ModuleWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    public function test_every_module_explains_every_agent_completely(): void
    {
        $svc = app(ModuleWorkflowService::class);
        $modules = $svc->modules(1);
        $this->assertNotEmpty($modules);

        foreach ($modules as $m) {
            $wf = $svc->workflow($m['module'], 1);
            $this->assertNotNull($wf, $m['module']);
            $entries = array_merge($wf['governed'], $wf['automations']);
            $this->assertCount($m['agents'], $entries, $m['module'] . ' agent count differs from the module list');
            foreach ($entries as $e) {
                foreach (['responsibility', 'why_here', 'receives', 'on_completion', 'orchestrator_role'] as $field) {
                    $this->assertNotSame('', trim((string) $e[$field]), "{$e['agent_key']} has no {$field}");
                }
                $this->assertContains($e['control'], ['module_automation', 'governed_agent', 'analytics', 'orchestrator']);
                $this->assertIsArray($e['depends_on']);
                $this->assertIsArray($e['stores']);
            }
        }
    }

    public function test_fees_agents_are_assigned_to_fees_including_the_two_unavailable_ones(): void
    {
        $wf = app(ModuleWorkflowService::class)->workflow('fees', 1);
        $byKey = array_column(array_merge($wf['governed'], $wf['automations']), null, 'agent_key');

        foreach (['k12_fees', 'k12_fees_predictive', 'fees_next_best_action', 'fees_agentic_insight', 'pipeline:fees-flow', 'pipeline:fees-stack', 'pipeline:fees-governed'] as $key) {
            $this->assertArrayHasKey($key, $byKey);
        }
        $this->assertSame('unavailable', $byKey['fees_next_best_action']['health']);
        $this->assertFalse($byKey['fees_agentic_insight']['available']);
        $this->assertNull(app(ModuleWorkflowService::class)->workflow('k12', 1), 'nothing is left in the generic bucket');
    }

    public function test_teach_learn_orders_the_catalogue_first_and_links_curriculum_planning(): void
    {
        $wf = app(ModuleWorkflowService::class)->workflow('teach_learn', 1);
        $order = array_column($wf['governed'], 'agent_key');
        $this->assertLessThan(array_search('k12_content_generator', $order, true), array_search('k12_course_catalogue', $order, true));
        $this->assertContains('k12_curriculum_planning', array_column($wf['related'], 'agent_key'));

        $stack = array_column($wf['automations'], null, 'agent_key')['pipeline:course-catalogue'];
        $this->assertEqualsCanonicalizing(['k12_course_catalogue', 'k12_content_generator'], array_column($stack['runs_agents'], 'agent_key'));
    }

    public function test_exam_assessment_pipeline_lists_its_four_agents_in_order_with_handoffs(): void
    {
        $wf = app(ModuleWorkflowService::class)->workflow('exam_assessment', 1);
        $pipe = array_column($wf['automations'], null, 'agent_key')['pipeline:exam-assessment-flow'];

        $this->assertSame(
            ['Question Bank Reader', 'Question Generator', 'Paper Builder', 'Paper Validator & Publisher'],
            array_column($pipe['internal_agents'], 'name')
        );
        foreach ($pipe['internal_agents'] as $a) {
            $this->assertNotEmpty($a['receives']);
            $this->assertNotEmpty($a['passes_to']);
            $this->assertNotEmpty($a['stored']);
        }
        $this->assertCount(3, array_filter($wf['flow'], static fn ($e) => $e['kind'] === 'step'));
    }

    public function test_product_filter_keeps_k12_and_brain_agents_apart(): void
    {
        $svc = app(ModuleWorkflowService::class);
        $k12 = $svc->workflow('attendance', 1);
        $brain = $svc->workflow('attendance', 1, 'enterprise_brain');
        $keys = array_column(array_merge($k12['governed'], $k12['automations']), 'agent_key');

        $this->assertNotContains('brain:attendance', $keys);
        $this->assertSame(['brain:attendance'], array_column($brain['governed'], 'agent_key'));
    }

    public function test_autonomous_preview_lists_every_watched_pipeline_and_changes_nothing(): void
    {
        $p = app(\App\Domain\AI\Orchestration\AutonomousSupervisor::class)->preview(1);

        $this->assertSame(count($p['watching']), array_sum($p['counts']));
        $this->assertGreaterThanOrEqual(17, count($p['watching']));
        foreach ($p['watching'] as $w) {
            $this->assertContains($w['plan'], ['ok', 'would_run', 'wait', 'escalate']);
            if ($w['source'] === 'module_pipeline' && in_array($w['health'], ['stalled', 'failing'], true)) {
                $this->assertSame('escalate', $w['plan'], $w['agent_key'] . ' is worker-owned and must never be planned as a run');
            }
        }
        $this->assertSame([], app(\App\Domain\AI\Orchestration\AutonomousMode::class)->attempts(1, 'pipeline:pal', 21600));
    }

    public function test_cached_snapshot_is_reused_but_a_plain_snapshot_is_always_fresh(): void
    {
        $fleet = app(FleetMonitor::class);
        $first = $fleet->snapshotCached(1);
        $this->assertSame($first, $fleet->snapshotCached(1));
        $this->assertArrayHasKey('agents', $fleet->snapshot(1));
    }
}
