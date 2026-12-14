<?php

namespace App\Domain\AI\Orchestration;

use App\Services\AI\Fees\FeesAgentPipelineService as GovernedFeesPipeline;
use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Lms\CourseCatalogueHierarchyValidator;
use App\Services\Lms\CurriculumPlanningAgentPipelineService;
use App\Services\Lms\EngagementAgentPipelineService;
use App\Services\Lms\ExamAssessmentAgentPipelineService;
use App\Services\Lms\PalAgentPipelineService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Two-way control & state synchronization bridge between centralized AI System Overview
 * and each module's own automation pipeline/service.
 *
 * Never creates a second automation engine or duplicate state table: every Start, Pause,
 * Resume, Stop, and State read delegates directly to the module's real service so both
 * interfaces read and mutate the exact same DB/cache record.
 */
class ModuleAutomationSyncService
{
    /** Module / agent aliases -> StatePipeline class & canonical target descriptor. */
    private const STATE_PIPELINE_MAP = [
        'teach_learn' => ['key' => 'pipeline:course-catalogue', 'class' => CourseCatalogueHierarchyValidator::class, 'type' => 'catalogue'],
        'pipeline:course-catalogue' => ['key' => 'pipeline:course-catalogue', 'class' => CourseCatalogueHierarchyValidator::class, 'type' => 'catalogue'],
        'pipeline:teach-learn' => ['key' => 'pipeline:course-catalogue', 'class' => CourseCatalogueHierarchyValidator::class, 'type' => 'catalogue'],
        'k12_course_catalogue' => ['key' => 'pipeline:course-catalogue', 'class' => CourseCatalogueHierarchyValidator::class, 'type' => 'catalogue'],

        'new_pal' => ['key' => 'pipeline:pal', 'class' => PalAgentPipelineService::class, 'type' => 'lms_loop'],
        'pal' => ['key' => 'pipeline:pal', 'class' => PalAgentPipelineService::class, 'type' => 'lms_loop'],
        'pipeline:pal' => ['key' => 'pipeline:pal', 'class' => PalAgentPipelineService::class, 'type' => 'lms_loop'],
        'k12_new_pal' => ['key' => 'pipeline:pal', 'class' => PalAgentPipelineService::class, 'type' => 'lms_loop'],

        'engagement' => ['key' => 'pipeline:engagement', 'class' => EngagementAgentPipelineService::class, 'type' => 'lms_loop'],
        'pipeline:engagement' => ['key' => 'pipeline:engagement', 'class' => EngagementAgentPipelineService::class, 'type' => 'lms_loop'],
        'k12_engagement' => ['key' => 'pipeline:engagement', 'class' => EngagementAgentPipelineService::class, 'type' => 'lms_loop'],

        'curriculum_planning' => ['key' => 'pipeline:curriculum-planning', 'class' => CurriculumPlanningAgentPipelineService::class, 'type' => 'lms_loop'],
        'pipeline:curriculum-planning' => ['key' => 'pipeline:curriculum-planning', 'class' => CurriculumPlanningAgentPipelineService::class, 'type' => 'lms_loop'],
        'k12_curriculum_planning' => ['key' => 'pipeline:curriculum-planning', 'class' => CurriculumPlanningAgentPipelineService::class, 'type' => 'lms_loop'],

        'lms_exam_assessment' => ['key' => 'pipeline:lms-exam-assessment', 'class' => ExamAssessmentAgentPipelineService::class, 'type' => 'lms_loop'],
        'pipeline:lms-exam-assessment' => ['key' => 'pipeline:lms-exam-assessment', 'class' => ExamAssessmentAgentPipelineService::class, 'type' => 'lms_loop'],
        'k12_exam_assessment' => ['key' => 'pipeline:lms-exam-assessment', 'class' => ExamAssessmentAgentPipelineService::class, 'type' => 'lms_loop'],

        'fees' => ['key' => 'pipeline:fees-governed', 'class' => GovernedFeesPipeline::class, 'type' => 'fees_governed'],
        'pipeline:fees-governed' => ['key' => 'pipeline:fees-governed', 'class' => GovernedFeesPipeline::class, 'type' => 'fees_governed'],
        'fees_pipeline' => ['key' => 'pipeline:fees-governed', 'class' => GovernedFeesPipeline::class, 'type' => 'fees_governed'],
    ];

