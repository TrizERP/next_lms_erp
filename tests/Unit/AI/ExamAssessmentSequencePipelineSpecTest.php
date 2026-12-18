<?php

namespace Tests\Unit\AI;

use App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline as P;
use PHPUnit\Framework\TestCase;

/** The Exam & Assessment workflow: its agent descriptors (what the dashboard renders) and the pure question selection. No database. */
class ExamAssessmentSequencePipelineSpecTest extends TestCase
{
    private function agents(): array
    {
        return (new \ReflectionClass(P::class))->newInstanceWithoutConstructor()->agents();
    }

    /** @return list<array<string,mixed>> */
    private function pool(): array
    {
        $pool = [];
        $id = 1;
        foreach ([1 => 'Easy', 2 => 'Medium', 3 => 'Hard'] as $concept => $level) {
            for ($i = 0; $i < 10; $i++) {
                $pool[] = ['id' => $id++, 'concept_id' => $concept, 'format_code' => $i % 2 ? 'mcq' : 'tf', 'difficulty' => $i < 4 ? 'Easy' : ($i < 8 ? 'Medium' : 'Hard'), 'marks' => 2, 'question' => "Q{$id}"];
            }
        }

        return $pool;
    }

    public function test_it_is_four_agents_that_each_do_one_step_of_the_manual_work(): void
    {
        $agents = $this->agents();

        $this->assertSame([1, 2, 3, 4], array_keys($agents));
        $this->assertSame(['Question Bank Reader', 'Question Generator', 'Paper Builder', 'Paper Validator & Publisher'], array_column($agents, 'name'));
        $this->assertSame(['agt_ea_bank_reader', 'agt_ea_generator', 'agt_ea_builder', 'agt_ea_publisher'], array_column($agents, 'agent_id'));
        foreach ($agents as $n => $a) {
            $this->assertSame($n, $a['order']);
            foreach (['purpose', 'tasks', 'tables', 'receives', 'produces', 'stored', 'passes_to', 'validation', 'safeguards'] as $key) {
                $this->assertArrayHasKey($key, $a, "Agent {$n} has no '{$key}'");
            }
            $this->assertNotEmpty($a['tasks']);
            $this->assertNotEmpty($a['validation']);
        }
    }

    public function test_the_two_writing_agents_are_approval_gated(): void
    {
        $agents = $this->agents();

        $this->assertStringContainsString('lms_question_master', $agents[2]['stored']);
        $this->assertStringContainsString('after the work was approved', implode(' ', $agents[2]['safeguards']));
        $this->assertStringContainsString('question_paper', $agents[4]['stored']);
        $this->assertStringContainsString('after the validated papers were approved', implode(' ', $agents[4]['safeguards']));
        $this->assertSame('Paper Validator & Publisher', \App\Services\Lms\ExamAssessmentAgentPipelineService::QP_AGENT[0]);
    }

    public function test_selection_gives_the_asked_count_without_duplicates_and_covers_every_concept(): void
    {
        $pick = P::selectQuestions($this->pool(), 9, 30, 20);

        $this->assertCount(9, $pick['ids']);
        $this->assertSame($pick['ids'], array_values(array_unique($pick['ids'])));
        $byId = array_column($this->pool(), null, 'id');
        $this->assertSame([1, 2, 3], array_values(array_unique(array_map(fn ($id) => $byId[$id]['concept_id'], $pick['ids']))) === [1, 2, 3] ? [1, 2, 3] : []);
    }

    public function test_selection_follows_the_difficulty_mix_the_pool_can_supply(): void
    {
        $pool = $this->pool();
        $pick = P::selectQuestions($pool, 10, 30, 20);
        $byId = array_column($pool, null, 'id');
        $got = array_count_values(array_map(fn ($id) => P::bucketOf($byId[$id]['difficulty']), $pick['ids']));

        $this->assertSame(3, $got['easy']);
        $this->assertSame(2, $got['hard']);
        $this->assertSame(5, $got['medium']);
    }

    public function test_selection_is_deterministic_and_never_exceeds_the_pool(): void
    {
        $this->assertSame(P::selectQuestions($this->pool(), 12, 30, 20), P::selectQuestions($this->pool(), 12, 30, 20));
        $this->assertCount(30, P::selectQuestions($this->pool(), 500, 30, 20)['ids']);
        $this->assertSame([], P::selectQuestions([], 5, 30, 20)['ids']);
    }

