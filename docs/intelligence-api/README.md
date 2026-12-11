# Intelligence API

One versioned front door to the central intelligence engines (recommendation, knowledge graph, AI providers
and model management, agent orchestration) for K-12, G2G and EB. Products call it; they do not call the
engines or a model provider directly.

**Status:** Phases 1 to 5 are built (phase 5 is the TypeScript and PHP clients, see "SDKs (Phase 5)" below; the rest is the gateway: skeleton, auth, tenancy, quota and metering; `/recommend`; template-mode
`/generate` and routing by `task_type`; `/signals`, `/graph/query`, `/workflows` and jobs). Every endpoint in the contract is
live except two features inside them: `options.async` on `/generate` and webhooks. Live endpoints: `POST /generate`
(`completion` and `template` modes), `GET /models`, `POST /recommend` (modules `fees`, `pal`, `exam_assessment`,
`curriculum_planning`, `engagement`), `POST /signals`, `POST /graph/query`, `POST /workflows`, `GET /jobs/{job_id}`,
`POST /jobs/{job_id}/cancel` and `POST /jobs/{job_id}/approval`. **Nothing here has run against the shared database**: the
tests use an in-memory database, and the `intelligence_jobs` migration has not been run (see the Phase 4 limits below).

| File | What it is |
|---|---|
| [openapi.yaml](openapi.yaml) | The contract: `/v1` endpoints, request and response envelopes, jobs, errors, webhook. The source of truth for the SDKs and contract tests. |
| [mapping.md](mapping.md) | How each endpoint maps to the routes, controllers and tables that exist today, what the gateway adds, and the open decisions. |

## Shape in one minute

```
Product (K-12 / G2G / EB)
   │  SDK: intelligence.recommend(...)
   ▼
/api/intelligence/v1/*        routes/intelligence_v1.php  (new)
   │  IntelligenceAuth → tenant scope → quota → metering → audit
   ▼
Adapters (app/Domain/Intelligence/…)        thin, no business logic
   ▼
Existing engines  (Recommendations, Signals, Orchestration, Generation, Governor, Knowledge graph)
```

- Endpoints: `POST /recommend`, `/generate`, `/graph/query`, `/signals`, `/workflows`; `GET /models`;
  `GET /jobs/{id}`, `POST /jobs/{id}/cancel`, `POST /jobs/{id}/approval`.
- Every `POST` carries `tenant_id`, `product`, `module`, `user_context`, `task_type`, `trace_id` and an `input`.
- Tenant scope comes from the token. `tenant_id` in the body is only checked against it.
- Quick calls return `200`; long work returns `202` and a `job_id`.
- Responses use the existing `{ success, message, data, errors }` envelope plus `trace_id`.

## Not in v1

Streaming generation (planned for v1.1), the stored-recommendation approval queue, and all administration
(configuration, templates, policies, reports). They stay on `/api/ai/*`. Details in `mapping.md` §2.

## Rules the build must keep

- The gateway adds no business logic and no prompts. They stay in the engines.
- No existing `/api/ai/*` route changes behaviour while products migrate.
- No credential is returned, and no stack trace or raw provider message.
- Frontend code resolves the base URL from configuration (`NEXT_PUBLIC_APP_ENV`); nothing is hardcoded.
- The tenant never comes from request input alone.
- A product service token can never select a tenant outside its own list, and is never super-admin.

## Turning it on (one-time, per environment)

1. **Migration.** Run only this one. Never a bare `php artisan migrate` on the shared estate.

   ```
   php artisan migrate --path=database/migrations/2026_12_08_100000_add_gateway_columns_to_ai_usage_events.php
   ```

   Until it has run, the gateway still answers, but its usage rows fail to write (logged as warnings, never
   shown to the caller).
2. **Secret.** Set `INTELLIGENCE_SERVICE_JWT_SECRET` to a long random value that is used nowhere else. With it
   unset, product service tokens are refused and only user tokens work.
3. **Service accounts.** Create one user per product (G2G, EB, and K-12 if it will call server to server) to
   be the actor in audit rows, and note its id.
