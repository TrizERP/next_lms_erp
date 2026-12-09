# Intelligence API v1: mapping to what already exists

Phase 0 deliverable. It ties each `/v1` endpoint in [openapi.yaml](openapi.yaml) to the route, controller and
domain code that serves it today, and lists what the gateway has to add. Everything marked **verified** was
read in this repository on 2026-12-08. Anything marked **to confirm** is an assumption for Phase 1 to check.

The gateway is **Option A**: it lives inside this Laravel application as a new route file
`routes/intelligence_v1.php` and `app/Domain/Intelligence/`. It adds a layer in front of existing engines.
No existing `/api/ai/*` route changes behaviour, so nothing breaks while products migrate.

## 1. What a call goes through today

`routes/ai.php` (prefix `api/ai`, from `config('ai.route_prefix')`) wraps every route in three middleware, in
this order:

1. `McpAuth` decodes the user JWT and reads `id`, `sub_institute_id`, `is_admin`, `is_student`,
   `user_profile_id`, `client_id`. A token without a positive `id` is refused.
2. `McpRateLimit` allows 60 calls a minute per user, plus a school-wide 600 a minute and 20,000 a day
   (`config/mcp.php`). `AiCompletionController` adds its own hourly and daily caps.
3. `McpContextHydrator` builds a scoped `McpRequestContext` (institute, academic year, term, role). The
   institute may be requested with the `X-MCP-Institute-Id` header or `meta.institute_id`, and is accepted
   only if it is in the token's allowed list. Only `is_admin = 2` skips that check.

Controllers extend `AiController`, read the scope with `scope($request)` (never from the request body), and
answer `{ success, message, data, errors }`. The gateway keeps both rules.

## 2. Endpoint mapping

