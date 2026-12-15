<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\AgentHandoffBus;
use App\Domain\AI\Orchestration\AgentSelector;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\FailureDiagnosis;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\ParallelWaveRunner;
use App\Domain\AI\Orchestration\PipelineStageLedger;
use App\Domain\AI\Orchestration\PipelineStageRunner;
use App\Domain\AI\Orchestration\TaskAttemptRunner;
use App\Domain\AI\Orchestration\TaskDecomposer;
use App\Domain\AI\Orchestration\TaskExecutionService;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Workflow\ConditionEvaluator;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Stage-by-stage execution of a five-agent module pipeline under the REAL orchestrator, run store and stage ledger,
 * against a throwaway in-memory SQLite database and array cache. Only the pipeline itself is a fake that behaves like
 * the Fees stack (own run state in the cache, one agent per stage, delivery waits for approval). No agent, message,
 * provider or shared database is involved.
 */
final class StagedPipelineInMemoryTest extends TestCase
{
    private const INST = 259;
    private const AGENT = 'pipeline:fake-stack';

    private \Illuminate\Foundation\Application $app;
    private OrchestrationRunStore $store;
    private WorkflowOrchestrator $orch;
    private McpRequestContext $scope;
    private FakeStack $stack;
    private PipelineStageRunner $runner;
    private $registry;
    private $executor;

    protected function setUp(): void
    {
        parent::setUp();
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

        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'This test must never touch the shared database.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require dirname(__DIR__, 4) . '/database/migrations/2026_08_20_000005_create_workflow_tables.php')->up();
        DB::table('workflow_definitions')->insert([
            'workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY, 'name' => 'Master', 'domain' => 'k12', 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        config(['ai.orchestration' => [
            'queue_store' => 'database',
            'retry' => ['default_retries' => 0, 'max_retries_cap' => 3, 'base_delay' => 0, 'factor' => 2, 'max_delay' => 0, 'jitter_pct' => 0],
            'timeouts' => ['task_timeout' => 300, 'run_timeout' => 60],
            'parallel' => ['enabled' => false, 'queue' => 'orchestration', 'claim_wait' => 0, 'poll_ms' => 50],
            'lease' => ['seconds' => 900, 'max_attempts' => 3],
            'goal' => ['enabled' => false],
            'chat_mode' => 'off',
            'chat_timeout' => 30,
        ]]);

        $this->scope = new McpRequestContext(7, 'admin', self::INST, [self::INST], null, null, null, null, true, false);
        $this->stack = new FakeStack();
        $this->runner = new PipelineStageRunner(new PipelineStageLedger(), static fn (object $s, int $inst, string $run) => 'fake_run:' . $inst . ':' . $run);

        $d = new AgentDescriptor(self::AGENT, 'Fake Stack', 'k12', 'k12', 'fees', 'state_pipeline', 'pipeline', 'five stage', 'X', allowedRoles: ['admin']);
        $registry = Mockery::mock(CentralAgentRegistry::class);
        $registry->shouldReceive('find')->andReturn($d);
        $registry->shouldReceive('all')->andReturn([$d]);
        $registry->shouldReceive('ensureOrchestratorRegistered')->andReturnNull();
        $audit = Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing();
        $this->store = new OrchestrationRunStore($registry, $audit);

        $executor = Mockery::mock(ExistingAgentExecutor::class);
        $executor->shouldReceive('execute')->andReturnUsing(function (AgentDescriptor $dd, McpRequestContext $scope, array $input, string $runReference) {
            return $this->runner->run(self::AGENT, 'Fake Stack', $this->stack, $scope, $input, $runReference, 5, [
                1 => ['name' => 'Reader'], 2 => ['name' => 'Analyst'], 3 => ['name' => 'Drafter'], 4 => ['name' => 'Delivery', 'approval' => ['what' => 'Real reminders', 'after' => 'Sent once.', 'approve_via' => 'fees_delivery']], 5 => ['name' => 'Summary'],
            ]);
        });

