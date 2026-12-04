<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The LMS, PAL, Engagement, Curriculum, Exam Assessment, Teach/Learn, Course Catalogue and both Fees pipeline stacks.
 *
 * They are not ModuleAgentPipeline classes: each keeps its on/off + last-run state in its own table. This class
 * knows WHERE each stack keeps that state and HOW to call the stack's own entry point. It holds no agent data:
 * what an agent is doing is read from the table on every call, and a run is the stack's own runPipeline().
 */
final class StatePipelineCatalog
{
    /**
     * invoke: 'inst_options' = runPipeline($inst, $options); 'inst_ctx_options' = runPipeline($inst, $ctx, $options);
     *         'observe' = no safe one-shot entry point, so the orchestrator reports its state and never runs it.
     */
    public const STACKS = [
        'pipeline:pal' => [
            'name' => 'PAL Pipeline', 'module' => 'pal', 'class' => \App\Services\lms\PalAgentPipelineService::class,
            'table' => 'lms_pal_agent_state', 'where' => [], 'invoke' => 'inst_options',
            'keywords' => ['pal', 'personalised learning', 'learning pathway'], 'capabilities' => ['pal_pipeline'], 'entities' => ['student', 'standard'],
        ],
        'pipeline:engagement' => [
            'name' => 'Engagement Pipeline', 'module' => 'engagement', 'class' => \App\Services\lms\EngagementAgentPipelineService::class,
            'table' => 'lms_engagement_agent_state', 'where' => [], 'invoke' => 'inst_options',
            'keywords' => ['engagement', 'student engagement'], 'capabilities' => ['engagement_pipeline'], 'entities' => ['student', 'standard'],
        ],
        'pipeline:curriculum-planning' => [
            'name' => 'Curriculum Planning Pipeline', 'module' => 'curriculum_planning', 'class' => \App\Services\lms\CurriculumPlanningAgentPipelineService::class,
            'table' => 'lms_curriculum_planning_agent_state', 'where' => [], 'invoke' => 'inst_options',
            'keywords' => ['curriculum', 'lesson plan', 'pacing'], 'capabilities' => ['curriculum_pipeline'], 'entities' => ['standard', 'subject'],
        ],
        'pipeline:lms-exam-assessment' => [
            'name' => 'LMS Exam Assessment Pipeline', 'module' => 'exam_assessment', 'class' => \App\Services\lms\ExamAssessmentAgentPipelineService::class,
            'table' => 'lms_exam_assessment_agent_state', 'where' => [], 'invoke' => 'inst_options',
            'keywords' => ['chapter assessment', 'question bank', 'assessment generation'], 'capabilities' => ['assessment_pipeline'], 'entities' => ['chapter', 'standard'],
        ],
        'pipeline:teach-learn' => [
            'name' => 'Teach/Learn Pipeline', 'module' => 'teach_learn', 'class' => \App\Services\lms\TeachLearnAgentPipelineService::class,
            'table' => null, 'where' => [], 'invoke' => 'inst_options',
            'keywords' => ['teach learn', 'teaching content', 'lms content'], 'capabilities' => ['teach_learn_pipeline'], 'entities' => ['standard', 'subject'],
        ],
        'pipeline:course-catalogue' => [
            'name' => 'Course Catalogue Pipeline', 'module' => 'teach_learn', 'class' => \App\Services\Lms\CourseCatalogueHierarchyValidator::class,
            'table' => 'lms_catalogue_agent_state', 'where' => [], 'invoke' => 'observe',
            'keywords' => ['course catalogue', 'hierarchy validation'], 'capabilities' => ['catalogue_validation'], 'entities' => ['course', 'standard'],
        ],
        'pipeline:fees-stack' => [
            'name' => 'Fees Five-Agent Stack', 'module' => 'fees', 'class' => \App\Services\Fees\FeesAgentPipelineService::class,
            'table' => 'fees_agent_state', 'where' => ['agent_key' => 'k12_fees'], 'invoke' => 'inst_ctx_options',
            'keywords' => ['fees stack', 'fee arrears sequence', 'fees delivery'], 'capabilities' => ['fees_stack_pipeline'], 'entities' => ['student', 'fee'],
        ],
        'pipeline:fees-governed' => [
            'name' => 'Fees Governed Sweep', 'module' => 'fees', 'class' => \App\Services\AI\Fees\FeesAgentPipelineService::class,
            'table' => 'fees_agent_state', 'where' => ['agent_key' => 'fees_pipeline'], 'invoke' => 'inst_options',
            'keywords' => ['fees sweep', 'fees predictive', 'fee recommendations'], 'capabilities' => ['fees_governed_sweep'], 'entities' => ['student', 'fee'],
        ],
    ];

