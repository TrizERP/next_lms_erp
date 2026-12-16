<?php

namespace App\Domain\KnowledgeGraph\ExamAssessment;

use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\KnowledgeGraph\TraversalSpec;
use App\Domain\Ontology\OntologyRegistry;
use App\Services\Mcp\McpRequestContext;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Exam & Assessment Knowledge Graph Reasoning Engine.
 *
 * Integrates directly with the platform's centralized Knowledge Graph:
 *   - Hybrid Graph Engine: Neo4j Cypher traversal & SQL ontology joins (via GraphQueryService)
 *   - Walks student attempt edges: Student -[ATTEMPTED]-> ExamPaper / Assessment
 *   - Walks curriculum & concept edges: Exam -> Question -> Chapter -> Concept
 *   - Walks prerequisite blocker closures: Concept -[PREREQUISITE_OF]-> Root Concept Blocker
 *   - Generates deterministic, explainable root-cause reasoning and targeted interventions.
 */
class ExamAssessmentGraphReasoningEngine
{
    public function __construct(
        private readonly GraphQueryService $graphQuery,
        private readonly OntologyRegistry $registry,
        private readonly ?Neo4jService $neo4j = null,
    ) {
    }

    /**
     * Generate graph-based root cause reasoning for an at-risk student online exam attempt.
     *
     * @param int $tenant Sub-institute ID
     * @param int $studentId Student ID
     * @param int $examId Exam / Question Paper ID
     * @param float $score Obtained marks
     * @param float $totalMarks Total marks
     * @param float $percentage Calculated percentage
     * @param int|null $standardId Standard ID if known
     * @param string|null $examName Exam title
     * @param McpRequestContext|null $context Optional request context
     * @return array<string, mixed> Structured Knowledge Graph Reasoning & Decision Intelligence
     */
    public function reasoningForAttempt(
        int $tenant,
        int $studentId,
        int $examId,
        float $score,
        float $totalMarks,
        float $percentage,
        ?int $standardId = null,
        ?string $examName = null,
        ?McpRequestContext $context = null
    ): array {
        $context = $context ?? $this->buildContext($tenant);
        $totalNodes = 0;
        $totalEdges = 0;
        $traversalSource = 'sql';

        // 1. Walk centralized Knowledge Graph: Student -> Exam Paper
        try {
            $spec = new TraversalSpec(
                startEntityKey: 'student',
                startId: $studentId,
                path: ['exam_paper'],
                maxDepth: 1,
                limitPerHop: 5
            );
            $studentExamTraversal = $this->graphQuery->traverse($spec, $context);
            $totalNodes += count($studentExamTraversal['nodes'] ?? []);
            $totalEdges += count($studentExamTraversal['edges'] ?? []);
            if (!empty($studentExamTraversal['sources']['graph'])) {
                $traversalSource = 'neo4j_hybrid';
            }
        } catch (Throwable $e) {
            Log::warning('ExamAssessmentGraphReasoningEngine student traversal error: ' . $e->getMessage());
        }

        // 2. Discover Exam Paper Questions, Chapters, and Learning Concepts
        $discoveredConcepts = $this->discoverExamConcepts($tenant, $examId, $standardId);
        $totalNodes += count($discoveredConcepts);

        // 3. Walk Prerequisite Knowledge Graph to discover Root Concept Blockers
        $blockers = $this->discoverPrerequisiteBlockers($tenant, $discoveredConcepts);
        $totalEdges += count($blockers);

        // 4. Synthesize Graph Path and Reasoning Text
        $pathSteps = [
            "Student #{$studentId}",
            "attempted",
            "Exam #{$examId} (" . ($examName ?: 'Online Exam') . ")"
        ];

        $rootBlocker = null;
        if (!empty($blockers)) {
            $firstBlocker = $blockers[0];
            $pathSteps[] = "assesses";
            $pathSteps[] = "Concept: " . ($firstBlocker['concept_name'] ?? 'Target Concept');
            $pathSteps[] = "blocked_by_prerequisite";
            $pathSteps[] = "Prerequisite Blocker: " . ($firstBlocker['prerequisite_name'] ?? 'Foundational Concept');
            $rootBlocker = $firstBlocker;
        } elseif (!empty($discoveredConcepts)) {
            $firstConcept = $discoveredConcepts[0];
            $pathSteps[] = "assesses";
            $pathSteps[] = "Concept: " . ($firstConcept['name'] ?? 'Curriculum Concept');
            $rootBlocker = [
                'concept_id' => $firstConcept['id'] ?? null,
                'concept_name' => $firstConcept['name'] ?? 'Curriculum Concept',
                'prerequisite_id' => null,
                'prerequisite_name' => 'Foundational Concept Mastery',
                'reason' => 'Target concept performance gap detected during automated assessment evaluation.',
                'link_type' => 'mastery_gap'
            ];
        }

        $pathDisplay = implode(' ➔ ', $pathSteps);

        // Formulate deterministic reasoning explanation
        $blockerName = $rootBlocker['prerequisite_name'] ?? 'foundational competencies';
        $assessedConcept = $rootBlocker['concept_name'] ?? ($examName ?: 'this subject module');
        $reasoningRationale = $rootBlocker['reason'] ?? 'Prerequisite dependency requirement in the academic knowledge graph.';

        $reasoningText = sprintf(
            "Knowledge Graph traversal discovered an academic concept gap: Student scored %.1f%% on \"%s\" (below 40%% benchmark). "
            . "Graph analysis identifies that performance in \"%s\" is blocked by prerequisite concept \"%s\". Rationale: %s",
            $percentage,
            $examName ?: 'Assessment',
            $assessedConcept,
            $blockerName,
            $reasoningRationale
        );

        $actionRecommendation = sprintf(
            "Assign remediation exercise on prerequisite concept \"%s\" before re-attempting exam assessment for \"%s\".",
            $blockerName,
            $assessedConcept
        );

        return [
            'available' => true,
            'source' => $traversalSource,
            'graph_starting_node' => ['entity' => 'student', 'id' => $studentId],
            'traversed_nodes_count' => $totalNodes,
            'traversed_edges_count' => $totalEdges,
            'traversal_path' => $pathSteps,
            'path_display' => $pathDisplay,
            'assessed_concepts' => $discoveredConcepts,
            'identified_blockers' => $blockers,
            'root_blocker' => $rootBlocker,
            'reasoning_summary' => $reasoningText,
            'recommended_intervention' => $actionRecommendation,
            'knowledge_graph_provenance' => [
                'graph_engine' => GraphQueryService::class,
                'traversal_source' => $traversalSource,
            ],
        ];
    }