    /** Module slug / pipeline key -> CentralAgentRegistry PIPELINE_CLASSES key. */
    private const MODULE_PIPELINE_MAP = [
        'users' => 'pipeline:users',
        'pipeline:users' => 'pipeline:users',
        'attendance' => 'pipeline:attendance',
        'pipeline:attendance' => 'pipeline:attendance',
        'fees-flow' => 'pipeline:fees',
        'fees_flow' => 'pipeline:fees',
        'pipeline:fees' => 'pipeline:fees',
        'exam' => 'pipeline:exam',
        'exam-flow' => 'pipeline:exam',
        'exam_flow' => 'pipeline:exam',
        'pipeline:exam' => 'pipeline:exam',
        'exam_assessment' => 'pipeline:exam_assessment',
        'exam-assessment-flow' => 'pipeline:exam_assessment',
        'exam_assessment_flow' => 'pipeline:exam_assessment',
        'pipeline:exam_assessment' => 'pipeline:exam_assessment',
        'timetable' => 'pipeline:timetable',
        'pipeline:timetable' => 'pipeline:timetable',
        'admission' => 'pipeline:admission',
        'admissions' => 'pipeline:admission',
        'admission-flow' => 'pipeline:admission',
        'admission_flow' => 'pipeline:admission',
        'pipeline:admission' => 'pipeline:admission',
        'transport' => 'pipeline:transport',
        'transport-flow' => 'pipeline:transport',
        'transport_flow' => 'pipeline:transport',
        'pipeline:transport' => 'pipeline:transport',
        'inventory' => 'pipeline:inventory',
        'inventory-flow' => 'pipeline:inventory',
        'inventory_flow' => 'pipeline:inventory',
        'pipeline:inventory' => 'pipeline:inventory',
    ];

    public function __construct(
        private readonly Container $container,
        private readonly FleetMonitor $fleet,
    ) {
    }

    /**
     * Activate or resume the real module automation for the caller's tenant.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function start(
        string $target,
        McpRequestContext $scope,
        ?int $intervalSeconds = null,
        array $options = [],
        bool $runImmediately = true
    ): array {
        return $this->activate($target, $scope, $intervalSeconds, $options, $runImmediately, 'started');
    }

    /**
     * Resume a paused module automation (or resume an interrupted checkpointed cycle when applicable).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function resume(
        string $target,
        McpRequestContext $scope,
        ?int $intervalSeconds = null,
        array $options = [],
        bool $runImmediately = false
    ): array {
        return $this->activate($target, $scope, $intervalSeconds, $options, $runImmediately, 'resumed');
    }

    /**
     * Pause / stop the real module automation without deleting state history.
     *
     * @return array<string, mixed>
     */
    public function stop(string $target, McpRequestContext $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $resolved = $this->resolve($target);

        if ($resolved['kind'] === 'module_pipeline') {
            /** @var ModuleAgentPipeline $pipeline */
            $pipeline = $resolved['service'];
            $automation = $pipeline->stopAuto($inst, $scope);
            FleetMonitor::flushSnapshot($inst);

            return [
                'target' => $resolved['key'],
                'action' => 'paused',
                'is_active' => false,
                'automation' => $automation,
                'fleet_agent' => $this->findFleetAgent($inst, $resolved['key']),
            ];
        }

        $svc = $resolved['service'];
        if ($resolved['type'] === 'fees_governed') {
            $result = $svc->deactivate($inst);
        } else {
            $result = $svc->deactivateContinuousMonitoring($inst);
        }
        FleetMonitor::flushSnapshot($inst);

        return [
            'target' => $resolved['key'],
            'action' => 'paused',
            'is_active' => false,
            'deactivation' => $result,
            'state' => $svc->getAgentState($inst),
            'fleet_agent' => $this->findFleetAgent($inst, $resolved['key']),
        ];
    }

