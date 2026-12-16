# Security and Permission Validation — K-12

## 1. The audit finding, and the real gap this initiative closed

Unlike G2G, K-12's `GraphRagRetriever::contextFor(int $studentId, ...)` had **no scope parameter at all** — it cannot check whether the caller is authorized to see the named student's coherence map. Its only pre-existing caller (`CoherenceMapController::explain()`) gets protection for free only because its route parameter happens to be named `{learnerId}`, which `PalApiAuth::resolveTargetLearner()` keys on by naming convention. `EvidenceOrchestrator` has no such route-naming convention to inherit, so it performs the check itself:

```php
private function authorizedForStudent(?McpRequestContext $context, int $studentId): bool
{
    if ($context === null) return false;                                    // fail closed
    if ($context->isAdmin) return true;
    if ($context->isStudent) return $context->userId === $studentId;         // self only
    return is_array($context->restrictedStudentIds)
        && in_array($studentId, $context->restrictedStudentIds, true);      // staff: TeacherClassScopeService's own list
}
```

This reuses `McpRequestContext::$restrictedStudentIds` — computed by the existing `TeacherClassScopeService::allowedStudentIds()`, the same class every other teacher-scope check in this codebase already calls. No new permission table, no new role concept.

**Deliberate asymmetry, found and preserved, not invented:** `ContextAssembler::authorizeStudentAccess()` (the pre-existing `SharedContext` authorization) grants **admin** access unconditionally at that step — a cross-tenant student only surfaces later, inside the graph resolver, as `not_found` rather than `unauthorized`. **Staff**, by contrast, gets an explicit `denied:cross_tenant` branch. This is why `EvidencePermissionEnforcementTest`-equivalent cross-tenant proof for this product (`EvidenceRagControllerTest::test_a_student_in_another_tenant_is_rejected_outright...`) authenticates as **staff**, not admin — using admin would have (correctly, per the existing design) fallen through to `not_found` instead of `403`.

## 2. Proof: unauthorized coherence-map evidence cannot reach the AI model

`tests/Feature/GraphRag/EvidenceOrchestratorTest.php` — real `McpRequestContext` objects, no fakes for the authorization check itself:

```
php vendor/bin/phpunit --filter EvidenceOrchestratorTest tests/Feature/GraphRag/EvidenceOrchestratorTest.php
```
```
✓ document and coherence evidence are combined for an authorized admin
✓ a student cannot retrieve coherence evidence for another student
✓ a student can retrieve their own coherence evidence
✓ staff is restricted to their own allowed student ids
✓ an empty restricted student ids list means reaches nobody
✓ with no context at all coherence evidence is never retrieved
✓ an evidence retrieved audit row is written
✓ a tiny item budget trims the result and flags truncation
✓ under the default budget nothing is truncated

Tests: 9 passed (29 assertions)
```

`test_a_student_cannot_retrieve_coherence_evidence_for_another_student` and `test_an_empty_restricted_student_ids_list_means_reaches_nobody` are the direct proof: both assert `$result->items === []` — the denied evidence is never constructed in the first place, so it cannot appear in `toPromptDocuments()`'s output. `test_with_no_context_at_all_coherence_evidence_is_never_retrieved` goes one step further, asserting `GraphRagRetriever::contextFor()` was called **zero** times — fail closed means never attempted, not merely filtered afterward.

`tests/Feature/GraphRag/EvidenceHttpIntegrationTest.php` extends this through the real HTTP → `AiModelClientFactory`/`GeminiClient` → (faked) provider round trip: `Http::assertSent()`/`Http::assertNothingSent()` confirm what was actually transmitted.

## 3. What is already protected upstream (reused, not re-implemented)

- `ContentEmbeddingService::searchChunks($forStudent: true)` already excludes staff-authored content from a student caller (checking `content_master.user_profile_name`) before a row ever reaches `EvidenceOrchestrator`.
- Tenant scoping: every query (`content_master.sub_institute_id`, `CoherenceMapRepository`'s own Cypher) is tenant-filtered.

## 4. What this explicitly does not claim

- **A general role-based ACL inside `EvidenceAccessGate`.** Ships with an empty `min_role_category` map, for the same reason as G2G: `ContentEmbeddingService`'s student/staff content split and the student-scope check above already cover the identifiable sensitivity; no further rule was invented.
- **Fine-grained, per-subject (standard/section) teacher scope for coherence evidence.** `TeacherClassScopeService::allowedStudentIds()` is tenant-wide union of homeroom + subject-teacher assignments, the same scope every other caller of that method already gets — not narrowed further here.
