<?php

namespace Tests\Unit\AI\DevPilot;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\LiveApplyService;
use App\Domain\AI\DevPilot\Work\ProjectService;
use App\Domain\AI\DevPilot\Work\RequirementService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** The rules that decide whether a changed file may be written into the live application. No database is touched. */
class LiveApplyRulesTest extends TestCase
{
    private function blocked(string $path, bool $inSeed, bool $liveExists, ?string $seed, ?string $live): ?string
    {
        $svc = (new \ReflectionClass(LiveApplyService::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod($svc, 'blocked');
        $m->setAccessible(true);

        return $m->invoke($svc, $path, $inSeed, $liveExists, $seed, $live);
    }

    public function test_an_untouched_module_file_may_be_applied(): void
    {
        $this->assertNull($this->blocked('resources/views/inward_outward/show_inward.blade.php', true, true, 'a', 'a'));
        $this->assertNull($this->blocked('resources/views/inward_outward/new.blade.php', false, false, null, null));
    }

    public function test_configuration_database_dependency_and_credential_files_are_never_applied(): void
    {
        foreach (['.env', 'config/app.php', 'database/migrations/2026_01_01_x.php', 'composer.json', 'vendor/a/b.php', 'storage/logs/x.log', 'tests/run.php'] as $p) {
            $this->assertNotNull($this->blocked($p, true, true, 'a', 'a'), $p);
        }
    }

    public function test_a_live_file_edited_after_the_sandbox_was_made_is_not_overwritten(): void
    {
        $this->assertStringContainsString('changed after', (string) $this->blocked('app/X.php', true, true, 'seed', 'edited since'));
    }

    public function test_a_new_file_never_replaces_an_existing_one_and_a_removed_live_file_is_refused(): void
    {
        $this->assertNotNull($this->blocked('app/New.php', false, true, null, 'x'));
        $this->assertNotNull($this->blocked('app/Gone.php', true, false, 'a', null));
    }

    public function test_it_is_off_unless_switched_on(): void
    {
        $this->assertFalse((new DevPilotPolicy(['enabled' => true]))->liveApplyEnabled());
        $this->assertTrue((new DevPilotPolicy(['live_apply_enabled' => true]))->liveApplyEnabled());
    }
}
