<?php

namespace Tests\Unit\Intelligence;

use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Governance\GovernanceReport;
use App\Domain\Governance\GovernanceValidator;
use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Gateway\CallContext;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Jobs\ApprovalDecisionRules;
use App\Domain\Intelligence\Jobs\GoalEngine;
use App\Domain\Intelligence\Jobs\JobService;
use App\Domain\Intelligence\Jobs\JobStore;
use App\Domain\Intelligence\Jobs\WorkflowStartRules;
use App\Domain\Workflow\ConditionEvaluator;
use App\Domain\Workflow\StepHandler;
use App\Domain\Workflow\StepHandlerRegistry;
use App\Domain\Workflow\StepResult;
use App\Domain\Workflow\Steps\ApprovalStepHandler;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowRunContext;
use App\Http\Controllers\Intelligence\JobsController;
use App\Http\Controllers\Intelligence\WorkflowsController;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * POST /v1/workflows and the jobs endpoints, against the REAL WorkflowEngine (real step handlers for approvals, real
 * workflow tables) and the real job store, in a throwaway in-memory SQLite database. The goal path goes through a
 * fake of the orchestration queue seam, and the queue's own integration is covered separately.
 *
 * What is proved: a retried start never starts a second run, a job is visible only to the tenant and product that made
 * it, only the person an approval is for can decide it, and no engine text ever reaches a caller.
 */
class JobsTest extends TestCase
{
    use GatewayHarness;

    private const T = 41;

    /** What a failing step throws; it must never appear in anything a caller receives. */
    public const SECRET = 'SQLSTATE[HY000] connection to db-internal-7.example refused';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();

        (require dirname(__DIR__, 3) . '/database/migrations/2026_08_20_000005_create_workflow_tables.php')->up();
        (require dirname(__DIR__, 3) . '/database/migrations/2026_12_09_100000_create_intelligence_jobs_table.php')->up();

