<?php

namespace Tests\Unit\AI\Orchestration;

use App\Domain\AI\Orchestration\ChatOrchestrationBridge;
use App\Domain\AI\Orchestration\GoalPlanner;
use PHPUnit\Framework\TestCase;

final class GoalAndBridgePureTest extends TestCase
{
    public function test_plan_validation_drops_unknown_agents_duplicates_bad_edges_and_write_switches(): void
    {
        $plan = GoalPlanner::validate([
            'intent' => 'x',
            'tasks' => [
                ['task_id' => 'a', 'agent_key' => 'fees', 'input' => ['limit' => 5, 'persist' => true, 'n' => ['send' => 1, 'ok' => 2]]],
                ['task_id' => 'b', 'agent_key' => 'ghost'],
                ['task_id' => 'c', 'agent_key' => 'fees', 'input' => ['limit' => 5, 'n' => ['ok' => 2]]],
                ['task_id' => 'd', 'agent_key' => 'att', 'depends_on' => ['a', 'zzz', 'd']],
            ],
        ], ['fees', 'att'], 5);

        $this->assertSame(['a', 'd'], array_column($plan['tasks'], 'task_id'));
        $this->assertSame(['limit' => 5, 'n' => ['ok' => 2]], $plan['tasks'][0]['input']);
        $this->assertSame(['a'], $plan['tasks'][1]['depends_on']);
    }

    public function test_plan_validation_caps_tasks_and_breaks_cycles(): void
    {
        $plan = GoalPlanner::validate(['tasks' => [
            ['task_id' => 'a', 'agent_key' => 'fees', 'depends_on' => ['b']],
            ['task_id' => 'b', 'agent_key' => 'att', 'depends_on' => ['a']],
        ]], ['fees', 'att'], 5);
        $this->assertSame([[], []], array_column($plan['tasks'], 'depends_on'));

        $capped = GoalPlanner::validate(['tasks' => [
            ['agent_key' => 'fees', 'input' => ['i' => 1]], ['agent_key' => 'fees', 'input' => ['i' => 2]], ['agent_key' => 'fees', 'input' => ['i' => 3]],
        ]], ['fees'], 2);
        $this->assertCount(2, $capped['tasks']);
    }

    public function test_bridge_sections_and_payload_describe_a_partial_run(): void
    {
        $run = [
            'run_reference' => 'R1', 'status' => 'partial', 'final_answer' => 'Summary',
            'tasks' => [
                ['task_id' => 't1', 'agent_key' => 'a', 'agent_name' => 'A', 'status' => 'completed', 'attempts' => 1],
                ['task_id' => 't2', 'agent_key' => 'b', 'agent_name' => 'B', 'status' => 'failed', 'attempts' => 2, 'error' => 'boom', 'depends_on' => ['t1']],
            ],
        ];
        $titles = array_column(ChatOrchestrationBridge::sections($run), 'title');
        $this->assertSame(['Execution plan', 'What each agent did', 'Orchestrated result', 'Not everything finished'], $titles);

        $payload = ChatOrchestrationBridge::payload($run);
        $this->assertTrue($payload['resumable']);
        $this->assertSame('R1', $payload['run_reference']);
        $this->assertCount(2, $payload['tasks']);
    }
}
