<?php

namespace Tests\Unit\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotCatalog;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Sandbox\PathGuard;
use App\Domain\AI\DevPilot\Work\AnalysisValidator;
use App\Domain\AI\DevPilot\Work\AwaitingPersonException;
use App\Domain\AI\DevPilot\Work\PriorityScorer;
use App\Domain\AI\DevPilot\Work\TaskType;
use App\Domain\AI\Orchestration\AwaitsApproval;
use PHPUnit\Framework\TestCase;

/** The Requirement Analyst's validator, the Development Manager's priority rule and the pause message. All pure. */
final class AnalysisRulesTest extends TestCase
{
    private function validator(int $maxTasks = 5, int $maxSubtasks = 2): AnalysisValidator
    {
        return new AnalysisValidator(new PathGuard('', new DevPilotPolicy([])), $maxTasks, $maxSubtasks);
    }

    public function test_a_clean_analysis_passes_through_intact(): void
    {
        $a = $this->validator()->validate([
            'summary' => 'Export receipts',
            'functional_requirements' => ['Export CSV'],
            'technical_requirements' => ['Stream large files'],
            'user_stories' => [['ref' => 'US-1', 'as_a' => 'accountant', 'i_want' => 'to export receipts', 'so_that' => 'I can reconcile',
                'acceptance_criteria' => [['given' => 'receipts exist', 'when' => 'I export', 'then' => 'a CSV downloads']], 'priority' => 2]],
            'implementation_steps' => ['Add exporter', 'Add route'],
            'tasks' => [
                ['ref' => 'code', 'title' => 'Write exporter', 'task_type' => 'coding', 'story_ref' => 'US-1', 'affected_files' => ['src/Export.php'], 'priority' => 2],
                ['ref' => 'test', 'title' => 'Test exporter', 'task_type' => 'testing', 'depends_on' => ['code']],
            ],
            'risks' => ['Large exports'],
            'needs_clarification' => false,
        ]);

        $this->assertSame([], $a['warnings']);
        $this->assertSame('US-1', $a['user_stories'][0]['ref']);
        $this->assertSame('a CSV downloads', $a['user_stories'][0]['acceptance_criteria'][0]['then']);
        $this->assertSame(['code', 'test'], array_column($a['tasks'], 'ref'));
        $this->assertSame(['code'], $a['tasks'][1]['depends_on']);
        $this->assertSame('US-1', $a['tasks'][0]['story_ref']);
        $this->assertFalse($a['needs_clarification']);
    }

    public function test_untrusted_parts_are_corrected_and_reported(): void
    {
        $a = $this->validator(3, 1)->validate([
            'user_stories' => [['i_want' => ''], ['i_want' => 'x', 'acceptance_criteria' => []]],
            'tasks' => [
                ['ref' => 'a b', 'title' => 'Code', 'type' => 'Implementation', 'affected_files' => ['src/A.php', '../../etc/passwd', '.env'], 'story_ref' => 'US-9',
                    'depends_on' => ['ghost', 'a_b'], 'subtasks' => [['title' => 'One', 'task_type' => 'code'], ['title' => 'Two', 'task_type' => 'code']]],
                ['ref' => 'a b', 'title' => 'Duplicate ref', 'task_type' => 'qa'],
                ['title' => 'Unknown', 'task_type' => 'painting'],
                ['title' => '', 'task_type' => 'coding'],
                ['title' => 'Fourth', 'task_type' => 'review'],
                ['title' => 'Over the cap', 'task_type' => 'review'],
            ],
            'needs_clarification' => true,   // with no questions this is ignored
        ]);

        $this->assertCount(1, $a['user_stories']);
        $this->assertSame(['a_b', 'a_b_2', 't5'], array_column($a['tasks'], 'ref'), 'refs made safe and unique; bad tasks dropped; capped at 3');
        $this->assertSame('coding', $a['tasks'][0]['task_type']);
        $this->assertSame('testing', $a['tasks'][1]['task_type']);
        $this->assertSame(['src/A.php'], $a['tasks'][0]['affected_files']);
        $this->assertNull($a['tasks'][0]['story_ref']);
        $this->assertSame([], $a['tasks'][0]['depends_on']);
        $this->assertCount(1, $a['tasks'][0]['subtasks']);
        $this->assertFalse($a['needs_clarification']);

        $joined = implode("\n", $a['warnings']);
        foreach (['no "I want"', 'no testable acceptance criteria', 'unknown type "painting"', 'no title', 'unsafe path', 'unknown story US-9', 'dependency on ghost', 'first 3 tasks', 'first 1 subtasks', 'names no files'] as $expected) {
            $this->assertStringContainsString($expected, $joined);
        }
    }

