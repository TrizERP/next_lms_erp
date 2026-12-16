<?php

namespace App\Domain\AI\Agents;

use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Recommendations\RecommendationDrafter;
use App\Domain\AI\Signals\SignalStore;
use App\Domain\Governance\GovernanceReport;
use App\Domain\Governance\Verb;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\Ontology\EntityResolver;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\ContextObject;
use App\Domain\SharedContext\Rejected;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use RuntimeException;

/**
 * Everything an agent is handed — and the reason agents cannot overreach.
 *
 * An agent never receives a database connection, a query builder, or the ability to
 * construct its own request context. It gets this object: a set of already-scoped
 * services plus its own manifest. Each write path here re-checks the manifest before
 * doing anything, so an agent that tries to recommend when it is only licensed to
 * explain is refused by its own context rather than by a reviewer noticing later.
 */
class AgentContext
{
    private array $toolCalls = [];

    private int $signalsDetected = 0;

    private int $evidenceCollected = 0;

    private int $casesOpened = 0;

    private int $recommendationsDrafted = 0;

    public function __construct(
        public readonly AgentManifest $manifest,
        public readonly McpRequestContext $scope,
        public readonly int $runId,
        public readonly array $input,
        private readonly EntityResolver $entities,
        private readonly GraphQueryService $graph,
        private readonly SignalStore $signals,
        private readonly EvidenceStore $evidence,
        private readonly CaseBuilder $cases,
        private readonly ExplanationBuilder $explanations,
        private readonly RecommendationDrafter $recommendations,
        private readonly ContextGraphResolver $contextGraph,
        // Additive (Shared Context Graph Phase 2 integration). Nullable with
        // a lazy container fallback in sharedContextFor() below, deliberately
        // -- not a hard constructor requirement -- so every pre-existing
        // `new AgentContext(...)` call site (ExistingAgentExecutor's
        // code-agent path, and the two DevPilot test files that construct
        // this class directly) keeps compiling and behaving unchanged
        // without having to be touched. Only AgentRunner is updated to pass
        // the real resolved contract explicitly, per this phase's own scope.
        private readonly ?ContextAssemblyContract $sharedContext = null,
    ) {
    }

    // ---- Reading -----------------------------------------------------------

    /**
     * Resolve records of an ontology entity. Refused for entities outside the
     * manifest, so an academic agent cannot browse payroll.
     */
    public function resolveEntity(string $entityKey, ?string $search = null, int $limit = 25): array
    {
        $this->assertEntity($entityKey);

        return $this->entities->resolve($entityKey, $this->scope, $search, $limit);
    }

    public function resolveOne(string $entityKey, int|string $id): ?array
    {
        $this->assertEntity($entityKey);

        return $this->entities->resolveOne($entityKey, $id, $this->scope);
    }

    /**
     * Walk a relationship. The graph layer applies the same tenant filter on every
     * hop, so traversal cannot be used to reach records a direct read would refuse.
     */
    public function neighbours(string $entityKey, int|string $id, string $relation, int $limit = 25): array
    {
        $this->assertEntity($entityKey);

        return array_map(
            fn ($node) => $node->toArray(),
            $this->graph->neighbours($entityKey, $id, $relation, $this->scope, $limit)
        );
    }

    public function evidenceFor(string $entityKey, int|string $id, ?string $kind = null, int $limit = 50): array
    {
        $this->assertEntity($entityKey);

        return $this->evidence->forSubject($entityKey, $id, $this->scope, $kind, $limit);
    }

    public function signalHistoryFor(string $entityKey, int|string $id, int $limit = 50): array
    {
        $this->assertEntity($entityKey);

        return $this->signals->historyFor($entityKey, $id, $this->scope, $limit);
    }

    /**
     * A subject's assembled context — identity, activities, KG relationships
     * and history — from whichever `ContextGraphResolver` grain answers this
     * entity key. The same gate as every other read here: an agent not
     * licensed to read this entity cannot read its context either.
     */
    public function contextFor(string $entityKey, int|string $id): array
    {
        $this->assertEntity($entityKey);

        return $this->contextGraph->forSubject($entityKey, $id, (int) $this->scope->selectedInstituteId);
    }

