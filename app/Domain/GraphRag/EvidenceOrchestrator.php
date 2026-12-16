<?php

namespace App\Domain\GraphRag;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\Coherence\GraphRagRetriever;
use App\Services\PAL\ContentModel\ContentEmbeddingService;
use Illuminate\Support\Str;

/**
 * K-12's Evidence Orchestrator — wraps two existing, unmodified, pure-
 * retrieval services into the shared `RagEvidenceItem` contract, with an
 * honest authorization trail. ZERO NEW RETRIEVAL CODE: every fact this class
 * adds comes from calling `ContentEmbeddingService::searchChunks()` and
 * `App\Services\PAL\Coherence\GraphRagRetriever::contextFor()` exactly as
 * their own existing callers (`ContentKnowledgeAnswerer`,
 * `CoherenceMapController`) already do — never a new query, never a new
 * store.
 *
 * COHERENCE-MAP EVIDENCE CLOSES A REAL, DOCUMENTED GAP.
 * `GraphRagRetriever::contextFor(int $studentId, ...)` takes a bare student
 * id with no scope parameter at all — it cannot check whether the CALLER is
 * authorized to see that student's coherence map. Its only existing caller
 * (`CoherenceMapController::explain()`) gets that check for free only
 * because its route param happens to be named `{learnerId}`, which
 * `PalApiAuth::resolveTargetLearner()` keys on by convention. This
 * orchestrator has no such route-naming convention to rely on, so it
 * performs the self/admin/teacher-scope check itself, using the caller's
 * `McpRequestContext` (`isAdmin`/`isStudent`/`restrictedStudentIds`), before
 * ever calling `contextFor()` for a named student — fail closed (no
 * `McpRequestContext` at all, or a role this method does not recognise)
 * means the coherence-map evidence is skipped entirely, never retrieved.
 */
final class EvidenceOrchestrator
{
    private const PRODUCT_ID = 'k12';

    public function __construct(
        private readonly ContentEmbeddingService $content,
        private readonly GraphRagRetriever $graphRag,
        private readonly AiAuditLogger $auditLogger,
        private readonly EvidenceAccessGate $accessGate,
        private readonly EvidenceBudgetEnforcer $budgetEnforcer,
    ) {
    }