        $this->workflow('intervention', [
            ['key' => 'review', 'type' => 'approval', 'label' => 'Principal review', 'config' => ['approver_role' => 'principal'], 'next' => 'finish'],
            ['key' => 'finish', 'type' => 'noop', 'label' => 'Finish'],
        ]);
        $this->workflow('instant', [['key' => 'finish', 'type' => 'noop', 'label' => 'Finish']]);
        $this->workflow('exploding', [['key' => 'blow', 'type' => 'boom', 'label' => 'Blow up']]);
        $this->workflow('staff_only', [['key' => 'finish', 'type' => 'noop']], ['principal']);
        $this->workflow('assigned', [
            ['key' => 'review', 'type' => 'approval', 'config' => ['assigned_to' => 55], 'next' => 'finish'],
            ['key' => 'finish', 'type' => 'noop'],
        ]);
    }

    protected function tearDown(): void
    {
        CallContext::end();
        parent::tearDown();
    }

    // ---- fixtures ----------------------------------------------------------

    /** @param array<int, array<string, mixed>> $steps @param array<int, string> $roles */
    private function workflow(string $key, array $steps, array $roles = [], ?int $tenant = null): void
    {
        $definition = DB::table('workflow_definitions')->insertGetId([
            'workflow_key' => $key, 'name' => $key, 'domain' => 'k12', 'trigger_type' => 'manual', 'status' => 1,
            'sub_institute_id' => $tenant, 'allowed_roles' => json_encode($roles), 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        $version = DB::table('workflow_versions')->insertGetId([
            'definition_id' => $definition, 'version' => 1, 'status' => 'published', 'steps' => json_encode($steps),
            'entry_step_key' => $steps[0]['key'], 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        DB::table('workflow_definitions')->where('id', $definition)->update(['active_version_id' => $version]);
    }

    private function engine(): WorkflowEngine
    {
        $governance = $this->createMock(GovernanceValidator::class);
        $governance->method('authorizeRole')->willReturnCallback(
            static fn (McpRequestContext $scope, array $roles): GovernanceReport => ($roles === [] && ! $scope->isStudent) || in_array($scope->role, $roles, true)
                ? GovernanceReport::pass()
                : GovernanceReport::fail([['rule' => 'role', 'message' => 'Your role does not permit this operation.']])
        );

        $noop = new class implements StepHandler {
            public function type(): string
            {
                return 'noop';
            }

            public function isConsequential(array $config): bool
            {
                return false;
            }

            public function handle(array $config, array $state, WorkflowRunContext $run, McpRequestContext $scope): StepResult
            {
                return StepResult::completed(['internal_note' => 'STEP-OUTPUT-NOT-FOR-CALLERS']);
            }
        };
        $boom = new class implements StepHandler {
            public function type(): string
            {
                return 'boom';
            }

            public function isConsequential(array $config): bool
            {
                return false;
            }

            public function handle(array $config, array $state, WorkflowRunContext $run, McpRequestContext $scope): StepResult
            {
                throw new RuntimeException(JobsTest::SECRET);
            }
        };

        return new WorkflowEngine(
            new StepHandlerRegistry([new ApprovalStepHandler(), $noop, $boom]),
            new ConditionEvaluator(),
            $governance,
            $this->createMock(AiAuditLogger::class),
        );
    }

    private function service(?GoalEngine $goals = null, bool $administrator = false): JobService
    {
        $admins = $this->createMock(AdministratorCheck::class);
        $admins->method('isAdministrator')->willReturn($administrator);

        return new JobService(new JobStore(), $this->engine(), $goals ?? new FakeGoalEngine(), $admins);
    }

    private function scope(int $user = 7, string $role = 'staff', int $tenant = self::T, bool $student = false): McpRequestContext
    {
        return new McpRequestContext($user, $role, $tenant, [$tenant], null, null, null, null, false, $student);
    }

    /** @param array<string, mixed> $input */
    private function envelope(array $input = [], string $user = '7', string $trace = 'trace-job-0001'): Envelope
    {
        return new Envelope((string) self::T, 'k12', 'academic', ['user_id' => $user, 'role' => 'staff', 'locale' => null, 'academic_year' => null, 'term_id' => null], 'intervene', $trace, ['async' => false, 'include_sources' => true, 'language' => null], $input);
    }

    /** @param array<string, mixed> $input */
    private function start(JobService $service, array $input, ?string $key = 'idem-key-0001', ?McpRequestContext $scope = null, string $product = 'k12', int $tenant = self::T): array
    {
        return $service->start((new WorkflowStartRules())->parse($input), $this->envelope($input), $scope ?? $this->scope(), $tenant, $product, $key);
    }

    private function refusal(callable $call): GatewayException
    {
        try {
            $call();
        } catch (GatewayException $e) {
            return $e;
        }

        $this->fail('The call should have been refused.');
    }

    private function approvalId(): int
    {
        return (int) DB::table('workflow_approvals')->orderByDesc('id')->value('id');
    }

    // ---- starting ----------------------------------------------------------

    public function test_a_named_workflow_that_reaches_an_approval_gate_is_an_awaiting_approval_job(): void
    {
        $outcome = $this->start($this->service(), ['workflow_key' => 'intervention', 'subject' => ['entity' => 'student', 'id' => 88231]]);
        $job = $outcome['job'];

        $this->assertTrue($outcome['created']);
        $this->assertMatchesRegularExpression('/^job_[a-f0-9]{24}$/', $job['job_id']);
        $this->assertSame('awaiting_approval', $job['status']);
        $this->assertSame('workflow', $job['kind']);
        $this->assertSame((string) $this->approvalId(), $job['awaiting_approval']['approval_id']);
        $this->assertSame('principal', $job['awaiting_approval']['required_role']);
        $this->assertSame('review', $job['progress']['current_step']);
        $this->assertSame(2, $job['progress']['steps_total']);
        $this->assertNull($job['result']);
        $this->assertNull($job['error']);

        // The subject reached the engine's own run record.
        $run = DB::table('workflow_runs')->first();
        $this->assertSame('student', $run->subject_entity_key);
        $this->assertSame(88231, (int) $run->subject_id);
        $this->assertSame((string) $run->id, DB::table('intelligence_jobs')->value('engine_ref'));
    }

    public function test_a_workflow_with_no_gate_completes_and_its_result_holds_no_step_output(): void
    {
        $job = $this->start($this->service(), ['workflow_key' => 'instant'])['job'];

        $this->assertSame('completed', $job['status']);
        $this->assertSame('instant', $job['result']['result']['workflow_key']);
        $this->assertSame([['key' => 'finish', 'label' => 'Finish', 'status' => 'completed']], $job['result']['result']['steps']);
        $this->assertNull($job['result']['model_used']);
        $this->assertStringNotContainsString('STEP-OUTPUT-NOT-FOR-CALLERS', json_encode($job));
        // The engine did store it; the test is only meaningful if it did.
        $this->assertStringContainsString('STEP-OUTPUT-NOT-FOR-CALLERS', (string) DB::table('workflow_runs')->value('state'));
    }

    public function test_a_failed_workflow_says_what_kind_of_failure_and_never_the_engines_text(): void
    {
        $job = $this->start($this->service(), ['workflow_key' => 'exploding'])['job'];

        $this->assertSame('failed', $job['status']);
        $this->assertSame('workflow_failed', $job['error']['code']);
        $this->assertSame('The workflow could not be completed.', $job['error']['message']);
        $this->assertStringNotContainsString('db-internal', json_encode($job));

        // The engine DID record the raw text, on the run and on the step.
        $this->assertStringContainsString('db-internal-7', (string) DB::table('workflow_runs')->value('error_message'));
        $this->assertStringContainsString('db-internal-7', (string) DB::table('workflow_steps')->value('error_message'));
        $this->assertStringNotContainsString('db-internal', json_encode($this->service()->show($job['job_id'], self::T, 'k12', $this->scope())));
    }

    public function test_the_engines_own_refusal_of_the_callers_role_is_a_403_and_leaves_no_job(): void
    {
        $e = $this->refusal(fn () => $this->start($this->service(), ['workflow_key' => 'staff_only']));

        $this->assertSame(403, $e->status);
        $this->assertSame('forbidden', $e->errorCode);
        $this->assertSame(0, DB::table('intelligence_jobs')->count());
        $this->assertSame(0, DB::table('workflow_runs')->count());
    }

    public function test_an_unknown_workflow_is_a_422_on_the_key_and_leaves_no_job(): void
    {
        $e = $this->refusal(fn () => $this->start($this->service(), ['workflow_key' => 'does_not_exist']));

        $this->assertSame(422, $e->status);
        $this->assertArrayHasKey('input.workflow_key', $e->errors);
        $this->assertSame(0, DB::table('intelligence_jobs')->count());
    }

    public function test_an_unexpected_engine_failure_is_a_safe_502_and_the_key_stays_spent(): void
    {
        $engine = $this->createMock(WorkflowEngine::class);
        $engine->method('start')->willThrowException(new RuntimeException(self::SECRET));
        $service = new JobService(new JobStore(), $engine, new FakeGoalEngine(), $this->createMock(AdministratorCheck::class));

        $e = $this->refusal(fn () => $this->start($service, ['workflow_key' => 'instant']));

        $this->assertSame(502, $e->status);
        $this->assertStringNotContainsString('db-internal', $e->getMessage());
        $this->assertCount(1, $this->reported);
        // A retry on the same key must not start the work a second time.
        $this->assertSame('failed', DB::table('intelligence_jobs')->value('status'));
        $again = $this->start($this->service(), ['workflow_key' => 'instant'])['job'];
        $this->assertSame('failed', $again['status']);
        $this->assertSame('start_interrupted', $again['error']['code']);
        $this->assertSame(0, DB::table('workflow_runs')->count());
    }

    // ---- idempotency -------------------------------------------------------

    public function test_a_retried_start_returns_the_same_job_and_starts_one_run(): void
    {
        $service = $this->service();
        $first = $this->start($service, ['workflow_key' => 'intervention']);
        $second = $this->start($service, ['workflow_key' => 'intervention']);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['job']['job_id'], $second['job']['job_id']);
        $this->assertSame(1, DB::table('workflow_runs')->count());
        $this->assertSame(1, DB::table('workflow_approvals')->count());
        $this->assertSame(1, DB::table('intelligence_jobs')->count());
    }

    public function test_the_same_key_on_a_different_request_is_a_conflict_not_someone_elses_job(): void
    {
        $service = $this->service();
        $this->start($service, ['workflow_key' => 'intervention']);

        $e = $this->refusal(fn () => $this->start($service, ['workflow_key' => 'instant']));
        $this->assertSame(409, $e->status);
        $this->assertSame('conflict', $e->errorCode);

        // Input counts as part of the request, and key order does not.
        $this->start($service, ['workflow_key' => 'instant', 'input' => ['a' => 1, 'b' => 2]], 'idem-key-0002');
        $same = $this->start($service, ['input' => ['b' => 2, 'a' => 1], 'workflow_key' => 'instant'], 'idem-key-0002');
        $this->assertFalse($same['created']);
        $e = $this->refusal(fn () => $this->start($service, ['workflow_key' => 'instant', 'input' => ['a' => 1, 'b' => 3]], 'idem-key-0002'));
        $this->assertSame(409, $e->status);
    }

    public function test_the_key_is_scoped_to_the_tenant_and_the_product(): void
    {
        $service = $this->service();
        $mine = $this->start($service, ['workflow_key' => 'instant'])['job'];
        $otherProduct = $service->start((new WorkflowStartRules())->parse(['workflow_key' => 'instant']), $this->envelope(), $this->scope(), self::T, 'g2g', 'idem-key-0001');
        $otherTenant = $service->start((new WorkflowStartRules())->parse(['workflow_key' => 'instant']), $this->envelope(), $this->scope(7, 'staff', 42), 42, 'k12', 'idem-key-0001');

        $this->assertTrue($otherProduct['created']);
        $this->assertTrue($otherTenant['created']);
        $this->assertCount(3, array_unique([$mine['job_id'], $otherProduct['job']['job_id'], $otherTenant['job']['job_id']]));
    }

    public function test_a_start_without_a_key_is_never_deduplicated(): void
    {
        $service = $this->service();
        $a = $this->start($service, ['workflow_key' => 'instant'], null);
        $b = $this->start($service, ['workflow_key' => 'instant'], null);

        $this->assertTrue($a['created'] && $b['created']);
        $this->assertNotSame($a['job']['job_id'], $b['job']['job_id']);
        $this->assertSame(2, DB::table('workflow_runs')->count());
    }

    public function test_a_refused_start_frees_its_key_for_the_fixed_request(): void
    {
        $service = $this->service();
        $this->refusal(fn () => $this->start($service, ['workflow_key' => 'does_not_exist']));

        $fixed = $this->start($service, ['workflow_key' => 'instant']);

        $this->assertTrue($fixed['created']);
        $this->assertSame('completed', $fixed['job']['status']);
    }

    public function test_a_start_still_in_flight_is_a_409_and_a_dead_one_becomes_a_failed_job(): void
    {
        $service = $this->service();
        $start = (new WorkflowStartRules())->parse(['workflow_key' => 'instant']);
        $hash = (new ReflectionMethod(JobService::class, 'requestHash'))->invoke($service, $start, $this->envelope(['workflow_key' => 'instant']));
        (new JobStore())->reserve(self::T, 'k12', 'workflow', 'workflow', 'instant', 'idem-key-0001', $hash, 'trace-x', 7);

        $e = $this->refusal(fn () => $this->start($service, ['workflow_key' => 'instant']));
        $this->assertSame(409, $e->status);

        DB::table('intelligence_jobs')->update(['updated_at' => Carbon::now()->subMinutes(10)]);
        $job = $this->start($service, ['workflow_key' => 'instant'])['job'];

        $this->assertSame('failed', $job['status']);
        $this->assertSame('start_interrupted', $job['error']['code']);
        $this->assertSame(0, DB::table('workflow_runs')->count());
    }

    // ---- reading -----------------------------------------------------------

    public function test_a_job_is_visible_only_to_the_tenant_and_product_that_made_it(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'instant'])['job']['job_id'];

        $this->assertSame($id, $service->show($id, self::T, 'k12', $this->scope())['job_id']);

        foreach ([[42, 'k12'], [self::T, 'g2g'], [42, 'g2g']] as [$tenant, $product]) {
            $e = $this->refusal(fn () => $service->show($id, $tenant, $product, $this->scope(7, 'staff', $tenant)));
            $this->assertSame(404, $e->status, "tenant {$tenant} product {$product}");
            $this->assertSame('not_found', $e->errorCode);
        }

        foreach (['job_' . str_repeat('0', 24), 'job_nothex', '1', '../etc', ''] as $bad) {
            $this->assertSame(404, $this->refusal(fn () => $service->show($bad, self::T, 'k12', $this->scope()))->status, $bad);
        }
    }

    public function test_the_status_follows_the_engine_and_is_recorded(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];
        $this->assertSame('awaiting_approval', DB::table('intelligence_jobs')->value('status'));

        // The run is finished behind the gateway's back (a person decided in the app).
        DB::table('workflow_runs')->update(['status' => 'completed', 'finished_at' => '2026-12-09 10:00:00']);

        $this->assertSame('completed', $service->show($id, self::T, 'k12', $this->scope())['status']);
        $this->assertSame('completed', DB::table('intelligence_jobs')->value('status'));
    }

    public function test_every_engine_status_maps_to_one_the_contract_names(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];

        $expected = ['pending' => 'queued', 'running' => 'running', 'approved' => 'running', 'awaiting_approval' => 'awaiting_approval', 'completed' => 'completed',
            'failed' => 'failed', 'timed_out' => 'failed', 'rejected' => 'failed', 'cancelled' => 'cancelled', 'something_new' => 'running'];
        foreach ($expected as $engineStatus => $jobStatus) {
            DB::table('workflow_runs')->update(['status' => $engineStatus]);
            $this->assertSame($jobStatus, $service->show($id, self::T, 'k12', $this->scope())['status'], $engineStatus);
        }

        DB::table('workflow_runs')->update(['status' => 'timed_out']);
        $this->assertSame('timed_out', $service->show($id, self::T, 'k12', $this->scope())['error']['code']);
        DB::table('workflow_runs')->update(['status' => 'rejected']);
        $this->assertSame('approval_rejected', $service->show($id, self::T, 'k12', $this->scope())['error']['code']);
    }

    public function test_a_job_whose_run_has_vanished_is_failed_not_an_error(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'instant'])['job']['job_id'];
        DB::table('workflow_runs')->delete();

        $job = $service->show($id, self::T, 'k12', $this->scope());

        $this->assertSame('failed', $job['status']);
        $this->assertSame('job_unavailable', $job['error']['code']);
    }

    // ---- cancelling --------------------------------------------------------

    public function test_cancelling_a_parked_workflow_stops_it_and_closes_its_approval(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];
        $approval = $this->approvalId();

        $job = $service->cancel($id, self::T, 'k12', $this->scope());

        $this->assertSame('cancelled', $job['status']);
        $this->assertNull($job['awaiting_approval']);
        $this->assertSame('cancelled', DB::table('workflow_runs')->value('status'));
        $this->assertSame('expired', DB::table('workflow_approvals')->where('id', $approval)->value('status'));
        $this->assertSame('skipped', DB::table('workflow_steps')->where('step_key', 'review')->value('status'));

        // Nothing can now be approved on it, and cancelling again is a conflict.
        $e = $this->refusal(fn () => $service->decide($id, self::T, 'k12', $approval, 'approve', null, $this->scope(8, 'principal'), false));
        $this->assertSame(409, $e->status);
        $this->assertSame(409, $this->refusal(fn () => $service->cancel($id, self::T, 'k12', $this->scope()))->status);
        $this->assertSame('cancelled', DB::table('workflow_runs')->value('status'));
    }

    public function test_a_finished_job_cannot_be_cancelled(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'instant'])['job']['job_id'];

        $e = $this->refusal(fn () => $service->cancel($id, self::T, 'k12', $this->scope()));

        $this->assertSame(409, $e->status);
        $this->assertSame('completed', DB::table('workflow_runs')->value('status'));
    }

    public function test_the_engine_will_not_cancel_a_run_that_is_running_or_finished_or_another_tenants(): void
    {
        // The gateway checks first, but a run can change between that check and the cancel; the engine's own guard decides.
        $engine = $this->engine();
        $this->start($this->service(), ['workflow_key' => 'intervention']);
        $approval = $this->approvalId();

        DB::table('workflow_runs')->update(['status' => 'running']);
        $this->assertSame('running', $engine->cancel(1, $this->scope())['status']);
        $this->assertSame('running', DB::table('workflow_runs')->value('status'));
        $this->assertSame('pending', DB::table('workflow_approvals')->where('id', $approval)->value('status'));

        DB::table('workflow_runs')->update(['status' => 'completed']);
        $this->assertSame('completed', $engine->cancel(1, $this->scope())['status']);

        DB::table('workflow_runs')->update(['status' => 'awaiting_approval']);
        $this->assertSame('failed', $engine->cancel(1, $this->scope(7, 'staff', 42))['status'], 'another tenant has no such run');
        $this->assertSame('awaiting_approval', DB::table('workflow_runs')->value('status'));

        $this->assertSame('cancelled', $engine->cancel(1, $this->scope())['status']);
    }

    public function test_cancel_is_tenant_and_product_scoped(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];

        $this->assertSame(404, $this->refusal(fn () => $service->cancel($id, 42, 'k12', $this->scope(7, 'staff', 42)))->status);
        $this->assertSame(404, $this->refusal(fn () => $service->cancel($id, self::T, 'g2g', $this->scope()))->status);
        $this->assertSame('awaiting_approval', DB::table('workflow_runs')->value('status'));
    }

    // ---- approving ---------------------------------------------------------

    public function test_the_role_the_gate_names_can_approve_and_the_run_finishes(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];

        $job = $service->decide($id, self::T, 'k12', $this->approvalId(), 'approve', 'Looks right', $this->scope(8, 'principal'), false);

        $this->assertSame('completed', $job['status']);
        $this->assertSame('approved', DB::table('workflow_approvals')->value('status'));
        $this->assertSame(8, (int) DB::table('workflow_approvals')->value('decided_by'), 'the decision is the caller\'s, not the starter\'s');
        $this->assertSame('Looks right', DB::table('workflow_approvals')->value('comment'));
    }

    public function test_someone_without_the_role_cannot_approve_but_an_administrator_can(): void
    {
        $id = $this->start($this->service(), ['workflow_key' => 'intervention'])['job']['job_id'];
        $approval = $this->approvalId();

        $e = $this->refusal(fn () => $this->service()->decide($id, self::T, 'k12', $approval, 'approve', null, $this->scope(9, 'teacher'), false));
        $this->assertSame(403, $e->status);
        $this->assertSame('pending', DB::table('workflow_approvals')->value('status'));

        $job = $this->service(null, true)->decide($id, self::T, 'k12', $approval, 'approve', null, $this->scope(9, 'teacher'), false);
        $this->assertSame('completed', $job['status']);
    }

    public function test_an_approval_assigned_to_a_person_is_theirs_alone_even_for_an_administrator(): void
    {
        $service = $this->service(null, true);
        $id = $this->start($service, ['workflow_key' => 'assigned'])['job']['job_id'];
        $approval = $this->approvalId();

        $this->assertSame(403, $this->refusal(fn () => $service->decide($id, self::T, 'k12', $approval, 'approve', null, $this->scope(56, 'principal'), false))->status);
        $this->assertSame('completed', $service->decide($id, self::T, 'k12', $approval, 'approve', null, $this->scope(55, 'teacher'), false)['status']);
    }

    public function test_a_service_token_cannot_decide_an_approval(): void
    {
        $service = $this->service(null, true);
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];

        $e = $this->refusal(fn () => $service->decide($id, self::T, 'k12', $this->approvalId(), 'approve', null, $this->scope(9001, 'staff'), true));

        $this->assertSame(403, $e->status);
        $this->assertSame('pending', DB::table('workflow_approvals')->value('status'));
    }

    public function test_an_approval_that_belongs_to_another_job_or_tenant_is_not_found(): void
    {
        $service = $this->service(null, true);
        $a = $this->start($service, ['workflow_key' => 'intervention'], 'idem-key-000a')['job']['job_id'];
        $b = $this->start($service, ['workflow_key' => 'intervention'], 'idem-key-000b')['job']['job_id'];
        $approvalOfB = $this->approvalId();

        // Job A with job B's approval id.
        $this->assertSame(404, $this->refusal(fn () => $service->decide($a, self::T, 'k12', $approvalOfB, 'approve', null, $this->scope(8, 'principal'), false))->status);
        $this->assertSame(404, $this->refusal(fn () => $service->decide($a, self::T, 'k12', 99999, 'approve', null, $this->scope(8, 'principal'), false))->status);
        $this->assertSame(2, DB::table('workflow_approvals')->where('status', 'pending')->count());
        $this->assertNotSame($a, $b);
    }

    public function test_rejecting_ends_the_job_as_failed_with_a_fixed_reason(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];

        $job = $service->decide($id, self::T, 'k12', $this->approvalId(), 'reject', 'Not now', $this->scope(8, 'principal'), false);

        $this->assertSame('failed', $job['status']);
        $this->assertSame('approval_rejected', $job['error']['code']);
        $this->assertStringNotContainsString('Not now', json_encode($job), 'a reviewer\'s comment is not part of the job');
    }

    public function test_repeating_a_decision_is_harmless_and_the_opposite_one_is_a_conflict(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];
        $approval = $this->approvalId();
        $principal = $this->scope(8, 'principal');

        $service->decide($id, self::T, 'k12', $approval, 'approve', null, $principal, false);
        $again = $service->decide($id, self::T, 'k12', $approval, 'approve', null, $principal, false);

        $this->assertSame('completed', $again['status']);
        $this->assertSame(1, DB::table('workflow_runs')->count());
        $this->assertSame(409, $this->refusal(fn () => $service->decide($id, self::T, 'k12', $approval, 'reject', null, $principal, false))->status);
    }

    public function test_an_expired_approval_cannot_be_decided(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];
        DB::table('workflow_approvals')->update(['expires_at' => Carbon::now()->subHour()]);

        $this->assertSame(409, $this->refusal(fn () => $service->decide($id, self::T, 'k12', $this->approvalId(), 'approve', null, $this->scope(8, 'principal'), false))->status);
        $this->assertSame('awaiting_approval', DB::table('workflow_runs')->value('status'));
        // And the job no longer offers it.
        $this->assertNull($service->show($id, self::T, 'k12', $this->scope())['awaiting_approval']);
    }

    // ---- goals -------------------------------------------------------------

    public function test_a_goal_is_queued_with_the_orchestrators_product_and_never_a_caller_supplied_task_list(): void
    {
        $goals = new FakeGoalEngine();
        $service = $this->service($goals);

        $job = $service->start(
            (new WorkflowStartRules())->parse(['goal' => 'Create development tasks for the open gaps', 'subject' => ['entity' => 'employee', 'id' => 5521], 'input' => ['horizon' => 'q1'], 'max_agents' => 3]),
            $this->envelope(),
            $this->scope(),
            self::T,
            'g2g',
            'idem-key-0001'
        )['job'];

        $this->assertSame('queued', $job['status']);
        $this->assertSame('people_competency', $goals->submitted[0]['options']['product']);
        $this->assertSame(['horizon' => 'q1', 'subject' => ['entity' => 'employee', 'id' => 5521]], $goals->submitted[0]['options']['input']);
        $this->assertSame(3, $goals->submitted[0]['options']['max_agents']);
        $this->assertArrayNotHasKey('tasks', $goals->submitted[0]['options']);
        $this->assertSame('orchestration', DB::table('intelligence_jobs')->value('engine'));
        $this->assertSame(0, DB::table('workflow_runs')->count(), 'a goal opens no named-workflow run');
    }

    public function test_an_impossible_goal_is_a_422_on_the_goal_and_frees_the_key(): void
    {
        $goals = new FakeGoalEngine();
        $goals->invalid = 'No agent can carry out this request.';
        $service = $this->service($goals);

        $e = $this->refusal(fn () => $this->start($service, ['goal' => 'Do something impossible']));

        $this->assertSame(422, $e->status);
        $this->assertSame(['No agent can carry out this request.'], $e->errors['input.goal']);
        $this->assertSame([], $goals->submitted);
        $this->assertSame(0, DB::table('intelligence_jobs')->count());
    }

    public function test_a_goal_job_follows_the_queue_and_carries_only_a_summary(): void
    {
        $goals = new FakeGoalEngine();
        $service = $this->service($goals);
        $id = $this->start($service, ['goal' => 'Plan the term'])['job']['job_id'];
        $ref = array_key_first($goals->entries);

        $goals->entries[$ref]['status'] = 'running';
        $this->assertSame('running', $service->show($id, self::T, 'k12', $this->scope())['status']);

        $goals->entries[$ref] = ['status' => 'completed', 'summary' => 'Three tasks were created.', 'tenant' => self::T];
        $done = $service->show($id, self::T, 'k12', $this->scope());
        $this->assertSame('completed', $done['status']);
        $this->assertSame(['summary' => 'Three tasks were created.'], $done['result']['result']);

        $goals->entries[$ref] = ['status' => 'failed', 'summary' => null, 'tenant' => self::T];
        $failed = $service->show($id, self::T, 'k12', $this->scope());
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('orchestration_failed', $failed['error']['code']);
    }

    public function test_a_queued_goal_can_be_cancelled_but_one_the_supervisor_took_cannot(): void
    {
        $goals = new FakeGoalEngine();
        $service = $this->service($goals);
        $queued = $this->start($service, ['goal' => 'Plan the term'], 'idem-key-000a')['job']['job_id'];
        $taken = $this->start($service, ['goal' => 'Plan the year'], 'idem-key-000b')['job']['job_id'];
        $goals->entries[array_key_last($goals->entries)]['status'] = 'running';

        $this->assertSame('cancelled', $service->cancel($queued, self::T, 'k12', $this->scope())['status']);
        $e = $this->refusal(fn () => $service->cancel($taken, self::T, 'k12', $this->scope()));
        $this->assertSame(409, $e->status);
        $this->assertSame('running', $service->show($taken, self::T, 'k12', $this->scope())['status']);
    }

    public function test_a_goal_job_has_no_approval_step(): void
    {
        $service = $this->service();
        $id = $this->start($service, ['goal' => 'Plan the term'])['job']['job_id'];

        $this->assertSame(409, $this->refusal(fn () => $service->decide($id, self::T, 'k12', 1, 'approve', null, $this->scope(8, 'principal'), false))->status);
    }

    // ---- the HTTP-facing controllers --------------------------------------

    private function startRequest(array $input, ?string $key = 'idem-key-0001', string $role = 'staff', bool $student = false): Request
    {
        $request = Request::create('/api/intelligence/v1/workflows', 'POST', [], [], [], $key === null ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $request->attributes->set('intelligence.envelope', $this->envelope($input));
        $request->attributes->set('intelligence.tenant', self::T);
        $request->attributes->set('intelligence.principal', new Principal('user', 7, null, [self::T], false, []));
        $request->attributes->set('intelligence.call', ['product' => 'k12', 'endpoint' => 'workflows', 'trace_id' => 'trace-job-0001', 'job_id' => null]);
        $request->attributes->set('mcp_context', $this->scope(7, $role, self::T, $student));

        return $request;
    }

    public function test_the_start_answers_202_with_a_location_and_marks_a_replay(): void
    {
        $controller = new WorkflowsController($this->service(), new WorkflowStartRules());
        CallContext::begin(['endpoint' => 'workflows', 'trace_id' => 't', 'product' => 'k12', 'module' => 'academic', 'task_type' => 'intervene', 'job_id' => null]);

        $first = $controller->start($this->startRequest(['workflow_key' => 'instant']));
        $body = json_decode($first->getContent(), true);

        $this->assertSame(202, $first->getStatusCode());
        $this->assertSame('/api/intelligence/v1/jobs/' . $body['data']['job_id'], $first->headers->get('Location'));
        $this->assertNull($first->headers->get('Idempotent-Replay'));
        $this->assertSame('trace-job-0001', $body['trace_id']);
        $this->assertSame($body['data']['job_id'], CallContext::current()['job_id'], 'the usage row of this call names the job');

        $replay = $controller->start($this->startRequest(['workflow_key' => 'instant']));
        $this->assertSame(202, $replay->getStatusCode());
        $this->assertSame('true', $replay->headers->get('Idempotent-Replay'));
        $this->assertSame($body['data']['job_id'], json_decode($replay->getContent(), true)['data']['job_id']);
    }

    public function test_a_student_cannot_start_a_workflow_and_a_bad_key_is_a_422(): void
    {
        $controller = new WorkflowsController($this->service(), new WorkflowStartRules());

        $student = $this->refusal(fn () => $controller->start($this->startRequest(['workflow_key' => 'instant'], 'idem-key-0001', 'student', true)));
        $this->assertSame(403, $student->status);

        $badKey = $this->refusal(fn () => $controller->start($this->startRequest(['workflow_key' => 'instant'], 'short')));
        $this->assertSame(422, $badKey->status);
        $this->assertSame(0, DB::table('intelligence_jobs')->count());
    }

    /** @param array<string, mixed> $body */
    private function jobRequest(string $method, array $body = [], string $role = 'principal', int $user = 8, string $product = 'k12', int $tenant = self::T, bool $service = false, bool $student = false): Request
    {
        $request = Request::create('/api/intelligence/v1/jobs/x', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body === [] ? '' : json_encode($body));
        $request->attributes->set('intelligence.tenant', $tenant);
        $request->attributes->set('intelligence.principal', new Principal($service ? 'service' : 'user', $user, $service ? $product : null, [$tenant], false, []));
        $request->attributes->set('intelligence.call', ['product' => $product, 'endpoint' => 'jobs_show', 'trace_id' => 'trace-job-0002', 'job_id' => null]);
        $request->attributes->set('intelligence.trace_id', 'trace-job-0002');
        $request->attributes->set('mcp_context', $this->scope($user, $role, $tenant, $student));

        return $request;
    }

    public function test_the_job_endpoints_work_without_an_envelope(): void
    {
        $service = $this->service();
        $controller = new JobsController($service, new ApprovalDecisionRules());
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];

        $show = json_decode($controller->show($this->jobRequest('GET'), $id)->getContent(), true);
        $this->assertSame('awaiting_approval', $show['data']['status']);
        $this->assertSame('trace-job-0002', $show['trace_id']);

        $approved = $controller->approval($this->jobRequest('POST', ['approval_id' => (string) $this->approvalId(), 'decision' => 'approve']), $id);
        $this->assertSame(200, $approved->getStatusCode());
        $this->assertSame('completed', json_decode($approved->getContent(), true)['data']['status']);

        $this->assertSame(409, $this->refusal(fn () => $controller->cancel($this->jobRequest('POST'), $id))->status);
    }

    public function test_the_approval_body_takes_exactly_the_documented_fields(): void
    {
        $controller = new JobsController($this->service(), new ApprovalDecisionRules());
        $id = $this->start($this->service(), ['workflow_key' => 'intervention'])['job']['job_id'];

        foreach ([
            [],
            ['approval_id' => 'abc', 'decision' => 'approve'],
            ['approval_id' => '1', 'decision' => 'approved'],
            ['approval_id' => '1', 'decision' => 'approve', 'comment' => str_repeat('x', 1001)],
            ['approval_id' => '1', 'decision' => 'approve', 'modifications' => ['x' => 1]],
        ] as $body) {
            $this->assertSame(422, $this->refusal(fn () => $controller->approval($this->jobRequest('POST', $body === [] ? ['x' => 1] : $body), $id))->status, json_encode($body));
        }
        $this->assertSame('pending', DB::table('workflow_approvals')->value('status'));
    }

    public function test_a_student_or_another_tenants_caller_sees_no_job(): void
    {
        $service = $this->service();
        $controller = new JobsController($service, new ApprovalDecisionRules());
        $id = $this->start($service, ['workflow_key' => 'instant'])['job']['job_id'];

        $this->assertSame(403, $this->refusal(fn () => $controller->show($this->jobRequest('GET', [], 'student', 3, 'k12', self::T, false, true), $id))->status);
        $this->assertSame(404, $this->refusal(fn () => $controller->show($this->jobRequest('GET', [], 'staff', 3, 'k12', 42), $id))->status);
        $this->assertSame(404, $this->refusal(fn () => $controller->show($this->jobRequest('GET', [], 'staff', 3, 'g2g', self::T, true), $id))->status);
    }

    public function test_a_service_principal_is_refused_the_approval_by_the_controller_too(): void
    {
        $service = $this->service(null, true);
        $controller = new JobsController($service, new ApprovalDecisionRules());
        $id = $this->start($service, ['workflow_key' => 'intervention'])['job']['job_id'];

        $e = $this->refusal(fn () => $controller->approval($this->jobRequest('POST', ['approval_id' => (string) $this->approvalId(), 'decision' => 'approve'], 'staff', 9001, 'k12', self::T, true), $id));

        $this->assertSame(403, $e->status);
        $this->assertSame('pending', DB::table('workflow_approvals')->value('status'));
    }

    // ---- input rules -------------------------------------------------------

    public function test_the_start_input_needs_exactly_one_of_workflow_or_goal(): void
    {
        $rules = new WorkflowStartRules();

        foreach ([
            [],
            ['workflow_key' => 'instant', 'goal' => 'do it'],
            ['workflow_key' => 'Bad Key'],
            ['workflow_key' => 'ai_master_orchestrator'],
            ['goal' => ''],
            ['goal' => str_repeat('x', 2001)],
            ['goal' => 'ok', 'tasks' => [['id' => 'a']]],
            ['workflow_key' => 'instant', 'max_agents' => 3],
            ['goal' => 'ok', 'max_agents' => 13],
            ['goal' => 'ok', 'subject' => ['entity' => 'Student', 'id' => 1]],
            ['goal' => 'ok', 'subject' => ['entity' => 'student', 'id' => 0]],
            ['goal' => 'ok', 'input' => ['a', 'b']],
        ] as $input) {
            $e = $this->refusal(fn () => $rules->parse($input));
            $this->assertSame(422, $e->status, json_encode($input));
        }

        $this->assertSame('instant', $rules->parse(['workflow_key' => 'instant'])->workflowKey);
        $this->assertTrue($rules->parse(['goal' => ' Plan the term '])->isGoal());
        $this->assertSame('Plan the term', $rules->parse(['goal' => ' Plan the term '])->goal);
        $this->assertNull($rules->idempotencyKey(null));
        $this->assertSame('abc-12345', $rules->idempotencyKey('abc-12345'));
        $this->assertSame(422, $this->refusal(fn () => $rules->idempotencyKey("abc-12345\n"))->status);
        $this->assertSame(422, $this->refusal(fn () => $rules->idempotencyKey(str_repeat('a', 129)))->status);
    }
}