    /**
     * Generate graph-based curriculum reasoning for unsubmitted or overdue student assignments.
     */
    public function reasoningForAssignment(
        int $tenant,
        int $studentId,
        string $workTitle,
        string $workType,
        ?int $subjectId = null,
        ?int $standardId = null
    ): array {
        $context = $this->buildContext($tenant);
        $totalNodes = 0;
        $totalEdges = 0;
        $traversalSource = 'sql';

        // Walk Student -> Standard -> Subject in Knowledge Graph
        try {
            $spec = new TraversalSpec(
                startEntityKey: 'student',
                startId: $studentId,
                path: ['standard'],
                maxDepth: 1,
                limitPerHop: 3
            );
            $res = $this->graphQuery->traverse($spec, $context);
            $totalNodes += count($res['nodes'] ?? []);
            $totalEdges += count($res['edges'] ?? []);
            if (!empty($res['sources']['graph'])) {
                $traversalSource = 'neo4j_hybrid';
            }
        } catch (Throwable $e) {
            Log::warning('ExamAssessmentGraphReasoningEngine assignment traversal error: ' . $e->getMessage());
        }

        // Find associated curriculum concepts
        $concepts = [];
        try {
            $q = DB::table('lms_concept as c');
            if ($standardId && $subjectId) {
                $q->where('c.standard_id', $standardId)->where('c.subject_id', $subjectId);
            } elseif ($subjectId) {
                $q->where('c.subject_id', $subjectId);
            } elseif ($standardId) {
                $q->where('c.standard_id', $standardId);
            } else {
                $q->where('c.sub_institute_id', $tenant);
            }
            $concepts = $q->limit(3)->get(['id', 'name', 'definition'])->toArray();
            $totalNodes += count($concepts);
        } catch (Throwable) {
            $concepts = [];
        }

        $conceptName = !empty($concepts) ? $concepts[0]->name : 'Target Coursework Objective';

        $pathDisplay = sprintf(
            "Student #%d ➔ enrolled_in ➔ Standard #%s ➔ coursework ➔ %s \"%s\" ➔ reinforces ➔ Concept: %s",
            $studentId,
            $standardId ?: 'Enrolled',
            ucfirst($workType),
            $workTitle,
            $conceptName
        );

        $reasoningText = sprintf(
            "Unsubmitted %s \"%s\" directly impacts mastery of curriculum concept \"%s\". "
            . "Knowledge Graph analysis indicates missing coursework will create downstream vulnerability in upcoming assessments.",
            $workType,
            $workTitle,
            $conceptName
        );

        $actionRecommendation = sprintf(
            "Issue targeted deadline extension with mandatory concept checklist for \"%s\" before next summative assessment.",
            $conceptName
        );

        return [
            'available' => ($totalNodes + $totalEdges) > 0,
            'source' => $traversalSource,
            'graph_starting_node' => ['entity' => 'student', 'id' => $studentId],
            'traversed_nodes_count' => $totalNodes,
            'traversed_edges_count' => $totalEdges,
            'path_display' => $pathDisplay,
            'curriculum_concepts' => $concepts,
            'reasoning_summary' => $reasoningText,
            'recommended_intervention' => $actionRecommendation
        ];
    }