    /**
     * The shared Context Object for one subject, per
     * docs/context-graph/CONTEXT_LAYER_DESIGN.md §5/§8 and
     * SHARED_CONTEXT_CONTRACT_V1.md. Builds `$scope` from this
     * AgentContext's own already-resolved, already-verified
     * McpRequestContext -- never from agent input -- with `entity_type`/
     * `entity_id` from this method's own parameters.
     *
     * Pure addition: no existing agent is required to call this. Gated by
     * the same entity allow-list every other read here is gated by, so an
     * agent not licensed to read an entity cannot read its shared context
     * either.
     *
     * Fail-closed rule for callers (SHARED_CONTEXT_CONTRACT_V1.md §5):
     * `Rejected(unauthorized)`/`Rejected(ambiguous_scope)` must be treated as
     * an outright refusal -- never a silent fallback to a broader request.
     * Only `Rejected(not_found)` may fall through to whatever the caller's
     * own baseline (no-context) behavior already is. This method itself does
     * not enforce that (it cannot know a caller's baseline); the pilot
     * caller (AcademicRiskAgent) applies it at its own call site.
     */
    public function sharedContextFor(string $entityKey, int|string $id): ContextObject|Rejected
    {
        $this->assertEntity($entityKey);

        $sharedContext = $this->sharedContext ?? app(ContextAssemblyContract::class);

        return $sharedContext->assemble([
            'tenant_id' => (int) $this->scope->selectedInstituteId,
            'user_id' => (int) $this->scope->userId,
            'role' => $this->scope->role,
            'is_admin' => $this->scope->isAdmin,
            'is_student' => $this->scope->isStudent,
            'user_profile_id' => $this->scope->userProfileId,
            'client_id' => $this->scope->clientId,
            'entity_type' => $entityKey,
            'entity_id' => $id,
        ]);
    }

    // ---- Writing (each gated by the manifest) ------------------------------

    /**
     * @param  array<int, \App\Domain\AI\Signals\DetectedSignal>  $detected
     * @return array{signal_ids:array<int,int>, evidence_ids:array<int,int>}
     */
    public function recordSignals(array $detected): array
    {
        $this->assertVerb(Verb::Detect);

        $signalIds = [];
        $evidenceIds = [];

        foreach ($detected as $signal) {
            if (! $this->manifest->permitsSignal($signal->signalKey)) {
                throw new RuntimeException(sprintf(
                    'Agent "%s" is not licensed to raise the signal "%s".',
                    $this->manifest->key,
                    $signal->signalKey
                ));
            }

            $stored = $this->signals->store($signal, $this->scope, $this->runId);

            if ($stored['signal_id'] !== null) {
                $signalIds[] = $stored['signal_id'];
                $this->signalsDetected++;
            }

            $evidenceIds = array_merge($evidenceIds, $stored['evidence_ids']);
        }

        $evidenceIds = array_values(array_unique($evidenceIds));
        $this->evidenceCollected += count($evidenceIds);

        return ['signal_ids' => $signalIds, 'evidence_ids' => $evidenceIds];
    }

    /**
     * @param  array<int, \App\Domain\AI\Signals\DetectedSignal>  $signals
     */
    public function openCase(
        string $caseType,
        array $signals,
        array $signalIds,
        array $evidenceIds
    ): ?int {
        $this->assertVerb(Verb::Analyse);

        $caseId = $this->cases->buildFromSignals(
            $caseType,
            $signals,
            $signalIds,
            $evidenceIds,
            $this->scope,
            $this->runId
        );

        if ($caseId !== null) {
            $this->casesOpened++;
        }

        return $caseId;
    }