    /**
     * @param  array{studentId?: int, conceptId?: int, forStudent?: bool, role?: string, roleCategory?: string, module?: string}  $options
     */
    public function build(int $tenantId, int $callerId, string $query, array $options = [], ?McpRequestContext $context = null): RagEvidenceResult
    {
        $retrievalStartedAt = microtime(true);

        $forStudent = $options['forStudent'] ?? ($context?->isStudent ?? false);
        $items = $this->documentItems($tenantId, $query, $forStudent);

        if (isset($options['studentId'], $options['conceptId'])
            && is_numeric($options['studentId'])
            && is_numeric($options['conceptId'])
            && $this->authorizedForStudent($context, (int) $options['studentId'])
        ) {
            $items = [...$items, ...$this->coherenceItems($tenantId, (int) $options['studentId'], (int) $options['conceptId'])];
        }

        // Defensive only: the two sources above use disjoint evidenceId
        // namespaces ('doc:'/'graph:'), so no live overlap is expected — the
        // identity rule is still part of the contract, not an assumption
        // about the caller.
        $seen = [];
        $deduped = [];

        foreach ($items as $item) {
            $key = $item->identityKey();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $deduped[] = $item;
        }

        $items = $deduped;

        $accessResult = $this->accessGate->apply($items, $options['roleCategory'] ?? null);
        $items = $accessResult['items'];

        $budget = EvidenceBudget::fromConfig();
        $retrievalElapsedMs = (int) round((microtime(true) - $retrievalStartedAt) * 1000);
        $overRetrievalTime = $retrievalElapsedMs > $budget->maxRetrievalWallClockMs;

        $budgetOutcome = $this->budgetEnforcer->apply(
            $items,
            $budget,
            $overRetrievalTime ? $budget->degradedItems : $budget->maxItems,
            $overRetrievalTime ? ['retrieval_wall_clock_exceeded'] : [],
        );
        $items = $budgetOutcome->items;

        $conflicts = self::detectConflicts($items);
        $traceId = (string) Str::uuid();

        $requestContext = array_filter([
            'role' => $options['role'] ?? null,
            'role_category' => $options['roleCategory'] ?? null,
            'module' => $options['module'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);

        $this->auditLogger->record(AiAuditLogger::EVIDENCE_RETRIEVED, $context, [
            'actor_id' => $callerId,
            'sub_institute_id' => $tenantId,
            'related_type' => 'RagEvidenceResult',
            'payload' => array_filter([
                'trace_id' => $traceId,
                'query' => $query,
                'evidence_count' => count($items),
                'conflict_count' => count($conflicts),
                'retrieval_methods' => array_values(array_unique(array_map(
                    static fn (RagEvidenceItem $i): string => $i->retrievalMethod,
                    $items,
                ))),
                'request_context' => $requestContext === [] ? null : $requestContext,
                'access_denied' => $accessResult['deniedEvidenceIds'] === [] ? null : $accessResult['deniedEvidenceIds'],
            ], static fn ($v) => $v !== null),
        ]);

        if ($budgetOutcome->truncated) {
            $this->auditLogger->record(AiAuditLogger::EVIDENCE_TRUNCATED, $context, [
                'actor_id' => $callerId,
                'sub_institute_id' => $tenantId,
                'related_type' => 'RagEvidenceResult',
                'payload' => [
                    'trace_id' => $traceId,
                    'reasons' => $budgetOutcome->truncationReasons,
                    'dropped_evidence_ids' => $budgetOutcome->droppedEvidenceIds,
                    'original_item_count' => $budgetOutcome->originalItemCount,
                    'surviving_item_count' => count($items),
                    'estimated_tokens' => $budgetOutcome->estimatedTokens,
                ],
            ]);
        }

        return new RagEvidenceResult($items, $conflicts, $traceId, $budgetOutcome->truncated, $budgetOutcome->truncationReasons);
    }

    /**
     * Self/admin/teacher-scope check for a NAMED student — see this class's
     * own docblock for why `GraphRagRetriever` cannot do this itself. Fail
     * closed: no context, or a role this method does not recognise, denies.
     */
    private function authorizedForStudent(?McpRequestContext $context, int $studentId): bool
    {
        if ($context === null) {
            return false;
        }

        if ($context->isAdmin) {
            return true;
        }

        if ($context->isStudent) {
            return $context->userId === $studentId;
        }

        // Staff/teacher: only the student ids TeacherClassScopeService
        // already computed for this caller — an empty array means "reaches
        // nobody", not unrestricted; a null here (should not happen for a
        // non-admin, non-student role, but treated the same as empty) also
        // denies rather than guessing.
        return is_array($context->restrictedStudentIds) && in_array($studentId, $context->restrictedStudentIds, true);
    }

    /** @return array<int, RagEvidenceItem> */
    private function documentItems(int $tenantId, string $query, bool $forStudent): array
    {
        $result = $this->content->searchChunks($query, $tenantId, 10, $forStudent);

        if (! ($result['ok'] ?? false)) {
            return [];
        }

        $items = [];

        foreach ($result['matches'] ?? [] as $match) {
            $contentMasterId = (string) $match['content_master_id'];
            $chunkText = (string) $match['chunk_text'];
            $title = trim((string) ($match['title'] ?? ''));
            // No stable per-chunk id exists in this schema (the embedding
            // JSON column holds positional chunks with no row id of their
            // own) — a short content hash gives a stable, honest identity
            // within this one request/response round trip, never a claim
            // of a real stored chunk id.
            $chunkHash = substr(hash('sha256', $chunkText), 0, 12);

            $items[] = new RagEvidenceItem(
                evidenceId: 'doc:' . $contentMasterId . ':' . $chunkHash,
                evidenceType: 'document_chunk',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: 'content_master',
                sourceId: $contentMasterId,
                documentId: $contentMasterId,
                documentChunkId: null,
                evidenceContent: $title !== '' ? $title . '. ' . $chunkText : $chunkText,
                relevanceScore: (float) ($match['score'] ?? 0.0),
                retrievalMethod: 'semantic',
                provenanceMetadata: ['original_id' => $contentMasterId, 'original_type' => 'ContentMaster', 'title' => $title],
            );
        }

        return $items;
    }

    /** @return array<int, RagEvidenceItem> */
    private function coherenceItems(int $tenantId, int $studentId, int $conceptId): array
    {
        $context = $this->graphRag->contextFor($studentId, $conceptId, $tenantId);
        $items = [];

        foreach ($context['root_blockers'] ?? [] as $blocker) {
            $blockerId = (int) $blocker['id'];

            $content = sprintf(
                'Concept #%d is blocked by prerequisite concept "%s" (mastery %s, gate %s, depth %d).',
                $conceptId,
                (string) $blocker['name'],
                is_numeric($blocker['mastery'] ?? null) ? number_format((float) $blocker['mastery'], 2) : 'unknown',
                is_numeric($blocker['gate'] ?? null) ? number_format((float) $blocker['gate'], 2) : 'unknown',
                (int) ($blocker['depth'] ?? 0),
            );

            $items[] = new RagEvidenceItem(
                evidenceId: 'graph:ConceptBlocker:' . $conceptId . ':' . $blockerId,
                evidenceType: 'graph_fact',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: 'GraphRagRetriever::contextFor',
                sourceId: (string) $blockerId,
                graphNodeIds: [(string) $conceptId, (string) $blockerId],
                graphPath: [
                    'origin' => ['label' => 'Concept', 'id' => (string) $conceptId],
                    'steps' => [
                        ['step' => 0, 'label' => 'Concept', 'id' => (string) $conceptId, 'relationship' => null],
                        ['step' => 1, 'label' => 'Concept', 'id' => (string) $blockerId, 'relationship' => 'gates'],
                    ],
                ],
                evidenceContent: $content,
                relevanceScore: 1.0,
                retrievalMethod: 'graph_traversal',
                provenanceMetadata: ['original_id' => (string) $blockerId, 'original_type' => 'ConceptBlocker', 'concept_id' => $conceptId],
            );
        }

        foreach ($context['misconceptions'] ?? [] as $misconception) {
            $misconceptionId = (int) $misconception['id'];
            $description = trim((string) ($misconception['description'] ?? ''));

            if ($description === '') {
                continue;
            }

            $items[] = new RagEvidenceItem(
                evidenceId: 'graph:Misconception:' . $conceptId . ':' . $misconceptionId,
                evidenceType: 'graph_fact',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: 'GraphRagRetriever::contextFor',
                sourceId: (string) $misconceptionId,
                graphNodeIds: [(string) $conceptId, (string) $misconceptionId],
                evidenceContent: sprintf('Known misconception for concept #%d: %s', $conceptId, $description),
                relevanceScore: 1.0,
                retrievalMethod: 'graph_traversal',
                provenanceMetadata: ['original_id' => (string) $misconceptionId, 'original_type' => 'Misconception', 'concept_id' => $conceptId],
            );
        }

        return $items;
    }

    /**
     * Conservative conflict rule: a conflict requires the same subject
     * identity (provenanceMetadata['subject_key']), the same named dimension
     * (provenanceMetadata['dimension']), no legitimate temporal/version
     * explanation, and genuinely different values
     * (provenanceMetadata['value']). Neither retrieval source above
     * populates these tags today, so this cannot currently produce a live
     * conflict — it exists, and is directly unit-testable, for a future
     * retrieval path that genuinely can.
     *
     * @param  array<int, RagEvidenceItem>  $items
     * @return array<int, RagEvidenceConflict>
     */
    public static function detectConflicts(array $items): array
    {
        $bySubjectAndDimension = [];

        foreach ($items as $item) {
            $subjectKey = $item->provenanceMetadata['subject_key'] ?? null;
            $dimension = $item->provenanceMetadata['dimension'] ?? null;

            if (! is_string($subjectKey) || $subjectKey === '' || ! is_string($dimension) || $dimension === '') {
                continue;
            }

            $bySubjectAndDimension[$subjectKey . '|' . $dimension][] = $item;
        }

        $conflicts = [];

        foreach ($bySubjectAndDimension as $groupKey => $group) {
            if (count($group) < 2) {
                continue;
            }

            for ($i = 0; $i < count($group); $i++) {
                for ($j = $i + 1; $j < count($group); $j++) {
                    $a = $group[$i];
                    $b = $group[$j];

                    if (self::explainedByVersionOrTime($a, $b)) {
                        continue;
                    }

                    $valueA = $a->provenanceMetadata['value'] ?? null;
                    $valueB = $b->provenanceMetadata['value'] ?? null;

                    if ($valueA === $valueB) {
                        continue;
                    }

                    [$subjectKey, $dimension] = explode('|', $groupKey, 2);

                    $conflicts[] = new RagEvidenceConflict(
                        conflictId: (string) Str::uuid(),
                        subjectKey: $subjectKey,
                        conflictingEvidenceIds: [$a->evidenceId, $b->evidenceId],
                        conflictDimension: $dimension,
                        values: [$a->evidenceId => $valueA, $b->evidenceId => $valueB],
                        detectedBy: 'EvidenceOrchestrator::detectConflicts',
                    );
                }
            }
        }

        return $conflicts;
    }

    private static function explainedByVersionOrTime(RagEvidenceItem $a, RagEvidenceItem $b): bool
    {
        if ($a->sourceVersion !== null && $b->sourceVersion !== null && $a->sourceVersion !== $b->sourceVersion) {
            return true;
        }

        if ($a->sourceTimestamp !== null && $b->sourceTimestamp !== null && $a->sourceTimestamp !== $b->sourceTimestamp) {
            return true;
        }

        return false;
    }
}