        $this->registry = $registry;
        $this->executor = $executor;
        $this->orch = $this->rebuildOrchestrator();
    }


    private function rebuildOrchestrator(): WorkflowOrchestrator
    {
        $policy = OrchestrationPolicy::fromConfig();
        $tasks = new TaskExecutionService($this->registry, $this->executor, new TaskAttemptRunner($policy, fn () => null, fn () => 0.0));
        $selector = (new \ReflectionClass(AgentSelector::class))->newInstanceWithoutConstructor();
        $graph = Mockery::mock(OrchestrationGraphService::class);
        $graph->shouldReceive('recordRunGraph')->andReturn(false);
        return new WorkflowOrchestrator(
            $this->registry, new TaskDecomposer($this->registry, $selector), new AgentHandoffBus(), $tasks, new ConditionEvaluator(),
            $this->store, $graph, new ParallelWaveRunner($this->store, $policy, $tasks), $policy
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function start(): array
    {
        return $this->orch->orchestrate('fees reminder cycle', $this->scope, ['tasks' => [['task_id' => 'fees', 'agent_key' => self::AGENT]]]);
    }

    /** @return array<string, mixed> */
    private function orchestration(array $run): array
    {
        return $run['tasks']['fees']['result']['_orchestration'] ?? [];
    }

    private function statuses(array $run): array
    {
        return array_column($this->orchestration($run)['stages'] ?? [], 'status');
    }

    public function test_every_stage_runs_once_in_order_with_a_handoff_between_each(): void
    {
        $this->stack->approvalNeeded = false;
        $run = $this->start();

        $this->assertSame('completed', $run['status']);
        $this->assertSame([1, 1, 1, 1, 1], array_values($this->stack->calls));
        $this->assertSame(['completed', 'completed', 'completed', 'completed', 'completed'], $this->statuses($run));
        $stages = $this->orchestration($run)['stages'];
        $this->assertSame('Analyst', $stages[0]['handoff']['to_agent'], 'stage 1 hands to stage 2 by name');
        $this->assertSame(5, $this->orchestration($run)['completed_stages']);
        $this->assertSame('Fake cycle finished.', $run['tasks']['fees']['summary']);
    }

    public function test_a_batch_waiting_for_approval_is_never_reported_as_completed(): void
    {
        $run = $this->start();

        $this->assertSame('awaiting_approval', $run['status']);
        $this->assertSame('awaiting_approval', $run['tasks']['fees']['status']);
        $approval = $this->orchestration($run)['approval'];
        $this->assertSame(4, $approval['stage']);
        $this->assertStringContainsString('sms', $approval['needs_approval_for']); $this->assertStringContainsString('Real reminders', $approval['needs_approval_for']);
        $this->assertSame('fp-1', $approval['payload_fingerprint']);
        $this->assertSame('fees_delivery', $approval['approve_via']);
        $this->assertNotEmpty($approval['pipeline_run_id'], 'the approval names the exact pipeline run it covers');
        $this->assertSame('Sent once.', $approval['after_approval']);
        $this->assertSame(0, $this->stack->sent, 'nothing was sent without approval');
    }

    public function test_after_approval_a_resume_reruns_only_delivery_onward_and_sends_once(): void
    {
        $run = $this->start();
        $this->stack->approved = true;

        $again = $this->orch->resume($run['run_reference'], $this->scope);

        $this->assertSame('completed', $again['status']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1, 4 => 2, 5 => 2], $this->stack->calls, 'stages 1-3 were not repeated');
        $this->assertSame(1, $this->stack->sent, 'the approved batch was sent exactly once');
        $this->assertArrayNotHasKey('approval', $this->orchestration($again));
    }

    public function test_a_crash_mid_pipeline_resumes_at_the_failed_stage_and_keeps_finished_work(): void
    {
        $this->stack->approvalNeeded = false;
        $this->stack->crashAt = 3;
        $run = $this->start();

        $this->assertSame('failed', $run['status']);
        $this->assertSame(['completed', 'completed', 'failed', 'waiting', 'waiting'], $this->statuses($run));
        $this->assertSame('handoff_failed', $this->orchestration($run)['diagnosis']['cause'], 'a cause is always named');

        // The server restarts: the cache is gone. The ledger and its snapshot are in the database.
        Cache::flush();
        $this->stack->crashAt = null;
        $again = $this->orch->resume($run['run_reference'], $this->scope);

        $this->assertSame('completed', $again['status']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 2, 4 => 1, 5 => 1], $this->stack->calls, 'stages 1 and 2 were not executed again');
        $this->assertSame(1, $this->orchestration($again)['resumes']);
        $this->assertContains('The pipeline\'s saved state had expired; it was restored from the last checkpoint.', $this->orchestration($again)['notes']);
    }

    public function test_a_transient_failure_is_retried_a_bounded_number_of_times_and_never_repeats_finished_stages(): void
    {
        config(['ai.orchestration.retry.default_retries' => 2]);
        $this->orch = $this->rebuildOrchestrator();
        $this->stack->approvalNeeded = false;
        $this->stack->crashAt = 3;
        $this->stack->crashMessage = 'The provider timed out (simulated).';

        $run = $this->start();

        $this->assertSame('failed', $run['status']);
        $this->assertSame('timeout', $this->orchestration($run)['diagnosis']['cause']);
        $this->assertSame(3, $this->stack->calls[3], 'one attempt plus exactly two bounded retries');
        $this->assertSame([1 => 1, 2 => 1, 3 => 3], $this->stack->calls, 'finished stages 1 and 2 were never repeated by a retry');
        $this->assertSame(3, (int) ($run['tasks']['fees']['attempts'] ?? 3));
    }

    public function test_a_permanent_failure_is_not_retried_and_no_business_data_is_touched(): void
    {
        config(['ai.orchestration.retry.default_retries' => 2]);
        $this->orch = $this->rebuildOrchestrator();
        $this->stack->approvalNeeded = false;
        $this->stack->crashAt = 2;
        $this->stack->crashMessage = 'Invalid API key provided';

        $run = $this->start();

        $this->assertSame('failed', $run['status']);
        $this->assertSame('credential_missing', $this->orchestration($run)['diagnosis']['cause']);
        $this->assertFalse($this->orchestration($run)['diagnosis']['recoverable']);
        $this->assertSame([1 => 1, 2 => 1], $this->stack->calls, 'no retry, and nothing after the failed stage ran');
        $this->assertSame(0, $this->stack->sent);
    }

    public function test_missing_input_pauses_only_that_task_and_the_answer_resumes_it(): void
    {
        $this->stack->approvalNeeded = false;
        $this->stack->needYear = true;
        $run = $this->start();

        $this->assertSame('awaiting_input', $run['tasks']['fees']['status']);
        $this->assertSame('awaiting_input', $run['status']);
        $q = $this->orchestration($run)['input_request'];
        $this->assertSame('academic_year', $q['field']);
        $this->assertSame(1, $q['stage']);

        $ledgers = new PipelineStageLedger();
        $ledger = $ledgers->load(self::INST, $run['run_reference'], self::AGENT);
        $ledger['input_answers']['academic_year'] = '2025';
        $ledgers->save(self::INST, $run['run_reference'], self::AGENT, $ledger);

        $again = $this->orch->resume($run['run_reference'], $this->scope);
        $this->assertSame('completed', $again['status']);
        $this->assertSame('2025', $this->stack->lastOptions['academic_year']);
        $this->assertTrue($this->stack->lastOptions['explicit_academic_year']);
    }

    public function test_a_gate_failure_names_the_failed_check_and_a_no_data_year_can_be_asked_about(): void
    {
        $this->stack->approvalNeeded = false;
        $this->stack->gateNoData = true;
        $run = $this->start();

        $this->assertSame('awaiting_input', $run['tasks']['fees']['status'], 'no enrolment in that year is a question about the year, not a dead end');
        $o = $this->orchestration($run);
        $this->assertSame('no_data', $o['diagnosis']['cause']);
        $this->assertStringContainsString('No students are enrolled', $o['diagnosis']['reason'], 'the failed check itself is shown');
        $this->assertSame('academic_year', $o['input_request']['field']);
    }

    public function test_the_same_run_cannot_execute_twice_at_once(): void
    {
        $lock = 'orch_stage_lock:' . self::INST . ':' . md5('RUN-X|' . self::AGENT);
        Cache::add($lock, 1, 900);

        $out = $this->runner->run(self::AGENT, 'Fake Stack', $this->stack, $this->scope, [], 'RUN-X', 5);

        $this->assertSame('failed', $out['status']);
        $this->assertTrue($out['non_retryable']);
        $this->assertSame([], $this->stack->calls, 'the pipeline was not started a second time');
    }

    public function test_an_orchestrated_run_never_overlaps_the_modules_own_automation_cycle(): void
    {
        Cache::add('own_cycle_lease:' . self::INST, 1, 900); // the module's automation is mid-cycle

        $out = $this->runner->run(self::AGENT, 'Fake Stack', $this->stack, $this->scope, [], 'RUN-Y', 5, [], 'own_cycle_lease:{inst}');
        $this->assertSame('failed', $out['status']);
        $this->assertSame([], $this->stack->calls, 'no second cycle was started');
        $this->assertTrue(Cache::has('own_cycle_lease:' . self::INST), 'the automation lease was left alone');

        Cache::forget('own_cycle_lease:' . self::INST);
        $this->stack->approvalNeeded = false;
        $ok = $this->runner->run(self::AGENT, 'Fake Stack', $this->stack, $this->scope, [], 'RUN-Z', 5, [], 'own_cycle_lease:{inst}');
        $this->assertSame('completed', $ok['status']);
        $this->assertFalse(Cache::has('own_cycle_lease:' . self::INST), 'the lease is handed back when the run ends');
    }

    public function test_one_institute_cannot_read_anothers_stage_ledger(): void
    {
        $this->stack->approvalNeeded = false;
        $run = $this->start();
        $ledgers = new PipelineStageLedger();

        $this->assertNotNull($ledgers->load(self::INST, $run['run_reference'], self::AGENT));
        $this->assertNull($ledgers->load(999, $run['run_reference'], self::AGENT));
    }

    public function test_failures_get_a_named_cause_and_a_safe_recovery(): void
    {
        $cases = [
            ['No academic year could be resolved for this institute', 'missing_input', 'ask_admin'],
            ['HTTP 429 Too Many Requests from provider', 'model_quota', 'retry'],
            ['cURL error: connection refused', 'model_unavailable', 'retry'],
            ['Invalid API key provided', 'credential_missing', 'none'],
            ['Gate 1 failed: the fee ledger or arrears scan could not be grounded.', 'gate_failed', 'none'],
            ['Gate 1 failed. The fee ledger could not be read: No students are enrolled for this academic year, so there is no fee position to report.', 'no_data', 'ask_admin'],
            ['Agent 3 cannot run yet: the pipeline expects Agent 2 next.', 'handoff_failed', 'resume'],
            ['This run was not found or has expired. Start again from Agent 1.', 'run_expired', 'resume'],
            ['Something nobody has seen before', 'unknown', 'none'],
        ];
        foreach ($cases as [$msg, $cause, $auto]) {
            $d = FailureDiagnosis::classify($msg);
            $this->assertSame($cause, $d['cause'], $msg);
            $this->assertSame($auto, $d['auto'], $msg);
            $this->assertNotSame('', $d['action']);
        }
        $this->assertSame('worker_stopped', FailureDiagnosis::classify('', ['worker_alive' => false])['cause']);
        $this->assertSame('no_progress', FailureDiagnosis::classify('', ['stuck_for_minutes' => 45])['cause']);
    }
}