    public function test_a_level_the_pool_cannot_supply_is_made_up_by_the_others(): void
    {
        $pool = array_values(array_filter($this->pool(), fn ($q) => $q['difficulty'] !== 'Hard'));
        $pick = P::selectQuestions($pool, 10, 30, 20);

        $this->assertCount(10, $pick['ids']);
        $this->assertSame(0, $pick['quota']['hard']);
    }

    public function test_homework_assignment_project_and_worksheet_get_distinct_ten_question_sets(): void
    {
        $config = require dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'exam_paper_types.php';
        $types = $config['types'];
        foreach (['homework', 'assignment', 'project', 'worksheet'] as $requiredType) {
            $this->assertContains($requiredType, $types);
        }

        $pool = [];
        for ($id = 1; $id <= 100; $id++) {
            $pool[] = [
                'id' => $id,
                'concept_id' => (int) ceil($id / 10),
                'format_code' => 'mcq',
                'difficulty' => ['Easy', 'Medium', 'Hard'][$id % 3],
                'marks' => 1,
                'question' => "Question {$id}",
            ];
        }

        $sets = P::selectDistinctQuestionSets($pool, $types, 10, 30, 20);
        $questionIds = [];
        foreach ($sets as $ids) {
            $this->assertCount(10, $ids);
            $questionIds = array_merge($questionIds, $ids);
        }

        $this->assertCount(count($types) * 10, $questionIds);
        $this->assertCount(count($questionIds), array_unique($questionIds));
    }

    public function test_missing_paper_backfill_only_targets_completed_chapters(): void
    {
        $chapters = [
            ['id' => 11, 'state' => 'done'],
            ['id' => 12, 'state' => 'running'],
            ['id' => 13, 'state' => 'pending'],
            ['id' => 14, 'state' => 'failed'],
            ['id' => 15, 'state' => 'skipped'],
            ['id' => 0, 'state' => 'done'],
        ];

        $this->assertSame([11], array_column(P::completedQueueChapters($chapters), 'id'));
    }

    public function test_queue_progress_counts_standards_and_chapters_across_completed_processing_and_pending(): void
    {
        $chapters = [
            ['id' => 1, 'name' => 'Module 1', 'standard_id' => 6, 'standard' => 'Standard 6', 'subject_id' => 1, 'subject' => 'Science', 'state' => 'skipped', 'papers' => 0],
            ['id' => 2, 'name' => 'World of Science', 'standard_id' => 6, 'standard' => 'Standard 6', 'subject_id' => 1, 'subject' => 'Science', 'state' => 'done', 'papers' => 8],
            ['id' => 3, 'name' => 'Living World', 'standard_id' => 7, 'standard' => 'Standard 7', 'subject_id' => 1, 'subject' => 'Science', 'state' => 'done', 'papers' => 8],
            ['id' => 4, 'name' => 'Materials', 'standard_id' => 7, 'standard' => 'Standard 7', 'subject_id' => 1, 'subject' => 'Science', 'state' => 'running', 'papers' => 0],
            ['id' => 5, 'name' => 'Magnets', 'standard_id' => 7, 'standard' => 'Standard 7', 'subject_id' => 1, 'subject' => 'Science', 'state' => 'pending', 'papers' => 0],
            ['id' => 6, 'name' => 'Motion', 'standard_id' => 8, 'standard' => 'Standard 8', 'subject_id' => 1, 'subject' => 'Science', 'state' => 'pending', 'papers' => 0],
        ];

        $progress = P::computeQueueProgress($chapters);

        $this->assertSame([
            'total' => 6,
            'completed' => 3,
            'done' => 2,
            'skipped' => 1,
            'failed' => 0,
            'processing' => 1,
            'pending' => 2,
            'papers_saved' => 16,
        ], $progress['chapters']);

        $this->assertSame([
            'total' => 3,
            'completed' => 1,
            'processing' => 1,
            'pending' => 1,
        ], $progress['standards']);

        $this->assertSame('completed', $progress['standards_list'][0]['status']);
        $this->assertSame('processing', $progress['standards_list'][1]['status']);
        $this->assertSame('pending', $progress['standards_list'][2]['status']);
    }

