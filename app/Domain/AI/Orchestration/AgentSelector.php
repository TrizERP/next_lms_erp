<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;

/**
 * Intelligent Agent Selection combining Neo4j Knowledge Graph discovery with
 * CentralAgentRegistry capability, entity, keyword, and role-based scoring.
 */
final class AgentSelector
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly OrchestrationGraphService $graph,
    ) {
    }

    /**
     * Select ranked existing agents for a natural-language request or explicit capabilities/entities.
     *
     * @param  array<int, string>  $entities
     * @param  array<int, string>  $capabilities
     * @return array{
     *   knowledge_graph_used: bool,
     *   selected: array<int, array<string, mixed>>,
     *   rejected: array<int, array<string, mixed>>
     * }
     */
    public function select(
        string $request,
        McpRequestContext $scope,
        ?string $product = null,
        array $entities = [],
        array $capabilities = [],
        int $limit = 6
    ): array {
        $text = mb_strtolower(trim($request));
        $inferredEntities = $entities !== [] ? $entities : $this->inferEntities($text);
        $inferredCapabilities = $capabilities !== [] ? $capabilities : $this->inferCapabilities($text);

        $all = $this->registry->all($scope->selectedInstituteId, $product);

        // Query Neo4j Knowledge Graph for structural candidate scores + dependencies.
        $graphResult = $this->graph->discoverCandidates($product, $inferredEntities, $inferredCapabilities, 20);
        $graphByKey = [];
        foreach ($graphResult['candidates'] as $candidate) {
            $graphByKey[$candidate['agent_key']] = $candidate;
        }

        $scored = [];
        $rejected = [];

        foreach ($all as $descriptor) {
            if ($descriptor->key === CentralAgentRegistry::MASTER_AGENT_KEY) {
                continue;
            }

            if (! $descriptor->available) {
                $rejected[] = [
                    'agent_key' => $descriptor->key,
                    'reason' => $descriptor->unavailableReason ?? 'Agent unavailable.',
                ];

                continue;
            }

            if (! $descriptor->permitsRole($scope->role)) {
                $rejected[] = [
                    'agent_key' => $descriptor->key,
                    'reason' => sprintf('Role "%s" is not authorized.', $scope->role),
                ];

                continue;
            }

            $score = 0.0;
            $reasons = [];

            foreach ($descriptor->keywords as $kw) {
                $needle = mb_strtolower($kw);
                if ($needle !== '' && str_contains($text, $needle)) {
                    $weight = str_contains($needle, ' ') ? 4.5 : 3.0;
                    $score += $weight;
                    $reasons[] = "keyword:{$kw}";
                }
            }

            foreach ($inferredEntities as $entity) {
                if (in_array($entity, $descriptor->entities, true)) {
                    $score += 2.5;
                    $reasons[] = "entity:{$entity}";
                }
            }

            foreach ($inferredCapabilities as $cap) {
                if (in_array($cap, $descriptor->capabilities, true)) {
                    $score += 3.5;
                    $reasons[] = "capability:{$cap}";
                }
            }

            if (isset($graphByKey[$descriptor->key])) {
                $gScore = (int) $graphByKey[$descriptor->key]['graph_score'];
                if ($gScore > 0) {
                    $score += min($gScore * 0.5, 6.0);
                    $reasons[] = "neo4j_graph_score:{$gScore}";
                }
            }

            // Slight preference for governed domain agents over raw module pipelines unless explicitly requested
            if ($score > 0.0) {
                if ($descriptor->source === 'ai_agents') {
                    $score += 0.5;
                }

                $scored[] = [
                    'descriptor' => $descriptor,
                    'score' => round($score, 2),
                    'reasons' => array_values(array_unique($reasons)),
                    'graph_dependencies' => $graphByKey[$descriptor->key]['dependencies'] ?? $descriptor->dependencies,
                ];
            }
        }

        usort($scored, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return [
            'knowledge_graph_used' => (bool) $graphResult['knowledge_graph_used'],
            'selected' => array_slice($scored, 0, max(1, $limit)),
            'rejected' => $rejected,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function inferEntities(string $text): array
    {
        $map = [
            'student' => ['student', 'students', 'pupil', 'learner', 'child', 'children'],
            'attendance' => ['attendance', 'absent', 'absence', 'present', 'punctuality'],
            'fees' => ['fee', 'fees', 'arrears', 'defaulter', 'payment', 'collection', 'dues'],
            'exam' => ['exam', 'marks', 'result', 'results', 'score', 'grade'],
            'enquiry' => ['admission', 'admissions', 'enquiry', 'enquiries', 'applicant'],
            'staff' => ['staff', 'teacher', 'teachers', 'employee', 'hr', 'faculty', 'user'],
            'skill' => ['skill', 'skills', 'competency', 'competencies', 'capability'],
            'task' => ['task', 'tasks', 'overdue', 'kra', 'kpa'],
            'curriculum' => ['curriculum', 'syllabus', 'lesson plan', 'unit'],
            'chapter' => ['chapter', 'topic', 'catalogue', 'catalog', 'content'],
            'route' => ['transport', 'bus', 'route', 'stop', 'vehicle'],
            'inventory_item' => ['inventory', 'stock', 'requisition', 'purchase order', 'vendor'],
        ];

        $found = [];
        foreach ($map as $entity => $terms) {
            foreach ($terms as $term) {
                if (str_contains($text, $term)) {
                    $found[] = $entity;
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @return array<int, string>
     */
    private function inferCapabilities(string $text): array
    {
        $map = [
            'academic_risk_detection' => ['academic risk', 'at risk', 'struggling', 'failing'],
            'low_attendance_detection' => ['attendance', 'absent', 'below 75'],
            'fee_arrears_detection' => ['fees', 'arrears', 'defaulter', 'pending fees'],
            'fee_default_forecasting' => ['forecast', 'predictive', 'trend', 'default risk'],
            'exam_low_score_detection' => ['exam', 'marks', 'low score', 'results'],
            'stalled_enquiry_detection' => ['admission', 'enquiry', 'stalled'],
            'cross_module_correlation' => ['correlate', 'correlation', 'cross module', 'cross-module', 'executive'],
            'workforce_analytics' => ['organization', 'headcount', 'attrition', 'department'],
            'talent_pipeline_analytics' => ['talent', 'recruitment', 'hiring'],
            'capability_gap_analysis' => ['capability', 'competency', 'skill gap'],
            'task_workload_analysis' => ['task', 'overdue', 'workload'],
        ];

        $found = [];
        foreach ($map as $cap => $terms) {
            foreach ($terms as $term) {
                if (str_contains($text, $term)) {
                    $found[] = $cap;
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }
}
