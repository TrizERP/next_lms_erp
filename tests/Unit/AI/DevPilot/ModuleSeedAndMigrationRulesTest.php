<?php

namespace Tests\Unit\AI\DevPilot;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\LiveApplyService;
use App\Domain\AI\DevPilot\Work\MigrationApplyService;
use App\Domain\AI\DevPilot\Work\ModuleSeedBuilder;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Domain\AI\ModuleAutomation\ModuleAnalyzer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/** Seed building and migration vetting, on a throw-away folder and without the database. */
class ModuleSeedAndMigrationRulesTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/seedtest-' . bin2hex(random_bytes(4));
        foreach (['app', 'routes', 'resources/views/inward_outward', 'resources/views/other'] as $d) {
            mkdir($this->tmp . '/live/' . $d, 0775, true);
        }
        file_put_contents($this->tmp . '/live/resources/views/inward_outward/show_inward.blade.php', '<p>inward</p>');
        file_put_contents($this->tmp . '/live/resources/views/other/x.blade.php', 'other');
        file_put_contents($this->tmp . '/live/.env', 'SECRET=1');
        file_put_contents($this->tmp . '/live/routes/inward_outward.php', "<?php\nRoute::group(['prefix' => 'inward_outward'], function () {});\n");
        file_put_contents($this->tmp . '/live/routes/web.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->tmp);
    }

    private function builder(): ModuleSeedBuilder
    {
        $policy = new DevPilotPolicy(['seed_build_root' => $this->tmp . '/seeds', 'max_file_bytes' => 200000]);
        $none = new ModuleAnalyzer(static fn () => [], static fn () => [], static fn () => null);

        // No frontend folder: these tests are about the backend files, whatever application sits beside this one.
        return new ModuleSeedBuilder($policy, fn () => $this->tmp . '/live', $none, fn () => '');
    }

    public function test_the_seed_holds_the_module_files_at_their_application_paths_and_nothing_else(): void
    {
        $out = $this->builder()->build(7, [['module' => 'inward-outward', 'label' => 'Inward Outward']]);
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($out['path'], \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $files[] = str_replace('\\', '/', substr($f->getPathname(), strlen($out['path']) + 1));
        }
        sort($files);
        $this->assertSame(['SCHEMA.md', 'resources/views/inward_outward/show_inward.blade.php', 'routes/inward_outward.php', 'tests/run.php'], $files);
    }

    public function test_the_seed_runner_passes_a_clean_seed_and_fails_a_broken_file(): void
    {
        $out = $this->builder()->build(7, [['module' => 'inward_outward']]);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($out['path'] . '/tests/run.php'), $o, $code);
        $this->assertSame(0, $code, implode("\n", $o));
        file_put_contents($out['path'] . '/routes/broken.php', '<?php function (');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($out['path'] . '/tests/run.php'), $o2, $code2);
        $this->assertSame(1, $code2);
    }

    public function test_a_module_with_no_files_is_refused(): void
    {
        $this->expectException(WorkException::class);
        $this->builder()->build(7, [['module' => 'nonexistent']]);
    }

    private function inspect(string $path, string $src): array
    {
        $svc = (new ReflectionClass(MigrationApplyService::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod($svc, 'inspect');
        $m->setAccessible(true);

        return $m->invoke($svc, $path, $src, false);
    }

    public function test_only_additive_migrations_pass_the_checks_that_need_no_database(): void
    {
        $name = 'database/migrations/2026_12_14_000001_add_x_to_y_table.php';
        $drop = "<?php return new class { public function up(): void { Schema::table('inward', function (\$t) { \$t->dropColumn('title'); }); } public function down(): void {} };";
        $this->assertNotNull($this->inspect($name, $drop)[2]);
        $raw = "<?php return new class { public function up(): void { DB::statement('UPDATE inward SET title=1'); } public function down(): void {} };";
        $this->assertNotNull($this->inspect($name, $raw)[2]);
        $this->assertNotNull($this->inspect('database/migrations/bad name.php', '<?php')[2]);
        $this->assertNotNull($this->inspect($name, '<?php class A {}')[2]);
    }

    public function test_a_down_method_that_drops_what_up_added_is_not_mistaken_for_a_destructive_change(): void
    {
        $svc = (new ReflectionClass(MigrationApplyService::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod($svc, 'upBody');
        $m->setAccessible(true);
        $src = "<?php return new class { public function up(): void { Schema::table('inward', function (\$t) { \$t->string('received_by')->nullable(); }); } public function down(): void { Schema::table('inward', function (\$t) { \$t->dropColumn('received_by'); }); } };";
        $up = $m->invoke($svc, $src);
        $this->assertStringContainsString("string('received_by')", $up);
        $this->assertStringNotContainsString('dropColumn', $up);
    }

    public function test_migrations_are_off_unless_switched_on(): void
    {
        $this->assertFalse((new DevPilotPolicy(['live_apply_enabled' => true]))->migrateEnabled());
        $this->assertTrue((new DevPilotPolicy(['migrate_enabled' => true]))->migrateEnabled());
    }

    public function test_seed_respects_max_files_and_keeps_runner_and_target_module_files(): void
    {
        mkdir($this->tmp . '/live/resources/views/fees_alpha', 0775, true);
        for ($i = 1; $i <= 6; $i++) {
            file_put_contents($this->tmp . "/live/resources/views/fees_alpha/f{$i}.blade.php", '<p>fee</p>');
        }
        $policy = new DevPilotPolicy(['seed_build_root' => $this->tmp . '/seeds', 'max_file_bytes' => 200000, 'max_files' => 5]);
        $none = new ModuleAnalyzer(static fn () => [], static fn () => [], static fn () => null);
        $builder = new ModuleSeedBuilder($policy, fn () => $this->tmp . '/live', $none, fn () => '');

        $out = $builder->build(7, [
            ['module' => 'inward_outward', 'label' => 'Inward Outward'],
            ['module' => 'fees_alpha', 'label' => 'Fees Alpha'],
        ]);

        $this->assertLessThanOrEqual(5, $out['files']);
        $this->assertFileExists($out['path'] . '/tests/run.php');
        $this->assertFileExists($out['path'] . '/SCHEMA.md');
        $this->assertFileExists($out['path'] . '/resources/views/inward_outward/show_inward.blade.php');
    }
}