    public function addHypothesis(
        int $caseId,
        string $statement,
        ?string $rationale = null,
        array $supporting = [],
        array $contradicting = [],
        ?float $confidence = null
    ): ?int {
        $this->assertVerb(Verb::Analyse);

        return $this->cases->addHypothesis(
            $caseId,
            $statement,
            $this->scope,
            $rationale,
            $supporting,
            $contradicting,
            $confidence
        );
    }

    /**
     * @return array{id:int|null, governance:GovernanceReport, narrative:string}
     */
    public function explain(
        int $caseId,
        array $claims,
        string $audience = 'teacher',
        ?string $subjectEntityKey = null,
        int|string|null $subjectId = null,
        ?string $subjectLabel = null,
        bool $usedKnowledgeGraph = false
    ): array {
        $this->assertVerb(Verb::Explain);

        return $this->explanations->build(
            $caseId,
            $claims,
            $this->scope,
            $audience,
            $subjectEntityKey,
            $subjectId,
            $subjectLabel,
            null,
            $usedKnowledgeGraph
        );
    }

    /**
     * Draft a recommendation. Two gates apply before RecommendVerb even sees it: the
     * agent must be licensed to recommend, and any workflow it binds to must be one
     * this agent is authorised for.
     *
     * @return array{id:int|null, governance:GovernanceReport, status:string}
     */
    public function recommend(array $draft): array
    {
        $this->assertVerb(Verb::Recommend);

        $workflowKey = $draft['workflow_key'] ?? null;

        if ($workflowKey !== null && ! $this->manifest->permitsWorkflow($workflowKey)) {
            throw new RuntimeException(sprintf(
                'Agent "%s" is not authorised to bind recommendations to workflow "%s".',
                $this->manifest->key,
                $workflowKey
            ));
        }

        $result = $this->recommendations->draft(
            $draft,
            $this->scope,
            $this->manifest->authorizedWorkflowKeys,
            $this->runId
        );

        if ($result['id'] !== null) {
            // A repeated risk scan may reach the same conclusion. Keep one current
            // approval request instead of filling the teacher's queue with duplicates.
            if ($result['status'] === 'pending_approval') {
                $this->recommendations->supersedePrevious(
                    (string) ($draft['subject_entity_key'] ?? 'student'),
                    $draft['subject_id'] ?? 0,
                    (string) ($draft['action_type'] ?? 'unspecified'),
                    (int) $result['id'],
                    $this->scope
                );
            }

            $this->recommendationsDrafted++;
        }

        return $result;
    }

    // ---- Bookkeeping -------------------------------------------------------

    public function noteToolCall(string $tool, string $status, ?int $durationMs = null, ?string $note = null): void
    {
        if (! $this->manifest->permitsTool($tool)) {
            throw new RuntimeException(sprintf(
                'Agent "%s" is not licensed to use the tool "%s".',
                $this->manifest->key,
                $tool
            ));
        }

        $this->toolCalls[] = array_filter([
            'tool' => $tool,
            'status' => $status,
            'duration_ms' => $durationMs,
            'note' => $note,
            'at' => now()->toIso8601String(),
        ], fn ($value) => $value !== null);
    }

    public function counters(): array
    {
        return [
            'signals_detected' => $this->signalsDetected,
            'evidence_collected' => $this->evidenceCollected,
            'cases_opened' => $this->casesOpened,
            'recommendations_drafted' => $this->recommendationsDrafted,
        ];
    }

    public function toolCalls(): array
    {
        return $this->toolCalls;
    }

    // ---- Guards ------------------------------------------------------------

    private function assertVerb(Verb $verb): void
    {
        if (! $this->manifest->permitsVerb($verb)) {
            throw new RuntimeException(sprintf(
                'Agent "%s" is licensed up to "%s" and may not "%s".',
                $this->manifest->key,
                $this->manifest->maxVerb->value,
                $verb->value
            ));
        }
    }

    private function assertEntity(string $entityKey): void
    {
        if (! $this->manifest->permitsEntity($entityKey)) {
            throw new RuntimeException(sprintf(
                'Agent "%s" may not read the entity "%s".',
                $this->manifest->key,
                $entityKey
            ));
        }
    }
}
