<?php

namespace App\Domain\KnowledgeGraph\Engagement;

/**
 * The Recommendation panel's "Graph Reasoning Intelligence" section for
 * Engagement — permanently unavailable today, by live-verified data
 * finding, not by a missing feature:
 *
 *   - `ENGAGED_WITH` edges: 0 anywhere on the platform (confirmed live).
 *   - `AttendanceRecord` nodes: 5,000, confined to a single tenant
 *     (confirmed live) — not usable for any other school.
 *   - `ATTENDED` edges (279) and `HAS_INCIDENT` edges (4,792, confirmed
 *     live to run StuDetail -> AcademicYear) do not mean real attendance
 *     or real incidents — they are not safe to present as either.
 *
 * This is a real class, not a stub that throws, so the day a genuine
 * engagement/attendance graph sync exists, only the query logic inside
 * `reasoningFor()` needs to change — not the controller wiring or the
 * frontend contract.
 */
class EngagementGraphReasoningEngine
{
    public function reasoningFor(int $tenant): array
    {
        return [
            [
                'id' => 'engagement.graph_reasoning.coverage',
                'title' => 'Engagement graph coverage',
                'category' => 'graph_reasoning',
                'severity' => 'info',
                'available' => false,
                'reason' => 'No usable Engagement graph substrate exists on this installation: ENGAGED_WITH has 0 edges '
                    .'platform-wide, AttendanceRecord nodes are confined to a single tenant, and the ATTENDED/'
                    .'HAS_INCIDENT edges that do exist do not represent real attendance or incidents (HAS_INCIDENT '
                    .'links a student record to an academic year, not an incident). This is independent of whether '
                    .'Knowledge Graph is switched on for this module.',
                'priority' => 'Minor',
                'priority_reason' => 'Not available — see reason.',
                'evidence' => [],
            ],
        ];
    }
}
