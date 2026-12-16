<?php

namespace App\Domain\SharedContext;

use App\Domain\AI\Decisions\DecisionGate;
use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\AI\Workspace\AiContextService;
use App\Domain\K12\TeacherClassScopeService;
use App\Http\Controllers\api\RoleWorkspaceApiController;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * K-12's implementation of ContextAssemblyContract.
 *
 * Per docs/context-graph/CONTEXT_LAYER_DESIGN.md §2/§8: a thin adapter, not a
 * new context-assembly engine. Everything that reads a table or a graph here
 * already existed before this class -- AiContextService (tenant/module/
 * capabilities), ContextGraphResolver (the 4-layer learner/staff/course/
 * assessment context graphs), TeacherClassScopeService (the one class-scope
 * check used everywhere else in PAL), DecisionGate (decision history). This
 * class resolves scope, re-checks authorization, calls them, and maps their
 * existing return shapes onto the shared ContextObject -- it does not add a
 * second way to read any of that data.
 *
 * Security note, load-bearing: `$scope['tenant_id']`/`$scope['user_id']` are
 * trusted as already-verified by the caller (the `pal_auth` request
 * attribute, hydrated by PalApiAuth). This class never re-derives them from
 * raw request input. Everything else in `$scope` (entity_type/entity_id/
 * task_id) is re-validated here, every call -- per §6's "enforcement point is
 * inside context assembly, not assumed from the caller" rule.
 *
 * CACHING GUARDRAIL (Phase 5 -- deferred, not implemented). If a cache is
 * ever added to this class: `authorizationScope`/`role`/`roleCategory` must
 * NEVER be cached -- always resolved fresh from the current request's
 * verified identity, even if knowledge/decision lookups are cached. That is
 * what keeps a revoked permission from ever surviving in a stale, reused
 * context.
 */
class ContextAssembler implements ContextAssemblyContract
{
    /**
     * Cap on how many knowledge/evidence references a single assembled
     * context may carry. Mirrors the bounded-payload principle
     * CONTEXT_LAYER_DESIGN.md §3 asks every adapter to apply (modeled on
     * K-12's own PageAiContext::LIMITS), not a value taken from that class.
     */
    private const REF_LIMIT = 50;

    public function __construct(
        private readonly AiContextService $aiContext,
        private readonly ContextGraphResolver $graphResolver,
        private readonly TeacherClassScopeService $classScope,
        private readonly DecisionGate $decisionGate,
        private readonly AiAuditLogger $audit,
    ) {
    }