| `/v1` endpoint | Backed by (verified) | Gateway adds |
|---|---|---|
| `POST /recommend` | Per-module readers: `GET /fees/recommendation-intelligence`, `/pal/…`, `/exam-assessment/…`, `/curriculum-planning/…`, `/engagement/…`, and `*NextBestActionResolver` in `app/Domain/AI/Recommendations/`. Fees also has `GET /fees/recommendation-intelligence/next-action`. | A **module adapter registry** (`RecommendAdapterRegistry`): the envelope `module` selects the adapter, which calls the same `*NextBestActionResolver` the screen's controller calls and `RecommendationShaper` reshapes its output to `ResultData`. `input.subject` maps to the resolver's own subject (`topPickFor`); no subject means `topPickForTenant`. Only the resolvers are wrapped, not the controllers' other cards (cross-module, graph reasoning, predictive, agentic), so `syear` is accepted but not needed. **Live in Phase 2**, see §8. |
| `POST /generate` (`template`) | `POST /generate` → `GenerationController::generate`. Validates `template_key`, `purpose`, `variables`, `domain`, `subject_entity_key`, `subject_id`, `case_id`; resolves the policy; renders the template; the output has a review step (`/generated-outputs/{output}/review`). | `TemplateGenerator` calls the same `AiPolicyResolver` (operation `generate_answers`) and `GenerationService`, maps `subject` to `subject_entity_key` and `subject_id`, sets `domain` from the product, and returns `output_id` and `needs_review`. It adds no prompt, picks no model, and never passes an exception's or provider's text to the caller. **Live in Phase 3**, see §9. |
| `POST /generate` (`completion`) | `POST /complete` → `AiCompletionController::complete`. Module must be in `AiModuleRegistry::keys()`; at most 8 messages; `max_tokens` 16 to 8192; resolves providers through `AiModelClientFactory` with fallback; returns provider and model used. | Maps `messages`, `json`, `max_tokens` and `temperature` one to one. `input.capability` (default `generative_ai`) is the `AiModuleRegistry` key the factory takes as its module; the envelope `module` is passed as the factory's `productModuleKey`, so a module's own AI Stack model binding applies. Fills `model_used` from `lastUsed()`. **Live in Phase 1.** |
| `POST /graph/query` | `POST /knowledge-graph/query` → `OntologyController::query`. `TraversalSpec` takes `entity`, `id`, `path` (max 6), `relations` (max 6), `max_depth` (1 to 6), `limit` (max 200), `prefer_graph`. Tenant comes from the scope. Neighbouring helpers: `GET /knowledge-graph/relations/{entity}` and the graph browser routes. | Maps fields directly. Converts the traversal result to `sources` (`graph_node`, `graph_path`). `GraphQueryInput` leaves `prefer_graph` out on purpose: that is an engine choice, not a caller choice. |
| `POST /signals` | `GET /signals` → `CaseController::signals`: `signal_key`, `min_severity`, `limit` through the signal reader, scoped. Related: `/cases`, `/subjects/{entity}/{id}`. | Maps the filters. `SignalStore::open()` had no subject filter, so it gained two optional trailing parameters for one (Phase 4, section 10). |
| `POST /workflows` (`workflow_key`) | `POST /workflows/{workflow}/execute` → `WorkflowController::execute` → `engine->start(workflow, scope, input, meta)`. Rows in `workflow_runs`, integer run id, status read with `GET /workflow-runs/{run}`. `input`, `recommendation_id`, `case_id`, `subject_*` are accepted. | A job row that points at the run (see §4). |
| `POST /workflows` (`goal`) | `POST /orchestration/submit` → `OrchestrationController::submit`: validates the plan first, queues it, answers `202` with a ticket. Also `/orchestration/execute` (synchronous), `/orchestration/runs/{runReference}`, `/orchestration/queue`, `/orchestration/queue/{ticket}/cancel`, `/orchestration/runs/{ref}/resume`. | Always uses `submit`, so `/workflows` is asynchronous as the spec says. `product` is translated (§3). |
| `GET /jobs/{job_id}` | `GET /workflow-runs/{run}` and `GET /orchestration/runs/{runReference}` (status, steps, usage). | One status shape for both engines (`Job`). |
| `POST /jobs/{job_id}/cancel` | `POST /orchestration/queue/{ticket}/cancel`. The workflow engine had no cancel; `WorkflowEngine::cancel()` was added in Phase 4. | `409 conflict` for anything that has started or finished. |
| `POST /jobs/{job_id}/approval` | `POST /approvals/{approval}/resolve` → `WorkflowController::resolveApproval`; `GET /approvals/pending`. | Checks the approval belongs to the job and the caller holds the gate's role, then delegates. |
| `GET /models` | `GET /configuration/options` (modules, providers, models for the institute), `GET /configuration/compatibility?module=` (ranked providers for a module), `GET /modules/{module}/models` (module bindings). Credentials are in `ai_api_keys`, write-only, masked on read. | Flattens to `ModelInfo`. `capability` (an `AiModuleRegistry` key) selects the ranking; `recommended` = the first ready provider in it, the next ready ones as `fallbacks`. Readiness uses cached verdicts (`live` = false), so no provider is contacted. Never returns keys, key previews or key ids. `task_type` alone is resolved through `config('intelligence.task_capabilities')`; an unknown one is a 422 listing the known ones, and an explicit `capability` wins. **Live in Phase 1; task routing in Phase 3.** |

### Deliberately not in v1

- **Approval queue for stored recommendations** (`/recommendations/pending|approve|reject|defer`). Stays on
  `/api/ai/*`. A recommendation that needs approval is flagged `requires_approval: true` in the result.
- **Administration**: configuration, templates, policies, module guardrails, graph settings, reports. These
  are console features, not capabilities products call.
- **Streaming.** `POST /ask/stream` serves the chat panel and stays where it is. Streaming `/generate` is a
  v1.1 addition (`Accept: text/event-stream`) and does not change this contract.
- **Autonomous development and dev-pilot routes.** Internal.