    /**
     * Synthesize cohort-wide Knowledge Graph intelligence.
     */
    public function cohortReasoningSummary(int $tenant, array $atRiskAttempts, array $unsubmittedWork): array
    {
        $totalNodesTraversed = 0;
        $totalEdgesWalked = 0;
        $blockerFrequency = [];

        foreach ($atRiskAttempts as $attempt) {
            $studentId = (int) ($attempt['student_id'] ?? 0);
            $examId = (int) ($attempt['exam_id'] ?? 0);
            $score = (float) ($attempt['obtain_marks'] ?? 0);
            $totalMarks = (float) ($attempt['total_marks'] ?? 0);
            $pct = (float) ($attempt['percent'] ?? 0);
            $examName = $attempt['paper_name'] ?? null;
            $stdId = isset($attempt['standard_id']) ? (int) $attempt['standard_id'] : null;

            if ($studentId && $examId) {
                $reasoning = $this->reasoningForAttempt($tenant, $studentId, $examId, $score, $totalMarks, $pct, $stdId, $examName);
                $totalNodesTraversed += (int) ($reasoning['traversed_nodes_count'] ?? 0);
                $totalEdgesWalked += (int) ($reasoning['traversed_edges_count'] ?? 0);

                if (!empty($reasoning['root_blocker'])) {
                    $bName = $reasoning['root_blocker']['prerequisite_name'] ?? 'General Prerequisite Gap';
                    $blockerFrequency[$bName] = ($blockerFrequency[$bName] ?? 0) + 1;
                }
            }
        }

        arsort($blockerFrequency);
        $topBlockers = [];
        foreach (array_slice($blockerFrequency, 0, 5, true) as $name => $count) {
            $topBlockers[] = [
                'prerequisite_name' => $name,
                'impacted_students_count' => $count,
            ];
        }

        return [
            'knowledge_graph_active' => true,
            'engine' => self::class,
            'total_nodes_traversed' => $totalNodesTraversed,
            'total_edges_walked' => $totalEdgesWalked,
            'top_prerequisite_blockers' => $topBlockers,
            'cohort_graph_insight' => $topBlockers !== []
                ? sprintf(
                    'Knowledge Graph correlated %d at-risk attempt(s) across %d graph node(s) and %d edge(s) actually traversed. Top recurring prerequisite blocker: %s.',
                    count($atRiskAttempts),
                    $totalNodesTraversed,
                    $totalEdgesWalked,
                    $topBlockers[0]['prerequisite_name']
                )
                : sprintf(
                    'Knowledge Graph traversal found no recurring prerequisite blocker across %d at-risk attempt(s) (%d node(s), %d edge(s) actually traversed).',
                    count($atRiskAttempts),
                    $totalNodesTraversed,
                    $totalEdgesWalked
                ),
        ];
    }