    /** Governed agents each stack runs (so its history and outputs can be read from ai_agent_runs). */
    private const GOVERNED = [
        'pipeline:fees-governed' => ['k12_fees', 'k12_fees_predictive'],
        'pipeline:fees-stack' => ['k12_fees'],
        'pipeline:pal' => ['k12_new_pal', 'pal_coherence_risk'],
        'pipeline:engagement' => ['k12_engagement'],
        'pipeline:curriculum-planning' => ['k12_curriculum_planning'],
        'pipeline:lms-exam-assessment' => ['k12_exam_assessment'],
        'pipeline:course-catalogue' => ['k12_course_catalogue', 'k12_content_generator'],
    ];

    /** @return array<int, string> */
    public static function governedAgents(string $stackKey): array
    {
        return self::GOVERNED[$stackKey] ?? [];
    }

    /** Stalled once the next cycle is this many intervals overdue and the heartbeat is just as old. */
    private const STALL_INTERVALS = 3;

    public function __construct(private readonly Container $container)
    {
    }

    /** @return array<int, int> institutes with at least one active state-table automation */
    public function activeInstitutes(): array
    {
        $out = [];
        foreach (self::STACKS as $cfg) {
            if ($cfg['table'] === null) {
                continue;
            }
            try {
                if (! Schema::hasTable($cfg['table'])) {
                    continue;
                }
                $q = DB::table($cfg['table'])->where('is_active', 1);
                foreach ($cfg['where'] as $col => $val) {
                    $q->where($col, $val);
                }
                foreach ($q->distinct()->pluck('sub_institute_id') as $i) {
                    $out[(int) $i] = (int) $i;
                }
            } catch (Throwable) {
            }
        }

        return array_values($out);
    }

