<?php

namespace App\Domain\SharedContext;

/**
 * The shared integration contract, per docs/context-graph/CONTEXT_LAYER_DESIGN.md
 * §5. One logical shape, implemented independently per product (K-12 here,
 * hand-copied -- not shared via a package or network call -- to G2G/Enterprise
 * Brain) by wrapping each product's own existing context/decision services.
 *
 * Deviation from the design doc's literal signature, noted per this
 * initiative's own rule of adapting faithfully rather than guessing:
 * `historyFor()` in the design doc is `historyFor(decisionId): array`, with
 * no scope parameter. The real K-12 callee this wraps -- `DecisionGate::
 * historyFor(int $recommendationId, McpRequestContext $context)` -- requires
 * a tenant-scoped context to enforce `sub_institute_id` isolation; calling it
 * without one is not possible without either hard-coding a tenant (unsafe)
 * or re-deriving trust from inside this method (against this initiative's
 * own "never trust tenant/user from anywhere but the verified caller" rule).
 * `$scope` is added, optional and additive, carrying the same
 * already-verified `tenant_id`/`user_id`/`role` shape `assemble()` takes, so
 * existing callers of the documented one-argument shape still type-check,
 * and no cross-tenant read is possible by construction.
 */
interface ContextAssemblyContract
{
    /**
     * Assemble a bounded, authorized Context Object for one scope.
     *
     * @param  array{tenant_id?:int, user_id?:int, role?:string, is_admin?:int|bool,
     *     is_student?:bool, user_profile_id?:int|null, client_id?:int|null,
     *     entity_type?:string|null, entity_id?:int|string|null, task_id?:string|null}  $scope
     *     tenant_id/user_id/role/etc. MUST already be verified server-side by the
     *     caller (e.g. from the `pal_auth` request attribute) -- never raw request
     *     input. entity_type/entity_id/task_id name what the caller wants context
     *     about and are re-validated inside assemble(), never trusted blindly.
     * @param  array{intent_hint?:string|null, session_id?:string|null}  $hints
     *     Caller-supplied, descriptive only. Never used for authorization.
     */
    public function assemble(array $scope, array $hints = []): ContextObject|Rejected;

    /**
     * Thin pass-through to the product's own decision-trace history.
     *
     * @param  string  $decisionId  A recommendation id (ai_recommendations.id) in
     *     this product's own decision-trace table, as a string per the shared
     *     contract's cross-product id shape.
     * @param  array{tenant_id?:int, user_id?:int, role?:string}  $scope  Same
     *     already-verified shape as assemble()'s $scope. See class docblock.
     * @return array<int, array<string, mixed>> DecisionTrace rows, newest first.
     */
    public function historyFor(string $decisionId, array $scope = []): array;
}