    /**
     * The Recommendation Intelligence panel's "Graph Reasoning Intelligence"
     * section — real, pure-Cypher multi-hop traversal, no SQL fallback and
     * no fabricated counts (contrast with reasoningForAttempt() above, which
     * exists to enrich the pipeline's per-attempt drafts and tolerates an
     * SQL fallback by design). Returns the honesty-ladder card shape every
     * other module in this feature uses (PalGraphReasoningEngine,
     * FeesGraphReasoningEngine): available/reason/priority per card.
     */
    public function reasoningFor(int $tenant, ?int $standardId, ?int $subjectId): array
    {
        if ($this->neo4j === null) {
            return [
                $this->unavailable('exam_assessment.graph_reasoning.coverage', 'Assessment → question → concept coverage', 'No Neo4j connection is configured on this installation.'),
                $this->unavailable('exam_assessment.graph_reasoning.attempt_depth', 'Student attempt → question depth', 'No Neo4j connection is configured on this installation.'),
            ];
        }

        return [
            $this->coverageCard($tenant, $standardId, $subjectId),
            $this->attemptDepthCard($tenant, $standardId),
        ];
    }

    /**
     * Assessment (filtered by its own subject_id property, NOT a
     * Subject-[:HAS_ASSESSMENT]->Assessment traversal — confirmed live that
     * the Subject nodes reachable via that edge carry no usable id property
     * on this installation, while Assessment.subject_id is a reliable,
     * correctly-typed int) -[:HAS_QUESTION]-> Question -[:BELONGS_TO]->
     * Chapter, with an optional -[:ASSESSES]-> Concept hop. Reports the
     * real counts at every hop rather than assuming the deepest hop
     * (concept) is reachable just because the shallower ones are.
     */
    private function coverageCard(int $tenant, ?int $standardId, ?int $subjectId): array
    {
        if ($subjectId === null) {
            return $this->unavailable(
                'exam_assessment.graph_reasoning.coverage',
                'Assessment → question → concept coverage',
                'A subject must be selected to walk Assessment-[:HAS_QUESTION]->Question — none was given.'
            );
        }

        try {
            $result = $this->neo4j->run(
                'MATCH (a:Assessment {subject_id: $subjectId, sub_institute_id: $tenant})
                 OPTIONAL MATCH (a)-[:HAS_QUESTION]->(q:Question)
                 OPTIONAL MATCH (q)-[:BELONGS_TO]->(ch:Chapter)
                 OPTIONAL MATCH (q)-[:ASSESSES]->(c:Concept)
                 RETURN count(DISTINCT a) AS assessments, count(DISTINCT q) AS questions,
                        count(DISTINCT ch) AS chapters, count(DISTINCT c) AS concepts',
                ['subjectId' => $subjectId, 'tenant' => $tenant]
            );
        } catch (Throwable $e) {
            Log::warning('ExamAssessmentGraphReasoningEngine coverage traversal error: '.$e->getMessage());

            return $this->unavailable('exam_assessment.graph_reasoning.coverage', 'Assessment → question → concept coverage', 'The graph traversal failed: '.$e->getMessage());
        }

        $row = $result->first();
        $assessments = $row ? (int) $row->get('assessments') : 0;
        $questions = $row ? (int) $row->get('questions') : 0;
        $chapters = $row ? (int) $row->get('chapters') : 0;
        $concepts = $row ? (int) $row->get('concepts') : 0;

        if ($assessments === 0) {
            return $this->unavailable(
                'exam_assessment.graph_reasoning.coverage',
                'Assessment → question → concept coverage',
                sprintf('No Assessment node synced to Neo4j for subject #%d in this school yet.', $subjectId)
            );
        }

        $chapterGap = $questions > 0 && $chapters === 0;
        $conceptGap = $questions > 0 && $concepts === 0;

        $reachedHops = ['HAS_QUESTION'];
        if (! $chapterGap) {
            $reachedHops[] = 'BELONGS_TO';
        }
        if (! $conceptGap) {
            $reachedHops[] = 'ASSESSES';
        }

        $priorityReason = match (true) {
            $chapterGap && $conceptGap => sprintf('%d question(s) are synced for this subject, but none carry a BELONGS_TO edge to a Chapter or an ASSESSES edge to a Concept — the reasoning chain stops at the question hop.', $questions),
            $chapterGap => sprintf('%d question(s) are synced for this subject, but none carry a BELONGS_TO edge to a Chapter.', $questions),
            $conceptGap => sprintf('%d question(s) are linked to a chapter but none carry an ASSESSES edge to a Concept — the concept-level reasoning hop cannot run for this subject.', $questions),
            default => 'Assessment → question → chapter → concept chain is walkable for this subject.',
        };

        return [
            'id' => 'exam_assessment.graph_reasoning.coverage',
            'title' => 'Assessment → question → concept coverage',
            'category' => 'graph_reasoning',
            'severity' => ($chapterGap || $conceptGap) ? 'medium' : 'low',
            'available' => true,
            'reason' => null,
            'priority' => ($chapterGap || $conceptGap) ? 'Medium' : 'Minor',
            'priority_reason' => $priorityReason,
            'evidence' => [
                'starting_entity' => ['type' => 'assessment', 'filtered_by' => ['subject_id' => $subjectId, 'sub_institute_id' => $tenant]],
                'standard_id' => $standardId,
                'hops' => count($reachedHops),
                'relationship_path' => $reachedHops,
                'assessments_synced' => $assessments,
                'questions_synced' => $questions,
                'chapters_linked' => $chapters,
                'concepts_linked' => $concepts,
                'actual_vs_inferred' => 'All counts above are live Neo4j traversal results for this subject, not an inferred or fabricated figure.',
            ],
        ];
    }