4. **Issue a token** for a product, listing exactly the tenants it may act for:

   ```
   php artisan intelligence:issue-token g2g --user-id=<service account id> --tenants=41,42 --ttl-days=30
   ```

   It is printed once and not stored. Give it to the product's backend over a secure channel; never to a
   frontend. Tokens cannot outlive `INTELLIGENCE_SERVICE_JWT_MAX_TTL` (default 7 days) even if signed, so
   rotation is a scheduled job, not an emergency. There is no revocation list yet: to cut a token off before
   it expires, rotate the secret (which ends every service token at once).
5. **Call it.**

   ```
   curl -X POST "$BACKEND/api/intelligence/v1/generate" \
     -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"tenant_id":"41","product":"g2g","module":"competency",
          "user_context":{"user_id":"emp-5521","role":"staff"},
          "task_type":"generate_text",
          "input":{"mode":"completion","messages":[{"role":"user","content":"Summarise this gap in two lines."}]}}'
   ```

   A recommendation call (no model is involved, so it spends no provider quota):

   ```
   curl -X POST "$BACKEND/api/intelligence/v1/recommend" \
     -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"tenant_id":"41","product":"k12","module":"fees",
          "user_context":{"user_id":"1207","role":"staff"},
          "task_type":"next_best_action",
          "input":{"subject":{"entity":"student","id":"88231"}}}'
   ```

Switch it off without a deploy with `INTELLIGENCE_API_ENABLED=false`. Quotas are in `config/intelligence.php`.

## Known limits in Phase 4 (`/signals`, `/graph/query`, `/workflows`, jobs)

- **The job table has to be created first**, on its own, never with a bare `php artisan migrate` on the shared estate:
  `php artisan migrate --path=database/migrations/2026_12_09_100000_create_intelligence_jobs_table.php`.
  Without it `POST /workflows` fails with a `500`. It has not been run anywhere yet.
- `POST /workflows` with a `workflow_key` does not return until the run has finished or reached an approval gate, so a long workflow holds the
  request. A `goal` is only queued; it starts when the orchestrator supervisor runs (`ai:orchestrator-tick`, scheduler setting
  `ai.orchestration.tick_enabled`). If that is off, goals stay `queued`.
