<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\AgentHandoffBus;
use App\Domain\AI\Orchestration\AgentSelector;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\GoalEvaluator;
use App\Domain\AI\Orchestration\GoalOrchestrator;
use App\Domain\AI\Orchestration\GoalPlanner;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\ParallelWaveRunner;
use App\Domain\AI\Orchestration\TaskAttemptRunner;
use App\Domain\AI\Orchestration\TaskDecomposer;
use App\Domain\AI\Orchestration\TaskExecutionService;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Workflow\ConditionEvaluator;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The orchestration engine run for real (real store, queue, retry runner, parallel runner, goal loop) against a
 * THROWAWAY in-memory SQLite database. Only the agents are scripted.
 *
 * Safety: the DB, cache and queue drivers are forced to sqlite / array / sync BEFORE the application boots, and the very
 * first assertion refuses to continue if the default connection is anything else. Nothing here can reach the shared
 * MySQL server, run a real agent, or call Neo4j or a model.
 */
final class OrchestrationEngineInMemoryTest extends TestCase
{
    private \Illuminate\Foundation\Application $app;

    /** @var array<string, int> agent key => times the scripted executor ran it */
    private array $calls = [];

    /** @var array<string, callable(int): array<string, mixed>> */
    private array $script = [];

    /** @var array<string, array<int, array<string, mixed>>> every input an agent was run with */
    private array $inputs = [];

    /** @var array<int, array<string, mixed>> every run state handed to the Neo4j projection */
    private array $projected = [];
    private bool $graphResult = false;

    private OrchestrationRunStore $store;
    private WorkflowOrchestrator $orch;
    private McpRequestContext $scope;
    private CentralAgentRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();

