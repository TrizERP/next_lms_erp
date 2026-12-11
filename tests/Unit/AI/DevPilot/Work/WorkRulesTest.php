<?php

namespace Tests\Unit\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\RequirementStatus;
use App\Domain\AI\DevPilot\Work\SeedPathGuard;
use App\Domain\AI\DevPilot\Work\TaskStatus;
use App\Domain\AI\DevPilot\Work\TaskType;
use App\Domain\AI\DevPilot\Work\WorkException;
use PHPUnit\Framework\TestCase;

/** The pure rules of the work model: status machines, the role map and the seed-path boundary. */
final class WorkRulesTest extends TestCase
{
    public function test_requirement_status_machine_allows_only_its_edges(): void
    {
        $this->assertTrue(RequirementStatus::Draft->canMoveTo(RequirementStatus::Analysing));
        $this->assertTrue(RequirementStatus::Analysing->canMoveTo(RequirementStatus::NeedsClarification));
        $this->assertTrue(RequirementStatus::AwaitingApproval->canMoveTo(RequirementStatus::Approved));
        $this->assertTrue(RequirementStatus::Rejected->canMoveTo(RequirementStatus::Analysing));

        $this->assertFalse(RequirementStatus::Draft->canMoveTo(RequirementStatus::Approved), 'nothing is approved without analysis');
        $this->assertFalse(RequirementStatus::Analysed->canMoveTo(RequirementStatus::InProgress), 'work starts only after approval');
        $this->assertFalse(RequirementStatus::AwaitingApproval->canMoveTo(RequirementStatus::Analysing), 'a pending decision cannot be bypassed');
        $this->assertTrue(RequirementStatus::Done->isTerminal());
        $this->assertTrue(RequirementStatus::Cancelled->isTerminal());
        $this->assertFalse(RequirementStatus::InProgress->canStartAnalysis());
        $this->assertTrue(RequirementStatus::NeedsClarification->canStartAnalysis());
    }

    public function test_task_status_machine_allows_only_its_edges(): void
    {
        $this->assertTrue(TaskStatus::Ready->canMoveTo(TaskStatus::Assigned));
        $this->assertTrue(TaskStatus::Running->canMoveTo(TaskStatus::AwaitingApproval));
        $this->assertTrue(TaskStatus::AwaitingApproval->canMoveTo(TaskStatus::Running));
        $this->assertTrue(TaskStatus::Failed->canMoveTo(TaskStatus::Ready));

        $this->assertFalse(TaskStatus::Pending->canMoveTo(TaskStatus::Running), 'a task must be ready and assigned first');
        $this->assertFalse(TaskStatus::Ready->canMoveTo(TaskStatus::Completed));
        $this->assertFalse(TaskStatus::Completed->canMoveTo(TaskStatus::Ready), 'finished work stays finished');
        $this->assertTrue(TaskStatus::Cancelled->isTerminal());
        $this->assertFalse(TaskStatus::Running->isEditable());
        $this->assertTrue(TaskStatus::Blocked->isEditable());

        // Every non-terminal status can be cancelled.
        foreach (TaskStatus::cases() as $s) {
            if (! $s->isTerminal()) {
                $this->assertTrue($s->canMoveTo(TaskStatus::Cancelled), $s->value);
            }
        }
    }

    public function test_task_types_map_to_roles_and_agents(): void
    {
        $this->assertSame('dev_code_development', TaskType::Coding->defaultAgentKey());
        $this->assertSame('dev_testing', TaskType::Testing->defaultAgentKey());
        $this->assertSame('dev_code_review', TaskType::Review->defaultAgentKey());
        $this->assertSame('dev_requirement_analyst', TaskType::Analysis->defaultAgentKey());
        $this->assertSame('review', TaskType::roleOfAgent('dev_code_review'));
        $this->assertSame('manager', TaskType::roleOfAgent('dev_manager'));
        $this->assertNull(TaskType::roleOfAgent('fees_agent'));
    }

    public function test_seed_path_must_resolve_inside_a_seed_root(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'seedguard-' . bin2hex(random_bytes(4));
        $root = $base . DIRECTORY_SEPARATOR . 'seeds';
        $inside = $root . DIRECTORY_SEPARATOR . 'repo-a';
        $outside = $base . DIRECTORY_SEPARATOR . 'elsewhere';
        foreach ([$inside, $outside] as $d) {
            mkdir($d, 0775, true);
        }

        try {
            $guard = new SeedPathGuard(new DevPilotPolicy(['seed_roots' => [$root]]));
            $this->assertSame(realpath($inside), $guard->resolve($inside));
            $this->assertSame(realpath($inside), $guard->resolve($root . DIRECTORY_SEPARATOR . 'repo-a' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'repo-a'));

            foreach ([$outside, $root . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'elsewhere', $inside . DIRECTORY_SEPARATOR . 'missing', "bad\0path", ''] as $bad) {
                try {
                    $guard->resolve($bad);
                    $this->fail("accepted {$bad}");
                } catch (WorkException $e) {
                    $this->assertSame(422, $e->status);
                }
            }

            // A sibling folder whose name merely starts with the root's name is not inside it.
            $this->assertFalse(SeedPathGuard::inside($base . '/seeds-evil/x', $root));
            $this->assertTrue(SeedPathGuard::inside($root, $root));
        } finally {
            foreach ([$inside, $root, $outside, $base] as $d) {
                @rmdir($d);
            }
        }
    }

    public function test_policy_limits_have_safe_defaults_and_bounds(): void
    {
        $p = new DevPilotPolicy(['seed_path' => '/srv/seeds/sample']);
        $this->assertSame(25, $p->maxTasksPerRequirement());
        $this->assertSame(10, $p->maxSubtasksPerTask());
        $this->assertSame(['/srv/seeds'], array_map(static fn ($r) => str_replace('\\', '/', $r), $p->seedRoots()));

        $q = new DevPilotPolicy(['max_tasks_per_requirement' => 9999, 'max_subtasks_per_task' => -3, 'seed_roots' => ['', '/a']]);
        $this->assertSame(100, $q->maxTasksPerRequirement());
        $this->assertSame(0, $q->maxSubtasksPerTask());
        $this->assertSame(['/a'], $q->seedRoots());
    }
}