## 3. Envelope translation

| Envelope field | Existing equivalent | Rule |
|---|---|---|
| `tenant_id` | `McpRequestContext::selectedInstituteId` (`sub_institute_id`) | For K-12 the value is the institute id. Compared to the token's allowed list. A value outside it is `403 tenant_mismatch`. Never used as the scope by itself. G2G and EB mapping is open (§6). |
| `product` | Orchestrator `product` enum `all, k12, people_competency, enterprise_brain, shared`; `ai_usage_events.product` (default `k12`); `GenerationRequest.domain` (default `k12`) | `k12` → `k12`, `g2g` → `people_competency`, `eb` → `enterprise_brain`. `all` and `shared` are never accepted from a caller. If a service token names a product, the body must match it (`product_mismatch`). Whether `domain` takes the same values is **to confirm**. |
| `module` | The calling PRODUCT module (`fees`, `pal`, `competency`): `ai_module_model_bindings`, `ai_audit_logs` `module.<module>.<op>`. **Not** `AiModuleRegistry`, whose keys are AI capabilities (`generative_ai`, `recruitment_ai`...) and which `ai_usage_events.ai_module` also holds. | Free-form key by pattern. Recorded in the new `ai_usage_events.product_module`. The AI capability is a separate input (`input.capability`, `capability` on `/models`). |
| `user_context` | `McpRequestContext` (`userId`, `role` of `student`, `admin` or `staff`, `isAdmin`, `isStudent`) | The role is taken from the token. A service token maps to engine role `staff` with `is_admin` 0 (the product has already authenticated its own end user). The body copy is informational, except that a product naming a user a student only makes the per-user quota stricter. Personal data is never logged. |
| `task_type` | Template purpose, agent key, workflow key | Drives routing and the quota class. Free-form key, validated by pattern. |
| `trace_id` | none | New. Generated if absent, echoed in the response and header, written to `ai_usage_events` and the audit log. |

Response: `success`, `message`, `data`, `errors` are the existing fields. The gateway adds `trace_id` (always)
and `code` (errors only). Existing clients can read the new responses without changes.

## 4. Jobs

There are two engines with two id spaces: `workflow_runs.id` (integer) and orchestration `run_reference` /
queue `ticket` (string). Clients must not see that.

- New table `intelligence_jobs`: `job_id` (opaque, random), `tenant_id` (`sub_institute_id`), `product`,
  `kind`, `engine` (`workflow` or `orchestration`), `engine_ref`, `status`, `idempotency_key` + body hash,
  `trace_id`, timestamps. Unique on `(tenant_id, product, idempotency_key)`.
- `GET /jobs/{id}` loads the row (tenant and product must match, otherwise `404`), asks the engine for live
  state through `engine_ref`, maps it to `Job`, and caches terminal states.
- Status mapping (confirmed in section 10): queued ticket → `queued`; started → `running`;
  paused on a human step → `awaiting_approval`; finished → `completed`; failed or rejected → `failed`;
  cancelled ticket → `cancelled`.
- Webhooks: a `intelligence_webhook_endpoints` table, one registered HTTPS URL per product and tenant, never a
  URL from a request (SSRF). Delivery is signed and at-least-once.
- `/generate` with `options.async` needs a queued job and a queue worker, which Phase 4 did not add. It still answers `422 validation_failed`.

## 5. Metering, quota and audit

**Verified:** `ai_usage_events` already has `product`, `ai_module`, `provider`, `model`, `source`,
`input_tokens`, `output_tokens`, `latency_ms`, `estimated_cost_usd`, `outcome`, `finish_reason`, `error`,
`related_type`, `related_id`, `user_id`, `sub_institute_id`, with indexes on `(sub_institute_id, created_at)`
and `(product, created_at)`. Its columns match G2G's `ai_usage_events` and EB's `hpbrain_ai_usage_events`, so
the three can be combined. It is referenced today by `UsageTrackingModelClient`, `FallbackChainModelClient`,
`GoalOrchestrator`, `OrchestrationUsageContext` and `OrchestrationMetrics` (which of them write and which
only read is **to confirm**).