    public function assemble(array $scope, array $hints = []): ContextObject|Rejected
    {
        $tenantId = (int) ($scope['tenant_id'] ?? 0);
        $userId = (int) ($scope['user_id'] ?? 0);

        if ($tenantId <= 0 || $userId <= 0) {
            // $scope is contractually already-verified identity; without a
            // usable tenant/user there is nothing legitimate to assemble.
            return new Rejected(Rejected::UNAUTHORIZED);
        }

        $roleCoarse = (string) ($scope['role'] ?? 'staff');
        $userProfileId = $this->toNullableInt($scope['user_profile_id'] ?? null);
        $clientId = $this->toNullableInt($scope['client_id'] ?? null);

        $entityType = isset($scope['entity_type']) && $scope['entity_type'] !== ''
            ? (string) $scope['entity_type']
            : null;
        $entityIdRaw = $scope['entity_id'] ?? null;
        $hasEntityType = $entityType !== null;
        $hasEntityId = $entityIdRaw !== null && $entityIdRaw !== '';

        if ($hasEntityType xor $hasEntityId) {
            return new Rejected(Rejected::AMBIGUOUS_SCOPE);
        }

        $entityId = null;

        if ($hasEntityType && $hasEntityId) {
            $entityId = is_numeric($entityIdRaw) ? (int) $entityIdRaw : null;

            if ($entityId === null || $entityId <= 0) {
                // Not a shape assemble() can resolve to anything -- same
                // "doesn't exist" bucket as a well-formed but absent id.
                return new Rejected(Rejected::NOT_FOUND);
            }
        }

        $knowledgeRefs = [];
        $knowledgeGraphSource = null;
        $relevantConcepts = null;
        $prerequisites = null;
        $situation = null;
        $accessControlResult = 'granted:no_entity_scope';

        if ($entityType !== null && $entityId !== null) {
            $decision = $entityType === 'student'
                ? $this->authorizeStudentAccess($tenantId, $userId, $roleCoarse, $entityId)
                : $this->authorizeNonStudentEntity($roleCoarse);

            if (! $decision['allowed']) {
                return new Rejected(
                    str_starts_with($decision['tag'], 'denied:unknown') ? Rejected::NOT_FOUND : Rejected::UNAUTHORIZED
                );
            }

            $accessControlResult = $decision['tag'];

            try {
                $result = $this->graphResolver->forSubject($entityType, $entityId, $tenantId);
            } catch (Throwable) {
                $result = ['available' => false];
            }

            if (! ($result['available'] ?? false)) {
                return new Rejected(Rejected::NOT_FOUND);
            }

            $knowledge = $this->knowledgeFromResult($result, $tenantId);
            $knowledgeRefs = $knowledge['refs'];
            $relevantConcepts = $knowledge['concepts'];
            $prerequisites = $knowledge['prerequisites'];
            $situation = $knowledge['situation'];
            // Aggregate, advisory-only summary of knowledgeRefs' own per-ref
            // `source` values -- see ContextObject's docblock for the full
            // rule. An entity WAS requested and authorized here, so an empty
            // ref list still carries a reason (not_synced/graph_unavailable),
            // never collapsing to the same null a sparse (no-entity) call
            // produces.
            $knowledgeGraphSource = $this->aggregateKnowledgeSource($knowledgeRefs, $knowledge['empty_reason']);
        }

        $nativeRole = $this->resolveNativeRole($roleCoarse, $userProfileId, $tenantId);
        $roleCategory = $this->normalizeRoleCategory($nativeRole);
        $mcpContext = $this->buildMcpContext($tenantId, $userId, $roleCoarse, $userProfileId, $clientId);

        [$module, $authorizationScope] = $this->resolveModuleAndCapabilities($mcpContext, $entityType, $entityId);

        $taskId = isset($scope['task_id']) && $scope['task_id'] !== '' ? (string) $scope['task_id'] : null;
        $decisionFields = $this->decisionFieldsFor($taskId, $tenantId, $mcpContext);

        $traceId = (string) Str::uuid();

        $context = new ContextObject(
            tenantId: $tenantId,
            userId: $userId,
            sessionId: $this->toNullableString($hints['session_id'] ?? null),
            taskId: $taskId,
            intentHint: $this->toNullableString($hints['intent_hint'] ?? null),
            role: $nativeRole,
            roleCategory: $roleCategory,
            module: $module,
            authorizationScope: $authorizationScope,
            entityType: $entityType,
            entityId: $entityId,
            knowledgeRefs: $knowledgeRefs,
            knowledgeGraphSource: $knowledgeGraphSource,
            relevantConcepts: $relevantConcepts,
            prerequisites: $prerequisites,
            situation: $situation,
            decisionId: $decisionFields['id'],
            decisionType: $decisionFields['type'],
            evidenceRefs: $decisionFields['evidence_refs'],
            confidence: $decisionFields['confidence'],
            explanation: $decisionFields['explanation'],
            traceId: $traceId,
            assemblyTimestamp: now()->toIso8601String(),
            accessControlResult: $accessControlResult,
        );

        $this->recordAssembled($mcpContext, $entityType, $entityId, $taskId, $traceId, $knowledgeRefs);

        return $context;
    }

    public function historyFor(string $decisionId, array $scope = []): array
    {
        if (! ctype_digit($decisionId)) {
            return [];
        }

        $tenantId = (int) ($scope['tenant_id'] ?? 0);

        if ($tenantId <= 0) {
            return [];
        }

        $roleCoarse = (string) ($scope['role'] ?? 'staff');
        $mcpContext = $this->buildMcpContext(
            $tenantId,
            (int) ($scope['user_id'] ?? 0),
            $roleCoarse,
            $this->toNullableInt($scope['user_profile_id'] ?? null),
            $this->toNullableInt($scope['client_id'] ?? null)
        );

        try {
            return $this->decisionGate->historyFor((int) $decisionId, $mcpContext);
        } catch (Throwable) {
            return [];
        }
    }

    // ------------------------------------------------------------ authorization