    public function test_a_priority_chapter_runs_in_isolation_and_restores_the_original_queue(): void
    {
        $original = [
            'status' => 'running',
            'index' => 1,
            'run_id' => 'original-run',
            'chapters' => [
                ['id' => 11, 'state' => 'done', 'papers' => 8],
                ['id' => 12, 'state' => 'pending', 'papers' => 0],
                ['id' => 13, 'state' => 'pending', 'papers' => 0],
            ],
            'agent_statuses' => [['order' => 1, 'status' => 'completed']],
            'options' => ['easy_pct' => 30, 'hard_pct' => 20],
            'ctx' => ['user' => 7],
        ];

        $isolated = P::suspendQueueForPriority(
            $original,
            ['id' => 99, 'name' => 'Priority', 'state' => 'pending', 'papers' => 0],
            ['chapter_id' => 99, 'chapter_name' => 'Priority', 'state' => 'running'],
        );

        $this->assertSame('running', $isolated['status']);
        $this->assertSame(0, $isolated['index']);
        $this->assertSame([99], array_column($isolated['chapters'], 'id'));
        $this->assertSame('paused', $isolated['paused_loop']['status']);
        $this->assertSame([11, 12, 13], array_column($isolated['paused_loop']['chapters'], 'id'));
        $this->assertSame(1, $isolated['paused_loop']['index']);
        $this->assertSame('original-run', $isolated['paused_loop']['run_id']);

        $isolated['priority'] = array_merge($isolated['priority'], [
            'state' => 'completed',
            'run_id' => 'priority-run',
            'papers_saved' => 4,
        ]);
        $restored = P::restorePausedQueueAfterPriority($isolated);

        $this->assertSame('running', $restored['status']);
        $this->assertSame(1, $restored['index']);
        $this->assertSame('original-run', $restored['run_id']);
        $this->assertSame([11, 12, 13], array_column($restored['chapters'], 'id'));
        $this->assertSame(['user' => 7], $restored['ctx']);
        $this->assertSame('completed', $restored['priority']['state']);
        $this->assertSame('priority-run', $restored['priority']['run_id']);
        $this->assertSame(4, $restored['priority']['papers_saved']);
    }

    public function test_a_completed_original_queue_remains_completed_after_priority_run(): void
    {
        $isolated = P::suspendQueueForPriority([
            'status' => 'completed',
            'index' => 2,
            'chapters' => [['id' => 11, 'state' => 'done'], ['id' => 12, 'state' => 'done']],
        ], ['id' => 99, 'name' => 'Priority'], [
            'chapter_id' => 99,
            'chapter_name' => 'Priority',
            'state' => 'failed',
        ]);
        $isolated['priority']['state'] = 'failed';

        $restored = P::restorePausedQueueAfterPriority($isolated);

        $this->assertSame('completed', $restored['status']);
        $this->assertSame(2, $restored['index']);
        $this->assertSame([11, 12], array_column($restored['chapters'], 'id'));
        $this->assertSame('failed', $restored['priority']['state']);
    }

    public function test_a_running_agent_is_reset_when_the_paused_queue_resumes(): void
    {
        $isolated = P::suspendQueueForPriority([
            'status' => 'running',
            'index' => 0,
            'chapters' => [['id' => 11, 'state' => 'pending']],
            'agent_statuses' => [['order' => 1, 'status' => 'running']],
        ], ['id' => 99, 'name' => 'Priority'], [
            'chapter_id' => 99,
            'chapter_name' => 'Priority',
            'state' => 'skipped',
        ]);
        $isolated['priority']['state'] = 'skipped';

        $restored = P::restorePausedQueueAfterPriority($isolated);

        $this->assertSame('pending', $restored['agent_statuses'][0]['status']);
    }

    public function test_auto_approve_option_is_supported_by_pipeline(): void
    {
        $method = (new \ReflectionClass(P::class))->getMethod('optionKeys');
        $method->setAccessible(true);
        $instance = (new \ReflectionClass(P::class))->newInstanceWithoutConstructor();

        $this->assertContains('auto_approve', $method->invoke($instance));
    }
}
