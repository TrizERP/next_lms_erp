<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\ModuleAutomation\BlueprintPlanner;
use App\Domain\AI\ModuleAutomation\BlueprintSandboxTester;
use App\Domain\AI\ModuleAutomation\BlueprintValidator;
use App\Domain\AI\ModuleAutomation\ModuleAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * Module analysis -> proposed agents -> validation -> sandbox test, with NO shared database: the analyzer is fed a
 * fixture module (routes, controller source, schema) and the sandbox tester uses a private in-memory SQLite database.
 */
final class ModuleAutomationInMemoryTest extends TestCase
{
    private const SOURCE = <<<'PHP'
<?php
class HostelController {
    public function rooms() { return DB::table('hostel_rooms')->where('sub_institute_id', 1)->get(); }
    public function allocations() { $a = DB::table('hostel_allocations')->where('sub_institute_id', 1)->first(); return $a; }
    public function saveReport() { DB::table('hostel_reports')->insert(['title' => 'x']); }
    public function stale() { return DB::table('hostel_legacy_missing')->get(); }
    public function raw() { return DB::select("select * from sessions"); }
}
PHP;

    private const SCHEMA = [
        'hostel_rooms' => ['id', 'sub_institute_id', 'room_no', 'status'],
        'hostel_allocations' => ['id', 'sub_institute_id', 'student_id', 'room_id', 'status', 'remarks'],
        'hostel_reports' => ['id', 'sub_institute_id', 'title', 'summary', 'created_at', 'updated_at'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 4));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class] as $p) {
            $app->register(new $p($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->assertSame(':memory:', \Illuminate\Support\Facades\DB::connection()->getDatabaseName(), 'This test must never touch the shared database.');
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function analyze(array $existing = []): array
    {
        return (new ModuleAnalyzer(
            static fn (string $m): array => [['method' => 'GET', 'uri' => 'hostel/rooms', 'action' => 'HostelController@rooms'], ['method' => 'POST', 'uri' => 'hostel/report', 'action' => 'HostelController@saveReport']],
            static fn (array $c): array => ['HostelController' => ['file' => 'x.php', 'source' => self::SOURCE]],
            static fn (string $t): ?array => isset(self::SCHEMA[$t]) ? ['columns' => self::SCHEMA[$t]] : null,
            static fn (string $m): array => $existing,
        ))->analyze('hostel');
    }

    public function test_the_analysis_reads_the_modules_real_tables_and_drops_ones_that_do_not_exist(): void
    {
        $a = $this->analyze();
        $byName = array_column($a['tables'], null, 'name');
        $this->assertSame(['hostel_allocations', 'hostel_reports', 'hostel_rooms'], array_keys($byName));
        $this->assertSame('read', $byName['hostel_rooms']['access']);
        $this->assertSame('write', $byName['hostel_reports']['access']);
        $this->assertSame(['hostel_legacy_missing'], $a['unresolved_tables']);   // mentioned in code, absent from the schema: never used
        $this->assertTrue($a['tenant_isolated']);
        $this->assertSame(1, $a['manual_workflow']['views']);
        $this->assertSame(1, $a['manual_workflow']['mutations']);
    }

    public function test_the_plan_is_built_from_those_tables_with_an_approval_before_the_only_write(): void
    {
        $bp = (new BlueprintPlanner())->plan($this->analyze(), 'Summarise hostel allocation status every week');
        $this->assertSame('generate', $bp['mode']);
        $this->assertSame(['reader', 'analyst', 'drafter', 'approval', 'writer'], array_column($bp['agents'], 'role'));
        $this->assertSame(['hostel_allocations', 'hostel_rooms'], $bp['agents'][0]['reads']);
        $this->assertSame(['hostel_reports'], $bp['agents'][4]['writes']);
        $this->assertSame('status', $bp['agents'][1]['focus']['hostel_allocations']);
        $this->assertSame('hostel_reports', $bp['output_target']['table']);
        $this->assertSame('proposed', $bp['agents'][0]['status']);   // never active before it is registered and running
        $v = (new BlueprintValidator())->validate($bp, ['k12_fees']);
        $this->assertTrue($v['valid'], implode('; ', $v['errors']));
    }

    public function test_existing_automation_is_reused_and_no_duplicate_agent_is_generated(): void
    {
        $a = $this->analyze([['agent_key' => 'k12_hostel', 'name' => 'Hostel Occupancy Agent', 'purpose' => 'Hostel allocation status', 'capabilities' => ['allocation_status'], 'keywords' => ['hostel'], 'produces' => []]]);
        $bp = (new BlueprintPlanner())->plan($a, 'Summarise hostel allocation status');
        $this->assertSame('reuse_existing', $bp['mode']);
        $this->assertSame([], $bp['agents']);
        $this->assertSame('k12_hostel', $bp['reused_agents'][0]['agent_key']);
        $this->assertFalse((new BlueprintValidator())->validate($bp)['valid']);   // nothing to activate
    }

    public function test_a_module_with_no_tenant_scoped_table_is_refused_not_guessed(): void
    {
        $a = $this->analyze();
        foreach ($a['tables'] as &$t) {
            $t['tenant_column'] = null;
        }
        $bp = (new BlueprintPlanner())->plan($a, 'anything');
        $this->assertSame('blocked', $bp['mode']);
        $this->assertSame([], $bp['agents']);
    }

    public function test_the_validator_catches_a_missing_handoff_a_write_without_approval_and_a_duplicate(): void
    {
        $bp = (new BlueprintPlanner())->plan($this->analyze(), 'Summarise hostel allocation status');
        $broken = $bp;
        $broken['agents'][1]['produces'] = [];                       // analyst no longer produces 'findings'
        $v = (new BlueprintValidator())->validate($broken);
        $this->assertFalse($v['valid']);
        $this->assertStringContainsString("needs 'findings'", implode(' ', $v['errors']));

        $noApproval = $bp;
        array_splice($noApproval['agents'], 3, 1);                   // remove the approval agent
        $noApproval['agents'][3]['requires'] = ['draft', 'fingerprint'];
        $noApproval['agents'][3]['depends_on'] = ['gen_hostel_drafter'];
        $noApproval['agents'][3]['approval'] = false;
        $v = (new BlueprintValidator())->validate($noApproval);
        $this->assertStringContainsString('write_requires_approval', implode(' ', $v['errors']));

        $v = (new BlueprintValidator())->validate($bp, ['gen_hostel_reader']);
        $this->assertStringContainsString('no_duplicate_of_existing', implode(' ', $v['errors']));
    }

    public function test_the_sandbox_proves_sequence_handoffs_approval_isolation_failure_resume_and_no_repeat(): void
    {
        $bp = (new BlueprintPlanner())->plan($this->analyze(), 'Summarise hostel allocation status');
        $r = (new BlueprintSandboxTester())->test($bp, 7);
        $failed = array_filter($r['scenarios'], static fn ($s) => ! $s['passed']);
        $this->assertSame([], array_values($failed), json_encode($r['scenarios'], JSON_PRETTY_PRINT));
        $this->assertTrue($r['passed']);
        $names = array_column($r['scenarios'], 'scenario');
        foreach (['sequence_and_handoffs', 'no_write_before_approval', 'approved_draft_is_stored_once', 'duplicate_write_prevented', 'tenant_isolation', 'failure_stops_downstream', 'resume_from_checkpoint_without_repeating', 'missing_data_is_diagnosed'] as $must) {
            $this->assertContains($must, $names);
        }
    }
}