**Phase 1 migration** (`2026_12_08_100000_add_gateway_columns_to_ai_usage_events.php`; additive, nullable columns, so existing writers keep working):

| Add | Why | Index |
|---|---|---|
| `endpoint` (string 32) | which `/v1` route | `(sub_institute_id, endpoint, created_at)` |
| `trace_id` (string 64) | follow one call end to end | `trace_id` |
| `job_id` (string 64) | tie usage to a job | `job_id` |
| `task_type` (string 64) | cost per task | none for now |
| `product_module` (string 64) | the calling product module. `ai_module` already means the AI capability and is left alone | none for now |

The tenant column is `sub_institute_id`, which already exists. The `/v1` `tenant_id` is stored there for K-12;
the G2G and EB equivalent is decided in §6.

Token counts and cost are mostly empty today because `UsageTrackingModelClient` cannot see them for every
call site. The gateway reads them where the client reports them and writes null otherwise. Filling the gaps
belongs to model management, not to the gateway.

**Quota:** keep `McpRateLimit` as is. The gateway adds a per-product and per-endpoint class on top (for
example, generation is limited more tightly than graph reads). Limits live in `config/intelligence.php`.
Rate-limited and quota-exceeded calls answer `429` with `Retry-After`.

**Audit:** every call writes an `ai_audit_logs` row with event type `intelligence.<endpoint>`, tenant, product,
module, `trace_id`, outcome and the calling identity. No prompt text, no personal data.

## 6. Open decisions for Phase 1

| # | Decision | Recommendation |
|---|---|---|
| 1 | **Service-token identity.** `McpAuth` rejects a token without a positive user `id`. | Create one service-account user per product and put its id in the service token, so audit rows have an actor. Do not relax `McpAuth`. **Applied in Phase 1:** the token carries `id`; `intelligence:issue-token --user-id` sets it. The service-account user rows themselves still have to be created. |
| 2 | **Service-token signing.** | A separate secret (`INTELLIGENCE_SERVICE_JWT_SECRET`) from the user-JWT secret, so a leaked browser-side secret cannot mint a product token. **Applied.** No secret means no service token is accepted. |
| 3 | **Service-token claims.** | `typ=service`, `product`, `tenants[]` (allowed ids), `client_id`, `exp`. It must never produce `is_admin = 2`, so a product can never select an arbitrary tenant. **Applied:** the engine role is `staff` (not `system`: nothing downstream knows that role), `is_admin` is always 0, and a test pins it. |
| 4 | **Tenant model for G2G and EB.** | Confirm what `tenant_id` is in hp_erp and the EB schema, and whether their `ai_usage_events` use `sub_institute_id` too. Needed before the G2G rollout. |
| 5 | **Job store.** | New `intelligence_jobs` table (above) over reusing engine tables directly, so the id space is ours and engines can change. |
| 6 | **Where `GET` reads tenant from.** | The token only. `GET` carries no envelope. **Applied:** a token that lists one tenant needs nothing; one that lists several names the tenant in an `X-Tenant-Id` header, which can only choose among the tenants the token allows. |
| 7 | **Streaming.** | Leave out of v1; add as v1.1. |
| 8 | **Webhook registration.** | Admin-only registration screen or seeded config per product; no self-service in v1. |

## 7. Phase 1 checklist (status)