    public function test_a_dependency_cycle_is_cleared_not_kept(): void
    {
        $a = $this->validator()->validate(['tasks' => [
            ['ref' => 'a', 'title' => 'A', 'task_type' => 'coding', 'affected_files' => ['a.php'], 'depends_on' => ['b']],
            ['ref' => 'b', 'title' => 'B', 'task_type' => 'coding', 'affected_files' => ['b.php'], 'depends_on' => ['a']],
        ]]);
        $this->assertSame([[], []], array_column($a['tasks'], 'depends_on'));
        $this->assertStringContainsString('cycle', implode(' ', $a['warnings']));
    }

    public function test_clarification_needs_real_questions(): void
    {
        $a = $this->validator()->validate(['needs_clarification' => true, 'questions' => ['Which term?', '', 'Which format?']]);
        $this->assertTrue($a['needs_clarification']);
        $this->assertSame(['Which term?', 'Which format?'], $a['questions']);
    }

    public function test_priority_scores_favour_urgent_unblocking_and_approval_work(): void
    {
        $plan = [
            ['ref' => 'code', 'task_type' => 'coding', 'priority' => 3, 'depends_on' => [], 'affected_files' => ['src/A.php'], 'subtasks' => []],
            ['ref' => 'test', 'task_type' => 'testing', 'priority' => 3, 'depends_on' => ['code'], 'affected_files' => [], 'subtasks' => []],
            ['ref' => 'review', 'task_type' => 'review', 'priority' => 3, 'depends_on' => ['test'], 'affected_files' => [], 'subtasks' => []],
            ['ref' => 'config', 'task_type' => 'coding', 'priority' => 3, 'depends_on' => [], 'affected_files' => ['config/x.php'], 'subtasks' => []],
            ['ref' => 'urgent', 'task_type' => 'review', 'priority' => 1, 'depends_on' => [], 'affected_files' => [], 'subtasks' => [
                ['ref' => 'urgent_1', 'task_type' => 'coding', 'priority' => 1, 'depends_on' => [], 'affected_files' => ['u.php']],
            ]],
        ];
        $s = PriorityScorer::score($plan, static fn (array $n) => in_array('config/x.php', (array) ($n['affected_files'] ?? []), true));

        $this->assertSame(32.0, $s['code']);    // 20 + 2 dependants x 5 + coding 2
        $this->assertSame(26.0, $s['test']);    // 20 + 1 x 5 + testing 1
        $this->assertSame(20.0, $s['review']);
        $this->assertSame(25.0, $s['config']);  // 20 + approval 3 + coding 2
        $this->assertSame(40.0, $s['urgent']);
        $this->assertSame(42.0, $s['urgent_1']);
        $this->assertGreaterThan($s['test'], $s['code'], 'work that unblocks more comes first');

        // Even a cyclic plan terminates.
        $cyclic = [['ref' => 'x', 'task_type' => 'coding', 'priority' => 3, 'depends_on' => ['y'], 'subtasks' => []], ['ref' => 'y', 'task_type' => 'coding', 'priority' => 3, 'depends_on' => ['x'], 'subtasks' => []]];
        $this->assertCount(2, PriorityScorer::score($cyclic, static fn () => false));
    }

    public function test_a_pause_reads_as_an_approval_wait_to_the_console(): void
    {
        $e = AwaitingPersonException::planApproval(42, 'REQ-2026-0001');
        $this->assertInstanceOf(AwaitsApproval::class, $e);
        // The same pattern lib/intelligence/dev-pilot.ts uses to recognise a wait.
        $this->assertMatchesRegularExpression('/^Awaiting human approval \[([a-z_]+-[a-f0-9]{16})\] \(([a-z_]+)\): ?/', $e->getMessage());
        $this->assertStringContainsString('[task_plan-000000000000002a] (task_plan)', $e->getMessage());

        $c = AwaitingPersonException::clarification(7, ['Which term?']);
        $this->assertStringContainsString('[clarification-0000000000000007] (clarification): Answer the analyst\'s question(s): Which term?', $c->getMessage());
    }

    public function test_the_catalog_and_the_work_model_agree_on_roles(): void
    {
        $this->assertSame(TaskType::AGENT_BY_ROLE, array_flip(DevPilotCatalog::ROLES));
        $keys = array_column(DevPilotCatalog::definitions(), 'agent_key');
        foreach (TaskType::AGENT_BY_ROLE as $agentKey) {
            $this->assertContains($agentKey, $keys, "{$agentKey} is mapped to a role but not registered");
        }
        foreach (DevPilotCatalog::definitions() as $def) {
            $this->assertSame('object', $def['input_schema']['type']);
            $this->assertContains('summary', $def['output_schema']['required']);
        }
    }
}
