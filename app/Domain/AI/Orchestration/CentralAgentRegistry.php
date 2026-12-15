<?php

namespace App\Domain\AI\Orchestration;

use App\Agents\TeachLearn\ActivityContentAnalysisAgent;
use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentRegistry;
use App\Services\AI\Admission\AdmissionSequencePipeline;
use App\Services\AI\Attendance\AttendanceAgentPipelineService;
use App\Services\AI\Exam\ExamSequencePipeline;
use App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline;
use App\Services\AI\Fees\FeesSequencePipeline;
use App\Services\AI\Inventory\InventorySequencePipeline;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\AI\Timetable\TimetableSequencePipeline;
use App\Services\AI\Transport\TransportSequencePipeline;
use App\Services\AI\Users\UsersAgentPipelineService;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Central Agent Registry across all three products (k12, people_competency, enterprise_brain)
 * within next_lms_erp.
 *
 * Discovers real existing agents from:
 *   1. `ai_agents` manifests (via AgentRegistry)
 *   2. Code-backed domain agents (`ActivityContentAnalysisAgent`)
 *   3. `ModuleAgentPipeline` sequential pipelines (9 operational & academic pipelines)
 *   4. `App\Brain\Intelligence\*` domain intelligence modules (Enterprise Brain & People & Competency)
 *   5. `ai_master_orchestrator` (coordinator agent)
 *
 * Never fabricates dummy agents: every entry points to a real PHP class or pipeline service.
 */
class CentralAgentRegistry
{
    public const MASTER_AGENT_KEY = 'ai_master_orchestrator';