1. Migration for the five `ai_usage_events` columns. **Done.** The `intelligence_jobs` table is **deferred to Phase 4**, when the first job-creating endpoint ships; adding it earlier would leave an unused table.
2. `routes/intelligence_v1.php` registered by `AiServiceProvider`, prefix `api/intelligence/v1`, behind `IntelligenceMeter`, `IntelligenceAuth` (user and service tokens), `IntelligenceQuota`, then the existing `McpRateLimit` and `McpContextHydrator`. **Done.**
3. Envelope validation as in `openapi.yaml` (`EnvelopeRules`); response writer that adds `trace_id` and `code` (`GatewayResponder`). **Done.**
4. `GET /models` and `POST /generate` (`completion`) first, as they only wrap existing calls and exercise auth,
   tenancy, quota and metering end to end. **Done.**
5. Contract tests. **Partly done:** `tests/Unit/Intelligence` (73 tests) covers envelope rules, tokens, tenant isolation, quota, metering, the middleware stack and the controllers' refusal paths. **Not done:** tests generated from `openapi.yaml`, and "a service token can never read another tenant's job", which needs jobs (Phase 4).

## 8. Phase 2: `POST /recommend`

Code: `app/Domain/Intelligence/Recommend/` (`RecommendAdapter`, `RecommendAdapterRegistry`, `RecommendInputRules`,
`RecommendRequest`, `RecommendationShaper`, five adapters) and `app/Http/Controllers/Intelligence/RecommendController.php`.
Route `intelligence.recommend`, behind the same five middleware as the other endpoints. Quota: `INTELLIGENCE_RECOMMEND_PER_MINUTE`
(default 60 per tenant, product and minute).

| Envelope `module` | Resolver (same one the screen uses) | `input.subject.entity` | `input.filters` |
|---|---|---|---|
| `fees` | `FeesNextBestActionResolver` | any entity key | none |
| `pal` | `PalNextBestActionResolver` | `student` | `standard_id`, `subject_id` (both give the real-time coherence-map fallback) |
| `exam_assessment` | `ExamAssessmentNextBestActionResolver` | `student` | none |
| `curriculum_planning` | `CurriculumPlanningNextBestActionResolver` | `curriculum` | none |
| `engagement` | `EngagementNextBestActionResolver` | `student` | none |

What the gateway does, and nothing more:

- Refuses (403) any call from a student account, whether the token, the hydrated scope or `user_context.role` says so.
- Refuses (422) an unknown module (listing the available ones), a `task_type` other than `next_best_action`,
  `options.async`, unknown `input` fields, a malformed subject or filter. All problems are reported together under `input.*`.
- Fails closed (500) if the engine scope is not the tenant the gateway authorised.
- Reshapes the pick: `id` is `recommendation:<id>` or `case:<id>` (the two tables share no id space), `action` is the title,
  `priority` is always 1, `kind`, `risk_level`, `status` and `subject` are added, `requires_approval` is false for a case.
  Nothing is ranked, worded or scored by the gateway; `model_used` is null.
- Never returns `workflow_key` or `workflow_payload`. `sources` are `record` references to `ai_evidence` rows with the
  evidence summary (200 characters) as label, left out when `options.include_sources` is false.
- Answers an empty result honestly (`available: false` and the resolver's reason, HTTP 200) rather than an error.
- Turns an unexpected engine failure into 502 `engine_unavailable`; the real exception goes to the log, never to the caller.

Found while reading the resolvers (not changed; they belong to the module screens):

1. **`FeesNextBestActionResolver` has no `domain` filter.** The PAL, exam, curriculum and engagement resolvers each add
   `where domain = ...`; the Fees one does not. So `module: fees` can return another module's governed recommendation (or an
   open case) for the same subject, and with no subject it returns the highest-ranked item in the whole school. This is
   what the Fees "next action" screen does today. Adding `where('domain', 'fees')` to its two queries would fix both the
   screen and the gateway; it changes what an existing screen shows, so it is for the owner of that screen to decide.
2. The resolvers return one pick, so `input.limit` cannot yet return a list.
3. The four non-Fees screens' controllers apply no role check that I found; the gateway's student refusal is stricter.

