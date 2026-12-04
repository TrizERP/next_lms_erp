<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\AgentDetailService;
use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\StatePipelineCatalog;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Read-only. */
class AgentDetailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    public function test_state_table_outputs_keep_only_short_scalars_never_whole_reports(): void
    {
        $out = StatePipelineCatalog::scalarOnly([
            'total_points' => 0, 'ratio' => 0.5, 'ok' => true, 'label' => 'short',
            'latest_report' => ['big' => 'nested'], 'blob' => str_repeat('x', 500),
        ]);
        $this->assertSame(['total_points' => 0, 'ratio' => 0.5, 'ok' => true, 'label' => 'short'], $out);
    }

    public function test_every_fleet_row_says_what_it_is_and_who_drives_it(): void
    {
        foreach (app(FleetMonitor::class)->snapshot(1)['agents'] as $a) {
            $this->assertArrayHasKey('purpose', $a, $a['agent_key']);
            $this->assertContains($a['control'], ['module_automation', 'governed_agent', 'analytics', 'orchestrator'], $a['agent_key']);
            if (isset($a['outputs'])) {
                foreach ($a['outputs'] as $v) {
                    $this->assertIsScalar($v, $a['agent_key'] . ' leaks a nested value into outputs');
                }
            }
        }
    }

    public function test_detail_links_teach_learn_agents_in_both_directions(): void
    {
        $svc = app(AgentDetailService::class);
        $catalogue = $svc->detail('k12_course_catalogue', 1);
        $this->assertEqualsCanonicalizing(['k12_content_generator', 'k12_curriculum_planning', 'lms.activities'], array_column($catalogue['downstream'], 'agent_key'));
        $this->assertContains('pipeline:course-catalogue', $catalogue['run_by_stacks']);

        $generator = $svc->detail('k12_content_generator', 1);
        $this->assertSame(['k12_course_catalogue'], array_column($generator['upstream'], 'agent_key'));

        $stack = $svc->detail('pipeline:course-catalogue', 1);
        $this->assertSame('module_automation', $stack['agent']['control']);
        $this->assertContains('k12_course_catalogue', $stack['runs_agents']);
    }

    public function test_detail_for_exam_assessment_reads_its_own_state_and_unknown_agents_are_null(): void
    {
        $svc = app(AgentDetailService::class);
        $d = $svc->detail('pipeline:lms-exam-assessment', 1);
        $this->assertSame(['k12_exam_assessment'], $d['runs_agents']);
        $this->assertArrayHasKey('automation', $d['agent']);
        $this->assertNull($svc->detail('not_an_agent', 1));
    }
}
