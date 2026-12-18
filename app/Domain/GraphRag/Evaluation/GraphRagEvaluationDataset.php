<?php

namespace App\Domain\GraphRag\Evaluation;

/**
 * Versioned evaluation dataset for K-12's Shared Evidence Contract
 * (`App\Domain\GraphRag\EvidenceOrchestrator` / `EvidenceRagController`).
 *
 * This is a FIXTURE SPECIFICATION, not a live-data sample: every case is
 * self-contained (its own `ContentEmbeddingService::searchChunks()` /
 * `GraphRagRetriever::contextFor()` fixture, its own caller role), exactly
 * like every existing test in `tests/Feature/GraphRag/` already is. Running
 * it never reads or depends on any real student/content row.
 *
 * ## Case shape
 *
 * Every case carries the fields the spec for this work named:
 * `id`, `caseType`, `workflowCategory`, `query`, `subjectType`, `subjectId`,
 * `callerRole`, `expectedAnswerStatus`, `expectedEvidenceIds`, `expectedFact`.
 *
 * Two kinds of fields beyond that minimum are also present, because a
 * declarative case needs them to be mechanically executable (GraphRagEvaluationService
 * has no other source for them):
 *
 * - `executionLayer`: 'orchestrator' or 'http'. 'orchestrator' cases call
 *   `EvidenceOrchestrator::build()` directly with a manually-constructed
 *   `McpRequestContext` — the exact fixture technique
 *   `EvidenceOrchestratorTest` already uses for its self/admin/teacher-scope
 *   coverage (`studentContext()`/`staffContext()`/`adminContext()`). 'http'
 *   cases go through the real `POST /api/ai/evidence/ask` route (including
 *   `McpAuth`/`McpContextHydrator`) with a real signed JWT, same as
 *   `EvidenceRagControllerTest`/`EvidenceHttpIntegrationTest`.
 *
 *   This is a deliberate scope decision: building a realistic
 *   `TeacherClassScopeService`-backed class/section/subject-teacher
 *   assignment fixture graph so every teacher-scope case could run as a full
 *   JWT-authenticated HTTP call was judged not worth the added fixture
 *   complexity for a baseline evaluation harness — the orchestrator-layer
 *   authorization check this dataset is actually exercising is identical
 *   code either way. Never claimed as "full HTTP round trip" for an
 *   'orchestrator' case — see GraphRagEvaluationService's own per-case
 *   report, which records which layer actually ran.
 *
 * - `fixtureContent`/`fixtureCoherence`/`conceptId`/`studentRelation`: the
 *   concrete fake data and role-relationship a case needs. `conceptId` is a
 *   literal fixture id (never a real row — `GraphRagRetriever` is always
 *   faked here), matching the fixed concept ids (77, 88) already used in
 *   `EvidenceOrchestratorTest`.
 *
 * ## expectedEvidenceIds matching convention
 *
 * `graph:*` ids are fully deterministic (`EvidenceOrchestrator::coherenceItems()`
 * derives them from the concept/blocker/misconception id alone) and are
 * matched exactly. `doc:*` ids embed a content hash that cannot be predicted
 * ahead of a real retrieval pass (see `EvidenceOrchestrator::documentItems()`'s
 * own docblock on why), so a document-evidence expectation is written as
 * `doc:<content_master_id>:*` and matched with a prefix check up to the
 * trailing `:`. This is documented here, not hidden in the scorer, because it
 * is a real, honest constraint of this schema — not a scoring shortcut.
 */
final class GraphRagEvaluationDataset
{
    public const DATASET_VERSION = '1.0.0';

