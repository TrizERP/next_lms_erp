<?php

namespace Tests\Unit\Intelligence;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\Intelligence\Jobs\JobStore;
use App\Domain\Intelligence\Jobs\OrchestrationGoalEngine;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The two pieces under JobService that touch storage: the job table (its migration and JobStore) and the adapter over
 * the orchestration queue, the latter against the REAL queue and run store in a throwaway in-memory SQLite database.
 */
class JobInfrastructureTest extends TestCase
{
    use GatewayHarness;

    private const T = 41;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();

        // The queue remembers once per process whether its table exists; each test starts with a fresh database.
        $memo = (new ReflectionClass(OrchestrationQueue::class))->getProperty('dbAvailable');
        $memo->setValue(null, null);
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 3) . '/database/migrations/2026_12_09_100000_create_intelligence_jobs_table.php';
    }

    private function scope(int $tenant = self::T): McpRequestContext
    {
        return new McpRequestContext(7, 'staff', $tenant, [$tenant], null, null, null, null, false, false);
    }

    // ---- the table ---------------------------------------------------------

    public function test_the_migration_is_additive_repeatable_and_reversible(): void
    {
        $this->migration()->up();
        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('intelligence_jobs'));
        foreach (['job_id', 'sub_institute_id', 'product', 'kind', 'engine', 'engine_ref', 'status', 'idempotency_key', 'request_hash', 'trace_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('intelligence_jobs', $column), $column);
        }
        // It holds a pointer and a status; there is nowhere to put a result or an engine's text.
        foreach (['result', 'error', 'error_message', 'input', 'output', 'payload'] as $column) {
            $this->assertFalse(Schema::hasColumn('intelligence_jobs', $column), $column);
        }

        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('intelligence_jobs'));
        $this->migration()->down();
    }

    public function test_one_idempotency_key_is_one_job_per_tenant_and_product_and_a_race_cannot_make_two(): void
    {
        $this->migration()->up();
        $store = new JobStore();
        $reserve = fn (int $tenant, string $product, ?string $key) => $store->reserve($tenant, $product, 'workflow', 'workflow', 'x', $key, 'hash', 'trace', 7);

        $first = $reserve(self::T, 'k12', 'key-12345678');
        $second = $reserve(self::T, 'k12', 'key-12345678');

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created'], 'the unique index, not a prior read, decides a race');
        $this->assertSame($first['job']['job_id'], $second['job']['job_id']);

        $this->assertTrue($reserve(42, 'k12', 'key-12345678')['created']);
        $this->assertTrue($reserve(self::T, 'g2g', 'key-12345678')['created']);
        $this->assertTrue($reserve(self::T, 'k12', null)['created']);
        $this->assertTrue($reserve(self::T, 'k12', null)['created']);
        $this->assertSame(5, DB::table('intelligence_jobs')->count());
    }

    public function test_the_store_reads_only_inside_the_tenant_and_product_and_releases_only_unstarted_jobs(): void
    {
        $this->migration()->up();
        $store = new JobStore();
        $job = $store->reserve(self::T, 'k12', 'workflow', 'workflow', 'x', null, null, 'trace', 7)['job'];

        $this->assertNotNull($store->find($job['job_id'], self::T, 'k12'));
        $this->assertNull($store->find($job['job_id'], 42, 'k12'));
        $this->assertNull($store->find($job['job_id'], self::T, 'g2g'));

        $store->attach($job['job_id'], '12', 'running');
        $store->release($job['job_id']);
        $this->assertNotNull($store->find($job['job_id'], self::T, 'k12'), 'a job the engine took is never deleted');
        $this->assertSame('12', $store->find($job['job_id'], self::T, 'k12')['engine_ref']);

        $other = $store->reserve(self::T, 'k12', 'workflow', 'workflow', 'x', null, null, 'trace', 7)['job'];
        $store->release($other['job_id']);
        $this->assertNull($store->find($other['job_id'], self::T, 'k12'));
    }

    public function test_a_database_failure_other_than_the_duplicate_key_is_not_swallowed(): void
    {
        // No table at all: the insert fails, there is no existing job to return, and the failure must surface.
        $this->expectException(QueryException::class);

        (new JobStore())->reserve(self::T, 'k12', 'workflow', 'workflow', 'x', 'key-12345678', 'hash', 'trace', 7);
    }

    // ---- the goal engine over the real queue ------------------------------

    private function goalEngine(): OrchestrationGoalEngine
    {
        (require dirname(__DIR__, 3) . '/database/migrations/2026_08_20_000005_create_workflow_tables.php')->up();
        DB::table('workflow_definitions')->insert([
            'workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY, 'name' => 'Master', 'domain' => 'k12', 'trigger_type' => 'queue',
            'status' => 1, 'active_version_id' => 1, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);

        return new OrchestrationGoalEngine(
            (new ReflectionClass(WorkflowOrchestrator::class))->newInstanceWithoutConstructor(),
            new OrchestrationQueue(),
            (new ReflectionClass(OrchestrationRunStore::class))->newInstanceWithoutConstructor(),
        );
    }

    public function test_a_goal_is_queued_in_the_real_queue_for_this_tenant_only(): void
    {
        $engine = $this->goalEngine();

        $ticket = $engine->submit('Plan the term', $this->scope(), ['product' => 'k12']);

        $this->assertMatchesRegularExpression('/^QUEUE-[A-Z0-9]{10}$/', $ticket);
        $row = DB::table('workflow_runs')->where('run_reference', $ticket)->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertSame(['status' => 'queued', 'summary' => null], $engine->find($ticket, self::T));
        $this->assertNull($engine->find($ticket, 42), 'another tenant cannot see the ticket');
        $this->assertNull($engine->find('QUEUE-NOSUCHONE', self::T));
    }

    public function test_only_a_queued_goal_can_be_cancelled(): void
    {
        $engine = $this->goalEngine();
        $queued = $engine->submit('Plan the term', $this->scope(), []);
        $taken = $engine->submit('Plan the year', $this->scope(), []);
        DB::table('workflow_runs')->where('run_reference', $taken)->update(['status' => 'running']);

        $this->assertNull($engine->cancel($queued, 42), 'another tenant cannot cancel it');
        $this->assertSame('queued', $engine->find($queued, self::T)['status']);

        $this->assertSame('cancelled', $engine->cancel($queued, self::T));
        $this->assertSame('cancelled', $engine->find($queued, self::T)['status']);
        $this->assertSame('running', $engine->cancel($taken, self::T), 'a goal the supervisor took runs to its end');
        $this->assertNull($engine->cancel('QUEUE-NOSUCHONE', self::T));
    }

    public function test_a_completed_goal_gives_its_summary_and_nothing_else_of_the_run(): void
    {
        $engine = $this->goalEngine();
        $ticket = $engine->submit('Plan the term', $this->scope(), []);
        DB::table('workflow_runs')->where('run_reference', $ticket)->update([
            'status' => 'completed',
            'state' => json_encode(['run_reference' => $ticket, 'sub_institute_id' => self::T, 'summary' => 'Three tasks were created.', 'errors' => [['message' => 'db-internal-7 refused']], 'tasks' => [['output' => 'PRIVATE-TASK-OUTPUT']]]),
        ]);

        $found = $engine->find($ticket, self::T);

        $this->assertSame(['status' => 'completed', 'summary' => 'Three tasks were created.'], $found);
        $this->assertStringNotContainsString('PRIVATE-TASK-OUTPUT', json_encode($found));
    }

    public function test_an_overlong_summary_is_cut(): void
    {
        $engine = $this->goalEngine();
        $ticket = $engine->submit('Plan the term', $this->scope(), []);
        DB::table('workflow_runs')->where('run_reference', $ticket)->update([
            'status' => 'completed',
            'state' => json_encode(['run_reference' => $ticket, 'sub_institute_id' => self::T, 'summary' => str_repeat('a', 5000)]),
        ]);

        $this->assertSame(2000, mb_strlen($engine->find($ticket, self::T)['summary']));
    }
}