/** The orchestration queue seam, in memory. */
final class FakeGoalEngine implements GoalEngine
{
    /** @var array<int, array{goal: string, options: array<string, mixed>}> */
    public array $submitted = [];

    /** @var array<string, array{status: string, summary: ?string, tenant: int}> */
    public array $entries = [];

    public ?string $invalid = null;

    public function validate(string $goal, McpRequestContext $scope, array $options): void
    {
        if ($this->invalid !== null) {
            throw new InvalidArgumentException($this->invalid);
        }
    }

    public function submit(string $goal, McpRequestContext $scope, array $options): string
    {
        $reference = 'QUEUE-FAKE' . (count($this->entries) + 1);
        $this->submitted[] = ['goal' => $goal, 'options' => $options];
        $this->entries[$reference] = ['status' => 'queued', 'summary' => null, 'tenant' => $scope->selectedInstituteId];

        return $reference;
    }

    public function find(string $reference, int $tenant): ?array
    {
        $entry = $this->entries[$reference] ?? null;

        return $entry === null || $entry['tenant'] !== $tenant ? null : ['status' => $entry['status'], 'summary' => $entry['summary']];
    }

    public function cancel(string $reference, int $tenant): ?string
    {
        $entry = $this->entries[$reference] ?? null;
        if ($entry === null || $entry['tenant'] !== $tenant) {
            return null;
        }

        if ($entry['status'] === 'queued') {
            $this->entries[$reference]['status'] = 'cancelled';
        }

        return $this->entries[$reference]['status'];
    }
}