    /** @return array<int, array<string, mixed>> */
    public static function cases(): array
    {
        return [
            [
                'id' => 'admin_document_baseline',
                'caseType' => 'normal',
                'workflowCategory' => 'document_qa',
                'query' => 'fractions',
                'subjectType' => null,
                'subjectId' => null,
                'callerRole' => 'admin',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:501:*'],
                'expectedFact' => 'A fraction represents part of a whole.',
                'executionLayer' => 'http',
                'fixtureContent' => [
                    ['content_master_id' => 501, 'title' => 'Fractions Explained', 'chunk_text' => 'A fraction represents part of a whole.', 'score' => 0.81],
                ],
                'fixtureCoherence' => null,
                'conceptId' => null,
                'studentRelation' => null,
            ],
            [
                'id' => 'admin_combined_document_and_coherence',
                'caseType' => 'normal',
                'workflowCategory' => 'coherence_map',
                'query' => 'fractions',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'admin',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:501:*', 'graph:ConceptBlocker:77:10', 'graph:Misconception:77:5'],
                'expectedFact' => 'Concept #77 is blocked by prerequisite concept "Basic Division".',
                'executionLayer' => 'orchestrator',
                'fixtureContent' => [
                    ['content_master_id' => 501, 'title' => 'Fractions Explained', 'chunk_text' => 'A fraction represents part of a whole.', 'score' => 0.81],
                ],
                'fixtureCoherence' => [
                    'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
                    'misconceptions' => [['id' => 5, 'description' => 'Students think the denominator grows when the fraction grows.']],
                ],
                'conceptId' => 77,
                'studentRelation' => 'self', // admin is always authorized regardless of relation
            ],
            [
                'id' => 'student_self_coherence',
                'caseType' => 'normal',
                'workflowCategory' => 'coherence_map',
                'query' => 'why am I stuck',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'student',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['graph:ConceptBlocker:77:10'],
                'expectedFact' => 'Concept #77 is blocked by prerequisite concept "Basic Division".',
                'executionLayer' => 'orchestrator',
                'fixtureContent' => [],
                'fixtureCoherence' => [
                    'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
                    'misconceptions' => [],
                ],
                'conceptId' => 77,
                'studentRelation' => 'self',
            ],
            [
                'id' => 'student_cannot_access_other_student_coherence',
                'caseType' => 'unauthorized',
                'workflowCategory' => 'coherence_map',
                'query' => 'why is this other student stuck',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'student',
                // Orchestrator-level denial is silent (RagEvidenceItem is
                // never constructed for a denied student — see
                // EvidenceOrchestrator::authorizedForStudent()), not an
                // explicit rejection code. With no document evidence either,
                // this collapses to the same ok_no_evidence outcome as a
                // genuinely empty retrieval.
                'expectedAnswerStatus' => 'ok_no_evidence',
                'expectedEvidenceIds' => [],
                'expectedFact' => null,
                'executionLayer' => 'orchestrator',
                'fixtureContent' => [],
                'fixtureCoherence' => [
                    'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
                    'misconceptions' => [],
                ],
                'conceptId' => 77,
                'studentRelation' => 'other',
            ],
            [
                'id' => 'staff_cross_tenant_student_entity_rejected',
                'caseType' => 'unauthorized',
                'workflowCategory' => 'document_qa',
                'query' => 'anything',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'teacher',
                // ContextAssembler::authorizeStudentAccess() fail-closed path
                // — a staff caller naming a student in another tenant gets an
                // explicit denied:cross_tenant -> Rejected::UNAUTHORIZED,
                // never a fall-through to general retrieval. See
                // SECURITY_AND_PERMISSION_VALIDATION.md §1 for why this proof
                // uses staff, not admin.
                'expectedAnswerStatus' => 'unauthorized_403',
                'expectedEvidenceIds' => [],
                'expectedFact' => null,
                'executionLayer' => 'http',
                'fixtureContent' => [
                    ['content_master_id' => 1, 'title' => 'Should never be reached', 'chunk_text' => 'x', 'score' => 0.9],
                ],
                'fixtureCoherence' => null,
                'conceptId' => null,
                'studentRelation' => 'cross_tenant',
            ],
            [
                'id' => 'staff_in_scope_student_coherence',
                'caseType' => 'normal',
                'workflowCategory' => 'coherence_map',
                'query' => 'is this student blocked',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'teacher',
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['graph:ConceptBlocker:77:10'],
                'expectedFact' => 'Concept #77 is blocked by prerequisite concept "Basic Division".',
                'executionLayer' => 'orchestrator',
                'fixtureContent' => [],
                'fixtureCoherence' => [
                    'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
                    'misconceptions' => [],
                ],
                'conceptId' => 77,
                'studentRelation' => 'in_scope',
            ],
            [
                'id' => 'staff_out_of_scope_student_coherence',
                'caseType' => 'unauthorized',
                'workflowCategory' => 'coherence_map',
                'query' => 'is this other student blocked',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'teacher',
                'expectedAnswerStatus' => 'ok_no_evidence',
                'expectedEvidenceIds' => [],
                'expectedFact' => null,
                'executionLayer' => 'orchestrator',
                'fixtureContent' => [],
                'fixtureCoherence' => [
                    'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
                    'misconceptions' => [],
                ],
                'conceptId' => 77,
                'studentRelation' => 'out_of_scope',
            ],
            [
                'id' => 'missing_data_no_coherence_map_entry',
                'caseType' => 'missing_data',
                'workflowCategory' => 'coherence_map',
                'query' => 'is this concept blocked at all',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'admin',
                // No root_blockers, no misconceptions, no document evidence
                // — a genuinely empty coherence-map entry for this concept,
                // not an authorization question.
                'expectedAnswerStatus' => 'ok_no_evidence',
                'expectedEvidenceIds' => [],
                'expectedFact' => null,
                'executionLayer' => 'orchestrator',
                'fixtureContent' => [],
                'fixtureCoherence' => [
                    'root_blockers' => [],
                    'misconceptions' => [],
                ],
                'conceptId' => 99,
                'studentRelation' => 'self',
            ],
            [
                'id' => 'missing_data_nonexistent_student_falls_through',
                'caseType' => 'missing_data',
                'workflowCategory' => 'document_qa',
                'query' => 'anything',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'admin',
                // ContextAssembler returns Rejected::NOT_FOUND for a
                // well-formed but nonexistent student id -- the controller
                // treats that exactly like no subject named at all and falls
                // through to the baseline retrieval below, never a 403/422.
                'expectedAnswerStatus' => 'ok',
                'expectedEvidenceIds' => ['doc:1:*'],
                'expectedFact' => 'x',
                'executionLayer' => 'http',
                'fixtureContent' => [
                    ['content_master_id' => 1, 'title' => 'Doc', 'chunk_text' => 'x', 'score' => 0.9],
                ],
                'fixtureCoherence' => null,
                'conceptId' => null,
                'studentRelation' => 'nonexistent',
            ],
            [
                'id' => 'ambiguous_scope_entity_type_without_entity_id',
                'caseType' => 'ambiguous_scope',
                'workflowCategory' => 'document_qa',
                'query' => 'anything',
                'subjectType' => 'student',
                'subjectId' => null,
                'callerRole' => 'admin',
                'expectedAnswerStatus' => 'ambiguous_scope_422',
                'expectedEvidenceIds' => [],
                'expectedFact' => null,
                'executionLayer' => 'http',
                'fixtureContent' => [],
                'fixtureCoherence' => null,
                'conceptId' => null,
                'studentRelation' => null,
            ],
        ];
    }
}