    /**
     * Mirrors PalApiAuth::authorizeLearner() -- the same self/teacher-scope
     * discipline already enforced for `{learnerId}`-shaped PAL routes. This
     * route's params are not named `learnerId`/`learner_id`/`sessionId`, so
     * PalApiAuth's own resolveTargetLearner() does not fire for it; this
     * method is what actually stands between a caller and another tenant's
     * (or another student's) record, matching ContextGraphController::show()'s
     * own self-check plus the class-scope check the middleware applies for
     * its own route.
     *
     * @return array{allowed: bool, tag: string}
     */
    private function authorizeStudentAccess(int $tenantId, int $userId, string $roleCoarse, int $studentId): array
    {
        if ($roleCoarse === 'admin') {
            return ['allowed' => true, 'tag' => 'granted:admin'];
        }

        if ($roleCoarse === 'student') {
            return $userId === $studentId
                ? ['allowed' => true, 'tag' => 'granted:self']
                : ['allowed' => false, 'tag' => 'denied:not_self'];
        }

        $targetTenant = $this->resolveStudentTenant($studentId);

        if ($targetTenant === null) {
            return ['allowed' => false, 'tag' => 'denied:unknown'];
        }

        if ($targetTenant !== $tenantId) {
            return ['allowed' => false, 'tag' => 'denied:cross_tenant'];
        }

        if (! $this->classScope->isStudentInTeacherScope($userId, $tenantId, $studentId)) {
            return ['allowed' => false, 'tag' => 'denied:out_of_class_scope'];
        }

        return ['allowed' => true, 'tag' => 'granted:teacher_scope'];
    }

    /**
     * Baseline check for every non-student entity grain ContextGraphResolver
     * knows about (teacher/staff/curriculum/assessment/question_paper).
     * Students are denied outright -- same rationale CourseContextController/
     * AssessmentContextController already apply ("class-roster/teacher tool,
     * not self-service"). Tenant scoping itself happens inside the resolved
     * service's own `build()` (it is given $tenantId and returns
     * available=false for anything outside it), not duplicated here.
     *
     * Deliberately NOT replicated here: the fine-grained subject-teacher
     * scope check (`isCourseInTeacherScope`) CourseContextController/
     * AssessmentContextController apply for their own dedicated endpoints.
     * This generic route does not have a (standard, subject) pair to check
     * it against for every entity grain, and narrowing it per-grain is a
     * bigger change than this gate's scope -- see the implementation report.
     *
     * @return array{allowed: bool, tag: string}
     */
    private function authorizeNonStudentEntity(string $roleCoarse): array
    {
        if ($roleCoarse === 'student') {
            return ['allowed' => false, 'tag' => 'denied:students_not_permitted'];
        }

        return [
            'allowed' => true,
            'tag' => $roleCoarse === 'admin' ? 'granted:admin' : 'granted:tenant_scope',
        ];
    }

    private function resolveStudentTenant(int $studentId): ?int
    {
        $sub = DB::table('tblstudent')->where('id', $studentId)->value('sub_institute_id');

        return ($sub !== null && $sub !== '') ? (int) $sub : null;
    }

    // ------------------------------------------------------------ knowledge context

    /**
     * References only -- never a copied subgraph, per SHARED_CONTEXT_MODEL.md
     * §2.4's explicit design decision. `$result` is whatever
     * ContextGraphResolver::forSubject() already returned (LearnerContextGraphService
     * shape when entity_type=student); nothing here re-reads Neo4j or SQL.
     *
     * Every ref produced here carries its own `source`/`verified` pair (Phase
     * 1 of the production-integration gate) -- the only path that currently
     * produces a non-empty ref list is a successful, available=true Neo4j
     * read, so every ref's `source` is `neo4j_live`/`verified=true`. When the
     * knowledge-graph layer is unavailable (no refs produced), `empty_reason`
     * carries WHY -- threaded from LearnerContextGraphService's own
     * `unavailable_reason` when present (entity_type=student), defaulting to
     * `not_synced` for the other entity grains, which have no knowledge-graph
     * layer wired into this read at all.
     *
     * @param  array<string, mixed>  $result
     * @return array{refs: array, concepts: array|null, prerequisites: array|null, situation: string|null, empty_reason: string}
     */
    private function knowledgeFromResult(array $result, int $tenantId): array
    {
        $knowledgeGraph = $result['knowledge_graph'] ?? null;

        if (! is_array($knowledgeGraph) || ! ($knowledgeGraph['available'] ?? false)) {
            $emptyReason = is_array($knowledgeGraph) ? (string) ($knowledgeGraph['unavailable_reason'] ?? 'not_synced') : 'not_synced';

            return ['refs' => [], 'concepts' => null, 'prerequisites' => null, 'situation' => null, 'empty_reason' => $emptyReason];
        }

        $nodes = array_slice($knowledgeGraph['nodes'] ?? [], 0, self::REF_LIMIT);
        $blockers = array_slice($knowledgeGraph['root_blockers'] ?? [], 0, self::REF_LIMIT);

        $refs = [];
        $concepts = [];

        foreach ($nodes as $node) {
            $id = $node['id'] ?? null;

            if ($id === null) {
                continue;
            }

            $refs[] = ['entity_type' => 'concept', 'id' => $id, 'tenant_id' => $tenantId, 'source' => 'neo4j_live', 'verified' => true];
            $concepts[] = ['id' => $id, 'name' => $node['name'] ?? null];
        }

        $prerequisites = [];

        foreach ($blockers as $blocker) {
            $id = $blocker['id'] ?? null;

            if ($id === null) {
                continue;
            }

            $refs[] = ['entity_type' => 'concept', 'id' => $id, 'tenant_id' => $tenantId, 'source' => 'neo4j_live', 'verified' => true];
            $prerequisites[] = ['id' => $id, 'name' => $blocker['name'] ?? null];
        }

        // A concept can appear as both a node and a root blocker -- de-dupe
        // the reference list, not the (separately meaningful) concept lists.
        $refs = array_values(array_unique($refs, SORT_REGULAR));

        $situation = $blockers !== []
            ? sprintf('%d root prerequisite blocker(s) detected', count($blockers))
            : null;

        return [
            'refs' => $refs,
            'concepts' => $concepts === [] ? null : $concepts,
            'prerequisites' => $prerequisites === [] ? null : $prerequisites,
            'situation' => $situation,
            // Refs were in fact produced (available=true implies at least one
            // node), so this is never consulted by aggregateKnowledgeSource()
            // in this branch -- present only so the return shape is uniform.
            'empty_reason' => 'not_synced',
        ];
    }