Tests: `tests/Unit/Intelligence/RecommendTest.php` (24 tests) runs the real resolvers against an in-memory SQLite database
built from the real `ai_*` migration: governance filter, tenant isolation, per-module domain separation, ranking left to the
resolver, student refusal, fail-closed scope, engine failure not leaked, every input rule.

Not covered: an authenticated call against the shared database, and adapters for G2G and Enterprise Brain modules (they need
decision 4).

## 9. Phase 3: template-mode `/generate` and routing by `task_type`

Code: `app/Domain/Intelligence/Generate/` (`TaskRouter`, `TemplateInputRules`, `TemplateRequest`, `TemplateGenerator`) and the
two controllers that use them (`GenerateController`, `ModelsController`). Task table: `config/intelligence.php`, `task_capabilities`.

### Routing by `task_type`

A task is routed by looking it up in a table of `task_type => AI capability`, and the capability is what the AI Providers console
already ranks providers for. So the gateway holds no provider or model preference: an administrator's ranking decides.

| task_type | capability |
|---|---|
| `generate_text`, `summarize`, `draft` | `generative_ai` |
| `analyse` | `analytics_ai` |
| `generate_questions` | `assessment_ai` |
| `author_content` | `content_generation` |
| `plan_lesson` | `lesson_planning` |
| `evaluate_homework` / `evaluate_assignment` | `homework_evaluation_ai` / `assignment_evaluation_ai` |
| `translate` | `translation_ai` |
| `screen_candidate` | `recruitment_ai` |
| `answer_from_sop` | `knowledge_sop` |
| `plan_agent_task` | `agent_reasoning` |

- `GET /models?task_type=...` ranks that capability; an unknown task answers 422 listing the known ones; an explicit `capability` wins.
  The response now says which capability it used (`data.capability`).
- `POST /generate` (completion): `input.capability`, else the task's capability, else `generative_ai`. **An unmapped task_type is not an
  error here**, because completion has always run under `generative_ai` and callers send free-form task types. A typo therefore runs
  under the default instead of failing; only `/models` is strict.
- Left out on purpose: image generation and embeddings (not chat calls), and `next_best_action` (`recommendation_ai` is rule-based today, no model call).
- A test checks that every mapped capability exists in `AiModuleRegistry` and none is a non-chat one, so the table cannot drift.

### Template mode

Order of checks, each refusing before the model is reached: input shape (422, `input.*`) → template exists for this tenant (422) → not an
image template (422) → required variables present (422, one error per variable) → school AI policy allows `generate_answers` (403,
the policy's own message) → `GenerationService::generate` (prompt safety, grounding, render, model call, output safety and format,
provenance rows).

How the service's outcomes are translated (the service puts exception and provider text into its failure `error` string, so the gateway
only trusts the messages the service itself designs):

| Service outcome | Gateway answer |
|---|---|
| Grounding refusal (`missing_grounding` in the report) | 422, one error per empty variable |
| Prompt-safety refusal (non-empty report) | 422 "could not be generated safely"; the findings quote the caller's text and are not echoed |
| Any other failure (model error, empty answer) | 502 `provider_unavailable`, generic message; the request id is logged |
| Succeeded but failed output safety or format | 502 `engine_unavailable`; the content is **never** returned |
| `AiConfigurationException` | 503 `engine_unavailable` with the administrator-facing message |
| `AiProviderException` 429 / other | 429 `quota_exceeded` / 502 `provider_unavailable`. (The service catches model-call exceptions itself, so in practice a provider 429 arrives as the "any other failure" row.) |
| Anything unexpected | 502, logged |

Found while reading the service (not changed):

1. `GenerationService` returns `$exception->getMessage()` as the failure `error`, and `GenerationController` shows it to the user. Provider
   text can reach a browser through `/api/ai/generate` today; the gateway does not repeat that.
2. `GenerationController` reads `scope_type`, `scope_id`, `class_id` and similar fields from `$validated`, which never contains them, so its
   policy check always runs without a scope. The gateway passes only the tenant and the academic year, which is the same effective check.