- Cancel only works on work that has not started: a workflow parked on an approval, or a goal still in the queue. A running one answers `409`.
- Approvals can only be decided with a **user** token, never a product service token (the decision is recorded as a person's). A product that wants
  its own users to approve needs them to be K-12 users, or a decision on who the approver is (see `mapping.md` section 10).
- `/signals`, `/graph/query`, `/workflows` and jobs are refused to student accounts. `/graph/query` returns nothing for entities that are
  scoped by client unless the token was issued with a `client_id`.
- Signals and graph records are K-12 data. Until open decision 4 (the G2G and EB tenant model) is settled, do not issue a G2G or EB token that
  lists a K-12 institute id for these endpoints.
- `Idempotency-Key` is honoured by `POST /workflows` only. `POST /generate` still ignores it. `options.async` on `/generate` and webhooks are not built.
- A call example, start a workflow and poll it:

  ```
  curl -X POST "$BACKEND/api/intelligence/v1/workflows" \
    -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -H "Idempotency-Key: intervene-88231-2026-12" \
    -d '{"tenant_id":"41","product":"k12","module":"academic",
         "user_context":{"user_id":"1207","role":"staff"},
         "task_type":"start_intervention",
         "input":{"workflow_key":"academic_intervention","subject":{"entity":"student","id":"88231"}}}'
  # 202 {"data":{"job_id":"job_...","status":"awaiting_approval", ...}}
  curl "$BACKEND/api/intelligence/v1/jobs/job_..." -H "Authorization: Bearer $TOKEN"
  ```

## Known limits in Phase 3 (template `/generate`, `task_type` routing)

- Template mode needs a template that exists for the tenant (the seeded ones I found are all `k12.*`, screen-specific, with the page's data
  passed as `variables`). G2G and EB have no templates of their own yet, so for them template mode answers 422 "no published template".
- Image templates answer 422. `options.async` answers 422. `Idempotency-Key` is accepted and ignored on `/generate` (only `/workflows`
  honours it, Phase 4), so a retried template call generates, and is billed, twice.
- A generation that fails the output safety or format checks is a 502 and its content is never returned. The row is still written by the
  generation service, so an administrator can see it.
- `output_id` and `needs_review` are returned, but recording the human review is not part of the API yet (open decision 9 in `mapping.md`).
- In completion mode an unmapped `task_type` runs under `generative_ai` instead of failing (`GET /models` is strict). Known tasks are in
  `config/intelligence.php` under `task_capabilities`.
- A call example, template mode:

  ```
  curl -X POST "$BACKEND/api/intelligence/v1/generate" \
    -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
    -d '{"tenant_id":"41","product":"k12","module":"exam_assessment",
         "user_context":{"user_id":"1207","role":"staff"},
         "task_type":"generate_text",
         "input":{"mode":"template","template_key":"k12.exam_assessment.summary",
                  "purpose":"Summary of online exams",
                  "variables":{"page_title":"Online exams","records":"8B Fractions test: 31 attempts, average 72%"}}}'
  ```

## Known limits in Phase 2 (`/recommend`)

- It answers **one** pick per call: the module resolvers rank a single best next action. `input.limit` is
  validated (1 to 50) but cannot return more than one until a resolver can rank a list.
- Only `task_type: next_best_action`. Any other value answers 422.
- Only the five K-12 modules above have adapters. `competency` (G2G) or an Enterprise Brain module answers 422 with
  the list of available modules, until those products get adapters of their own.
- Student accounts are refused (403) for every module, and so is a call whose `user_context.role` is `student`.
  This is the rule the Fees screen already applies, applied to all five here; the other four screens' own
  controllers apply no role check that I found, so the gateway is stricter than they are.
- The Fees resolver does not filter by `domain`: with `module: fees` the pick can be a governed recommendation or
  open case from another domain for the same subject (or, with no subject, anywhere in the school). That is what the
  Fees screen shows today, and the gateway returns it unchanged. See `mapping.md` §8.
- An internal `workflow_key` is never returned. `sources` carry the evidence summary text (cut to 200 characters),
  the same text the module screen shows to staff.

## Known limits in Phase 1

- A call refused before the tenant is settled (bad token, tenant outside the token, malformed envelope) is
  answered correctly but is **not** written to the usage or audit tables: it has no tenant to attribute a row
  to, and recording it would let an unauthenticated caller fill the table. Server logs and the rate limiter see it.
- `ai_usage_events` token counts and cost stay empty for model calls, because the model-client interface does not
  expose them (a limit that was already there; see `UsageTrackingModelClient`).
- A model call can already produce two usage rows (one from the fallback chain, one from the usage wrapper).
  That is existing behaviour; the gateway stamps both with the trace id and does not change it.
- `/generate` serves `completion` and `template` modes (see Phase 3). `options.async` answers 422.
- The gateway cannot yet be reached end to end in an automated test against a real database: the suite uses an
  in-memory SQLite database and the real middleware stack, with the engine controllers' refusal paths tested but
  the provider call itself not. That call is `/api/ai/complete`'s own code path.

## Checking the spec

The contract is plain OpenAPI 3.1. Lint it with any OpenAPI 3.1 linter in CI (for example Redocly or
Spectral). Phase 0 was checked locally for YAML syntax, that every `$ref` resolves, that operation ids are
unique, and that no schema is unused. It has **not** yet been through a full OpenAPI 3.1 linter.

## SDKs (Phase 5)

Products call the gateway through a client, not through hand-built HTTP. Both clients take the base URL from configuration
(there is no default), refuse an origin outside their allow list before sending the token, build the envelope and trace id,
and turn every failure into one exception with the gateway's `code`, a safe message, the `trace_id`, and `retryable`.

| Client | Where | For |
|---|---|---|
| TypeScript | `packages/intelligence-client` in the Next.js repo (`@shared/intelligence-client`; the K-12 app wires it in `lib/intelligence/gateway.ts`) | K-12 web app, G2G and EB front ends |
| PHP | `app/Domain/Intelligence/Client/` in this repo (`IntelligenceClient`, built on Laravel's HTTP client; bound in `AiServiceProvider`, settings under `intelligence.client`) | Laravel backends: hp_erp and K-12. To use it in hp_erp, copy the folder and change the namespace |

```php
$result = app(IntelligenceClient::class)->recommend(
    module: 'fees',
    user: ['user_id' => '1207', 'role' => 'staff'],
    input: ['subject' => ['entity' => 'student', 'id' => '88231']],
);
$result->data['result']['recommendations']; // $result->traceId for support
```

A product backend sets `INTELLIGENCE_CLIENT_BASE_URL`, `_PRODUCT`, `_TENANT_ID`, `_TOKEN` (a service token from
`php artisan intelligence:issue-token`) and, recommended, `_ALLOWED_ORIGINS`. The gateway host itself sets none of them.

The contract is the single source: the TypeScript types are generated from a copy of `openapi.yaml`
(`npm run intelligence:types`, with `--from` to take a newer copy from this repo), and each client has a test that fails when the
contract gains an operation the client has no method for. The PHP client returns arrays, not generated classes, so its
response shapes are as documented in `openapi.yaml` rather than enforced by types.

Neither client retries on its own; the caller decides, using `retryable` and `Retry-After`.

## Rollout (Phase 6)

One product at a time, each signed off before the next starts.

**G2G (first, in progress).** Decision: G2G hosts its own gateway (Option B) in the `hp_erp` application, with the same contract; its
engines stay there (the K-12 gateway never reads G2G data). Branch `feat/intelligence-api-v1-gateway` in `hp_erp`; see its
`docs/intelligence-api/g2g.md`. First vertical slice: `POST /signals` for competency gap, backed by G2G's existing `InsightService`
and detectors, called with a G2G service token whose account's own profile and rights decide what is returned. `/signals` is extended
additively for this (group findings with `subject: null` and extra fields); the contract change is documented in `openapi.yaml`.
Task and tracking signals (`hr.task_workflow`, `hr.learning_assignments`, `hr.onboarding_probation`) and `/recommend` are built too.
G2G's `/recommend` is a read of the recommendations G2G already stored and that await a decision (most confident first, up to
`input.limit`, no free-text prose, always `requires_approval: true`); `subject` and `filters` are refused because they are not per subject.
`/workflows` is deferred until it is decided which writes a product may start in G2G. Not signed off: it has not run against a database.

**K-12 (second, started).** Of the five Next.js routes under `app/api/ai/`, only `field-edit` has an endpoint in the contract (it is
`/generate`, template `k12.field_edit`). It now goes through the gateway behind the server flag `AI_GATEWAY_FIELD_EDIT` (off by default; the
direct `/api/ai/generate` call stays as the fallback), with the browser contract unchanged; see `docs/AI_FIELD_ASSISTANT.md` in the Next.js
repo. `ask/stream` (assistant chat), `ask/translate`, `ask/localize` and `assistance-tickets` have no contract endpoint and stay as they are
until the contract grows one. No old route is marked deprecated yet: that waits until the flag has run in a real environment. Not signed off.

**EB (third, not started).**

## Operations (Phase 7)

What operations and finance need to run the gateway. Everything below is configuration in `config/intelligence.php` and read-only commands;
none of it changes a response body.

### Rotating the service-token secret

A product service token is signed with `INTELLIGENCE_SERVICE_JWT_SECRET`. To change it without cutting anyone off:

1. Make a new secret (32 random bytes or more): `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
2. Set `INTELLIGENCE_SERVICE_JWT_SECRET` to the new one and `INTELLIGENCE_SERVICE_JWT_SECRET_PREVIOUS` to the old one (comma separated if
   there is more than one). Deploy and clear the config cache. Tokens signed with either now verify; `intelligence:issue-token` signs with the new one only.
3. Issue new tokens (`php artisan intelligence:issue-token ...`) and give them to each product's backend.
4. Once `max_ttl_seconds` (default 7 days) have passed since step 2, every token signed with the old secret has expired. Remove
   `INTELLIGENCE_SERVICE_JWT_SECRET_PREVIOUS` and deploy again.

While a previous secret is listed it can still forge tokens, so do not leave it there. **If a secret has leaked, skip the overlap**: set
only the new secret. Every outstanding token stops working at once; reissue them. With no current secret set, service tokens are refused
whatever the previous list says.

### When something behind the gateway fails

| What fails | What the caller gets | What operators get |
|---|---|---|
| The usage counters (the cache store) | `503 engine_unavailable` with `Retry-After: 5` (default `INTELLIGENCE_QUOTA_ON_STORE_FAILURE=closed`, so no unmetered call can spend a paid provider key). Set it to `open` to keep read endpoints up instead | The exception is reported on every call |
| The usage write (`ai_usage_events`) | The call still succeeds | A warning in the log; the call is missing from usage, so billing under-counts until fixed |
| An engine | `502 engine_unavailable` | Reported with the trace id |
| An AI provider | `502 provider_unavailable` (the provider chain's own fallback runs first) | The model row carries the error |
| Anything unexpected | `500 internal_error` and a trace id, nothing internal | Full exception, reported |

### Usage, cost and billing

`ai_usage_events` already holds everything: one row per authenticated gateway call (`source = intelligence_gateway`, no tokens) plus one row per model
call made during it (tokens and estimated cost, same `trace_id`). Two read-only commands report on it:

```
php artisan intelligence:usage-report                                    # this month so far, per tenant and product
php artisan intelligence:usage-report --month=2027-01 --by-endpoint
php artisan intelligence:usage-report --month=2027-01 --tenant=41 --format=json   # or csv
php artisan intelligence:billing-export 2027-01 --output=intelligence-billing-2027-01.csv
```

Read the numbers this way:

- **billable_calls** are calls that succeeded. `refused_calls` (rate limit, quota) and `failed_calls` are shown, never billed.
- **provider_cost_usd** is the platform's own estimate for models that an administrator has priced. `unpriced_model_calls` counts the
  model calls that had no price: a non-zero value means the cost is incomplete.
- A model row that names no tenant is charged to the tenant of the gateway call with the same trace id. Model rows with no trace id are the
  K-12 application's own AI use and are not part of the gateway's usage.
- Months are midnight to midnight in the application's timezone (`config('app.timezone')`), the zone `created_at` is stored in.
- `intelligence:billing-export` leaves `unit_price` and `amount` empty until a price is set in `intelligence.billing.unit_prices`
  (per billable call, per endpoint). Pricing is a commercial decision and is not defaulted. The command never overwrites an existing file.
- There is no web dashboard yet. A screen would have to show every tenant's usage to an operator, which needs a decision on who that
  operator is before it is built (the existing AI admin screens are per school).

### Versioning and deprecation

- The version is in the path: `/api/intelligence/v1/...`. Every response carries `X-Intelligence-Api-Version: v1`.
- **Not a new version (additive):** a new endpoint, a new optional request field, a new response field, a new `signal_key` or `task_type`.
  Clients must ignore response fields they do not know; both SDKs do.
- **A new version (breaking):** removing or renaming an endpoint, field, error code or enum value, making an optional field required, changing
  what a field means. It ships as `/v2` next to `/v1`; `/v1` is not edited in place.
- **Deprecating an endpoint, or the whole version:** add an entry under `intelligence.versioning.deprecations` (see the config comment). From
  then on its responses carry `Deprecation: @<unix time>` (once `deprecated_at` has passed), `Sunset: <HTTP date>` and `Link` headers with
  `rel="deprecation"` and `rel="successor-version"`. Nothing is refused because of them; removal is a release, not a clock.
- **Proposed notice period: at least 180 days between `deprecated_at` and `sunset`**, longer for an endpoint a product's released mobile app
  calls. This is a proposal for sign-off; no code enforces it.

### Load and capacity

`tests/Unit/Intelligence/MeteringTest.php` proves the limiter's behaviour under a burst (200 attempts per tenant admit exactly the limit, and
tenants never borrow from each other) and what happens when the counter store fails. It is not a performance test. For one, run
`docs/intelligence-api/load/signals.k6.js` against a staging gateway with a staging service token (it has not been run against any environment yet);
read the 429 share, the p95 latency and the `engine_unavailable` count, and set the per-minute limits above what the busiest tenant legitimately needs.

## Next

Phase 7 (above) is built in this repo; the same hardening is mirrored in `hp_erp` for G2G. Deferred from Phase 4, with no number yet ("4b"): `options.async` on `/generate` and webhooks (both need a queue
worker). Still open: decision 4 (the EB tenant model; for G2G it is settled by Option B: its own gateway, its own `sub_institute_id` tenants), decision 9 (who records a review, and who approves on behalf of a product),
and an authenticated end-to-end run against a real database.
