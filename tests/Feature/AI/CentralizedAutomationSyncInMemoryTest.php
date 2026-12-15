<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Orchestration\AgentDetailService;
use App\Domain\AI\Orchestration\AutonomousMode;
use App\Domain\AI\Orchestration\AutonomousSupervisor;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\ModuleAutomationSyncService;
use App\Domain\AI\Orchestration\ModuleWorkflowService;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\StatePipelineCatalog;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Http\Controllers\AI\OrchestrationController;
use App\Http\Controllers\AI\PalAgentController;
use App\Http\Controllers\AI\TeachLearnCatalogueAgentController;
use App\Mcp\ToolRegistry;
use App\Services\AI\Attendance\AttendanceAgentPipelineService;
use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\Lms\ContentAgentService;
use App\Services\Lms\CourseCatalogueHierarchyValidator;
use App\Services\Lms\PalAgentPipelineService;
use App\Services\Lms\TeachLearnAgentPipelineService;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end in-memory verification of centralized Agent Automation synchronization:
 * - Actual module automation auto-registers & appears in AI Overview without duplicate setup
 * - AI Overview reflects real Running, Completed, Pending, Failed, Progress %, Last/Next execution, Stage
 * - Two-way Start / Pause / Resume / Stop synchronization with role permission enforcement
 * - Unified Teach/Learn Continuous Loop executes the 5-Stage 3-Agent pipeline without duplicate generation
 * - Completed & failed runs synchronize across both surfaces with tenant isolation and locking
 */
final class CentralizedAutomationSyncInMemoryTest extends TestCase
{
    private const INST_A = 259;
    private const INST_B = 260;