    /** @var array<string, array<string, mixed>> */
    private const AGENT_METADATA = [
        // Two manifest rows whose runner classes were never written. They are Fees agents (they ran under Fees),
        // so they are listed under the Fees module, as unavailable, instead of the generic domain bucket.
        // Autonomous Development pilot: sandboxed, human-started, approval-gated (see App\Domain\AI\DevPilot).
        'dev_requirement_analysis' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['requirement_analysis'], 'keywords' => ['autonomous development', 'dev pilot'], 'produces' => ['analysis']],
        'dev_planning' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['implementation_planning'], 'keywords' => ['autonomous development', 'dev pilot'], 'dependencies' => ['dev_requirement_analysis'], 'produces' => ['plan']],
        'dev_code_development' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['code_generation'], 'keywords' => ['autonomous development', 'dev pilot'], 'dependencies' => ['dev_planning'], 'produces' => ['code_changes']],
        'dev_testing' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['test_execution'], 'keywords' => ['autonomous development', 'dev pilot'], 'dependencies' => ['dev_code_development'], 'produces' => ['test_result']],
        'dev_error_fixing' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['test_failure_repair'], 'keywords' => ['autonomous development', 'dev pilot'], 'dependencies' => ['dev_testing'], 'produces' => ['fix_result']],
        'dev_code_review' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['code_review'], 'keywords' => ['autonomous development', 'dev pilot'], 'dependencies' => ['dev_error_fixing'], 'produces' => ['review']],
        'dev_github_integration' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['pull_request_preparation'], 'keywords' => ['autonomous development', 'dev pilot'], 'dependencies' => ['dev_code_review'], 'produces' => ['pull_request']],
        'dev_manager' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['development_coordination', 'task_prioritisation', 'task_delegation'], 'keywords' => ['autonomous development', 'development manager'], 'dependencies' => [], 'produces' => ['task_plan', 'assignments']],
        'dev_requirement_analyst' => ['product' => 'autonomous_dev', 'module' => 'autonomous_development', 'capabilities' => ['requirement_analysis', 'user_story_generation', 'acceptance_criteria'], 'keywords' => ['autonomous development', 'requirement analyst'], 'dependencies' => ['dev_manager'], 'produces' => ['user_stories', 'task_plan']],
        'fees_next_best_action' => ['product' => 'k12', 'module' => 'fees'],
        'fees_agentic_insight' => ['product' => 'k12', 'module' => 'fees'],
        'k12_academic_risk' => [
            'product' => 'k12',
            'module' => 'student',
            'capabilities' => ['academic_risk_detection', 'student_profiling', 'case_creation', 'intervention_recommendation'],
            'keywords' => ['academic risk', 'at risk', 'struggling', 'failing', 'assessment decline', 'missed assignment', 'student risk'],
            'dependencies' => [],
            'produces' => ['academic_risk_cases', 'recommendations'],
        ],
        'pal_coherence_risk' => [
            'product' => 'k12',
            'module' => 'new_pal',
            'capabilities' => ['prerequisite_root_blocker_analysis', 'knowledge_graph_reasoning', 'learning_gap_detection'],
            'keywords' => ['coherence', 'root blocker', 'prerequisite', 'concept gap', 'compounding gap', 'mastery blocker'],
            'dependencies' => ['k12_new_pal'],
            'produces' => ['coherence_cases', 'root_blockers'],
        ],
        'k12_fees' => [
            'product' => 'k12',
            'module' => 'fees',
            'capabilities' => ['fee_arrears_detection', 'defaulter_analysis', 'collection_recommendation'],
            'keywords' => ['fees', 'fee', 'arrears', 'defaulter', 'pending fees', 'unpaid', 'collection', 'dues'],
            'dependencies' => [],
            'produces' => ['fee_collection_cases', 'arrears_summary'],
        ],
        'k12_fees_predictive' => [
            'product' => 'k12',
            'module' => 'fees',
            'capabilities' => ['fee_default_forecasting', 'trend_analysis', 'proactive_outreach_recommendation'],
            'keywords' => ['fee forecast', 'predictive fees', 'default risk', 'worsening balance', 'payment trend'],
            'dependencies' => ['k12_fees'],
            'produces' => ['fee_forecast_cases', 'projected_30d_risk'],
        ],
        'k12_attendance' => [
            'product' => 'k12',
            'module' => 'attendance',
            'capabilities' => ['low_attendance_detection', 'absenteeism_analysis', 'attendance_followup_recommendation'],
            'keywords' => ['attendance', 'absent', 'absenteeism', 'below 75', 'missing school', 'punctuality'],
            'dependencies' => [],
            'produces' => ['attendance_cases', 'low_attendance_students'],
        ],
        'k12_admissions' => [
            'product' => 'k12',
            'module' => 'admissions',
            'capabilities' => ['stalled_enquiry_detection', 'admission_followup_recommendation'],
            'keywords' => ['admission', 'admissions', 'enquiry', 'enquiries', 'stalled enquiry', 'overdue followup', 'prospective'],
            'dependencies' => [],
            'produces' => ['admission_cases', 'overdue_enquiries'],
        ],
        'k12_exam' => [
            'product' => 'k12',
            'module' => 'exam',
            'capabilities' => ['exam_low_score_detection', 'result_analysis', 'remediation_recommendation'],
            'keywords' => ['exam', 'exams', 'marks', 'result', 'results', 'low score', 'failing mark', 'report card'],
            'dependencies' => [],
            'produces' => ['exam_result_cases', 'low_score_students'],
        ],
        'k12_exam_assessment' => [
            'product' => 'k12',
            'module' => 'exam_assessment',
            'capabilities' => ['online_exam_analysis', 'assessment_risk_detection', 'homework_status'],
            'keywords' => ['online exam', 'assessment', 'quiz', 'question paper', 'homework', 'assignment'],
            'dependencies' => [],
            'produces' => ['exam_assessment_cases', 'online_exam_summary'],
        ],
        'k12_new_pal' => [
            'product' => 'k12',
            'module' => 'new_pal',
            'capabilities' => ['pal_mastery_analysis', 'adaptive_learning_intervention', 'gamification_summary'],
            'keywords' => ['pal', 'new pal', 'adaptive learning', 'mastery', 'gamification', 'learning journey'],
            'dependencies' => [],
            'produces' => ['pal_intervention_cases', 'mastery_summary'],
        ],
        'k12_engagement' => [
            'product' => 'k12',
            'module' => 'engagement',
            'capabilities' => ['student_engagement_profiling', 'disengagement_detection', 'intervention_drafting'],
            'keywords' => ['engagement', 'disengaged', 'participation', 'activity stream', 'attention'],
            'dependencies' => ['k12_attendance'],
            'produces' => ['engagement_cases', 'engagement_profiles'],
        ],
        'k12_curriculum_planning' => [
            'product' => 'k12',
            'module' => 'curriculum_planning',
            'capabilities' => ['syllabus_coverage_audit', 'lesson_pacing_analysis', 'curriculum_gap_detection'],
            'keywords' => ['curriculum', 'syllabus', 'lesson pace', 'lesson plan', 'unit coverage', 'behind schedule'],
            'dependencies' => ['k12_course_catalogue'],
            'produces' => ['curriculum_cases', 'behind_schedule_periods'],
        ],
        'k12_course_catalogue' => [
            'product' => 'k12',
            'module' => 'teach_learn',
            'capabilities' => ['course_hierarchy_validation', 'catalogue_gap_detection'],
            'keywords' => ['course catalogue', 'catalogue', 'hierarchy', 'chapter', 'topic', 'teach learn', 'subject mapping'],
            'dependencies' => [],
            'produces' => ['hierarchy_issues', 'catalogue_counts'],
        ],
        'k12_content_generator' => [
            'product' => 'k12',
            'module' => 'teach_learn',
            'capabilities' => ['topic_content_generation', 'content_model_verification'],
            'keywords' => ['generate content', 'topic content', 'content generation', 'author content', 'learning module'],
            'dependencies' => ['k12_course_catalogue'],
            'produces' => ['generated_topic_modules'],
        ],
    ];

    /** @var array<string, array{class: class-string<ModuleAgentPipeline>, product: string, domain: string, module: string, keywords: array<int,string>, capabilities: array<int,string>, entities: array<int,string>}> */
    private const PIPELINE_CLASSES = [
        'pipeline:users' => [
            'class' => UsersAgentPipelineService::class,
            'product' => 'people_competency',
            'domain' => 'people_competency',
            'module' => 'user',
            'keywords' => ['user pipeline', 'account directory', 'role permission', 'staff accounts', 'access review'],
            'capabilities' => ['account_audit', 'role_permission_mapping', 'access_review_drafting'],
            'entities' => ['staff', 'user', 'role'],
        ],
        'pipeline:attendance' => [
            'class' => AttendanceAgentPipelineService::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'attendance',
            'keywords' => ['attendance pipeline', 'register audit', 'attendance graph validation', 'class teacher followup'],
            'capabilities' => ['register_audit', 'neo4j_roster_validation', 'absence_pattern_analysis', 'followup_drafting'],
            'entities' => ['student', 'attendance', 'division'],
        ],
        'pipeline:fees-flow' => [
            'class' => FeesSequencePipeline::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'fees',
            'keywords' => ['fees pipeline', 'fees flow', 'fee receipt gap', 'fees sequence'],
            'capabilities' => ['fee_gap_audit', 'teacher_fee_followup_drafting'],
            'entities' => ['student', 'fees'],
        ],
        'pipeline:exam-flow' => [
            'class' => ExamSequencePipeline::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'exam',
            'keywords' => ['exam pipeline', 'exam flow', 'exam schedule audit', 'exam subject allocation'],
            'capabilities' => ['exam_schedule_audit', 'subject_allocation_validation', 'marks_analysis'],
            'entities' => ['exam', 'subject', 'student'],
        ],
        'pipeline:exam-assessment-flow' => [
            'class' => ExamAssessmentSequencePipeline::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'exam_assessment',
            'keywords' => ['exam assessment pipeline', 'question paper pipeline', 'chapter assessment'],
            'capabilities' => ['online_exam_audit', 'chapter_assessment_pipeline'],
            'entities' => ['exam_paper', 'chapter', 'student'],
        ],
        'pipeline:timetable' => [
            'class' => TimetableSequencePipeline::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'timetable',
            'keywords' => ['timetable pipeline', 'teacher clash', 'schedule conflict', 'class coverage'],
            'capabilities' => ['timetable_clash_detection', 'schedule_coverage_audit'],
            'entities' => ['timetable', 'teacher', 'division'],
        ],
        'pipeline:admission-flow' => [
            'class' => AdmissionSequencePipeline::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'admissions',
            'keywords' => ['admission pipeline', 'admission flow', 'enquiry validation', 'admission action ledger'],
            'capabilities' => ['enquiry_audit', 'neo4j_admission_validation', 'action_ledger_queuing'],
            'entities' => ['enquiry', 'student'],
        ],
        'pipeline:transport-flow' => [
            'class' => TransportSequencePipeline::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'transportation',
            'keywords' => ['transport pipeline', 'bus capacity', 'route audit', 'driver clash', 'bus stop'],
            'capabilities' => ['route_vehicle_audit', 'neo4j_stop_validation', 'capacity_conflict_detection'],
            'entities' => ['route', 'vehicle', 'student'],
        ],
        'pipeline:inventory-flow' => [
            'class' => InventorySequencePipeline::class,
            'product' => 'k12',
            'domain' => 'k12',
            'module' => 'inventory',
            'keywords' => ['inventory pipeline', 'requisition', 'purchase order', 'vendor concentration', 'stock audit'],
            'capabilities' => ['inventory_audit', 'procurement_validation', 'vendor_risk_analysis'],
            'entities' => ['inventory_item', 'vendor'],
        ],
    ];

    /** @var array<string, array{class: class-string, rules?: class-string, name: string, product: string, module: string, purpose: string, keywords: array<int,string>, capabilities: array<int,string>, entities: array<int,string>}> */
    private const BRAIN_MODULES = [
        'brain:cross_module' => [
            'class' => \App\Brain\Intelligence\CrossModuleInsights::class,
            'name' => 'Enterprise Brain Cross-Module Insight Agent',
            'product' => 'enterprise_brain',
            'module' => 'cross_module',
            'purpose' => 'Correlates attendance rates and exam results across classes with statistical confidence.',
            'keywords' => ['cross module', 'correlation', 'executive insight', 'attendance vs results', 'enterprise brain'],
            'capabilities' => ['cross_module_correlation', 'statistical_synthesis', 'executive_summary'],
            'entities' => ['standard', 'attendance', 'result'],
        ],
        'brain:execution_center' => [
            'class' => \App\Brain\Intelligence\ExecutionCenter::class,
            'name' => 'Enterprise Brain Execution Center Agent',
            'product' => 'enterprise_brain',
            'module' => 'execution_center',
            'purpose' => 'Monitors ESO execution health, verification status, attention queue, and recorded impact.',
            'keywords' => ['execution center', 'eso', 'execution health', 'impact', 'outcome verification'],
            'capabilities' => ['eso_monitoring', 'execution_verification', 'impact_tracking'],
            'entities' => ['eso_execution', 'decision', 'outcome'],
        ],
        'brain:organization' => [
            'class' => \App\Brain\Intelligence\OrganizationIntelligence::class,
            'rules' => \App\Brain\Intelligence\OrganizationSignalRules::class,
            'name' => 'People & Competency Organization Intelligence Agent',
            'product' => 'people_competency',
            'module' => 'organization',
            'purpose' => 'Analyses staff headcount, department coverage, hiring, attrition, and skill matrix signals.',
            'keywords' => ['organization', 'headcount', 'attrition', 'departments', 'workforce', 'staff directory'],
            'capabilities' => ['workforce_analytics', 'department_coverage', 'attrition_signals'],
            'entities' => ['staff', 'department', 'skill'],
        ],
        'brain:talent' => [
            'class' => \App\Brain\Intelligence\TalentIntelligence::class,
            'rules' => \App\Brain\Intelligence\TalentSignalRules::class,
            'name' => 'People & Competency Talent Intelligence Agent',
            'product' => 'people_competency',
            'module' => 'talent',
            'purpose' => 'Analyses recruitment pipelines, job postings, candidate applications, and hiring bottlenecks.',
            'keywords' => ['talent', 'recruitment', 'hiring', 'job posting', 'candidates', 'applications'],
            'capabilities' => ['talent_pipeline_analytics', 'hiring_bottleneck_detection'],
            'entities' => ['staff', 'job_role', 'application'],
        ],
        'brain:capability' => [
            'class' => \App\Brain\Intelligence\CapabilityIntelligence::class,
            'rules' => \App\Brain\Intelligence\CapabilitySignalRules::class,
            'name' => 'People & Competency Capability Intelligence Agent',
            'product' => 'people_competency',
            'module' => 'capability',
            'purpose' => 'Audits role capabilities, skill gaps, proficiency distribution, and competency alignment.',
            'keywords' => ['capability', 'competency', 'skill gap', 'proficiency', 'role alignment'],
            'capabilities' => ['capability_gap_analysis', 'competency_mapping'],
            'entities' => ['skill', 'competency', 'job_role'],
        ],
        'brain:task_management' => [
            'class' => \App\Brain\Intelligence\TaskIntelligence::class,
            'rules' => \App\Brain\Intelligence\TaskSignalRules::class,
            'name' => 'People & Competency Task Intelligence Agent',
            'product' => 'people_competency',
            'module' => 'task_management',
            'purpose' => 'Tracks task allocation, overdue workstreams, KRA/KPA completion, and staff workload.',
            'keywords' => ['task management', 'overdue tasks', 'workload', 'kra', 'kpa', 'workstream'],
            'capabilities' => ['task_workload_analysis', 'overdue_task_detection'],
            'entities' => ['task', 'staff'],
        ],
        'brain:staff_attendance' => [
            'class' => \App\Brain\Intelligence\StaffAttendanceIntelligence::class,
            'rules' => \App\Brain\Intelligence\StaffAttendanceSignalRules::class,
            'name' => 'People & Competency Staff Attendance Agent',
            'product' => 'people_competency',
            'module' => 'staff_attendance',
            'purpose' => 'Analyses biometric punch logs, missing sign-outs, and staff attendance coverage.',
            'keywords' => ['staff attendance', 'biometric', 'punch in', 'punch out', 'faculty attendance'],
            'capabilities' => ['staff_punch_analytics', 'attendance_anomaly_detection'],
            'entities' => ['staff', 'staff_attendance'],
        ],
        'brain:career' => [
            'class' => \App\Brain\Intelligence\CareerIntelligence::class,
            'rules' => \App\Brain\Intelligence\CareerSignalRules::class,
            'name' => 'People & Competency Career Intelligence Agent',
            'product' => 'people_competency',
            'module' => 'career',
            'purpose' => 'Analyses career exploration, counselling coverage, and occupational alignment signals.',
            'keywords' => ['career', 'career intelligence', 'counselling', 'occupation', 'pathway'],
            'capabilities' => ['career_alignment_analytics', 'pathway_signal_detection'],
            'entities' => ['student', 'occupation', 'career_cluster'],
        ],
        'brain:fees' => [
            'class' => \App\Brain\Intelligence\FeesIntelligence::class,
            'rules' => \App\Brain\Intelligence\FeesSignalRules::class,
            'name' => 'Enterprise Brain Fees Intelligence Agent',
            'product' => 'enterprise_brain',
            'module' => 'fees',
            'purpose' => 'Computes live institute-wide fee collection position, arrears coverage, and revenue signals.',
            'keywords' => ['brain fees', 'fee intelligence', 'collection position', 'revenue'],
            'capabilities' => ['fee_position_analytics', 'revenue_signal_detection'],
            'entities' => ['student', 'fees'],
        ],
        'brain:attendance' => [
            'class' => \App\Brain\Intelligence\AttendanceIntelligence::class,
            'rules' => \App\Brain\Intelligence\AttendanceSignalRules::class,
            'name' => 'Enterprise Brain Attendance Intelligence Agent',
            'product' => 'enterprise_brain',
            'module' => 'attendance',
            'purpose' => 'Computes school-wide attendance KPIs, per-standard rates, and register coverage signals.',
            'keywords' => ['brain attendance', 'school attendance rate', 'register coverage'],
            'capabilities' => ['attendance_kpi_analytics', 'register_signal_detection'],
            'entities' => ['student', 'attendance', 'standard'],
        ],
        'brain:result' => [
            'class' => \App\Brain\Intelligence\ResultIntelligence::class,
            'rules' => \App\Brain\Intelligence\ResultSignalRules::class,
            'name' => 'Enterprise Brain Result Intelligence Agent',
            'product' => 'enterprise_brain',
            'module' => 'result',
            'purpose' => 'Computes school-wide exam result averages, pass rates, and subject performance signals.',
            'keywords' => ['brain result', 'pass rate', 'exam analytics', 'class performance'],
            'capabilities' => ['result_kpi_analytics', 'academic_signal_detection'],
            'entities' => ['student', 'exam', 'result'],
        ],
    ];

    public function __construct(
        private readonly AgentRegistry $manifestRegistry,
        private readonly Container $container,
    ) {
    }

    /**
     * Return every real existing agent visible to the tenant (and optionally filtered).
     *
     * @return array<int, AgentDescriptor>
     */
    public function all(?int $subInstituteId = null, ?string $product = null, ?string $domain = null): array
    {
        $descriptors = [];

        // 1. Governed domain agents from `ai_agents`
        foreach ($this->manifestRegistry->all($subInstituteId) as $manifest) {
            if ($manifest->key === self::MASTER_AGENT_KEY) {
                continue;
            }

            // Generated agents are stages of one automation: they are listed through that automation (step 3c), not twice.
            if ($manifest->runnerClass === \App\Domain\AI\ModuleAutomation\GeneratedAutomationStore::RUNNER) {
                continue;
            }

            $meta = self::AGENT_METADATA[$manifest->key] ?? [];
            $resolvedProduct = $meta['product'] ?? $this->inferProduct($manifest->domain);
            $classExists = class_exists($manifest->runnerClass);
            $implementsContract = $classExists && is_subclass_of($manifest->runnerClass, Agent::class);
            $available = $classExists && $implementsContract;

            $descriptors[$manifest->key] = new AgentDescriptor(
                key: $manifest->key,
                name: $manifest->name,
                product: $resolvedProduct,
                domain: $manifest->domain,
                module: $meta['module'] ?? $manifest->domain,
                source: 'ai_agents',
                agentType: $manifest->agentType,
                purpose: (string) ($manifest->purpose ?? ''),
                runnerClass: $manifest->runnerClass,
                capabilities: $meta['capabilities'] ?? [$manifest->domain . '_analysis'],
                keywords: $meta['keywords'] ?? [$manifest->key, strtolower($manifest->name)],
                entities: $manifest->allowedEntities,
                signals: $manifest->allowedSignalKeys,
                tools: $manifest->allowedTools,
                dependencies: $meta['dependencies'] ?? [],
                produces: $meta['produces'] ?? ['cases', 'recommendations'],
                maxVerb: $manifest->maxVerb->value,
                mayExecuteActions: $manifest->mayExecuteActions,
                allowedRoles: $manifest->allowedRoles !== [] ? $manifest->allowedRoles : ['admin', 'staff'],
                available: $available,
                unavailableReason: $available ? null : sprintf('Runner class %s is missing or invalid.', $manifest->runnerClass),
                metadata: [
                    'manifest_id' => $manifest->id,
                    'authorized_workflow_keys' => $manifest->authorizedWorkflowKeys,
                    'min_confidence' => $manifest->minConfidence,
                    'timeout_seconds' => $manifest->timeoutSeconds,
                ],
            );
        }

        // 2. Code-backed Teach/Learn ActivityContentAnalysisAgent (not yet in ai_agents)
        $descriptors['lms.activities'] = new AgentDescriptor(
            key: 'lms.activities',
            name: 'Activity & Content Analysis Agent',
            product: 'k12',
            domain: 'teach_learn',
            module: 'teach_learn',
            source: 'code_agent',
            agentType: 'domain',
            purpose: 'Analyzes scheduled classroom sessions and homework over a sliding window and audits chapter content coverage.',
            runnerClass: ActivityContentAnalysisAgent::class,
            capabilities: ['activity_timeline_analysis', 'chapter_content_audit'],
            keywords: ['classroom activities', 'homework timeline', 'content audit', 'chapter resources'],
            entities: ['standard', 'subject', 'chapter', 'activity'],
            signals: [],
            tools: ['lms.activities'],
            dependencies: ['k12_course_catalogue'],
            produces: ['activities_summary', 'coverage_summary'],
            maxVerb: 'analyse',
            mayExecuteActions: false,
            allowedRoles: ['admin', 'staff', 'teacher'],
            available: class_exists(ActivityContentAnalysisAgent::class),
        );

        // 3. Sequential ModuleAgentPipeline services (9 multi-step pipelines)
        foreach (self::PIPELINE_CLASSES as $key => $cfg) {
            $class = $cfg['class'];
            $available = class_exists($class);
            $steps = [];
            $moduleName = str_replace('pipeline:', '', $key);

            if ($available) {
                try {
                    /** @var ModuleAgentPipeline $instance */
                    $instance = $this->container->make($class);
                    $steps = array_values(array_map(
                        fn ($a) => $a['name'] ?? ($a['agent_id'] ?? 'step'),
                        $instance->agents()
                    ));
                    $moduleName = $instance->module();
                } catch (Throwable) {
                    $available = false;
                }
            }

            $descriptors[$key] = new AgentDescriptor(
                key: $key,
                name: ucwords(str_replace(['pipeline:', '-'], ['', ' '], $key)) . ' Pipeline',
                product: $cfg['product'],
                domain: $cfg['domain'],
                module: $cfg['module'],
                source: 'module_pipeline',
                agentType: 'pipeline',
                purpose: sprintf('Sequential gated multi-agent pipeline (%d internal agents: %s).', count($steps), implode(' -> ', $steps)),
                runnerClass: $class,
                capabilities: $cfg['capabilities'],
                keywords: $cfg['keywords'],
                entities: $cfg['entities'],
                signals: [],
                tools: [],
                dependencies: [],
                produces: ['pipeline_steps', 'gates', 'final_report'],
                maxVerb: 'recommend',
                mayExecuteActions: false,
                allowedRoles: $key === 'pipeline:users' ? ['admin'] : ['admin', 'staff'],
                available: $available,
                metadata: [
                    'pipeline_module' => $moduleName,
                    'step_count' => count($steps),
                    'internal_agents' => $steps,
                ],
            );
        }

        // 3b. LMS / PAL / Fees pipeline stacks that keep their state in tables (see StatePipelineCatalog).
        foreach (StatePipelineCatalog::STACKS as $key => $cfg) {
            $available = class_exists($cfg['class']);
            $descriptors[$key] = new AgentDescriptor(
                key: $key,
                name: $cfg['name'],
                product: 'k12',
                domain: 'k12',
                module: $cfg['module'],
                source: 'state_pipeline',
                agentType: 'pipeline',
                purpose: $cfg['invoke'] === 'observe'
                    ? 'Existing continuous agent, observed by the orchestrator (state read live from its own table).'
                    : 'Existing continuous agent pipeline, run through its own runPipeline() entry point.',
                runnerClass: $cfg['class'],
                capabilities: $cfg['capabilities'],
                keywords: $cfg['keywords'],
                entities: $cfg['entities'],
                signals: [],
                tools: [],
                dependencies: [],
                produces: ['pipeline_state', 'summary_counts'],
                maxVerb: 'recommend',
                mayExecuteActions: false,
                allowedRoles: ['admin', 'staff'],
                available: $available,
                unavailableReason: $available ? null : 'Pipeline class is missing.',
                metadata: ['state_table' => $cfg['table'], 'invoke' => $cfg['invoke']],
            );
        }

        // 3c. Automations generated by Autonomous Development and activated for THIS institute (registered in `ai_agents`).
        if ($subInstituteId !== null) {
            foreach ($this->container->make(\App\Domain\AI\ModuleAutomation\GeneratedAutomationStore::class)->active($subInstituteId) as $bp) {
                $key = \App\Domain\AI\ModuleAutomation\GeneratedAutomationRunner::KEY_PREFIX . $bp['module'];
                $steps = array_values(array_map(static fn ($a) => (string) $a['name'], (array) $bp['agents']));
                $descriptors[$key] = new AgentDescriptor(
                    key: $key, name: ucwords(str_replace('_', ' ', (string) $bp['module'])) . ' Automation (generated)', product: 'k12', domain: 'k12', module: (string) $bp['module'],
                    source: 'state_pipeline', agentType: 'pipeline',
                    purpose: sprintf('Generated from the module analysis (%d agents: %s).', count($steps), implode(' -> ', $steps)),
                    runnerClass: \App\Domain\AI\ModuleAutomation\GeneratedAgent::class,
                    capabilities: ['generated_module_automation'], keywords: array_merge([(string) $bp['module']], \App\Domain\AI\ModuleAutomation\BlueprintPlanner::tokens((string) $bp['instruction'])),
                    entities: [], signals: [], tools: [], dependencies: [], produces: ['draft_report'],
                    maxVerb: 'recommend', mayExecuteActions: false, allowedRoles: ['admin'], available: true,
                    metadata: ['generated' => true, 'proposal' => $bp['proposal'] ?? null, 'pipeline_module' => $bp['module'], 'step_count' => count($steps), 'internal_agents' => $steps, 'instruction' => $bp['instruction'], 'blueprint_agents' => $bp['agents']],
                );
            }
        }

        // 4. Enterprise Brain & People & Competency Intelligence agents
        foreach (self::BRAIN_MODULES as $key => $cfg) {
            $available = class_exists($cfg['class']);
            $descriptors[$key] = new AgentDescriptor(
                key: $key,
                name: $cfg['name'],
                product: $cfg['product'],
                domain: $cfg['product'],
                module: $cfg['module'],
                source: 'brain_intelligence',
                agentType: 'intelligence',
                purpose: $cfg['purpose'],
                runnerClass: $cfg['class'],
                capabilities: $cfg['capabilities'],
                keywords: $cfg['keywords'],
                entities: $cfg['entities'],
                signals: [],
                tools: [],
                dependencies: [],
                produces: ['coverage', 'position', 'findings', 'rule_status'],
                maxVerb: 'analyse',
                mayExecuteActions: false,
                allowedRoles: ['admin', 'staff'],
                available: $available,
                metadata: [
                    'rules_class' => $cfg['rules'] ?? null,
                ],
            );
        }

        // 5. Master Orchestration Agent (coordinator)
        $descriptors[self::MASTER_AGENT_KEY] = new AgentDescriptor(
            key: self::MASTER_AGENT_KEY,
            name: 'Master AI Orchestration Agent',
            product: 'shared',
            domain: 'shared',
            module: 'orchestration',
            source: 'coordinator',
            agentType: 'coordinator',
            purpose: 'Centralized coordinator that decomposes complex multi-domain requests, selects optimal agents via Neo4j and the Central Registry, executes DAG workflows (sequential/parallel/conditional), and tracks handoffs.',
            runnerClass: MasterOrchestrationAgent::class,
            capabilities: ['task_decomposition', 'agent_selection', 'dag_orchestration', 'multi_agent_handoff', 'cross_product_coordination'],
            keywords: ['orchestrate', 'coordinate', 'multi-agent', 'workflow', 'cross module', 'master agent'],
            entities: ['student', 'staff', 'fees', 'attendance', 'exam', 'admissions'],
            signals: [],
            tools: [],
            dependencies: [],
            produces: ['orchestration_plan', 'handoffs', 'aggregated_result'],
            maxVerb: 'recommend',
            mayExecuteActions: false,
            allowedRoles: ['admin', 'staff'],
            available: true,
        );

        return array_values(array_filter($descriptors, static function (AgentDescriptor $d) use ($product, $domain): bool {
            if ($product !== null && $product !== '' && $product !== 'all') {
                if ($d->product !== $product && $d->product !== 'shared') {
                    return false;
                }
            }
            if ($domain !== null && $domain !== '' && $domain !== 'all') {
                if ($d->domain !== $domain && $d->domain !== 'shared') {
                    return false;
                }
            }

            return true;
        }));
    }

    public function find(string $agentKey, ?int $subInstituteId = null): ?AgentDescriptor
    {
        foreach ($this->all($subInstituteId) as $descriptor) {
            if ($descriptor->key === $agentKey) {
                return $descriptor;
            }
        }

        return null;
    }

    /**
     * @return array<int, AgentDescriptor>
     */
    public function forRole(string $role, ?int $subInstituteId = null, ?string $product = null, ?string $domain = null): array
    {
        return array_values(array_filter(
            $this->all($subInstituteId, $product, $domain),
            static fn (AgentDescriptor $d) => $d->permitsRole($role)
        ));
    }

    /**
     * Register `ai_master_orchestrator` in `ai_agents` and `workflow_definitions` idempotently
     * so AgentRunner, CapabilityController, and WorkflowRuns stay 100% consistent with zero schema migrations.
     */
    public function ensureOrchestratorRegistered(): void
    {
        try {
            if (Schema::hasTable('ai_agents')) {
                $exists = DB::table('ai_agents')
                    ->where('agent_key', self::MASTER_AGENT_KEY)
                    ->whereNull('sub_institute_id')
                    ->exists();

                if (! $exists) {
                    DB::table('ai_agents')->insert([
                        'agent_key' => self::MASTER_AGENT_KEY,
                        'name' => 'Master AI Orchestration Agent',
                        'domain' => 'shared',
                        'purpose' => 'Centralized coordinator for multi-agent DAG workflows across K-12, People & Competency, and Enterprise Brain.',
                        'description' => 'Decomposes requests, selects specialized agents via Central Registry and Neo4j, coordinates sequential/parallel/conditional execution, and records handoffs.',
                        'runner_class' => MasterOrchestrationAgent::class,
                        'agent_type' => 'coordinator',
                        'allowed_tools' => json_encode([]),
                        'allowed_entities' => json_encode(['student', 'staff', 'fees', 'attendance', 'exam', 'enquiry', 'curriculum', 'chapter']),
                        'allowed_signal_keys' => json_encode([]),
                        'max_verb' => 'recommend',
                        'may_execute_actions' => 0,
                        'authorized_workflow_keys' => 'ai_master_orchestrator',
                        'allowed_roles' => json_encode(['admin', 'staff']),
                        'min_confidence' => 0.5000,
                        'min_evidence_count' => 0,
                        'timeout_seconds' => 300,
                        'max_retries' => 1,
                        'config' => json_encode(['products' => ['k12', 'people_competency', 'enterprise_brain']]),
                        'status' => 1,
                        'sub_institute_id' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $this->manifestRegistry->flush();
                }
            }

            if (Schema::hasTable('workflow_definitions') && Schema::hasTable('workflow_versions')) {
                $def = DB::table('workflow_definitions')
                    ->where('workflow_key', self::MASTER_AGENT_KEY)
                    ->whereNull('sub_institute_id')
                    ->first();

                if (! $def) {
                    $defId = (int) DB::table('workflow_definitions')->insertGetId([
                        'workflow_key' => self::MASTER_AGENT_KEY,
                        'name' => 'Master AI Orchestration Workflow',
                        'domain' => 'shared',
                        'module' => 'orchestration',
                        'description' => 'Dynamic multi-agent DAG workflow managed by the Master AI Orchestration Agent.',
                        'trigger_type' => 'manual',
                        'requires_approval' => 0,
                        'is_consequential' => 0,
                        'allowed_roles' => json_encode(['admin', 'staff']),
                        'status' => 1,
                        'sub_institute_id' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $verId = (int) DB::table('workflow_versions')->insertGetId([
                        'definition_id' => $defId,
                        'version' => 1,
                        'status' => 'published',
                        'entry_step_key' => 'orchestrate',
                        'steps' => json_encode([
                            [
                                'key' => 'orchestrate',
                                'type' => 'agent',
                                'agent' => self::MASTER_AGENT_KEY,
                                'label' => 'Master AI Orchestration',
                            ],
                        ]),
                        'published_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    DB::table('workflow_definitions')->where('id', $defId)->update([
                        'active_version_id' => $verId,
                        'updated_at' => now(),
                    ]);
                }
            }
        } catch (Throwable) {
            // Non-fatal on read-only or partial test schemas.
        }
    }

    private function inferProduct(string $domain): string
    {
        return match ($domain) {
            'people_competency', 'hr', 'talent', 'capability' => 'people_competency',
            'enterprise_brain', 'brain' => 'enterprise_brain',
            'autonomous_dev' => 'autonomous_dev',
            default => 'k12',
        };
    }
}