    /** Live rows of one stack for one institute, newest first. @return array<int, array<string, mixed>> */
    public function rows(string $key, int $inst): array
    {
        $cfg = self::STACKS[$key] ?? null;
        if ($cfg === null || $cfg['table'] === null) {
            return [];
        }
        try {
            if (! Schema::hasTable($cfg['table'])) {
                return [];
            }
            $q = DB::table($cfg['table'])->where('sub_institute_id', $inst);
            foreach ($cfg['where'] as $col => $val) {
                $q->where($col, $val);
            }

            return $q->orderByDesc('id')->get()->map(fn ($r) => (array) $r)->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{health: string, automation: array<string, mixed>|null, outputs: array<string, mixed>, detail: string|null} */
    public function observe(string $key, int $inst): array
    {
        $rows = $this->rows($key, $inst);
        if ($rows === []) {
            return ['health' => 'idle', 'automation' => null, 'outputs' => [], 'detail' => null];
        }

        // Several rows (the catalogue keeps one per course): report the worst, so a problem is never hidden.
        $order = ['failing' => 0, 'stalled' => 1, 'running' => 2, 'active' => 3, 'stopped' => 4];
        $best = null;
        $counts = [];
        foreach ($rows as $r) {
            $h = $this->health($r);
            $counts[$h] = ($counts[$h] ?? 0) + 1;
            if ($best === null || $order[$h] < $order[$best[0]]) {
                $best = [$h, $r];
            }
        }
        [$health, $row] = $best;
        $summary = isset($row['summary_counts']) ? json_decode((string) $row['summary_counts'], true) : null;

        return [
            'health' => $health,
            'automation' => [
                'active' => (bool) $row['is_active'],
                'interval_seconds' => (int) $row['interval_seconds'],
                'last_cycle_at' => $row['last_run_at'] ?? null,
                'last_cycle_status' => $row['last_run_status'] ?? null,
                'next_run_at' => $row['next_run_at'] ?? null,
                'last_heartbeat_at' => $row['last_heartbeat_at'] ?? null,
                'rows' => count($rows),
                'by_health' => $counts,
            ],
            'outputs' => is_array($summary) ? self::scalarOnly($summary) : [],
            'detail' => $health === 'failing' ? 'Last run status: ' . ($row['last_run_status'] ?? 'unknown') : null,
        ];
    }

    /** Keep only short scalar values: state tables also carry whole reports, which belong in the module's own screen. */
    public static function scalarOnly(array $summary): array
    {
        $out = [];
        foreach ($summary as $k => $v) {
            if (is_bool($v) || is_int($v) || is_float($v) || (is_string($v) && mb_strlen($v) <= 40)) {
                $out[(string) $k] = $v;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row one state-table row */
    public function health(array $row): string
    {
        if (empty($row['is_active'])) {
            return 'stopped';
        }
        if (in_array(strtolower((string) ($row['last_run_status'] ?? '')), ['failed', 'error', 'failure'], true)) {
            return 'failing';
        }
        $interval = max(60, (int) ($row['interval_seconds'] ?? 300));
        $limit = Carbon::now()->subSeconds($interval * self::STALL_INTERVALS);
        $next = ! empty($row['next_run_at']) ? Carbon::parse($row['next_run_at']) : null;
        $beat = ! empty($row['last_heartbeat_at']) ? Carbon::parse($row['last_heartbeat_at']) : null;
        $last = ! empty($row['last_run_at']) ? Carbon::parse($row['last_run_at']) : null;
        // Overdue only counts when nothing else shows life: a fresh heartbeat or a recent run means it is working.
        $recentLife = ($beat && $beat->gte($limit)) || ($last && $last->gte($limit));
        if ($next && $next->lt($limit) && ! $recentLife) {
            return 'stalled';
        }

        return 'active';
    }

    /**
     * Run a stack through its own entry point.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: string, summary: string, result: array<string, mixed>, agent_run_id: null, counters: array<string, int>, error: string|null}
     */
    public function run(string $key, McpRequestContext $scope, array $input): array
    {
        $cfg = self::STACKS[$key] ?? null;
        if ($cfg === null) {
            throw new \RuntimeException("Unknown pipeline stack '{$key}'.");
        }
        $inst = $scope->selectedInstituteId;

        if ($cfg['invoke'] === 'observe') {
            $o = $this->observe($key, $inst);

            return [
                'status' => 'completed',
                'summary' => sprintf('%s is observed only (no one-shot run); state: %s.', $cfg['name'], $o['health']),
                'result' => $o,
                'agent_run_id' => null,
                'counters' => [],
                'error' => null,
            ];
        }

        $options = array_filter([
            'limit' => $input['limit'] ?? null,
            'academic_year' => $input['academic_year'] ?? $scope->academicYear,
            'standard_id' => $input['standard_id'] ?? null,
        ], static fn ($v) => $v !== null);

        $svc = $this->container->make($cfg['class']);
        $out = $cfg['invoke'] === 'inst_ctx_options'
            ? $svc->runPipeline($inst, $scope, $options)
            : $svc->runPipeline($inst, $options);
        $out = is_array($out) ? $out : ['raw' => $out];

        $ok = ($out['success'] ?? true) !== false && ! in_array((string) ($out['status'] ?? ''), ['failed', 'error'], true);

        return [
            'status' => $ok ? 'completed' : 'failed',
            'summary' => (string) ($out['summary']['headline'] ?? $out['final']['headline'] ?? $out['message'] ?? sprintf('%s finished.', $cfg['name'])),
            'result' => $out,
            'agent_run_id' => null,
            'counters' => ['steps_executed' => count((array) ($out['steps'] ?? $out['runs'] ?? []))],
            'error' => $ok ? null : (string) ($out['message'] ?? 'Pipeline run failed.'),
        ];
    }
}