3. `output_id` is returned but recording the human review (`POST /api/ai/generated-outputs/{id}/review`) needs a user token and records that
   user as the reviewer. A product that calls with a service token has no safe way to do this: recording its service account as the reviewer would
   claim a person reviewed it. **Open decision 9:** add `POST /v1/generated-outputs/{output_id}/review` taking the human reviewer's id in the body
   and recording it in the audit row, or leave review inside each product. K-12 users with their own user tokens can already use the existing route.

Not done: `options.async` (needs the job store, Phase 4); `Idempotency-Key` is accepted and ignored until then, so a retried template call generates
(and is billed) twice; image templates; an authenticated call against the shared database.

Tests: `TemplateGenerateTest` (26 tests) with the generation service, template registry and policy resolver replaced by doubles, so it proves the
gateway's behaviour around them, not the service itself.

## 10. Phase 4: `/signals`, `/graph/query`, `/workflows` and jobs

Code: `app/Domain/Intelligence/Read/` (`ReadInputRules`, `SignalsQuery`), `app/Domain/Intelligence/Jobs/` (`JobService`, `JobStore`, `JobStatus`,
`JobPresenter`, `WorkflowStartRules`, `ApprovalDecisionRules`, `GoalEngine` + `OrchestrationGoalEngine`), `app/Domain/Intelligence/Gateway/`
(`StaffOnly`, `EngineScope`, `ResultData`), and the four controllers `SignalsController`, `GraphQueryController`, `WorkflowsController`,
`JobsController`. Migration: `2026_12_09_100000_create_intelligence_jobs_table.php`.

| Endpoint | Calls | Gateway adds |
|---|---|---|
| `POST /signals` | `SignalStore::open()` | staff-only; validated severity ladder; subject filter; has-more flag; drops the detector's `components` and `context` |
| `POST /graph/query` | `GraphQueryService::traverse()` | staff-only; named entity/id/path/relations only (no query text), engine's own depth and limit caps; hides store and edge keys |
| `POST /workflows` (`workflow_key`) | `WorkflowEngine::start()` | role and entry conditions are the engine's; job id; `Idempotency-Key` |
| `POST /workflows` (`goal`) | `WorkflowOrchestrator::plan()` then `OrchestrationQueue::submit()` | same steps as `OrchestrationController::submit`; caller cannot supply a task list; product mapped k12, g2g to `people_competency`, eb to `enterprise_brain` |
| `GET /jobs/{id}` | `WorkflowEngine::status()` or the queue entry | tenant + product check; fixed status vocabulary; fixed error sentences |
| `POST /jobs/{id}/cancel` | `WorkflowEngine::cancel()` (new) or `OrchestrationQueue::cancel()` | only not-yet-started work |
| `POST /jobs/{id}/approval` | `WorkflowEngine::resolveApproval()` | approval must belong to the job; role/assignee check; user tokens only |

### The job table

`intelligence_jobs` holds a pointer (`engine`, `engine_ref`) and the last status seen, never a result or any engine text (a test pins that there is no
such column). Live state is read from the engine on every `GET`. `job_id` is `job_` + 24 random hex characters; it is looked up by id AND tenant AND
product, so another school's job, another product's job and an id that never existed all answer the same `404`.

### Idempotency-Key

The row is **reserved before any engine is touched**, and `(tenant, product, idempotency_key)` is a unique index, so two requests racing on one key cannot
both start work: the database decides. Then:

| Situation | Answer |
|---|---|
| Same key, same request | the existing job, `202`, `Idempotent-Replay: true`; nothing started |
| Same key, different request | `409 conflict` (the request is hashed: module, task type, user, key or goal, subject, input, max agents; key order does not matter) |
| Same key, still being started (under 2 minutes) | `409`, try again shortly |
| Same key, start died (over 2 minutes, no engine reference) | the job, `failed`, code `start_interrupted` |
| Start refused (403 role, 422 unknown workflow or impossible goal) | the reservation is deleted, so the key is free once the request is fixed |
| Engine failed in an unexpected way | `502`; the key stays spent on a `failed` job, because the engine may already have opened a run |
| No key | never deduplicated |

