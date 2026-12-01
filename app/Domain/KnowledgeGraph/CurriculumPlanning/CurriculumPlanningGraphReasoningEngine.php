<?php

namespace App\Domain\KnowledgeGraph\CurriculumPlanning;

use App\Services\Neo4jService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Recommendation panel's "Graph Reasoning Intelligence" section for
 * Curriculum Planning — real, pure-Cypher multi-hop traversal over
 * Curriculum-[:HAS_UNIT]->Unit-[:HAS_CHAPTER]->Chapter.
 *
 * Deliberately scopes by `standard_id` (via `toString()` coercion on both
 * sides) rather than `Curriculum.curriculumId` — confirmed live that most
 * Curriculum nodes carrying a real HAS_UNIT edge for this installation have
 * `curriculumId IS NULL` (a sync/property gap on that specific field), while
 * `standard_id`/`subject_id` are reliably populated across the same nodes,
 * just inconsistently typed (int on some rows, string on others) — hence
 * the `toString()` coercion rather than an exact-type property match, which
 * would silently miss half the real nodes.
 */
class CurriculumPlanningGraphReasoningEngine
{
    public function __construct(private readonly ?Neo4jService $neo4j = null)
    {
    }

    public function reasoningFor(int $tenant, ?int $standardId): array
    {
        if ($this->neo4j === null) {
            return [
                $this->unavailable('curriculum_planning.graph_reasoning.coverage', 'Curriculum → unit → chapter coverage', 'No Neo4j connection is configured on this installation.'),
            ];
        }

        return [$this->coverageCard($tenant, $standardId)];
    }

    private function coverageCard(int $tenant, ?int $standardId): array
    {
        try {
            if ($standardId !== null) {
                $result = $this->neo4j->run(
                    'MATCH (c:Curriculum) WHERE c.sub_institute_id = $tenant AND toString(c.standard_id) = toString($standardId)
                     OPTIONAL MATCH (c)-[:HAS_UNIT]->(u:Unit)
                     OPTIONAL MATCH (u)-[:HAS_CHAPTER]->(ch:Chapter)
                     RETURN count(DISTINCT c) AS curricula, count(DISTINCT u) AS units, count(DISTINCT ch) AS chapters, sum(ch.total_concepts) AS concepts_total',
                    ['tenant' => $tenant, 'standardId' => $standardId]
                );
            } else {
                $result = $this->neo4j->run(
                    'MATCH (c:Curriculum) WHERE c.sub_institute_id = $tenant
                     OPTIONAL MATCH (c)-[:HAS_UNIT]->(u:Unit)
                     OPTIONAL MATCH (u)-[:HAS_CHAPTER]->(ch:Chapter)
                     RETURN count(DISTINCT c) AS curricula, count(DISTINCT u) AS units, count(DISTINCT ch) AS chapters, sum(ch.total_concepts) AS concepts_total',
                    ['tenant' => $tenant]
                );
            }
        } catch (Throwable $e) {
            Log::warning('CurriculumPlanningGraphReasoningEngine coverage traversal error: '.$e->getMessage());

            return $this->unavailable('curriculum_planning.graph_reasoning.coverage', 'Curriculum → unit → chapter coverage', 'The graph traversal failed: '.$e->getMessage());
        }

        $row = $result->first();
        $curricula = $row ? (int) $row->get('curricula') : 0;
        $units = $row ? (int) $row->get('units') : 0;
        $chapters = $row ? (int) $row->get('chapters') : 0;
        $conceptsTotal = $row ? (int) ($row->get('concepts_total') ?? 0) : 0;

        if ($curricula === 0) {
            return $this->unavailable(
                'curriculum_planning.graph_reasoning.coverage',
                'Curriculum → unit → chapter coverage',
                $standardId !== null
                    ? sprintf('No Curriculum node synced to Neo4j for standard #%d in this school yet.', $standardId)
                    : 'No Curriculum node synced to Neo4j for this school yet.'
            );
        }

        $unitGap = $units === 0;
        $chapterGap = $units > 0 && $chapters === 0;

        $priorityReason = match (true) {
            $unitGap => sprintf('%d curriculum(a) are synced, but none carry a HAS_UNIT edge to a Unit — the structural chain stops at the curriculum hop.', $curricula),
            $chapterGap => sprintf('%d unit(s) are synced, but none carry a HAS_CHAPTER edge to a Chapter.', $units),
            default => sprintf('Curriculum → unit → chapter chain is walkable (%d chapter(s), %d total concept(s) covered).', $chapters, $conceptsTotal),
        };

        return [
            'id' => 'curriculum_planning.graph_reasoning.coverage',
            'title' => 'Curriculum → unit → chapter coverage',
            'category' => 'graph_reasoning',
            'severity' => ($unitGap || $chapterGap) ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            'priority' => ($unitGap || $chapterGap) ? 'Medium' : 'Minor',
            'priority_reason' => $priorityReason,
            'evidence' => [
                'starting_entity' => ['type' => 'curriculum', 'filtered_by' => ['standard_id' => $standardId, 'sub_institute_id' => $tenant]],
                'hops' => $chapterGap ? 1 : 2,
                'relationship_path' => $unitGap ? [] : ($chapterGap ? ['HAS_UNIT'] : ['HAS_UNIT', 'HAS_CHAPTER']),
                'curricula_synced' => $curricula,
                'units_linked' => $units,
                'chapters_linked' => $chapters,
                'concepts_total' => $conceptsTotal,
                'actual_vs_inferred' => 'All counts above are live Neo4j traversal results, not an inferred or fabricated figure.',
            ],
        ];
    }

    private function unavailable(string $id, string $title, string $reason): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'category' => 'graph_reasoning',
            'severity' => 'info',
            'available' => false,
            'reason' => $reason,
            'priority' => 'Minor',
            'priority_reason' => 'Not available — see reason.',
            'evidence' => [],
        ];
    }
}
