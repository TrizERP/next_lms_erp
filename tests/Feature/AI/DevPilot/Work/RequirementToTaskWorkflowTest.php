<?php

namespace Tests\Feature\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\RequirementToTaskWorkflow;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Models\AutonomousDev\DevApproval;
use App\Models\AutonomousDev\DevExecutionRecord;
use App\Models\AutonomousDev\DevRequirement;
use App\Models\AutonomousDev\DevTask;
use Illuminate\Support\Facades\Cache;

/** Requirement-to-task through the real stack (see DevStackTestCase): only the language model is scripted. */
final class RequirementToTaskWorkflowTest extends DevStackTestCase
{
    // --- tests -------------------------------------------------------------------------------------------------------

    public function test_the_planning_graph_is_the_contract_the_orchestrator_is_given(): void
    {
        $tasks = RequirementToTaskWorkflow::planningTasks();
        $this->assertSame(['intake', 'analyse', 'delegate'], array_column($tasks, 'task_id'));
        $this->assertSame(['dev_manager', 'dev_requirement_analyst', 'dev_manager'], array_column($tasks, 'agent_key'));
        $this->assertSame([[], ['intake'], ['analyse']], array_map(fn ($t) => $t['depends_on'] ?? [], $tasks));
    }

    public function test_a_requirement_goes_from_analysis_through_plan_approval_to_done(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis();
        $this->scriptCodingAndReview();

        // 1. Intake and analysis run; the plan then waits for a person, and no task exists yet.
        $first = $this->workflow->start($this->scope, $r->id);
        $this->assertSame('awaiting_approval', $first['run']['status']);
        $this->assertSame('awaiting_plan_approval', $first['progress']['phase']);
        $this->assertSame(0, $first['progress']['tasks']['total']);
        $this->assertNotEmpty($r->refresh()->workspace_key);
        $this->assertSame($first['run']['run_reference'], $r->workflow_run_reference);
        $this->assertCount(1, DevApproval::where('status', 'pending')->get());

        // 2. A person approves the plan; advancing creates the tasks and runs them one at a time, to the end.
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true, 'looks right');
        $second = $this->workflow->advance($this->scope, $r->id);

        $this->assertSame('done', $r->refresh()->status, json_encode($second['run']['steps']));
        $this->assertSame('done', $second['progress']['phase']);
        $this->assertSame(3, DevTask::where('requirement_id', $r->id)->count());
        $this->assertSame(['completed'], array_values(array_unique(array_values($this->statuses($r)))));

        // Each task was run by its default agent, once, and left an execution record under the same run.
        $records = DevExecutionRecord::orderBy('id')->get();
        $this->assertSame(['dev_code_development', 'dev_testing', 'dev_code_review'], $records->pluck('agent_key')->all());
        $this->assertSame(['completed'], $records->pluck('status')->unique()->values()->all());
        $this->assertSame([$first['run']['run_reference']], $records->pluck('run_reference')->unique()->values()->all());
        $this->assertTrue($records[1]->output['passed']);