### Status mapping (confirmed against the engines' code, replacing the "to confirm" note in §4)

`workflow_runs.status`: `pending` queued; `running` and `approved` running; `awaiting_approval`, `completed`, `cancelled` unchanged;
`failed`, `timed_out`, `rejected` failed (codes `workflow_failed`, `timed_out`, `approval_rejected`); anything unknown is `running`.
Orchestration queue: `queued`, `running`, `completed`, `failed`, `cancelled` unchanged (failed carries `orchestration_failed`).

### Approvals

`WorkflowEngine::resolveApproval()` checks only the tenant. The gateway adds: the approval row must be this job's run (`404` otherwise);
assigned to a person means that person only (even an administrator is refused); for a role, that role or an administrator
(`AdministratorCheck`); with neither, any staff user. A service token is always refused, because the decision is recorded as a person's
(`decided_by`). Repeating the same decision is a no-op; the opposite one or an expired approval is `409`.

### Found while reading (changed only where stated)

1. **`WorkflowEngine` had no way to cancel a run.** Added `cancel()` (additive): a conditional `UPDATE` that only closes a `pending` or
   `awaiting_approval` run, expires its pending approvals and skips its waiting step, and records the transition. A run that is mid-step is left alone
   and its current status is reported.
2. **The in-app approval list shows an approval with no assignee to every role** (`whereNull(assigned_to) OR ...`), and `resolveApproval` does not
   check role or assignee at all. The gateway is deliberately stricter than the screen; the screen is not changed.
3. **`SignalStore::open()` treats an unknown severity as "all severities".** Left as is; the gateway validates the ladder itself. It now accepts two
   optional trailing parameters (`subjectEntityKey`, `subjectId`); every existing caller is unchanged.
4. **`WorkflowEngine::start()` runs synchronously**, so `POST /workflows` for a named workflow does not return until the run has finished or parked.
   Fine for the short workflows seeded today; a long one would hold the HTTP request. A queue would fix it, and is the same worker `options.async` needs.
5. **Raw exception text is stored** in `workflow_runs.error_message` and `workflow_steps.error_message` (and in the run's `state`). The job mapper never
   reads those columns, and a test inserts a secret through a throwing step and checks it is absent from every response.
6. **Orchestration goals depend on the supervisor.** `ai:orchestrator-tick` (scheduler, `ai.orchestration.tick_enabled`) must be running, or a goal stays
   `queued` for ever. A goal that has been taken cannot be cancelled (the queue cannot stop it).
7. **`GraphQueryService` returns nothing for an entity with a client column when the scope has no `client_id`**, and a service token's `client_id` is
   optional. Issue graph tokens with `--client-id`.
8. **Signals and graph nodes are K-12 data.** A G2G or EB token whose `tenants[]` holds a K-12 institute id would read that institute's signals.
   This is open decision 4 (tenant model) again; it matters here more than for `/recommend`, which has no G2G or EB adapter.

### Not done

`options.async` on `/generate` (needs a queue worker); webhooks (`intelligence_webhook_endpoints`); `Idempotency-Key` on `/generate` (still ignored);
approvals by a service token (who the approver is stays open decision 9's sibling); an authenticated run against the shared database; the migration has
not been run anywhere.

Tests: `JobsTest` (40, real `WorkflowEngine`, real approval step handler and workflow tables), `SignalsAndGraphTest` (18, real `SignalStore`),
`JobInfrastructureTest` (8, real orchestration queue and run store), plus new cases in `GatewayMiddlewareTest`. 26 deliberate breakages of the code
(each approval, tenant, product, idempotency, student and status rule) were each caught by at least one test.