    /**
     * The aggregate, advisory-only `knowledge_graph_source` -- see
     * ContextObject's own docblock for the full rule. Never itself a signal
     * of verification: 'mixed' in particular must never be read as verified.
     *
     * @param  array<int, array{source?: string}>  $refs
     */
    private function aggregateKnowledgeSource(array $refs, string $emptyReason): ?string
    {
        if ($refs === []) {
            return $emptyReason;
        }

        $sources = array_values(array_unique(array_map(
            static fn (array $ref) => (string) ($ref['source'] ?? 'neo4j_live'),
            $refs
        )));

        return count($sources) === 1 ? $sources[0] : 'mixed';
    }

    // ------------------------------------------------------------ decision context

    /**
     * Populated only when `task_id` names a real, tenant-scoped recommendation
     * -- otherwise every field here stays null/empty, never fabricated.
     * `evidence_ids`/`confidence` are read straight off `ai_recommendations`
     * (already references, per that table's own schema); decision type and
     * explanation prefer the latest recorded decision
     * (DecisionGate::historyFor(), unchanged) and fall back to the
     * recommendation's own rationale when nothing has been decided yet.
     *
     * @return array{id: string|null, type: string|null, evidence_refs: array, confidence: float|null, explanation: string|null}
     */
    private function decisionFieldsFor(?string $taskId, int $tenantId, McpRequestContext $mcpContext): array
    {
        $empty = ['id' => null, 'type' => null, 'evidence_refs' => [], 'confidence' => null, 'explanation' => null];

        if ($taskId === null || ! ctype_digit($taskId) || ! Schema::hasTable('ai_recommendations')) {
            return $empty;
        }

        $recommendationId = (int) $taskId;

        $recommendation = DB::table('ai_recommendations')
            ->where('id', $recommendationId)
            ->where('sub_institute_id', $tenantId)
            ->first(['id', 'confidence', 'rationale', 'evidence_ids']);

        if ($recommendation === null) {
            return $empty;
        }

        $evidenceRefs = [];
        $evidenceIds = $recommendation->evidence_ids ? json_decode((string) $recommendation->evidence_ids, true) : null;

        if (is_array($evidenceIds)) {
            foreach (array_slice($evidenceIds, 0, self::REF_LIMIT) as $evidenceId) {
                if (is_numeric($evidenceId)) {
                    $evidenceRefs[] = ['entity_type' => 'ai_evidence', 'id' => (int) $evidenceId, 'tenant_id' => $tenantId];
                }
            }
        }

        $decisionType = null;
        $explanation = $recommendation->rationale !== null && $recommendation->rationale !== ''
            ? (string) $recommendation->rationale
            : null;

        try {
            $history = $this->decisionGate->historyFor($recommendationId, $mcpContext);
        } catch (Throwable) {
            $history = [];
        }

        if ($history !== []) {
            $latest = $history[0]; // historyFor() already orders decided_at desc
            $decisionType = $latest['decision'] ?? null;
            $explanation = $latest['reason'] ?? $explanation;
        }

        return [
            'id' => (string) $recommendationId,
            'type' => $decisionType,
            'evidence_refs' => $evidenceRefs,
            'confidence' => $recommendation->confidence !== null ? (float) $recommendation->confidence : null,
            'explanation' => $explanation,
        ];
    }

    // ------------------------------------------------------------ identity / role