/** Behaves like the Fees stack: own run state in the cache, gates, a delivery stage that needs approval. */
final class FakeStack
{
    /** @var array<int, int> stage => times executed */
    public array $calls = [];
    public int $sent = 0;
    public bool $approvalNeeded = true;
    public bool $approved = false;
    public ?int $crashAt = null;
    public ?string $crashMessage = null;
    public bool $needYear = false;
    public bool $gateNoData = false;
    public array $lastOptions = [];

    public function runStep(int $inst, McpRequestContext $ctx, int $n, array $options = []): array
    {
        $this->lastOptions = $options;
        if ($n === 1) {
            if ($this->needYear && empty($options['academic_year'])) {
                return ['success' => false, 'pipeline_status' => 'failed', 'error' => 'No academic year could be resolved for this institute, and fees belong to a year.'];
            }
            if ($this->gateNoData && empty($options['academic_year'])) {
                return ['success' => false, 'error' => 'Gate 1 failed: the fee ledger or arrears scan could not be grounded.', 'details' => ['gate_1' => ['checks' => [
                    'tenant_isolation' => ['status' => 'passed', 'message' => 'ok'],
                    'ledger_grounded' => ['status' => 'failed', 'message' => 'The fee ledger could not be read: No students are enrolled for this academic year, so there is no fee position to report.'],
                ]]]];
            }
            $state = ['run_id' => 'run-' . bin2hex(random_bytes(3)), 'inst' => $inst, 'user' => $ctx->userId, 'next_step' => 1, 'previews' => []];
        } else {
            $state = Cache::get('fake_run:' . $inst . ':' . ($options['run_id'] ?? ''));
            if (! is_array($state) || $state['user'] !== $ctx->userId) {
                return ['success' => false, 'error' => 'This run was not found or has expired. Start again from Agent 1.'];
            }
            if ($state['next_step'] !== $n) {
                return ['success' => false, 'error' => "Agent {$n} cannot run yet: the pipeline expects Agent {$state['next_step']} next.", 'run_id' => $state['run_id']];
            }
        }
        $this->calls[$n] = ($this->calls[$n] ?? 0) + 1;

        if ($this->crashAt === $n) {
            $state['next_step'] = null;
            Cache::put('fake_run:' . $inst . ':' . $state['run_id'], $state, 3600);

            throw new \RuntimeException($this->crashMessage ?? "Agent {$n} cannot run yet: the pipeline expects Agent {$n} next (simulated crash).");
        }

        $names = [1 => 'Reader', 2 => 'Analyst', 3 => 'Drafter', 4 => 'Delivery', 5 => 'Summary'];
        $waits = false;
        if ($n === 4) {
            $waits = $this->approvalNeeded && ! $this->approved;
            if (! $waits && $this->approvalNeeded) {
                $this->sent++;
            }
        }
        $state['next_step'] = $n < 5 ? $n + 1 : null;
        Cache::put('fake_run:' . $inst . ':' . $state['run_id'], $state, 3600);

        $out = ['success' => true, 'run_id' => $state['run_id'], 'step' => $n,
            'step_result' => ['step' => $n, 'agent_name' => $names[$n], 'agent_id' => 'agt_' . $n, 'gate' => 'passed', 'gate_score' => 1.0, 'summary' => $names[$n] . ' done',
                'output' => $n === 4 ? ['awaiting_approval' => $waits, 'message' => $waits ? 'No administrator has approved this exact batch yet.' : 'Delivered.', 'enabled_channels' => ['sms'], 'records_received' => 3, 'payload_fingerprint' => 'fp-1'] : []],
            'handoff' => ['valid' => true],
            'report_complete' => $n === 5,
        ];
        if ($n < 5) {
            $out['next'] = ['agent' => $n + 1, 'name' => $names[$n + 1], 'message' => 'handed to ' . $names[$n + 1]];
        } else {
            $out['summary'] = ['headline' => 'Fake cycle finished.'];
        }

        return $out;
    }
}
