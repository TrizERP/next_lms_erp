# Deployment / Rollback Checklist — K-12 (LMS+PAL)

Covers this workstream's additions only (the Evaluation & Integration layer on top of the already-implemented
Shared Evidence Contract — see `docs/shared-graph-rag/TEST_RESULTS.md`).

## Before merging

- [ ] **Use `vendor/bin/phpunit`, not `php artisan test`.** This repo's `php artisan test` is shadowed by a
  pre-existing, unrelated `app/Console/Commands/TestFunction.php` that registers its own `test` command with
  no `--filter` support — every verification in this workstream used `vendor/bin/phpunit` directly. Don't
  trust a `php artisan test --filter=GraphRag` run in this repo; it isn't running what it looks like it's
  running. (Flagged in the cross-product backlog as worth renaming/removing that shadowing command.)
- [ ] `vendor/bin/phpunit --testsuite Feature --filter GraphRag` green — last known: 33/33, 126 assertions.
- [ ] `vendor/bin/phpunit --group critical-security` green on its own — last known: 8/8.
- [ ] **Shared-DB cleanliness**: this repo's `phpunit.xml` has no SQLite override — tests run against the
  real, shared dev MySQL database. After any test run touching this area, verify no fixture rows were left
  behind (direct query for any `Evidence*`/`GraphRag*`/test-marker-named row in `school_setup`, `tblstudent`,
  `ai_api_keys`). Every new test here uses `DatabaseTransactions` specifically so this should always be
  clean — treat a non-clean result as a real bug, not routine noise.
- [ ] `php artisan graphrag:evaluate [--tenant=] [--format=]` runs clean; check
  `docs/shared-graph-rag/EVALUATION_BASELINE.md` for last captured scores.

## New CI workflow — not yet verified against a real runner

`.github/workflows/backend.yml` was created from scratch for this repo (none existed before) with a real
MySQL 8.0 service container (migrating a `vivek_erp`-named database cold on every run). **This was authored
to spec but never actually executed against a GitHub Actions runner in this environment** — the migrate-on-
cold-container timing and connection readiness are unverified in practice.

- [ ] Watch the **first real CI run** closely. If `php artisan migrate` races the MySQL container's readiness,
  add a wait-for-MySQL step (e.g. a `mysqladmin ping` retry loop) before migrating.
- [ ] Confirm the workflow uses `vendor/bin/phpunit` (not `php artisan test`) for the same shadowing reason
  above.

## Config to verify

- `config/graph_rag.php` — same shape as EB's/G2G's; no new environment variables introduced by this
  workstream specifically.

## Rollback

- No destructive migrations were added — rollback is a plain `git revert`. Because every new test uses
  `DatabaseTransactions`, there is nothing to roll back on the shared dev database itself from running this
  workstream's own test suite.
- If reverting, also remove `.github/workflows/backend.yml` (this repo had no CI before this workstream) —
  otherwise a now-nonexistent test group/command will fail CI on an otherwise-clean revert.

## Known, disclosed limitations

- `graphrag:benchmark`'s embedding-search metric exercises `ContentEmbeddingService::searchChunks()`'s
  SQL-bound portion only, deliberately never its live `embed()` provider call (which is billed) — not a full
  production-shaped timing.
- Acceptance thresholds in `EVALUATION_BASELINE.md` are proposed, not yet team-agreed.
- `GraphQueryService`'s own, separate, pre-existing K-01 `restrictedStudentIds` gap (a different code path)
  remains unresolved — not touched by this workstream, still worth closing separately.