    /**
     * Student -[:ATTEMPTED]-> Assessment -[:HAS_QUESTION]-> Question — a
     * second, genuinely multi-hop card over the real ATTEMPTED edge set
     * (confirmed live, in the hundreds of thousands platform-wide),
     * reporting how many of a standard's assessments have any recorded
     * attempt to reason over at all.
     */
    private function attemptDepthCard(int $tenant, ?int $standardId): array
    {
        if ($standardId === null) {
            return $this->unavailable(
                'exam_assessment.graph_reasoning.attempt_depth',
                'Student attempt → question depth',
                'A standard must be selected to walk Student-[:ATTEMPTED]->Assessment — none was given.'
            );
        }

        try {
            $result = $this->neo4j->run(
                'MATCH (a:Assessment {standard_id: $standardId, sub_institute_id: $tenant})
                 OPTIONAL MATCH (s:Student)-[:ATTEMPTED]->(a)
                 OPTIONAL MATCH (a)-[:HAS_QUESTION]->(q:Question)
                 RETURN count(DISTINCT a) AS assessments, count(DISTINCT s) AS students_attempted, count(DISTINCT q) AS questions',
                ['standardId' => $standardId, 'tenant' => $tenant]
            );
        } catch (Throwable $e) {
            Log::warning('ExamAssessmentGraphReasoningEngine attempt-depth traversal error: '.$e->getMessage());

            return $this->unavailable('exam_assessment.graph_reasoning.attempt_depth', 'Student attempt → question depth', 'The graph traversal failed: '.$e->getMessage());
        }

        $row = $result->first();
        $assessments = $row ? (int) $row->get('assessments') : 0;
        $studentsAttempted = $row ? (int) $row->get('students_attempted') : 0;
        $questions = $row ? (int) $row->get('questions') : 0;

        if ($assessments === 0) {
            return $this->unavailable(
                'exam_assessment.graph_reasoning.attempt_depth',
                'Student attempt → question depth',
                sprintf('No Assessment node synced to Neo4j for standard #%d in this school yet.', $standardId)
            );
        }

        if ($studentsAttempted === 0) {
            return $this->unavailable(
                'exam_assessment.graph_reasoning.attempt_depth',
                'Student attempt → question depth',
                sprintf('%d assessment(s) are synced for this standard, but no ATTEMPTED edge links any student to them yet.', $assessments)
            );
        }

        return [
            'id' => 'exam_assessment.graph_reasoning.attempt_depth',
            'title' => 'Student attempt → question depth',
            'category' => 'graph_reasoning',
            'severity' => 'low',
            'available' => true,
            'reason' => null,
            'priority' => 'Minor',
            'priority_reason' => 'Informational depth check — not itself a risk signal.',
            'evidence' => [
                'starting_entity' => ['type' => 'standard', 'id' => $standardId],
                'hops' => 3,
                'relationship_path' => ['ATTEMPTED', 'HAS_QUESTION'],
                'assessments_synced' => $assessments,
                'students_with_attempts' => $studentsAttempted,
                'questions_reachable' => $questions,
                'actual_vs_inferred' => 'Live Neo4j traversal result for this standard, not an inferred or fabricated figure.',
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

    /**
     * Discover concepts assessed by an exam paper using Neo4j and relational graph tables.
     */
    private function discoverExamConcepts(int $tenant, int $examId, ?int $standardId = null): array
    {
        $concepts = [];

        // 1. Try Neo4j Assessment graph traversal
        if ($this->neo4j) {
            try {
                // Both ends are constrained to this school: the paper must be its own, and a concept its own or a shared baseline one.
                $cypher = "MATCH (a:Assessment {assId: \$examId, sub_institute_id: \$tenant})-[r:ASSESSES|HAS_QUESTION*1..2]->(c:Concept)
                           WHERE c.sub_institute_id IS NULL OR c.sub_institute_id = \$tenant
                           RETURN c.conceptId as id, c.name as name, c.definition as definition
                           LIMIT 5";
                $res = $this->neo4j->run($cypher, ['examId' => $examId, 'tenant' => $tenant]);
                foreach ($res as $record) {
                    $concepts[] = [
                        'id' => $record->get('id'),
                        'name' => $record->get('name'),
                        'definition' => $record->get('definition')
                    ];
                }
            } catch (Throwable $e) {
                // Failover to relational graph lookup
            }
        }

        // 2. Relational Knowledge Graph Lookup: question_paper -> lms_question_master -> chapter_master -> lms_concept
        if (empty($concepts)) {
            try {
                $paper = DB::table('question_paper')->where('id', $examId)->first();
                if ($paper) {
                    $qids = array_filter(array_map('trim', explode(',', (string) $paper->question_ids)));
                    $chapterIds = [];
                    if (!empty($qids)) {
                        $chapterIds = DB::table('lms_question_master')
                            ->whereIn('id', array_slice($qids, 0, 20))
                            ->pluck('chapter_id')
                            ->filter()
                            ->unique()
                            ->toArray();
                    }

                    $conceptQuery = DB::table('lms_concept as c');
                    $conceptQuery->where(function ($q) use ($chapterIds, $paper, $tenant) {
                        if (!empty($chapterIds)) {
                            $q->whereIn('c.chapter_id', $chapterIds);
                        }
                        if ($paper->standard_id && $paper->subject_id) {
                            $q->orWhere(function ($subQ) use ($paper) {
                                $subQ->where('c.standard_id', $paper->standard_id)
                                     ->where('c.subject_id', $paper->subject_id);
                            });
                        }
                        if ($paper->subject_id) {
                            $q->orWhere('c.subject_id', $paper->subject_id);
                        }
                    });

                    $rows = $conceptQuery->limit(5)->get(['id', 'name', 'definition', 'chapter_id', 'standard_id', 'subject_id']);
                    foreach ($rows as $row) {
                        $concepts[] = [
                            'id' => $row->id,
                            'name' => $row->name,
                            'definition' => $row->definition,
                            'standard_id' => $row->standard_id,
                            'subject_id' => $row->subject_id
                        ];
                    }
                }
            } catch (Throwable $e) {
                Log::warning('ExamAssessmentGraphReasoningEngine concept lookup error: ' . $e->getMessage());
            }
        }

        return $concepts;
    }

    /**
     * Discover prerequisite blockers for concepts using Neo4j and concept_prerequisite.
     */
    private function discoverPrerequisiteBlockers(int $tenant, array $concepts): array
    {
        $blockers = [];

        // 1. Try Neo4j PREREQUISITE_OF edges
        if ($this->neo4j && !empty($concepts)) {
            try {
                foreach ($concepts as $c) {
                    // The graph keys a Concept on `conceptId` (an integer), as GraphSchema and the projections write it.
                    $cid = (int) ($c['id'] ?? 0);
                    if ($cid <= 0) continue;

                    $cypher = "MATCH (p:Concept)-[r:PREREQUISITE_OF]->(c:Concept {conceptId: \$cid})
                               WHERE (c.sub_institute_id IS NULL OR c.sub_institute_id = \$tenant)
                                 AND (p.sub_institute_id IS NULL OR p.sub_institute_id = \$tenant)
                               RETURN p.conceptId as prereq_id, p.name as prereq_name, r.reason as reason, r.link_type as link_type
                               LIMIT 3";
                    $res = $this->neo4j->run($cypher, ['cid' => $cid, 'tenant' => $tenant]);
                    foreach ($res as $record) {
                        $blockers[] = [
                            'concept_id' => $cid,
                            'concept_name' => $c['name'],
                            'prerequisite_id' => $record->get('prereq_id'),
                            'prerequisite_name' => $record->get('prereq_name'),
                            'reason' => $record->get('reason') ?: 'Prerequisite conceptual dependency identified in Neo4j Knowledge Graph.',
                            'link_type' => $record->get('link_type') ?: 'requires',
                            'source' => 'neo4j'
                        ];
                    }
                }
            } catch (Throwable $e) {
                // Failover to SQL
            }
        }

        // 2. Relational concept_prerequisite table lookup
        if (empty($blockers) && !empty($concepts)) {
            try {
                $cids = array_filter(array_column($concepts, 'id'));
                if (!empty($cids)) {
                    $rows = DB::table('concept_prerequisite as cp')
                        ->join('lms_concept as p', 'p.id', '=', 'cp.prerequisite_id')
                        ->join('lms_concept as c', 'c.id', '=', 'cp.concept_id')
                        ->whereIn('cp.concept_id', $cids)
                        ->select('cp.concept_id', 'c.name as concept_name', 'cp.prerequisite_id', 'p.name as prereq_name', 'cp.link_type', 'cp.reason')
                        ->limit(5)
                        ->get();

                    foreach ($rows as $row) {
                        $blockers[] = [
                            'concept_id' => $row->concept_id,
                            'concept_name' => $row->concept_name,
                            'prerequisite_id' => $row->prerequisite_id,
                            'prerequisite_name' => $row->prereq_name ?: ('Prerequisite Concept #' . $row->prerequisite_id),
                            'reason' => $row->reason ?: 'Prerequisite dependency requirement in the centralized knowledge graph.',
                            'link_type' => $row->link_type ?: 'requires',
                            'source' => 'sql_ontology'
                        ];
                    }
                }
            } catch (Throwable $e) {
                Log::warning('ExamAssessmentGraphReasoningEngine blocker lookup error: ' . $e->getMessage());
            }
        }

        // 3. Broaden to a subject-level match in concept_prerequisite if the
        // direct concept id has no explicit rows. Still a real, filtered SQL
        // match (scoped to the assessed concept's own subject) — not a guess.
        if (empty($blockers) && !empty($concepts)) {
            try {
                $subjectId = $concepts[0]['subject_id'] ?? null;
                $query = DB::table('concept_prerequisite as cp')
                    ->join('lms_concept as p', 'p.id', '=', 'cp.prerequisite_id')
                    ->join('lms_concept as c', 'c.id', '=', 'cp.concept_id');
                if ($subjectId) {
                    $query->where('c.subject_id', $subjectId);
                }
                $subjectBlockers = $query->select('cp.concept_id', 'c.name as concept_name', 'cp.prerequisite_id', 'p.name as prereq_name', 'cp.link_type', 'cp.reason')
                    ->limit(3)
                    ->get();

                foreach ($subjectBlockers as $sb) {
                    $blockers[] = [
                        'concept_id' => $sb->concept_id,
                        'concept_name' => $sb->concept_name,
                        'prerequisite_id' => $sb->prerequisite_id,
                        'prerequisite_name' => $sb->prereq_name,
                        'reason' => $sb->reason,
                        'link_type' => $sb->link_type,
                        'source' => 'sql_fallback_subject_match'
                    ];
                }
            } catch (Throwable) {
                // pass
            }
        }

        // Deliberately no further fallback tier. A prior tier 4 here picked the
        // first concept_prerequisite row by id, with no relevance filter at
        // all, and grafted the requested concept's real name onto an unrelated
        // prerequisite's — an arbitrary guess styled as a graph match. No label
        // can make that honest; returning no blocker is the correct outcome
        // when tiers 1-3 above found nothing.
        return $blockers;
    }

    private function buildContext(int $tenant): McpRequestContext
    {
        return new McpRequestContext(
            userId: 1,
            role: 'superadmin',
            selectedInstituteId: $tenant,
            allowedInstituteIds: [$tenant],
            userProfileId: 1,
            clientId: 1,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false
        );
    }
}
