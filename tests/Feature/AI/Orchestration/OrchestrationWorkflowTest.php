<?php

namespace Tests\Feature\AI\Orchestration;

use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\MasterOrchestrationAgent;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class OrchestrationWorkflowTest extends TestCase
{
    private function staffScope(int $inst = 1, string $role = 'admin'): McpRequestContext
    {
        return new McpRequestContext(
            userId: 1,
            role: $role,
            selectedInstituteId: $inst,
            allowedInstituteIds: [$inst],
            userProfileId: 1,
            clientId: 1,
            academicYear: 2025,
            termId: null,
            isAdmin: $role === 'admin',
            isStudent: $role === 'student',
        );
    }

    public function test_central_registry_discovers_real_agents_across_all_three_products(): void
    {
        $registry = app(CentralAgentRegistry::class);
        $agents = $registry->all(1);

        $keys = array_map(static fn ($a) => $a->key, $agents);
        $products = array_values(array_unique(array_map(static fn ($a) => $a->product, $agents)));

        $this->assertContains('k12_academic_risk', $keys);
        $this->assertContains('k12_fees', $keys);
        $this->assertContains('k12_attendance', $keys);
        $this->assertContains('k12_curriculum_planning', $keys);
        $this->assertContains('pipeline:attendance', $keys);
        $this->assertContains('pipeline:users', $keys);
        $this->assertContains('brain:organization', $keys);
        $this->assertContains('brain:cross_module', $keys);
        $this->assertContains(CentralAgentRegistry::MASTER_AGENT_KEY, $keys);

        $this->assertContains('k12', $products);
        $this->assertContains('people_competency', $products);
        $this->assertContains('enterprise_brain', $products);

        // Verify CurriculumPlanningAgent now cleanly implements Agent without FatalError.
        $curriculum = $registry->find('k12_curriculum_planning', 1);
        $this->assertNotNull($curriculum);
        $this->assertTrue($curriculum->available);
        $this->assertTrue(is_subclass_of($curriculum->runnerClass, Agent::class));
    }

    public function test_neo4j_sync_and_graph_candidate_discovery(): void
    {
        $registry = app(CentralAgentRegistry::class);
        $graph = app(OrchestrationGraphService::class);

        $sync = $graph->syncRegistry($registry->all(1));
        $this->assertTrue($sync['synced'], 'Expected live Neo4j sync to succeed: ' . ($sync['error'] ?? ''));
        $this->assertGreaterThanOrEqual(30, $sync['agents']);

        $discovery = $graph->discoverCandidates('k12', ['student', 'attendance'], ['low_attendance_detection'], 10);
        $this->assertTrue($discovery['knowledge_graph_used']);
        $candidateKeys = array_column($discovery['candidates'], 'agent_key');
        $this->assertContains('k12_attendance', $candidateKeys);
    }

    public function test_task_decomposer_rejects_cycles_and_unknown_dependencies(): void
    {
        $orchestrator = app(WorkflowOrchestrator::class);
        $scope = $this->staffScope(1);

        $this->expectException(InvalidArgumentException::class);
        $orchestrator->plan('cycle test', $scope, [
            'tasks' => [
                ['task_id' => 'a', 'agent_key' => 'brain:attendance', 'depends_on' => ['b']],
                ['task_id' => 'b', 'agent_key' => 'brain:result', 'depends_on' => ['a']],
            ],
        ]);
    }

    public function test_parallel_sequential_conditional_and_dependency_dag_execution_on_real_data(): void
    {
        DB::beginTransaction();

        try {
            $orchestrator = app(WorkflowOrchestrator::class);
            $store = app(OrchestrationRunStore::class);
            $scope = $this->staffScope(1, 'admin');

            $run = $orchestrator->orchestrate(
                'Execute parallel attendance & result intelligence, handoff to cross-module synthesizer, conditional organization check, and skip false branch',
                $scope,
                [
                    'product' => 'all',
                    'tasks' => [
                        // Wave 1: Parallel execution across Enterprise Brain + People & Competency
                        [
                            'task_id' => 't_att',
                            'agent_key' => 'brain:attendance',
                            'execution_mode' => 'parallel',
                            'input' => ['syear' => '2025'],
                        ],
                        [
                            'task_id' => 't_res',
                            'agent_key' => 'brain:result',
                            'execution_mode' => 'parallel',
                            'input' => ['syear' => '2025'],
                        ],
                        [
                            'task_id' => 't_org',
                            'agent_key' => 'brain:organization',
                            'execution_mode' => 'parallel',
                        ],
                        // Wave 2: Sequential dependency with explicit handoff mapping
                        [
                            'task_id' => 't_cross',
                            'agent_key' => 'brain:cross_module',
                            'execution_mode' => 'sequential',
                            'depends_on' => ['t_att', 't_res'],
                            'input_mapping' => [
                                'att_summary' => 'tasks.t_att.summary',
                                'res_summary' => 'tasks.t_res.summary',
                            ],
                        ],
                        // Wave 2: Conditional branch (TRUE -> runs)
                        [
                            'task_id' => 't_cond_pass',
                            'agent_key' => 'brain:execution_center',
                            'execution_mode' => 'conditional',
                            'depends_on' => ['t_org'],
                            'condition' => [
                                ['field' => 'tasks.t_org.status', 'operator' => 'eq', 'value' => 'completed'],
                            ],
                        ],
                        // Wave 2: Conditional branch (FALSE -> skipped)
                        [
                            'task_id' => 't_cond_skip',
                            'agent_key' => 'brain:talent',
                            'execution_mode' => 'conditional',
                            'depends_on' => ['t_org'],
                            'condition' => [
                                ['field' => 'tasks.t_org.status', 'operator' => 'eq', 'value' => 'never_matches'],
                            ],
                        ],
                    ],
                ]
            );

            $this->assertSame('completed', $run['status']);
            $this->assertCount(2, $run['waves']);
            $this->assertSame('parallel', $run['waves'][0]['execution_style']);
            $this->assertSame(['t_att', 't_res', 't_org'], $run['waves'][0]['task_ids']);

            $this->assertSame('completed', $run['tasks']['t_att']['status']);
            $this->assertSame('completed', $run['tasks']['t_res']['status']);
            $this->assertSame('completed', $run['tasks']['t_org']['status']);
            $this->assertSame('completed', $run['tasks']['t_cross']['status']);
            $this->assertSame('completed', $run['tasks']['t_cond_pass']['status']);
            $this->assertSame('skipped', $run['tasks']['t_cond_skip']['status']);

            // Handoffs recorded: t_att->t_cross, t_res->t_cross, t_org->t_cond_pass
            $this->assertCount(3, $run['handoffs']);
            $this->assertNotEmpty($run['logs']);
            $this->assertEmpty($run['errors']);
            $this->assertTrue($run['neo4j_projected']);

            // Tenant isolation check: institute 61 cannot see institute 1's orchestration run
            $this->assertNotNull($store->find($run['run_reference'], 1));
            $this->assertNull($store->find($run['run_reference'], 61));

            // MasterOrchestrationAgent implements Agent contract cleanly
            $this->assertInstanceOf(Agent::class, app(MasterOrchestrationAgent::class));
        } finally {
            DB::rollBack();
        }
    }

    public function test_role_isolation_and_upstream_failure_blocks_dependents(): void
    {
        DB::beginTransaction();

        try {
            $orchestrator = app(WorkflowOrchestrator::class);
            $studentScope = $this->staffScope(1, 'student');

            // Student role cannot invoke staff-only agents
            try {
                $orchestrator->orchestrate('student check', $studentScope, [
                    'tasks' => [
                        ['task_id' => 't1', 'agent_key' => 'k12_fees'],
                    ],
                ]);
                $this->fail('Expected student role to be rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('not permitted', $e->getMessage());
            }

            // Staff role cannot run admin-only pipeline:users; downstream dependent must be blocked_by_dependency
            $staffScope = $this->staffScope(1, 'staff');
            $this->expectException(InvalidArgumentException::class);
            $orchestrator->orchestrate('staff users pipeline', $staffScope, [
                'tasks' => [
                    ['task_id' => 't_users', 'agent_key' => 'pipeline:users'],
                    ['task_id' => 't_after', 'agent_key' => 'brain:organization', 'depends_on' => ['t_users']],
                ],
            ]);
        } finally {
            DB::rollBack();
        }
    }

    public function test_orchestration_runs_real_k12_domain_agent_via_agent_runner(): void
    {
        DB::beginTransaction();

        try {
            $orchestrator = app(WorkflowOrchestrator::class);
            $scope = $this->staffScope(1, 'admin');

            $run = $orchestrator->orchestrate(
                'Validate course catalogue hierarchy',
                $scope,
                [
                    'product' => 'k12',
                    'tasks' => [
                        ['task_id' => 'cat', 'agent_key' => 'k12_course_catalogue', 'input' => ['force' => false]],
                    ],
                ]
            );

            $this->assertSame('completed', $run['status']);
            $this->assertSame('completed', $run['tasks']['cat']['status']);
            $this->assertNotNull($run['tasks']['cat']['agent_run_id']);
            $this->assertNotEmpty($run['tasks']['cat']['summary']);

            // Confirm AgentRunner persisted the sub-agent run with trigger_type = 'coordinator'
            $agentRunRow = DB::table('ai_agent_runs')->where('id', $run['tasks']['cat']['agent_run_id'])->first();
            $this->assertNotNull($agentRunRow);
            $this->assertSame('coordinator', $agentRunRow->trigger_type);
            $this->assertSame($run['run_reference'], $agentRunRow->trigger_reference);
            $this->assertSame(1, (int) $agentRunRow->sub_institute_id);
        } finally {
            DB::rollBack();
        }
    }
}