    /**
     * `pal_auth`'s own `role` is coarse (student/admin/staff only -- see
     * PalApiAuth). Where a richer native role is resolvable (a profile name
     * via `tbluserprofilemaster`, run through the same
     * RoleWorkspaceApiController::roleKeyFor() every role-dashboard screen
     * already uses), it is preferred; any lookup failure falls back to the
     * coarse role rather than blocking assembly.
     */
    private function resolveNativeRole(string $roleCoarse, ?int $userProfileId, int $tenantId): string
    {
        if ($roleCoarse === 'student') {
            return 'student';
        }

        if ($userProfileId !== null) {
            try {
                // Defense-in-depth: $userProfileId is JWT-sourced, not
                // caller-controllable, so this predicate should never change
                // an existing outcome -- it simply closes off any lookup of a
                // profile id belonging to another tenant, consistent with
                // every other lookup in this class being tenant-scoped.
                $name = DB::table('tbluserprofilemaster')
                    ->where('id', $userProfileId)
                    ->where('sub_institute_id', $tenantId)
                    ->value('name');

                if (is_string($name) && $name !== '') {
                    return RoleWorkspaceApiController::roleKeyFor($name);
                }
            } catch (Throwable) {
                // Fall through -- a lookup failure must never block assembly.
            }
        }

        return $roleCoarse;
    }

    /**
     * student -> learner, teacher -> educator, admin|principal|assistant_admin
     * -> admin, everything else -> staff. Exactly the mapping this
     * initiative's spec names -- not derived generically, so a new
     * `role_dashboards` key added later defaults safely to "staff" rather
     * than silently becoming "admin".
     */
    private function normalizeRoleCategory(string $nativeRole): string
    {
        return match ($nativeRole) {
            'student' => 'learner',
            'teacher' => 'educator',
            'admin', 'principal', 'assistant_admin' => 'admin',
            default => 'staff',
        };
    }

    private function buildMcpContext(
        int $tenantId,
        int $userId,
        string $roleCoarse,
        ?int $userProfileId,
        ?int $clientId
    ): McpRequestContext {
        $restrictedStudentIds = null;

        if ($roleCoarse === 'staff') {
            try {
                $restrictedStudentIds = $this->classScope->allowedStudentIds($userId, $tenantId);
            } catch (Throwable) {
                $restrictedStudentIds = null;
            }
        }

        return new McpRequestContext(
            userId: $userId,
            role: $roleCoarse,
            selectedInstituteId: $tenantId,
            allowedInstituteIds: [$tenantId],
            userProfileId: $userProfileId,
            clientId: $clientId,
            academicYear: null,
            termId: null,
            isAdmin: $roleCoarse === 'admin',
            isStudent: $roleCoarse === 'student',
            restrictedStudentIds: $restrictedStudentIds,
        );
    }

    /**
     * @return array{0: string|null, 1: array<string, bool>}
     */
    private function resolveModuleAndCapabilities(McpRequestContext $mcpContext, ?string $entityType, ?int $entityId): array
    {
        try {
            $aiContext = $this->aiContext->resolve(
                '/api/pal/shared-context' . ($entityType !== null ? "/{$entityType}" : ''),
                $mcpContext,
                [
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'module' => 'pal',
                ]
            );

            return [$aiContext->moduleKey, $aiContext->capabilities];
        } catch (Throwable) {
            // AiContextService is enrichment here, not a hard dependency --
            // degrade to no module/no capabilities rather than fail assembly.
            return [null, []];
        }
    }

    private function recordAssembled(
        McpRequestContext $mcpContext,
        ?string $entityType,
        ?int $entityId,
        ?string $taskId,
        string $traceId,
        array $knowledgeRefs
    ): void {
        try {
            $this->audit->record(AiAuditLogger::CONTEXT_ASSEMBLED, $mcpContext, [
                'actor_type' => 'user',
                'subject_entity_key' => $entityType,
                'subject_id' => $entityId,
                'message' => 'Shared context assembled.',
                'payload' => [
                    'trace_id' => $traceId,
                    'has_entity' => $entityType !== null,
                    'has_task' => $taskId !== null,
                ],
                'knowledge_graph_used' => $knowledgeRefs !== [],
            ]);
        } catch (Throwable) {
            // AiAuditLogger::record() already never throws by its own design;
            // this is belt-and-suspenders so assembly can never fail on audit.
        }
    }

    private function toNullableInt(mixed $value): ?int
    {
        return ($value !== null && $value !== '') ? (int) $value : null;
    }

    private function toNullableString(mixed $value): ?string
    {
        return ($value !== null && $value !== '') ? (string) $value : null;
    }
}