    /**
     * Read synchronized live state directly from both the module's store and AI Overview's FleetMonitor.
     *
     * @return array<string, mixed>
     */
    public function state(string $target, McpRequestContext $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $resolved = $this->resolve($target);
        $agent = $this->findFleetAgent($inst, $resolved['key']);

        if ($resolved['kind'] === 'module_pipeline') {
            /** @var ModuleAgentPipeline $pipeline */
            $pipeline = $resolved['service'];
            $auto = $pipeline->autoState($inst);

            return [
                'target' => $resolved['key'],
                'is_active' => (bool) ($auto['active'] ?? false),
                'automation' => $auto,
                'fleet_agent' => $agent,
            ];
        }

        $svc = $resolved['service'];
        $state = $svc->getAgentState($inst);

        return [
            'target' => $resolved['key'],
            'is_active' => (bool) ($state['is_active'] ?? false),
            'state' => $state,
            'fleet_agent' => $agent,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function activate(
        string $target,
        McpRequestContext $scope,
        ?int $intervalSeconds,
        array $options,
        bool $runImmediately,
        string $action
    ): array {
        $inst = $scope->selectedInstituteId;
        $resolved = $this->resolve($target);

        if ($resolved['kind'] === 'module_pipeline') {
            /** @var ModuleAgentPipeline $pipeline */
            $pipeline = $resolved['service'];
            $automation = $pipeline->startAuto($inst, $scope, $intervalSeconds, $options);
            BackgroundTick::ensureWorker();
            FleetMonitor::flushSnapshot($inst);

            return [
                'target' => $resolved['key'],
                'action' => $action,
                'is_active' => true,
                'automation' => $automation,
                'fleet_agent' => $this->findFleetAgent($inst, $resolved['key']),
            ];
        }

        $svc = $resolved['service'];
        $interval = max(10, min(86400, $intervalSeconds ?? 60));

        if ($resolved['type'] === 'catalogue') {
            /** @var CourseCatalogueHierarchyValidator $svc */
            $activation = $svc->activateContinuousMonitoring($inst, $interval, $options, $runImmediately);
        } elseif ($resolved['type'] === 'fees_governed') {
            /** @var GovernedFeesPipeline $svc */
            $activation = $svc->activateContinuousMonitoring($inst, max(60, $interval));
        } else {
            $activation = $svc->activateContinuousMonitoring($inst, $interval);
        }

        BackgroundTick::ensureWorker();
        FleetMonitor::flushSnapshot($inst);

        return [
            'target' => $resolved['key'],
            'action' => $action,
            'is_active' => true,
            'activation' => $activation,
            'state' => $svc->getAgentState($inst),
            'fleet_agent' => $this->findFleetAgent($inst, $resolved['key']),
        ];
    }

    /** @return array<string, mixed> */
    private function resolve(string $target): array
    {
        $norm = strtolower(trim($target));

        if (isset(self::STATE_PIPELINE_MAP[$norm])) {
            $cfg = self::STATE_PIPELINE_MAP[$norm];

            return [
                'kind' => 'state_pipeline',
                'key' => $cfg['key'],
                'type' => $cfg['type'],
                'service' => $this->container->make($cfg['class']),
            ];
        }

        if (isset(self::MODULE_PIPELINE_MAP[$norm])) {
            $key = self::MODULE_PIPELINE_MAP[$norm];
            $class = CentralAgentRegistry::PIPELINE_CLASSES[$key] ?? null;
            if ($class !== null) {
                return [
                    'kind' => 'module_pipeline',
                    'key' => $key,
                    'type' => 'module_pipeline',
                    'service' => $this->container->make($class),
                ];
            }
        }

        throw new InvalidArgumentException("Unsupported automation target '{$target}'.");
    }

    /** @return array<string, mixed>|null */
    private function findFleetAgent(int $inst, string $agentKey): ?array
    {
        $snap = $this->fleet->snapshot($inst);
        foreach ($snap['agents'] as $agent) {
            if (($agent['agent_key'] ?? '') === $agentKey) {
                return $agent;
            }
        }

        return null;
    }
}