        // A minimal container built in code: it reads no .env and no config file, so it has no way to reach the shared
        // database, cache or queue. Only the services the orchestrator uses are registered.
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 4));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
            'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']], 'failed' => ['driver' => 'null']],
        ]));
        foreach ([
            \Illuminate\Filesystem\FilesystemServiceProvider::class,
            \Illuminate\Database\DatabaseServiceProvider::class,
            \Illuminate\Cache\CacheServiceProvider::class,
            \Illuminate\Bus\BusServiceProvider::class,
            \Illuminate\Queue\QueueServiceProvider::class,
        ] as $provider) {
            $app->register(new $provider($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->app = $app;

        // Refuse to run against anything but the throwaway database.
        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'This test must never touch the shared database.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require dirname(__DIR__, 4) . '/database/migrations/2026_08_20_000005_create_workflow_tables.php')->up();
        DB::table('workflow_definitions')->insert([
            'workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY, 'name' => 'Master', 'domain' => 'k12', 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        config(['ai.orchestration' => [
            'queue_store' => 'database',
            'retry' => ['default_retries' => 1, 'max_retries_cap' => 3, 'base_delay' => 0, 'factor' => 2, 'max_delay' => 0, 'jitter_pct' => 0],
            'timeouts' => ['task_timeout' => 300, 'run_timeout' => 60],
            'parallel' => ['enabled' => false, 'queue' => 'orchestration', 'claim_wait' => 0, 'poll_ms' => 50],
            'lease' => ['seconds' => 900, 'max_attempts' => 3],
            'goal' => ['enabled' => true, 'max_iterations' => 3, 'max_tasks' => 12, 'max_delegations' => 4, 'ai_module' => 'agent_reasoning'],
            'chat_mode' => 'off',
            'chat_timeout' => 30,
        ]]);

        $this->scope = new McpRequestContext(7, 'admin', 259, [259], null, null, null, null, true, false);
        $this->build();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function descriptor(string $key, bool $writes = false, array $roles = ['admin']): AgentDescriptor
    {
        return new AgentDescriptor($key, strtoupper($key), 'k12', 'k12', $key, 'ai_agents', 'analysis', 'purpose ' . $key, 'X', mayExecuteActions: $writes, allowedRoles: $roles);
    }

    /** @param array<int, AgentDescriptor> $extra */
    private function build(array $extra = []): void
    {
        $descriptors = array_merge(
            array_map(fn (string $k) => $this->descriptor($k), ['a1', 'a2', 'a3', 'a4']),
            [$this->descriptor('writer', true), $this->descriptor('staff_only', false, ['staff'])],
            $extra
        );
        $byKey = [];
        foreach ($descriptors as $d) {
            $byKey[$d->key] = $d;
        }

        $registry = Mockery::mock(CentralAgentRegistry::class);
        $registry->shouldReceive('find')->andReturnUsing(fn (string $k) => $byKey[$k] ?? null);
        $registry->shouldReceive('all')->andReturn(array_values($byKey));
        $registry->shouldReceive('ensureOrchestratorRegistered')->andReturnNull();
        $this->registry = $registry;

        $audit = Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing();
        $this->store = new OrchestrationRunStore($registry, $audit);

        $executor = Mockery::mock(ExistingAgentExecutor::class);
        $executor->shouldReceive('execute')->andReturnUsing(function (AgentDescriptor $d, $scope, array $input) {
            $this->calls[$d->key] = ($this->calls[$d->key] ?? 0) + 1;
            $this->inputs[$d->key][] = $input;
            $fn = $this->script[$d->key] ?? null;

            return $fn ? $fn($this->calls[$d->key]) : $this->ok($d->key . ' done');
        });

        $policy = OrchestrationPolicy::fromConfig();
        $tasks = new TaskExecutionService($registry, $executor, new TaskAttemptRunner($policy, fn () => null, fn () => 0.0));

        $selector = (new \ReflectionClass(AgentSelector::class))->newInstanceWithoutConstructor();
        $graph = Mockery::mock(OrchestrationGraphService::class);
        $graph->shouldReceive('recordRunGraph')->andReturnUsing(function (array $state, McpRequestContext $scope) {
            $this->projected[] = ['ref' => $state['run_reference'], 'status' => $state['status'], 'inst' => $scope->selectedInstituteId, 'tasks' => count($state['tasks']), 'task_status' => array_map(static fn ($t) => $t['status'], $state['tasks'])];

            return $this->graphResult;
        });

        $this->orch = new WorkflowOrchestrator(
            $registry,
            new TaskDecomposer($registry, $selector),
            new AgentHandoffBus(),
            $tasks,
            new ConditionEvaluator(),
            $this->store,
            $graph,
            new ParallelWaveRunner($this->store, $policy, $tasks),
            $policy
        );

        // The queue job resolves these from the container when the sync queue runs it.
        $this->app->instance(OrchestrationRunStore::class, $this->store);
        $this->app->instance(TaskExecutionService::class, $tasks);
        $this->audit = $audit;
        $this->tasksService = $tasks;
    }

    private AiAuditLogger $audit;
    private TaskExecutionService $tasksService;

    /** @return array<string, mixed> */
    private function ok(string $summary, array $result = []): array
    {
        return ['status' => 'completed', 'summary' => $summary, 'result' => $result, 'agent_run_id' => null, 'counters' => [], 'error' => null];
    }

    /** @return array<string, mixed> */
    private function failed(string $error = 'boom'): array
    {
        return ['status' => 'failed', 'summary' => '', 'result' => [], 'agent_run_id' => null, 'counters' => [], 'error' => $error];
    }

    /** @param array<int, array<string, mixed>> $tasks */
    private function orchestrate(array $tasks, array $extra = []): array
    {
        return $this->orch->orchestrate('test', $this->scope, ['tasks' => $tasks] + $extra);
    }

    // ------------------------------------------------------------------------------------------------ execution

    public function test_the_run_is_projected_to_neo4j_as_it_progresses_not_only_when_it_finishes(): void
    {
        $this->graphResult = true;
        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1'], ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x']]]);

        // Several snapshots, all for the caller's tenant and run.
        $this->assertGreaterThan(2, count($this->projected));
        $this->assertSame([259], array_values(array_unique(array_column($this->projected, 'inst'))));
        $this->assertSame([$run['run_reference']], array_values(array_unique(array_column($this->projected, 'ref'))));

        // The plan was in the graph before anything ran...
        $this->assertSame('running', $this->projected[0]['status']);
        $this->assertSame(['x' => 'pending', 'y' => 'pending'], $this->projected[0]['task_status']);
        // ...a snapshot caught it mid-flight (x done, y not yet)...
        $this->assertContains(['x' => 'completed', 'y' => 'pending'], array_column($this->projected, 'task_status'));
        // ...and the last one is the finished run.
        $last = end($this->projected);
        $this->assertSame('completed', $last['status']);
        $this->assertSame(['x' => 'completed', 'y' => 'completed'], $last['task_status']);
        $this->assertTrue($run['neo4j_projected']);
        $this->assertGreaterThan(2, $run['neo4j_syncs']);
    }

    public function test_a_graph_that_goes_down_mid_run_is_tried_once_then_left_alone_until_the_end(): void
    {
        $this->graphResult = false;
        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1'], ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x']]]);

        $this->assertSame('completed', $run['status']);
        $this->assertCount(2, $this->projected, 'one mid-run attempt and one final attempt, not one per task');
        $this->assertFalse($run['neo4j_projected']);
    }

    public function test_resuming_a_run_projects_the_final_state_again_for_the_same_tenant(): void
    {
        $this->script['a2'] = fn (int $n) => $n === 1 ? $this->failed('down') : $this->ok('ok');
        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a2', 'max_retries' => 0]]);
        $this->assertSame('failed', $run['status']);

        $again = $this->orch->resume($run['run_reference'], $this->scope);
        $this->assertSame('completed', $again['status']);
        $statuses = array_column($this->projected, 'status');
        $this->assertContains('failed', $statuses, 'the failed state reached the graph');
        $this->assertSame('completed', end($statuses), 'and so did the resumed, finished state');
        $this->assertSame([259], array_values(array_unique(array_column($this->projected, 'inst'))));
    }

    public function test_an_unavailable_graph_never_fails_a_run(): void
    {
        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1']]);
        $this->assertSame('completed', $run['status']);
        $this->assertFalse($run['neo4j_projected']);
    }

    public function test_dag_runs_in_dependency_order_and_hands_results_downstream(): void
    {
        $this->script['a1'] = fn () => $this->ok('first', ['rows' => 3]);

        $run = $this->orchestrate([
            ['task_id' => 'x', 'agent_key' => 'a1'],
            ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x']],
        ], ['input' => ['limit' => 5]]);

        $this->assertSame('completed', $run['status']);
        $this->assertSame(['x'], $run['waves'][0]['task_ids']);
        $this->assertSame(['y'], $run['waves'][1]['task_ids']);
        $this->assertSame(5, $this->inputs['a1'][0]['limit'], 'caller input now reaches the agent');
        $this->assertSame('first', $this->inputs['a2'][0]['_handoff_context']['x']['summary'], 'structured handoff');
        $this->assertCount(1, $run['handoffs']);
    }

    public function test_write_switches_never_reach_an_agent(): void
    {
        $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1', 'input' => ['persist' => true, 'send' => true, 'limit' => 2]]], ['input' => ['approve' => true]]);

        $this->assertSame(['limit' => 2], $this->inputs['a1'][0]);
    }

    public function test_failed_task_retries_with_history_then_succeeds(): void
    {
        $this->script['a1'] = fn (int $n) => $n < 3 ? $this->failed('flaky ' . $n) : $this->ok('third time');

        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1', 'max_retries' => 2]]);

        $this->assertSame('completed', $run['tasks']['x']['status']);
        $this->assertSame(3, $run['tasks']['x']['attempts']);
        $this->assertSame(['failed', 'failed', 'completed'], array_column($run['tasks']['x']['attempt_history'], 'status'));
        $this->assertSame(3, $this->calls['a1']);
    }

    public function test_default_retry_policy_applies_when_a_task_sets_none(): void
    {
        $this->script['a1'] = fn () => $this->failed();

        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1']]);

        $this->assertSame(2, $this->calls['a1'], 'one attempt + the platform default of one retry');
        $this->assertSame('failed', $run['status']);
    }

    public function test_failure_blocks_dependants_and_the_run_is_partial(): void
    {
        $this->script['a1'] = fn () => $this->failed();

        $run = $this->orchestrate([
            ['task_id' => 'x', 'agent_key' => 'a1', 'max_retries' => 0],
            ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x']],
            ['task_id' => 'z', 'agent_key' => 'a3'],
        ]);

        $this->assertSame('blocked_by_dependency', $run['tasks']['y']['status']);
        $this->assertSame('completed', $run['tasks']['z']['status']);
        $this->assertSame('partial', $run['status']);
        $this->assertArrayNotHasKey('a2', $this->calls);
    }

    public function test_condition_skips_a_branch(): void
    {
        $run = $this->orchestrate([
            ['task_id' => 'x', 'agent_key' => 'a1'],
            ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x'], 'condition' => [['field' => 'tasks.x.status', 'operator' => 'eq', 'value' => 'failed']]],
        ]);

        $this->assertSame('skipped', $run['tasks']['y']['status']);
        $this->assertArrayNotHasKey('a2', $this->calls);
    }

    public function test_a_role_that_may_not_use_an_agent_is_refused_at_planning(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->orchestrate([['task_id' => 'x', 'agent_key' => 'staff_only']]);
    }

    public function test_run_time_limit_closes_unstarted_tasks_as_timed_out(): void
    {
        $this->script['a1'] = function () {
            sleep(2);

            return $this->ok('slow');
        };

        $run = $this->orchestrate([
            ['task_id' => 'x', 'agent_key' => 'a1', 'max_retries' => 0],
            ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x']],
        ], ['run_timeout' => 1]);

        $this->assertSame('completed', $run['tasks']['x']['status']);
        $this->assertSame('timed_out', $run['tasks']['y']['status']);
        $this->assertStringContainsString('time limit', $run['tasks']['y']['error']);
        $this->assertArrayNotHasKey('a2', $this->calls);
    }

    // ------------------------------------------------------------------------------- durability, resume, recovery

    public function test_state_is_checkpointed_to_the_database_not_just_the_cache(): void
    {
        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1']]);
        Cache::flush();

        $cp = $this->store->loadCheckpoint($run['run_reference'], 259);

        $this->assertNotNull($cp);
        $this->assertSame('completed', $cp['tasks']['x']['status']);
        $this->assertNull($this->store->loadCheckpoint($run['run_reference'], 999), 'another institute cannot load it');
        $this->assertSame('completed', DB::table('workflow_steps')->first()->status);
        $this->assertNull(DB::table('workflow_runs')->first()->timeout_at, 'the lease ends with the run');
    }

    public function test_resume_runs_only_what_did_not_finish(): void
    {
        $this->script['a2'] = fn (int $n) => $n === 1 ? $this->failed('down') : $this->ok('recovered');

        $first = $this->orchestrate([
            ['task_id' => 'x', 'agent_key' => 'a1', 'max_retries' => 0],
            ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x'], 'max_retries' => 0],
            ['task_id' => 'z', 'agent_key' => 'a3', 'depends_on' => ['y'], 'max_retries' => 0],
        ]);
        $this->assertSame('partial', $first['status']);
        $this->assertSame('failed', $first['tasks']['y']['status']);
        $this->assertSame('blocked_by_dependency', $first['tasks']['z']['status']);

        $final = $this->orch->resume($first['run_reference'], $this->scope);

        $this->assertSame('completed', $final['status']);
        $this->assertSame(1, $this->calls['a1'], 'the finished task is NOT run again');
        $this->assertSame(2, $this->calls['a2']);
        $this->assertSame(1, $this->calls['a3']);
        $this->assertSame(1, $final['resumes']);
        $this->assertSame('recovered', $this->inputs['a3'][0]['_handoff_context']['y']['summary'], 'downstream sees the recovered result');
        $this->assertSame('completed', DB::table('workflow_runs')->first()->status);
    }

    public function test_resume_is_refused_for_another_institute(): void
    {
        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1']]);
        $other = new McpRequestContext(7, 'admin', 999, [999], null, null, null, null, true, false);

        $this->expectException(\InvalidArgumentException::class);
        $this->orch->resume($run['run_reference'], $other);
    }

    public function test_dead_worker_is_detected_by_its_lapsed_lease_and_the_run_resumes_from_its_checkpoint(): void
    {
        $queue = new OrchestrationQueue();
        $ticket = $queue->submit('big analysis', $this->scope, [])['ticket'];

        // A worker takes the ticket and does part of the work (a1 done and checkpointed, a2 mid-flight) ...
        $claimed = $queue->claim($ticket);
        $this->assertSame(1, $claimed['attempts']);
        $this->assertNull($queue->claim($ticket), 'a second worker cannot take a running ticket');

        $plan = $this->orch->plan('x', $this->scope, ['tasks' => [
            ['task_id' => 'x', 'agent_key' => 'a1'], ['task_id' => 'y', 'agent_key' => 'a2', 'depends_on' => ['x']],
        ]]);
        $state = $this->store->openRun('big analysis', $this->scope, $plan, 'shared', ['run_reference' => $ticket]);
        $this->store->updateTask($state, 'x', ['status' => 'completed', 'summary' => 'x done', 'attempts' => 1], $this->scope);
        $this->store->updateTask($state, 'y', ['status' => 'running'], $this->scope);
        $this->assertCount(0, $queue->expired(), 'the lease is still valid');

        // ... and dies. Its lease is never renewed.
        DB::table('workflow_runs')->where('run_reference', $ticket)->update(['timeout_at' => now()->subMinute()]);
        $expired = $queue->expired();
        $this->assertSame([$ticket], array_column($expired, 'ticket'));

        $this->assertSame('queued', $queue->requeueOrFail($ticket, 'The worker running this request stopped before it finished.'));
        $again = $queue->claim($ticket);
        $this->assertSame(2, $again['attempts']);

        $checkpoint = $this->orch->checkpointOf($ticket, 259);
        $this->assertNotNull($checkpoint, 'the second worker finds the first one\'s checkpoint');

        $final = $this->orch->resume($ticket, $this->scope);

        $this->assertSame('completed', $final['status']);
        $this->assertArrayNotHasKey('a1', $this->calls, 'finished work is not repeated');
        $this->assertSame(1, $this->calls['a2']);
        $this->assertSame($ticket, $final['run_reference'], 'one run, one row, under the ticket');
        $this->assertSame(1, DB::table('workflow_runs')->count());
    }

    public function test_a_ticket_fails_for_good_after_the_attempt_budget(): void
    {
        $queue = new OrchestrationQueue();
        $ticket = $queue->submit('x', $this->scope)['ticket'];
        foreach ([1, 2] as $_) {
            $queue->claim($ticket);
            $this->assertSame('queued', $queue->requeueOrFail($ticket, 'died'));
        }
        $queue->claim($ticket);
        $this->assertSame('failed', $queue->requeueOrFail($ticket, 'died again'));
        $this->assertSame('failed', $queue->find($ticket)['status']);
    }

    public function test_queue_is_durable_atomic_and_tenant_scoped(): void
    {
        $queue = new OrchestrationQueue();
        $t = $queue->submit('hello', $this->scope, ['max_agents' => 3]);

        $this->assertSame('queued', $t['status']);
        $this->assertArrayNotHasKey('ctx', $t, 'the stored scope is never shown');
        $this->assertSame(1, DB::table('workflow_runs')->where('trigger_type', 'queue')->count());

        $fresh = new OrchestrationQueue(); // a different process
        $this->assertSame(['queued' => 1, 'running' => 0, 'completed' => 0, 'failed' => 0, 'cancelled' => 0], $fresh->counts(259));
        $this->assertNull($fresh->find($t['ticket'], 999));
        $this->assertSame([], $fresh->list(999));
        $this->assertNotNull($fresh->cancel($t['ticket'], 259));
        $this->assertNull($fresh->cancel($t['ticket'], 999));
        $this->assertSame('cancelled', $fresh->find($t['ticket'])['status']);
        $this->assertNull($fresh->claim($t['ticket']), 'a cancelled ticket cannot be claimed');
        $this->assertSame(259, $fresh->scopeOf($queue->submit('s', $this->scope) + ['ctx' => $this->scope->toArray()])->selectedInstituteId);
    }

    // ------------------------------------------------------------------------------------------ parallel waves

    public function test_independent_tasks_run_as_queue_jobs_when_parallel_is_on(): void
    {
        config(['ai.orchestration.parallel.enabled' => true]);
        $this->build();

        $run = $this->orchestrate([
            ['task_id' => 'x', 'agent_key' => 'a1'], ['task_id' => 'y', 'agent_key' => 'a2'], ['task_id' => 'z', 'agent_key' => 'a3'],
        ]);

        $this->assertSame('completed', $run['status']);
        $this->assertSame('parallel', $run['waves'][0]['execution_style']);
        $this->assertSame(['a1' => 1, 'a2' => 1, 'a3' => 1], $this->calls, 'each task ran exactly once');
        $this->assertSame(3, DB::table('workflow_steps')->where('status', 'completed')->count());
        $this->assertNotEmpty($run['tasks']['x']['attempt_history']);
    }

    public function test_a_task_no_worker_claims_is_run_by_the_dispatcher(): void
    {
        Queue::fake();
        config(['ai.orchestration.parallel.enabled' => true]);
        $this->build();

        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1'], ['task_id' => 'y', 'agent_key' => 'a2']]);

        Queue::assertPushed(\App\Jobs\RunOrchestrationTaskJob::class, 2);
        $this->assertSame('completed', $run['status'], 'no worker, yet the wave finished');
        $this->assertSame(['a1' => 1, 'a2' => 1], $this->calls);
    }

    public function test_unfinished_parallel_tasks_time_out_at_the_deadline(): void
    {
        Queue::fake();
        config(['ai.orchestration.parallel.enabled' => true, 'ai.orchestration.parallel.claim_wait' => 600]);
        $this->build();

        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1'], ['task_id' => 'y', 'agent_key' => 'a2']], ['run_timeout' => 1]);

        $this->assertSame('timed_out', $run['tasks']['x']['status']);
        $this->assertSame('timed_out', $run['tasks']['y']['status']);
        $this->assertSame([], $this->calls);
        $this->assertSame('failed', $run['status']);
    }

    public function test_a_worker_cannot_claim_a_step_twice_or_overwrite_a_timed_out_step(): void
    {
        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1']]);
        $sid = DB::table('workflow_steps')->value('id');
        DB::table('workflow_steps')->where('id', $sid)->update(['status' => 'pending']);

        $this->assertTrue($this->store->claimStep($sid));
        $this->assertFalse($this->store->claimStep($sid), 'the claim is atomic');
        $this->store->timeOutSteps([$sid], 'deadline');
        $this->assertFalse($this->store->finishStep($sid, $this->ok('late'), 5), 'a late result is discarded');
        $this->assertSame('failed', DB::table('workflow_steps')->where('id', $sid)->value('status'));
        $this->assertNotNull($run);
    }

    // ------------------------------------------------------------------------------------------- delegation

    public function test_an_agent_can_ask_for_more_work_through_the_orchestrator(): void
    {
        $this->script['a1'] = fn () => $this->ok('need more', ['_requests' => [
            ['agent_key' => 'a3', 'input' => ['days' => 30], 'reason' => 'trend needed'],
            ['agent_key' => 'a3', 'input' => ['days' => 30], 'reason' => 'asked twice'],   // duplicate
            ['agent_key' => 'writer', 'reason' => 'send it'],                              // can write
            ['agent_key' => 'staff_only'],                                                 // role not permitted
            ['agent_key' => 'ghost'],                                                      // unknown
            ['agent_key' => CentralAgentRegistry::MASTER_AGENT_KEY],                       // itself
        ]]);

        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1']]);

        $added = array_values(array_filter($run['tasks'], fn ($t) => ($t['origin'] ?? '') === 'delegation'));
        $this->assertCount(1, $added, 'only the one valid, non-duplicate request was accepted');
        $this->assertSame('a3', $added[0]['agent_key']);
        $this->assertSame('completed', $added[0]['status']);
        $this->assertSame(['x'], $added[0]['depends_on']);
        $this->assertSame(30, $this->inputs['a3'][0]['days']);
        $this->assertSame('need more', $this->inputs['a3'][0]['_handoff_context']['x']['summary']);
        $this->assertArrayNotHasKey('writer', $this->calls);
        $refusals = array_filter($run['logs'], fn ($l) => $l['event'] === 'orchestration.delegation.refused');
        $this->assertCount(5, $refusals);
    }

    public function test_delegation_budget_is_enforced(): void
    {
        config(['ai.orchestration.goal.max_delegations' => 1]);
        $this->build();
        $this->script['a1'] = fn () => $this->ok('x', ['_requests' => [['agent_key' => 'a2'], ['agent_key' => 'a3']]]);

        $run = $this->orchestrate([['task_id' => 'x', 'agent_key' => 'a1']]);

        $this->assertCount(1, array_filter($run['tasks'], fn ($t) => ($t['origin'] ?? '') === 'delegation'));
    }

    // -------------------------------------------------------------------------------------------- goal loop

    private function goals(array $plan, array $verdicts): GoalOrchestrator
    {
        $planner = Mockery::mock(GoalPlanner::class);
        $planner->shouldReceive('plan')->andReturn($plan);
        $planner->shouldReceive('catalog')->andReturn(['a1' => [], 'a2' => [], 'a3' => [], 'a4' => []]);

        $evaluator = Mockery::mock(GoalEvaluator::class);
        $evaluator->shouldReceive('evaluate')->andReturnUsing(function () use (&$verdicts) {
            return array_shift($verdicts);
        });

        return new GoalOrchestrator($this->orch, $planner, $evaluator, $this->store, OrchestrationPolicy::fromConfig(), $this->audit);
    }

    private function plan(array $tasks, string $refusal = null): array
    {
        return ['source' => 'llm', 'intent' => 'test intent', 'tasks' => $tasks, 'refusal' => $refusal, 'note' => null];
    }

    private function verdict(string $decision, array $extra = []): array
    {
        return $extra + ['decision' => $decision, 'reason' => 'because', 'answer' => null, 'question' => null, 'tasks' => [], 'source' => 'llm'];
    }

    public function test_goal_loop_plans_executes_observes_replans_and_completes(): void
    {
        $events = [];
        $goal = $this->goals(
            $this->plan([['task_id' => 'p1', 'agent_key' => 'a1', 'depends_on' => []], ['task_id' => 'p2', 'agent_key' => 'a2', 'depends_on' => ['p1'], 'reason' => 'needs p1']]),
            [
                $this->verdict('replan', ['tasks' => [['task_id' => 'n', 'agent_key' => 'a3', 'depends_on' => ['p1'], 'input' => ['days' => 7], 'reason' => 'gap']]]),
                $this->verdict('complete', ['answer' => 'Final answer for the user.']),
            ]
        );

        $run = $goal->run('Find out why attendance dropped', $this->scope, [], function (string $e, array $p) use (&$events) {
            $events[] = $e;
        });

        $this->assertSame('completed', $run['goal']['status']);
        $this->assertSame('Final answer for the user.', $run['final_answer']);
        $this->assertSame(2, $run['goal']['iteration']);
        $this->assertSame(['replan', 'complete'], array_column($run['decisions'], 'decision'));
        $this->assertSame(['a1' => 1, 'a2' => 1, 'a3' => 1], $this->calls);
        $replanned = array_values(array_filter($run['tasks'], fn ($t) => $t['origin'] === 'replan'))[0];
        $this->assertSame(['p1'], $replanned['depends_on'], 'the replanned task builds on completed work');
        $this->assertSame('completed', $run['status']);
        foreach (['orchestration.goal.planned', 'orchestration.goal.decision', 'orchestration.goal.replanned', 'orchestration.goal.finished', 'orchestration.completed'] as $e) {
            $this->assertContains($e, $events);
        }
    }

    public function test_goal_stops_for_a_person_when_the_evaluator_cannot_proceed_and_can_be_resumed(): void
    {
        $this->script['a2'] = fn (int $n) => $n === 1 ? $this->failed('upstream down') : $this->ok('back up');
        $goal = $this->goals(
            $this->plan([['task_id' => 'p1', 'agent_key' => 'a1'], ['task_id' => 'p2', 'agent_key' => 'a2', 'max_retries' => 0]]),
            [
                $this->verdict('ask_human', ['question' => 'Fees service is down; retry later?']),
                $this->verdict('complete', ['answer' => 'All good now.']),
            ]
        );

        $run = $goal->run('goal', $this->scope);
        $this->assertSame('awaiting_input', $run['goal']['status']);
        $this->assertSame('Fees service is down; retry later?', $run['goal']['question']);
        $this->assertSame('partial', $run['status']);

        $resumed = $goal->resume($run['run_reference'], $this->scope);

        $this->assertSame('completed', $resumed['goal']['status']);
        $this->assertSame('All good now.', $resumed['final_answer']);
        $this->assertSame(1, $this->calls['a1'], 'finished work kept');
        $this->assertSame(2, $this->calls['a2']);
    }

    public function test_replanning_is_bounded_by_the_iteration_budget(): void
    {
        config(['ai.orchestration.goal.max_iterations' => 2]);
        $this->build();
        $replan = fn (string $agent) => $this->verdict('replan', ['tasks' => [['task_id' => 'n', 'agent_key' => $agent, 'depends_on' => [], 'input' => [], 'reason' => 'more']]]);
        $goal = $this->goals($this->plan([['task_id' => 'p1', 'agent_key' => 'a1']]), [$replan('a2'), $replan('a3'), $replan('a4')]);

        $run = $goal->run('goal', $this->scope);

        $this->assertSame('awaiting_input', $run['goal']['status'], 'it stops and asks instead of looping forever');
        $this->assertLessThanOrEqual(2, $run['goal']['iteration']);
    }

    public function test_a_refused_goal_runs_no_agent(): void
    {
        $goal = $this->goals($this->plan([], 'No agent can answer that.'), []);

        $run = $goal->run('write me a poem', $this->scope);

        $this->assertSame('abandoned', $run['goal']['status']);
        $this->assertSame('No agent can answer that.', $run['final_answer']);
        $this->assertSame([], $this->calls);
        $this->assertSame('completed', DB::table('workflow_runs')->first()->status);
    }

    public function test_goal_mode_is_off_unless_switched_on(): void
    {
        config(['ai.orchestration.goal.enabled' => false]);
        $goal = $this->goals($this->plan([]), []);

        $this->expectException(\InvalidArgumentException::class);
        $goal->run('anything', $this->scope);
    }
}