    private \Illuminate\Foundation\Application $app;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC'],
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => [
                        'driver' => 'sqlite',
                        'database' => ':memory:',
                        'prefix' => '',
                        'foreign_key_constraints' => false,
                    ],
                ],
            ],
            'cache' => [
                'default' => 'array',
                'stores' => ['array' => ['driver' => 'array', 'serialize' => false]],
                'prefix' => 'sync_test',
            ],
        ]));

        foreach ([
            \Illuminate\Filesystem\FilesystemServiceProvider::class,
            \Illuminate\Database\DatabaseServiceProvider::class,
            \Illuminate\Cache\CacheServiceProvider::class,
        ] as $provider) {
            $app->register(new $provider($app));
        }

        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->app = $app;

        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'Test must run strictly in-memory.');

        // Bind a throwing ExceptionHandler so any internal controller exception surfaces immediately in tests.
        $this->app->instance('request', Request::create('/'));
        $this->app->instance('view', Mockery::mock(\Illuminate\Contracts\View\Factory::class));
        $this->app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(\Throwable $e) { throw $e; }
            public function shouldReport(\Throwable $e) { return true; }
            public function render($request, \Throwable $e) { throw $e; }
            public function renderForConsole($output, \Throwable $e) {}
        });

        // Keep BackgroundTick::ensureWorker() from spawning an external OS process during tests.
        Cache::put(BackgroundTick::HEARTBEAT_KEY, getmypid(), 300);
        Cache::put('pipeline_worker:pid_alive:' . getmypid(), true, 300);
        Cache::put('pipeline_worker:launch', 1, 300);

        $this->createSchema();
        $this->seedHierarchy(self::INST_A, 7, 'Standard 7');
        $this->seedHierarchy(self::INST_B, 8, 'Standard 8');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function createSchema(): void
    {
        Schema::create('lms_catalogue_agent_state', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->unique();
            $t->string('agent_key', 64)->default('k12_course_catalogue');
            $t->boolean('is_active')->default(true);
            $t->boolean('auto_generate_content')->default(true);
            $t->string('content_agent_status', 32)->default('active');
            $t->integer('content_tasks_completed')->default(0);
            $t->integer('content_tasks_generated')->default(0);
            $t->integer('content_tasks_verified')->default(0);
            $t->integer('interval_seconds')->default(60);
            $t->dateTime('last_run_at')->nullable();
            $t->string('last_run_status', 32)->nullable();
            $t->dateTime('next_run_at')->nullable();
            $t->dateTime('last_heartbeat_at')->nullable();
            $t->integer('daemon_pid')->nullable();
            $t->string('latest_hash', 64)->nullable();
            $t->text('summary_counts')->nullable();
            $t->timestamps();
        });

        Schema::create('lms_catalogue_hierarchy_validations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('agent_key', 64)->default('k12_course_catalogue');
            $t->string('status', 32)->default('completed');
            $t->string('data_hash', 64)->nullable();
            $t->integer('standards_count')->default(0);
            $t->integer('subjects_count')->default(0);
            $t->integer('chapters_count')->default(0);
            $t->integer('topics_count')->default(0);
            $t->integer('intelligence_count')->default(0);
            $t->integer('complete_hierarchies_count')->default(0);
            $t->integer('issues_count')->default(0);
            $t->integer('missing_subjects_count')->default(0);
            $t->integer('missing_chapters_count')->default(0);
            $t->integer('missing_topics_count')->default(0);
            $t->integer('missing_intelligence_count')->default(0);
            $t->integer('broken_mappings_count')->default(0);
            $t->text('summary')->nullable();
            $t->text('issues')->nullable();
            $t->text('newly_discovered')->nullable();
            $t->text('resolved')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->integer('duration_ms')->default(0);
            $t->timestamps();
        });

        Schema::create('lms_catalogue_content_tasks', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('topic_id');
            $t->string('status', 32)->default('pending');
            $t->unsignedBigInteger('content_id')->nullable();
            $t->timestamps();
        });

        Schema::create('lms_pal_agent_state', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->unique();
            $t->string('agent_key', 64)->default('k12_new_pal');
            $t->boolean('is_active')->default(true);
            $t->integer('interval_seconds')->default(60);
            $t->dateTime('last_run_at')->nullable();
            $t->string('last_run_status', 32)->nullable();
            $t->dateTime('next_run_at')->nullable();
            $t->dateTime('last_heartbeat_at')->nullable();
            $t->integer('daemon_pid')->nullable();
            $t->string('latest_hash', 64)->nullable();
            $t->text('summary_counts')->nullable();
            $t->timestamps();
        });

        Schema::create('standard', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->integer('sort_order')->default(1);
            $t->unsignedBigInteger('grade_id')->nullable();
        });

        Schema::create('subject', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('subject_name');
        });

        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('standard_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('display_name');
            $t->string('allow_content')->default('Yes');
        });

        Schema::create('chapter_master', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('standard_id');
            $t->unsignedBigInteger('subject_id');
            $t->string('chapter_name');
            $t->integer('show_hide')->default(1);
            $t->integer('sort_order')->default(1);
            $t->integer('syear')->default(2025);
        });

        Schema::create('topic_master', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('chapter_id');
            $t->string('name');
            $t->text('source_evidence')->nullable();
            $t->float('confidence')->default(0);
            $t->integer('evidence_verified')->default(0);
        });

        Schema::create('lms_concept', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('topic_id')->nullable();
        });

        Schema::create('content_master', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('chapter_id')->nullable();
            $t->unsignedBigInteger('topic_id')->nullable();
            $t->string('source')->nullable();
            $t->text('description')->nullable();
            $t->integer('show_hide')->default(1);
        });

        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        DB::table('tbluser')->insert(['id' => 7, 'sub_institute_id' => self::INST_A, 'first_name' => 'Admin', 'last_name' => 'User']);

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'parent_id' => 0, 'name' => 'Admin'],
            ['id' => 5, 'parent_id' => 0, 'name' => 'Teacher'],
        ]);
    }

    private function seedHierarchy(int $inst, int $stdId, string $stdName): void
    {
        DB::table('standard')->insert([
            'id' => $stdId,
            'sub_institute_id' => $inst,
            'name' => $stdName,
            'sort_order' => $stdId,
        ]);
        DB::table('subject')->insert([
            'id' => $stdId * 10,
            'sub_institute_id' => $inst,
            'subject_name' => 'Science',
        ]);
        DB::table('sub_std_map')->insert([
            'sub_institute_id' => $inst,
            'standard_id' => $stdId,
            'subject_id' => $stdId * 10,
            'display_name' => 'Science',
            'allow_content' => 'Yes',
        ]);
        DB::table('chapter_master')->insert([
            'id' => $stdId * 100,
            'sub_institute_id' => $inst,
            'standard_id' => $stdId,
            'subject_id' => $stdId * 10,
            'chapter_name' => 'Chapter 1: Matter',
            'show_hide' => 1,
            'sort_order' => 1,
        ]);
        DB::table('topic_master')->insert([
            'id' => $stdId * 1000,
            'sub_institute_id' => $inst,
            'chapter_id' => $stdId * 100,
            'name' => 'States of Matter',
        ]);
    }

    private function adminScope(int $inst = self::INST_A): McpRequestContext
    {
        return new McpRequestContext(7, 'admin', $inst, [$inst], 1, 1, 2025, null, true, false);
    }

    private function teacherScope(int $inst = self::INST_A): McpRequestContext
    {
        return new McpRequestContext(21, 'staff', $inst, [$inst], 5, 1, 2025, null, false, false);
    }

    private function makeRequest(McpRequestContext $scope, array $payload = []): Request
    {
        $req = Request::create('/api/ai/test', 'POST', $payload);
        $req->attributes->set('mcp_context', $scope);

        return $req;
    }

    private function bindContainerServices(?object $pipelineMock = null, ?object $contentMock = null): void
    {
        $contentAgent = $contentMock ?? Mockery::mock(ContentAgentService::class);
        if ($contentMock === null) {
            $contentAgent->shouldReceive('countRemainingPendingTopics')->andReturn(0);
            $contentAgent->shouldReceive('getContentStats')->andReturn([
                'total_tasks' => 1,
                'verified_existing' => 0,
                'generated_new' => 1,
                'pending' => 0,
            ]);
            // Enforce unified 5-stage rule: legacy processTopicIntelligence must NOT be called.
            $contentAgent->shouldNotReceive('processTopicIntelligence');
        }
        $this->app->instance(ContentAgentService::class, $contentAgent);

        $tlPipeline = $pipelineMock ?? $this->makeSuccessfulTeachLearnMock();
        $this->app->instance(TeachLearnAgentPipelineService::class, $tlPipeline);

        $validator = new CourseCatalogueHierarchyValidator();
        $this->app->instance(CourseCatalogueHierarchyValidator::class, $validator);

        // Minimal registry returning the active LMS + Attendance automations so FleetMonitor runs in-memory cleanly.
        $registry = Mockery::mock(CentralAgentRegistry::class);
        $registry->shouldReceive('all')->andReturnUsing(function (?int $inst) {
            $inst = $inst ?? self::INST_A;

            return [
                new \App\Domain\AI\Orchestration\AgentDescriptor(
                    key: 'pipeline:course-catalogue',
                    name: 'Course Catalogue Pipeline',
                    product: 'k12',
                    domain: 'academics',
                    module: 'teach_learn',
                    source: 'state_pipeline',
                    agentType: 'pipeline',
                    purpose: 'Validates hierarchy & drives 5-stage Teach/Learn pipeline',
                    runnerClass: CourseCatalogueHierarchyValidator::class,
                ),
                new \App\Domain\AI\Orchestration\AgentDescriptor(
                    key: 'pipeline:teach-learn',
                    name: 'Teach/Learn Pipeline',
                    product: 'k12',
                    domain: 'academics',
                    module: 'teach_learn',
                    source: 'state_pipeline',
                    agentType: 'pipeline',
                    purpose: 'Synchronized 3-agent 5-stage content workflow',
                    runnerClass: TeachLearnAgentPipelineService::class,
                ),
                new \App\Domain\AI\Orchestration\AgentDescriptor(
                    key: 'pipeline:pal',
                    name: 'PAL Pipeline',
                    product: 'k12',
                    domain: 'academics',
                    module: 'new_pal',
                    source: 'state_pipeline',
                    agentType: 'pipeline',
                    purpose: 'Personalized adaptive learning monitor',
                    runnerClass: PalAgentPipelineService::class,
                ),
                new \App\Domain\AI\Orchestration\AgentDescriptor(
                    key: 'pipeline:attendance',
                    name: 'Attendance Pipeline',
                    product: 'k12',
                    domain: 'operations',
                    module: 'attendance',
                    source: 'module_pipeline',
                    agentType: 'pipeline',
                    purpose: 'Attendance pattern monitoring pipeline',
                    runnerClass: AttendanceAgentPipelineService::class,
                ),
            ];
        });
        $this->app->instance(CentralAgentRegistry::class, $registry);

        $stateCatalog = new StatePipelineCatalog($this->app);
        $this->app->instance(StatePipelineCatalog::class, $stateCatalog);

        $fleet = new FleetMonitor($registry, $this->app, $stateCatalog);
        $this->app->instance(FleetMonitor::class, $fleet);
        $this->app->instance(ModuleAutomationSyncService::class, new ModuleAutomationSyncService($this->app, $fleet));

        $palPipeline = Mockery::mock(PalAgentPipelineService::class)->makePartial();
        $palPipeline->shouldAllowMockingProtectedMethods();
        $this->app->instance(PalAgentPipelineService::class, $palPipeline);

        $attPipeline = new AttendanceAgentPipelineService(
            Mockery::mock(ToolRegistry::class),
            Mockery::mock(\App\Domain\KnowledgeGraph\People\PeopleGraphService::class)
        );
        $this->app->instance(AttendanceAgentPipelineService::class, $attPipeline);
    }

    private function makeSuccessfulTeachLearnMock(array &$recordedCalls = []): object
    {
        $steps = [
            ['step' => 1, 'agent_name' => 'Course catalogue reader', 'agent_id' => 'agt_34dc52f6dc24', 'status' => 'success', 'duration_ms' => 12],
            ['step' => 2, 'agent_name' => 'Activity timeline reader', 'agent_id' => 'agt_e39a5505022e', 'status' => 'success', 'duration_ms' => 18],
            ['step' => 3, 'agent_name' => 'Content model coverage agent', 'agent_id' => 'agt_a52e39ddbd8b', 'status' => 'success', 'duration_ms' => 45],
        ];

        $tl = new class($recordedCalls, $steps) extends TeachLearnAgentPipelineService {
            private array $callsRef;
            private array $fakeSteps;

            public function __construct(&$calls, array $fakeSteps)
            {
                $this->callsRef = &$calls;
                $this->fakeSteps = $fakeSteps;
            }

            public function runPipeline(int $subInstituteId, array $options = []): array
            {
                $this->callsRef[] = ['inst' => $subInstituteId, 'options' => $options];

                return $this->observeCycle($subInstituteId, function () use ($subInstituteId, $options): array {
                    $steps = [];
                    foreach ($this->fakeSteps as $idx => $st) {
                        $n = $idx + 1;
                        $this->reportStage($subInstituteId, $n, ['Course catalogue reader', 'Activity timeline reader', 'Content model coverage agent'], $steps);
                        $steps['step_' . $n] = $st;
                    }

                    return [
                        'success' => true,
                        'pipeline_status' => 'completed',
                        'sub_institute_id' => $subInstituteId,
                        'standard' => ['id' => (int) ($options['standard_id'] ?? 7), 'name' => 'Standard 7', 'total_chapters' => 1],
                        'pipeline_execution' => ['steps' => $this->fakeSteps],
                        'steps' => $this->fakeSteps,
                        'content_generation' => [
                            'generated_count' => 1,
                            'verified_count' => 1,
                            'failed_count' => 0,
                            'pending_count' => 0,
                        ],
                    ];
                });
            }
        };

        return $tl;
    }

    private function makeOrchestrationController(): OrchestrationController
    {
        return new OrchestrationController(
            $this->app->make(CentralAgentRegistry::class),
            (new \ReflectionClass(WorkflowOrchestrator::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(OrchestrationRunStore::class))->newInstanceWithoutConstructor(),
            Mockery::mock(OrchestrationGraphService::class)->shouldIgnoreMissing(),
            new AdministratorCheck(),
            new OrchestrationQueue(),
            $this->app->make(FleetMonitor::class),
            new AutonomousMode(),
            (new \ReflectionClass(AgentDetailService::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ModuleWorkflowService::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(AutonomousSupervisor::class))->newInstanceWithoutConstructor(),
        );
    }

    private function makeTeachLearnController(): TeachLearnCatalogueAgentController
    {
        return new TeachLearnCatalogueAgentController(
            $this->app->make(CourseCatalogueHierarchyValidator::class),
            $this->app->make(ContentAgentService::class),
            $this->app->make(TeachLearnAgentPipelineService::class),
        );
    }

    public function test_module_activation_auto_registers_in_ai_overview_with_tenant_isolation(): void
    {
        $calls = [];
        $this->bindContainerServices($this->makeSuccessfulTeachLearnMock($calls));

        // Before activation: institute 259 has no Teach/Learn or PAL rows yet.
        $fleet = $this->app->make(FleetMonitor::class);
        $before = $fleet->snapshot(self::INST_A);
        $this->assertFalse($before['modules']['teach_learn']['active']);
        $this->assertFalse($before['modules']['new_pal']['active']);

        // Activate inside Teach/Learn module controller (institute A only).
        $tlCtrl = $this->makeTeachLearnController();
        $res = $tlCtrl->start($this->makeRequest($this->adminScope(self::INST_A), [
            'interval_seconds' => 60,
            'standard_id' => 7,
            'selected_resources' => ['Presentation', 'Revision Notes'],
        ]));
        $this->assertSame(200, $res->getStatusCode());

        // Activate PAL and Attendance directly on their modules for institute A.
        $this->app->make(PalAgentPipelineService::class)->activateContinuousMonitoring(self::INST_A, 90);
        $this->app->make(AttendanceAgentPipelineService::class)->startAuto(self::INST_A, $this->adminScope(self::INST_A), 120);

        // AI Overview automatically discovers and shows active modules with zero manual AI Overview creation.
        $afterA = $fleet->snapshot(self::INST_A);
        $this->assertTrue($afterA['modules']['teach_learn']['active']);
        $this->assertTrue($afterA['modules']['teach_learn']['auto_registered']);
        $this->assertTrue($afterA['modules']['new_pal']['active']);
        $this->assertTrue($afterA['modules']['attendance']['active']);

        // Strict tenant isolation: Institute B remains completely idle/inactive.
        $afterB = $fleet->snapshot(self::INST_B);
        $this->assertFalse($afterB['modules']['teach_learn']['active']);
        $this->assertFalse($afterB['modules']['new_pal']['active']);
        $this->assertFalse($afterB['modules']['attendance']['active']);
        $this->assertSame(0, DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_B)->count());
    }

    public function test_centralized_monitoring_reports_real_counts_progress_times_and_current_stage(): void
    {
        $calls = [];
        $this->bindContainerServices($this->makeSuccessfulTeachLearnMock($calls));

        $tlCtrl = $this->makeTeachLearnController();
        $tlCtrl->start($this->makeRequest($this->adminScope(self::INST_A), ['interval_seconds' => 60]));

        $orchCtrl = $this->makeOrchestrationController();
        $fleetPayload = json_decode($orchCtrl->fleet($this->makeRequest($this->adminScope(self::INST_A)))->getContent(), true);
        $fleet = $fleetPayload['data']['fleet'];

        $byKey = array_column($fleet['agents'], null, 'agent_key');
        $cat = $byKey['pipeline:course-catalogue'];
        $tl = $byKey['pipeline:teach-learn'];

        // Both Teach/Learn pipeline rows report real 3-stage completion metrics and timestamps.
        $this->assertSame(3, $cat['metrics']['completed']);
        $this->assertSame(0, $cat['metrics']['failed']);
        $this->assertSame(0, $cat['metrics']['pending']);
        $this->assertSame(100, $cat['metrics']['progress_percent']);
        $this->assertNotEmpty($cat['metrics']['last_execution']);
        $this->assertNotEmpty($cat['metrics']['next_execution']);

        $this->assertSame(3, $tl['metrics']['completed']);
        $this->assertSame(100, $tl['metrics']['progress_percent']);

        // Module rollup deduplicates mirrored Teach/Learn stage totals cleanly (3, not 6).
        $mod = $fleet['modules']['teach_learn'];
        $this->assertSame(3, $mod['completed']);
        $this->assertSame(0, $mod['pending']);
        $this->assertSame(0, $mod['failed']);
        $this->assertSame(100, $mod['progress_percent']);
        $this->assertNotEmpty($mod['last_execution']);
        $this->assertNotEmpty($mod['next_execution']);
    }

    public function test_two_way_synchronization_and_role_permissions(): void
    {
        $calls = [];
        $this->bindContainerServices($this->makeSuccessfulTeachLearnMock($calls));

        $tlCtrl = $this->makeTeachLearnController();
        $orchCtrl = $this->makeOrchestrationController();

        // 1. Start in Teach/Learn module -> AI Overview reads active.
        $tlCtrl->start($this->makeRequest($this->adminScope(), ['interval_seconds' => 60]));
        $syncState1 = json_decode($orchCtrl->automationState($this->makeRequest($this->adminScope()), 'teach_learn')->getContent(), true);
        $this->assertTrue($syncState1['data']['is_active']);
        $this->assertTrue($syncState1['data']['state']['is_active']);

        // 2. Non-admin teacher is forbidden (403) from pausing or starting via AI Overview.
        $denied = $orchCtrl->pauseAutomation($this->makeRequest($this->teacherScope()), 'teach_learn');
        $this->assertSame(403, $denied->getStatusCode());
        $this->assertTrue((bool) DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_A)->value('is_active'));

        // 3. Permitted admin pauses in AI Overview -> Teach/Learn module DB & controller reflect paused.
        $paused = $orchCtrl->pauseAutomation($this->makeRequest($this->adminScope()), 'teach_learn');
        $this->assertSame(200, $paused->getStatusCode());
        $this->assertFalse((bool) DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_A)->value('is_active'));
        $tlModuleState = json_decode($tlCtrl->state($this->makeRequest($this->adminScope()))->getContent(), true);
        $this->assertFalse($tlModuleState['data']['state']['is_active']);
        $this->assertSame('paused', $tlModuleState['data']['state']['status']);

        // 4. Resume from AI Overview -> Teach/Learn module & Fleet reflect active.
        $resumed = $orchCtrl->resumeAutomation($this->makeRequest($this->adminScope()), 'teach_learn');
        $this->assertSame(200, $resumed->getStatusCode());
        $this->assertTrue((bool) DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_A)->value('is_active'));
        $fleetAfterResume = $this->app->make(FleetMonitor::class)->snapshotCached(self::INST_A);
        $this->assertTrue($fleetAfterResume['modules']['teach_learn']['active']);

        // 5. Stop in Teach/Learn module -> AI Overview shows stopped immediately (cache flushed).
        $tlCtrl->stop($this->makeRequest($this->adminScope()));
        $fleetAfterStop = $this->app->make(FleetMonitor::class)->snapshotCached(self::INST_A);
        $this->assertFalse($fleetAfterStop['modules']['teach_learn']['active']);

        // 6. Verify two-way sync for Attendance (ModuleAgentPipeline) and PAL too.
        $orchCtrl->startAutomation($this->makeRequest($this->adminScope()), 'attendance');
        $this->assertTrue($this->app->make(AttendanceAgentPipelineService::class)->autoState(self::INST_A)['active']);
        $orchCtrl->pauseAutomation($this->makeRequest($this->adminScope()), 'attendance');
        $this->assertFalse($this->app->make(AttendanceAgentPipelineService::class)->autoState(self::INST_A)['active']);

        $orchCtrl->startAutomation($this->makeRequest($this->adminScope()), 'pal');
        $this->assertTrue($this->app->make(PalAgentPipelineService::class)->getAgentState(self::INST_A)['is_active']);
        $orchCtrl->pauseAutomation($this->makeRequest($this->adminScope()), 'pal');
        $this->assertFalse($this->app->make(PalAgentPipelineService::class)->getAgentState(self::INST_A)['is_active']);
    }

    public function test_unified_teach_learn_loop_executes_five_stage_pipeline_without_duplicates(): void
    {
        $calls = [];
        $this->bindContainerServices($this->makeSuccessfulTeachLearnMock($calls));

        $tlCtrl = $this->makeTeachLearnController();

        // Activate upper Continuous Loop with 5-stage selections.
        $tlCtrl->start($this->makeRequest($this->adminScope(), [
            'interval_seconds' => 60,
            'standard_id' => 7,
            'teaching_approach' => 'Inquiry-based learning',
            'student_experiences' => ['ppt', 'branching_scenario'],
            'selected_resources' => ['Presentation', 'Revision Notes'],
            'generate_assessment' => true,
        ]));

        // Must have executed TeachLearnAgentPipelineService::runPipeline with saved 5-stage options.
        $this->assertCount(1, $calls);
        $this->assertSame(7, (int) ($calls[0]['options']['standard_id'] ?? 0));
        $this->assertSame('Inquiry-based learning', $calls[0]['options']['teaching_approach'] ?? null);
        $this->assertSame(['Presentation', 'Revision Notes'], $calls[0]['options']['selected_resources'] ?? null);

        // Scheduled tick executes the SAME unified 5-stage pipeline when next_run_at becomes due.
        DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_A)->update([
            'next_run_at' => Carbon::now()->subSeconds(5),
        ]);
        // Bust hash so tick executes full scan cleanly.
        DB::table('lms_catalogue_hierarchy_validations')->where('sub_institute_id', self::INST_A)->update([
            'data_hash' => 'outdated_hash',
        ]);
        $this->app->make(CourseCatalogueHierarchyValidator::class)->tickActiveAgents();
        $this->assertCount(2, $calls);

        // Running Stage 5 directly executes pipeline ONCE and synchronizes lms_catalogue_agent_state without duplicate rows.
        $pipeRes = $tlCtrl->pipeline($this->makeRequest($this->adminScope(), [
            'standard_id' => 7,
            'teaching_approach' => 'Explicit instruction / direct teaching',
            'selected_resources' => ['Presentation'],
        ]));
        $this->assertSame(200, $pipeRes->getStatusCode());
        $this->assertCount(3, $calls);
        $this->assertSame(1, DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_A)->count());
        $state = $this->app->make(CourseCatalogueHierarchyValidator::class)->getAgentState(self::INST_A);
        $this->assertSame('completed', $state['last_run_status']);
        $this->assertSame('Explicit instruction / direct teaching', $state['summary_counts']['pipeline_options']['teaching_approach'] ?? null);
    }

    public function test_failed_execution_and_locking_synchronize_without_duplicates(): void
    {
        $failingTl = new class() extends TeachLearnAgentPipelineService {
            public function __construct()
            {
            }

            public function runPipeline(int $subInstituteId, array $options = []): array
            {
                return $this->observeCycle($subInstituteId, static fn (): array => [
                    'success' => false,
                    'pipeline_status' => 'failed',
                    'failed_at_gate' => 2,
                    'error' => 'Activity Timeline Agent failed (simulated)',
                    'steps' => [
                        ['step' => 1, 'agent_name' => 'Course catalogue reader', 'status' => 'success', 'duration_ms' => 10],
                        ['step' => 2, 'agent_name' => 'Activity timeline reader', 'status' => 'failed', 'duration_ms' => 15],
                    ],
                ]);
            }
        };

        $this->bindContainerServices($failingTl);
        $tlCtrl = $this->makeTeachLearnController();

        $res = $tlCtrl->pipeline($this->makeRequest($this->adminScope(), ['standard_id' => 7]));
        $this->assertSame(422, $res->getStatusCode());

        // DB state & AI Overview BOTH reflect the failure accurately.
        $row = DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_A)->first();
        $this->assertNotNull($row);
        $this->assertSame('failed', $row->last_run_status);

        // Also test when active loop executes and fails OR manual Stage 5 fails -> both reflect failure
        $snapStoppedFail = $this->app->make(FleetMonitor::class)->snapshot(self::INST_A);
        $byKeyStoppedFail = array_column($snapStoppedFail['agents'], null, 'agent_key');
        $this->assertGreaterThanOrEqual(1, $byKeyStoppedFail['pipeline:course-catalogue']['metrics']['failed']);

        DB::table('lms_catalogue_agent_state')->where('sub_institute_id', self::INST_A)->update([
            'is_active' => true,
            'next_run_at' => Carbon::now()->subSeconds(5),
        ]);
        $snap = $this->app->make(FleetMonitor::class)->snapshot(self::INST_A);
        $byKey = array_column($snap['agents'], null, 'agent_key');
        $this->assertSame('failing', $byKey['pipeline:course-catalogue']['health']);
        $this->assertSame('failing', $snap['modules']['teach_learn']['health']);
        $this->assertGreaterThanOrEqual(1, $byKey['pipeline:course-catalogue']['metrics']['failed']);
        $lock = Cache::lock('lms_catalogue_agent_tick:' . self::INST_A, 900);
        $this->assertTrue($lock->get());
        try {
            $tickRes = $this->app->make(CourseCatalogueHierarchyValidator::class)->tickActiveAgents();
            $this->assertSame(0, $tickRes['ran']);
        } finally {
            $lock->release();
        }
    }

    public function test_real_teach_learn_all_standards_pipeline_aggregates_three_steps_for_overview(): void
    {
        $contentMock = Mockery::mock(ContentAgentService::class);
        $contentMock->shouldReceive('countRemainingPendingTopics')->andReturn(0);
        $contentMock->shouldReceive('checkChapterContentCoverage')->andReturn([
            'chapter_id' => 700,
            'covered' => ['Presentation', 'Revision Notes'],
            'missing' => [],
            'is_fully_covered' => true,
            'status' => 'complete',
        ]);
        $contentMock->shouldReceive('checkChapterResourceAvailability')->andReturn([
            'Presentation' => ['exists' => true, 'content_id' => 101],
            'Revision Notes' => ['exists' => true, 'content_id' => 102],
        ]);
        $contentMock->shouldReceive('getContentStats')->andReturn(['total_tasks' => 0]);

        $registryMock = Mockery::mock(ToolRegistry::class);
        $registryMock->shouldReceive('execute')->andReturnUsing(function (string $tool) {
            if ($tool === 'lms.courses') {
                return [
                    'courses' => [[
                        'standard_id' => 7,
                        'standard_name' => 'Standard 7',
                        'subject_id' => 70,
                        'subject_name' => 'Science',
                        'chapters' => [['chapter_id' => 700, 'chapter_name' => 'Chapter 1: Matter']],
                    ]],
                ];
            }

            return ['activities' => []];
        });

        $realTl = new TeachLearnAgentPipelineService($registryMock, $contentMock);
        $this->bindContainerServices($realTl, $contentMock);

        // Add empty tables referenced optionally by Gate E / Step 2 if queried.
        Schema::create('ai_agent_runs', function ($t) {
            $t->id();
            $t->string('run_reference')->nullable();
            $t->integer('agent_id')->nullable();
            $t->string('agent_key')->nullable();
            $t->string('trigger_type')->nullable();
            $t->string('trigger_reference')->nullable();
            $t->integer('triggered_by')->nullable();
            $t->string('subject_entity_key')->nullable();
            $t->integer('subject_id')->nullable();
            $t->text('input')->nullable();
            $t->text('output')->nullable();
            $t->text('tool_calls')->nullable();
            $t->string('status')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->integer('duration_ms')->default(0);
            $t->unsignedBigInteger('sub_institute_id');
            $t->integer('client_id')->nullable();
            $t->string('actor_role')->nullable();
            $t->timestamps();
        });

        $single = $realTl->runSingleStandardPipeline(self::INST_A, [
            'standard_name' => 'Standard 7',
            'standard_id' => 7,
            'check_only' => true,
            'selected_resources' => ['Presentation', 'Revision Notes'],
            'generate_assessment' => false,
        ]);
        $out = $realTl->runPipeline(self::INST_A, [
            'standard_name' => 'all',
            'check_only' => true,
            'selected_resources' => ['Presentation', 'Revision Notes'],
            'generate_assessment' => false,
        ]);

        $this->assertTrue($out['success'], 'single=' . json_encode($single) . ' all=' . json_encode($out));
        $this->assertCount(3, $out['steps']);
        $progress = $realTl->runtimeProgress(self::INST_A);
        $this->assertSame(3, $progress['total']);
        $this->assertSame(3, $progress['last_cycle']['completed']);
    }
}