        // The orchestration run holds the three planning steps plus the three task steps, in that order.
        $agents = array_column($second['run']['steps'], 'agent_key');
        $this->assertSame(['dev_manager', 'dev_requirement_analyst', 'dev_manager', 'dev_code_development', 'dev_testing', 'dev_code_review'], $agents);
        $this->assertSame('completed', $second['run']['status']);
    }

    public function test_failing_tests_fail_the_task_and_block_what_follows_until_it_is_retried(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis();
        // A first draft that does not implement divide: the sample repo's tests fail.
        $this->model->queue('write code for one step', ['files' => [['path' => 'src/Calculator.php', 'content' => str_replace('divide', 'halve', self::CALCULATOR)]]]);
        $this->workflow->start($this->scope, $r->id);
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true);

        $run = $this->workflow->advance($this->scope, $r->id);
        $status = $this->statuses($r);
        $this->assertSame(['completed', 'failed', 'pending'], array_values($status), json_encode($run['run']['steps']));
        $failed = DevExecutionRecord::where('agent_key', 'dev_testing')->first();
        $this->assertSame('tests_failed', $failed->error_code);
        $this->assertSame('in_progress', $r->refresh()->status);
        $this->assertSame('blocked', $run['progress']['phase']);
        $this->assertSame('failed', $run['progress']['stuck'][0]['status']);

        // Advancing again retries the failed testing task as a second attempt; the finished coding task is not repeated.
        // The code is unchanged, so the tests fail again and the review stays pending.
        $again = $this->workflow->advance($this->scope, $r->id);
        $this->assertSame([1, 2], DevExecutionRecord::where('agent_key', 'dev_testing')->orderBy('attempt')->pluck('attempt')->all());
        $this->assertSame(['failed', 'failed'], DevExecutionRecord::where('agent_key', 'dev_testing')->orderBy('attempt')->pluck('status')->all());
        $this->assertSame(1, DevExecutionRecord::where('agent_key', 'dev_code_development')->count());
        $this->assertSame(['completed', 'failed', 'pending'], array_values($this->statuses($r)));
        $this->assertSame('blocked', $again['progress']['phase']);
    }

    public function test_retrying_a_failed_testing_task_runs_error_fixing_and_completes_when_fixed(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis();
        $this->model->queue('write code for one step', ['files' => [['path' => 'src/Calculator.php', 'content' => str_replace('divide', 'halve', self::CALCULATOR)]]]);
        $this->workflow->start($this->scope, $r->id);
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true);

        $blocked = $this->workflow->advance($this->scope, $r->id);
        $this->assertSame('blocked', $blocked['progress']['phase']);
        $failed = DevExecutionRecord::where('agent_key', 'dev_testing')->first();
        $this->assertNotEmpty($failed->output['output'] ?? '');

        $this->model->queue('fix failing tests', ['files' => [['path' => 'src/Calculator.php', 'edits' => [['find' => 'public function halve(', 'replace' => 'public function divide(']]]]]);
        $this->model->queue('review a code change', ['verdict' => 'approve', 'findings' => []]);

        $fixed = $this->workflow->advance($this->scope, $r->id);
        $this->assertSame('done', $r->refresh()->status, json_encode($fixed['run']['steps']));
        $this->assertSame('done', $fixed['progress']['phase']);
        $this->assertSame(['completed'], array_values(array_unique(array_values($this->statuses($r)))));
        $this->assertSame(['failed', 'completed'], DevExecutionRecord::where('agent_key', 'dev_testing')->orderBy('attempt')->pluck('status')->all());
    }

    public function test_retrying_a_failed_testing_task_rechecks_when_saved_output_is_missing_and_sees_large_files(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis();
        $bigInvalid = "<?php\n" . str_repeat("// padding comment\n", 400) . str_replace("<?php\n", '', str_replace('divide', 'halve', self::CALCULATOR));
        $this->model->queue('write code for one step', ['files' => [['path' => 'src/Calculator.php', 'content' => $bigInvalid]]]);
        $this->workflow->start($this->scope, $r->id);
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true);

        $this->workflow->advance($this->scope, $r->id);
        $failed = DevExecutionRecord::where('agent_key', 'dev_testing')->first();
        // Simulate a failed record written before execution output was persisted on failure.
        $failed->forceFill(['output' => null])->save();

        $this->model->queue('fix failing tests', ['files' => [['path' => 'src/Calculator.php', 'edits' => [['find' => 'public function halve(', 'replace' => 'public function divide(']]]]]);
        $this->model->queue('review a code change', ['verdict' => 'approve', 'findings' => []]);

        $fixed = $this->workflow->advance($this->scope, $r->id);
        $this->assertSame('done', $r->refresh()->status, json_encode($fixed['run']['steps']));
        $fixCall = collect($this->model->calls)->first(fn (array $c) => str_contains($c['system'], 'fix failing tests'));
        $this->assertNotNull($fixCall);
        $this->assertStringContainsString('FAIL divide exists', $fixCall['user']);
        $this->assertStringContainsString('=== current src/Calculator.php ===', $fixCall['user']);
    }

    public function test_a_review_asking_for_changes_fails_its_task(): void
    {
        $this->assertSame(['changes_requested', 'The review asked for changes.'], RequirementToTaskWorkflow::verdict('dev_code_review', ['verdict' => 'changes_requested']));
        $this->assertNull(RequirementToTaskWorkflow::verdict('dev_code_review', ['verdict' => 'approve']));
        $this->assertSame('tests_failed', RequirementToTaskWorkflow::verdict('dev_testing', ['passed' => false])[0]);
        $this->assertNull(RequirementToTaskWorkflow::verdict('dev_testing', ['passed' => true]));
        $this->assertNull(RequirementToTaskWorkflow::verdict('dev_code_development', []), 'other agents have no verdict to check');
    }

    public function test_clarification_questions_pause_the_run_and_the_answers_resume_it(): void
    {
        $r = $this->requirement();
        $this->model->queue('and plan the work', ['needs_clarification' => true, 'questions' => ['Which number types?', 'Round the result?'], 'tasks' => []]);

        $first = $this->workflow->start($this->scope, $r->id);
        $this->assertSame('awaiting_clarification', $first['progress']['phase']);
        $this->assertSame(['Which number types?', 'Round the result?'], $first['progress']['questions']);
        $this->assertSame('needs_clarification', $r->refresh()->status);

        $this->requirements->answerClarifications($this->scope, $r->id, ['Integers and floats', 'No']);
        $this->scriptAnalysis();
        $second = $this->workflow->advance($this->scope, $r->id);

        $this->assertSame('awaiting_plan_approval', $second['progress']['phase']);
        $this->assertSame($first['run']['run_reference'], $second['run']['run_reference'], 'the same run continues');
        $this->assertSame(1, $second['run']['resumes']);
        $this->assertStringContainsString('Integers and floats', $this->model->calls[1]['user'], 'the answers reach the analyst');
    }

    public function test_a_sensitive_file_needs_the_task_approval_and_then_the_sandbox_approval_before_it_is_written(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis(['src/Calculator.php', 'composer.json']);
        $this->model->queue('write code for one step', ['files' => [
            ['path' => 'src/Calculator.php', 'content' => self::CALCULATOR],
            ['path' => 'composer.json', 'content' => "{\n    \"name\": \"sandbox/calculator\"\n}\n"],
        ]]);
        $this->model->queue('review a code change', ['verdict' => 'approve', 'findings' => []]);

        $this->workflow->start($this->scope, $r->id);
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true);

        // The manager marked the coding task for approval because it names composer.json: nothing runs until it is decided.
        $held = $this->workflow->advance($this->scope, $r->id);
        $this->assertSame('awaiting_approval', $held['progress']['phase']);
        $this->assertSame(0, DevExecutionRecord::count());
        $this->workflow->decide($this->scope, $this->approval('task')->id, true, true);

        // The agent then reaches the sandbox's own gate for the sensitive file; the request is mirrored for people to decide.
        $paused = $this->workflow->advance($this->scope, $r->id);
        $this->assertSame('awaiting_approval', $paused['progress']['phase']);
        $mirrored = $this->approval('file_change');
        $this->assertNotEmpty($mirrored->external_reference);
        $this->assertSame($r->refresh()->workspace_key, $mirrored->workspace_key);
        $this->assertSame('awaiting_approval', DevTask::where('reference', array_key_first($this->statuses($r)))->value('status'));
        $workspace = SandboxWorkspace::open($this->policy, self::INSTITUTE, (string) $r->workspace_key);
        $this->assertFileDoesNotExist($workspace->repoPath() . '/composer.json');

        // Deciding the mirrored row decides the sandbox record the paused agent checks; advancing then finishes the job.
        $this->workflow->decide($this->scope, $mirrored->id, true, true);
        $this->assertSame('approved', collect($this->sandboxApprovals->list($workspace))->firstWhere('id', $mirrored->external_reference)['status']);
        $done = $this->workflow->advance($this->scope, $r->id);

        $this->assertSame('done', $r->refresh()->status, json_encode($done['run']['steps']));
        $this->assertFileExists($workspace->repoPath() . '/composer.json');
        $coding = DevExecutionRecord::where('agent_key', 'dev_code_development')->get();
        $this->assertCount(1, $coding, 'the paused attempt continued; it was not restarted as a new one');
        $this->assertSame('completed', $coding[0]->status);
    }

    public function test_rejecting_the_sandbox_approval_blocks_the_task_with_the_reason(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis(['src/Calculator.php', 'composer.json']);
        $this->model->queue('write code for one step', ['files' => [
            ['path' => 'src/Calculator.php', 'content' => self::CALCULATOR],
            ['path' => 'composer.json', 'content' => "{\n    \"name\": \"sandbox/calculator\"\n}\n"],
        ]]);

        $this->workflow->start($this->scope, $r->id);
        $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, true);
        $this->workflow->advance($this->scope, $r->id);
        $this->workflow->decide($this->scope, $this->approval('task')->id, true, true);
        $this->workflow->advance($this->scope, $r->id);
        $this->workflow->decide($this->scope, $this->approval('file_change')->id, false, true, 'not this file');

        $result = $this->workflow->advance($this->scope, $r->id);
        $task = DevTask::where('requirement_id', $r->id)->orderBy('id')->first();
        $this->assertSame('blocked', $task->status);
        $this->assertStringContainsString('not this file', (string) $task->blocked_reason);
        $this->assertSame('blocked', $result['progress']['phase']);
    }

    public function test_only_an_administrator_decides_and_the_pilot_must_be_enabled(): void
    {
        $r = $this->requirement();
        $this->scriptAnalysis();
        $this->workflow->start($this->scope, $r->id);

        try {
            $this->workflow->decide($this->scope, $this->approval('task_plan')->id, true, false);
            $this->fail('A non-administrator must not decide.');
        } catch (WorkException $e) {
            $this->assertSame(403, $e->status);
        }

        $this->boot(['enabled' => false]);
        try {
            $this->workflow->advance($this->scope, $r->id);
            $this->fail('A disabled pilot must not run.');
        } catch (WorkException $e) {
            $this->assertSame(403, $e->status);
        }
    }

    public function test_one_call_per_requirement_at_a_time_and_a_new_run_only_when_allowed(): void
    {
        $r = $this->requirement();
        $lock = Cache::lock('dev-pilot:requirement:' . self::INSTITUTE . ':' . $r->id, 60);
        $this->assertTrue($lock->get());
        try {
            $this->workflow->start($this->scope, $r->id);
            $this->fail('A requirement being worked on must refuse a second call.');
        } catch (WorkException $e) {
            $this->assertSame(409, $e->status);
        } finally {
            $lock->release();
        }

        $this->scriptAnalysis();
        $this->workflow->start($this->scope, $r->id);
        try {
            $this->workflow->start($this->scope, $r->id);   // now awaiting plan approval: continue, do not start over
            $this->fail('A second start must be refused.');
        } catch (WorkException $e) {
            $this->assertSame(409, $e->status);
        }
        try {
            $this->workflow->advance($this->scope, 999999);
            $this->fail('An unknown requirement is not found.');
        } catch (WorkException $e) {
            $this->assertSame(404, $e->status);
        }
    }
}
