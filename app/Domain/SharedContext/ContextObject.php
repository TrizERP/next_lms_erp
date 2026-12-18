<?php

namespace App\Domain\SharedContext;

/**
 * The K-12 shape of the shared Context Object, per
 * docs/context-graph/SHARED_CONTEXT_MODEL.md §2 and §8 (versioning).
 *
 * Readonly, assembled once per call by ContextAssembler, never persisted as
 * its own row (per the shared model's "Context Layer owns nothing durable of
 * its own" rule in §5 -- it is a view, backed by references, not a copy).
 *
 * Field groups mirror the shared model's own sections:
 *   - Identity & scope        (§2.1): tenantId, userId, sessionId, taskId,
 *                                     intentHint, role, roleCategory, module,
 *                                     authorizationScope
 *   - Provenance/entity       (§2.6): entityType, entityId
 *   - Knowledge context       (§2.4): knowledgeRefs, relevantConcepts,
 *                                     prerequisites, situation
 *   - Decision context        (§2.5): decisionId, decisionType, evidenceRefs,
 *                                     confidence, explanation
 *   - Temporal & governance   (§2.2, §2.6): traceId, assemblyTimestamp,
 *                                     accessControlResult
 *
 * `knowledgeRefs`/`evidenceRefs` are always references (entity key + id +
 * tenant), never copied subgraphs or row contents -- per §2.4's explicit
 * design decision and §6's "minimum necessary fields" rule.
 *
 * Knowledge-graph provenance (Phase 1 of the K-12 production-integration
 * follow-up gate): K-12 is Neo4j-only -- there is no SQL-projection fallback
 * here, unlike Enterprise Brain -- so in practice only `neo4j_live`,
 * `not_synced`, and `graph_unavailable` are ever produced; `sql_projection`
 * and `mixed` are implemented anyway for cross-product contract consistency
 * (G2G/EB may legitimately need them). Per entry in `knowledgeRefs`, the
 * caller gets `source` (one of `neo4j_live|sql_projection|not_synced|
 * graph_unavailable`) and `verified` (bool, true only when
 * `source === 'neo4j_live'`) -- never a single aggregate field pretending
 * every reference shares one provenance.
 *
 * `knowledgeGraphSource` (below) is the aggregate, advisory-only summary:
 *   - `null` when no knowledge-graph lookup was attempted at all (no entity
 *     scope was requested for this assembly -- the sparse-context case).
 *   - the single shared `source` value when every ref (if any) agrees.
 *   - `'mixed'` when the per-ref sources disagree. CRITICAL: `'mixed'` must
 *     NEVER be read as verified by a caller -- verification is only ever a
 *     per-ref fact (`knowledgeRefs[i].verified`), never implied by the
 *     aggregate. A caller that needs to know whether ITS data is verified
 *     must read the per-ref flag, not this field.
 *   - when a knowledge-graph lookup WAS attempted for the requested entity
 *     but produced no references at all (K-12's realistic case, since there
 *     is no SQL-projection fallback to populate a ref from), the aggregate
 *     carries WHY: `'not_synced'` for a clean read that genuinely found
 *     nothing yet, `'graph_unavailable'` for a caught exception (Neo4j
 *     unreachable, timeout, etc.) -- these two are never collapsed into one
 *     "empty" result; see ContextAssembler::knowledgeFromResult().
 */
final class ContextObject
{
    /** Shared schema version this object was assembled under. See §8. */
    public const SCHEMA_VERSION = 1;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $userId,
        public readonly ?string $sessionId,
        public readonly ?string $taskId,
        public readonly ?string $intentHint,
        public readonly string $role,
        public readonly ?string $roleCategory,
        public readonly ?string $module,
        public readonly array $authorizationScope,
        public readonly ?string $entityType,
        public readonly int|string|null $entityId,
        public readonly array $knowledgeRefs,
        public readonly ?string $knowledgeGraphSource,
        public readonly ?array $relevantConcepts,
        public readonly ?array $prerequisites,
        public readonly ?string $situation,
        public readonly ?string $decisionId,
        public readonly ?string $decisionType,
        public readonly array $evidenceRefs,
        public readonly ?float $confidence,
        public readonly ?string $explanation,
        public readonly string $traceId,
        public readonly string $assemblyTimestamp,
        public readonly string $accessControlResult,
        public readonly int $contextSchemaVersion = self::SCHEMA_VERSION,
        public readonly int $ttlSeconds = 300,
        public readonly bool $isDurable = false,
        public readonly ?string $expiresAt = null,
    ) {
    }

    public function isExpired(?\DateTimeImmutable $now = null): bool
    {
        if ($this->isDurable || $this->expiresAt === null) {
            return false;
        }

        $current = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expiry = new \DateTimeImmutable($this->expiresAt);

        return $current >= $expiry;
    }

    /**
     * Wire shape, snake_case to match this codebase's existing JSON
     * conventions (ContextGraphController et al.) and the field names as
     * named in SHARED_CONTEXT_MODEL.md §2.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'context_schema_version' => $this->contextSchemaVersion,
            'tenant_id' => $this->tenantId,
            'user_id' => $this->userId,
            'session_id' => $this->sessionId,
            'task_id' => $this->taskId,
            'intent_hint' => $this->intentHint,
            'role' => $this->role,
            'role_category' => $this->roleCategory,
            'module' => $this->module,
            'authorization_scope' => $this->authorizationScope,
            'entity_type' => $this->entityType,
            'entity_id' => $this->entityId,
            'knowledge_refs' => $this->knowledgeRefs,
            'knowledge_graph_source' => $this->knowledgeGraphSource,
            'relevant_concepts' => $this->relevantConcepts,
            'prerequisites' => $this->prerequisites,
            'situation' => $this->situation,
            'decision_id' => $this->decisionId,
            'decision_type' => $this->decisionType,
            'evidence_refs' => $this->evidenceRefs,
            'confidence' => $this->confidence,
            'explanation' => $this->explanation,
            'trace_id' => $this->traceId,
            'assembly_timestamp' => $this->assemblyTimestamp,
            'access_control_result' => $this->accessControlResult,
            'ttl_seconds' => $this->ttlSeconds,
            'is_durable' => $this->isDurable,
            'expires_at' => $this->expiresAt,
        ];
    }
}
