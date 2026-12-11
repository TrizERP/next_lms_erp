# Deliverable 7 of 8 — Prioritized Gap Register

Master register for the entire audit series (2026-12-07 + 2026-12-08). Every row is read-only, evidence-backed; nothing here was remediated. Full root-cause narratives for pre-existing items live in `01-gap-register.md` and `05-updated-findings-register.md` (prior session); this register adds full detail for every item new this session (marked **[NEW 2026-12-08]**) and re-states prior items only as a severity/status summary with a pointer back to their source. Severity: **Critical** (live data-integrity/security exposure, actively worsening) · **High** (structural risk or large-scale exposure, not necessarily growing) · **Medium** (real but bounded) · **Low** (hygiene) · **Info** (context only).

---

## Critical — act first

| # | Project | Finding | Confidence | Severity | Urgency |
|---|---|---|---|---|---|
| **K-10** | K-12 | `neo4j:drain` consumer has processed zero rows since **2026-12-05 16:43:46**. 21,732 rows PENDING across 9+ tables as of 2026-12-08 (re-confirmed live, unchanged timestamp from the 2026-12-07 finding — still down). Trigger and outbox-write both confirmed healthy; the break is the consumer process itself. Root cause of *why* it stopped is BLOCKED (host-level access needed). | **CONFIRMED** (existence/scope); BLOCKED (root cause) | Critical | **Immediate** |
| **G-13** | G2G | **[NEW 2026-12-08]** `g2g:graph-drain` consumer has processed zero rows since **2026-12-04 11:31:42** — not caught by the 2026-12-07 pass. 691 rows PENDING, 650 created in the last 24h alone, zero FAILED/dead-lettered (proves the consumer isn't erroring, it simply isn't running — same signature as K-10). Mirrors K-10 exactly, on the other product, independently. | **CONFIRMED** | Critical | **Immediate** |

**Why these are ranked above everything else**: every other finding in this register assumes the respective pipeline is at least running, even if imperfectly. Both are confirmed not running, right now, on both products simultaneously, and the gap grows every day it's unaddressed. See `05-index-constraints-synchronization-audit.md` §4 for full evidence and the required-approvals list before any restart/backfill action — this audit did not and should not attempt either unilaterally.

---

## High

| # | Project | Finding | Confidence | Severity | Source |
|---|---|---|---|---|---|
| **G-14** | G2G | **[NEW 2026-12-08, corrected same session]** `(JobRole)-[:REQUIRES_SKILL]->(KasbaItem)` is NOT a sync failure — initial reconcile showed 0 of 87,804 synced, but a follow-up untagged-Cypher check found 73,677 live `REQUIRES_SKILL` edges pointing at legacy, untagged `:Skill` nodes instead: Pipeline A still writes this edge directly onto the canonical `JobRole` node using its own old vocabulary, while Pipeline B's declared canonical version (→`:KasbaItem`) is essentially unbuilt (1 edge total). Real, live impact: `GraphModuleBrowser`'s canonical Explorer matches only `:G2gNode:<Label>` patterns, so it shows **zero** skill requirements for every job role, even though the data fully exists via the legacy path. Core to the Capability Intelligence module's "what skills does this role require" value proposition. Separately, `(Person)-[:RATED]->(KasbaItem)` IS a genuine sync gap — 98.9% missing (24 of 1,790 total, checked both-endpoint-tagging combinations, no hidden legacy copy found). | CONFIRMED (both halves, including the correction) | High | `03` §4, corrected same session |
| **K-01** | K-12 | Decentralized KG path (`GraphQueryService`/`EntityResolver`) has no teacher/class-scope narrowing, unlike the centralized Explorer. Root cause: `McpRequestContext` has no field for a restricted-student-id list; a second live entry point (`ChatbotController`) independently reaches the same gap. Live, structural, not exploited as far as this audit found. Full fix design (low-risk, zero signature changes) already specified. | CONFIRMED (gap and root cause) | High | `04` §1.2 |
| **G-01 / G-10 / G-11** | G2G | 6 independent Pipeline-A-reading endpoints, each reinventing the same SQL-ownership tenant check with no shared middleware/trait — confirmed correct today, but only 2 of 6 have automated regression tests. A 7th endpoint added tomorrow inherits nothing. | CONFIRMED | High (structural) / Medium (current exploit) | `04` §2.2 |
| **G-02 / K-02** | Both | Whether the OS actually invokes `schedule:run` on either host is historically uncertain — and, per K-10/G-13 above, has now apparently materialized as a live incident on both products simultaneously rather than remaining theoretical. | VERIFIED (code admits uncertainty); BLOCKED (live infra state) | High | `05` §4.3 |

---

## Medium

| # | Project | Finding | Confidence | Source |
|---|---|---|---|---|
| **K-15** | K-12 | **[NEW 2026-12-08]** `(Question)-[:ASSESSES]->(Concept)` stale-duplicate-edge count grew from 283 (documented 2026-09-28, looked resolved) to **4,823** live today — a 17x increase, report-only (not auto-deleted). Plausibly connected to the K-10 outage (the stale-edge-prevention logic depends on the same enqueue path the outage has stopped). | CONFIRMED (count); NOT VERIFIED (link to K-10, growth timeline) | `03` §2 |
| **K-14** | K-12 | **[NEW 2026-12-08]** 9 tables (SalaryStructure, CounsellingCourse, Division, AcademicYear, Department, Institute, ItemCategory, ItemType, Vendor — 896 rows total) show reconcile drift that is **not** part of the current `sync_log` PENDING backlog — a separate, previously-uncatalogued gap predating the K-10 outage. Root cause not investigated. | CONFIRMED (existence); NOT VERIFIED (root cause) | `03` §1 |
| **G-15** | G2G | **[NEW 2026-12-08]** `competency_proficiency_levels` → `:ProficiencyLevel:G2gNode` — 0 of 168 SQL rows synced, flagged by the reconcile tool's own "missing labels" check (zero nodes of this label exist at all). The architecture doc documents this as already implemented. | CONFIRMED | `02` §B.1, `03` §3 |
| **G-16** | G2G | **[NEW 2026-12-08]** Org-structure edge drift: `(Department)-[:HAS_PARENT]->(Department)` 47% under SQL-expected (666 live vs. 1,261); `FOR_DEPARTMENT` 87% under (99 vs. 778); `HOLDS_JOBROLE` 24 rows short; `REQUIRES_COMPETENCY` 275 rows short (12%). FK-driven estimates, not individually stamped — magnitude warrants follow-up but not independently attributable to one cause yet. | PARTIALLY VERIFIED | `06` §4-5 |
| **K-08** | K-12 | "~37,000 dark nodes" resolved into three situations: `:Result` (32,258) recoverable via existing bridges, docblock incorrectly calls it permanent; `:JobRole` (3,832) a faithful non-issue mirror of SQL; remainder deliberately-untenanted reference data miscounted by an overly broad diagnostic. | CONFIRMED | `03` §6 |
| **G-12** | G2G | **[Quantified at scale, 2026-12-08]** Full-scale query (`MATCH (:G2gNode)-[r]-(m) WHERE NOT m:G2gNode ...`) found 78,005 total edges from canonical nodes into untagged legacy territory — of which 73,677 (≈94%) is the `REQUIRES_SKILL` finding above (G-14), and most of the remainder (984×4 = 3,936) is Pipeline A's own `REQUIRES_BEHAVIOUR`/`KNOWLEDGE`/`ABILITY`/`ATTITUTE` vocabulary, which was never part of Pipeline B's declared edge set in the first place — not a sync gap. In practice, G-12 is almost entirely the G-14 finding plus noise, not a separate widespread problem. | **CONFIRMED** (upgraded from PARTIALLY VERIFIED) | `03` §4a |
| **K-03** | K-12 | `content_master`↔`chapter_master`: ≈85% permanently unmapped (renumbered id space, no legacy-id column). Confirmed permanent. | VERIFIED | `02` §A.2 |
| **K-04** | K-12 | `/organization-management/knowledge-graph` shows two undeduplicated graph tabs (real Explorer + legacy SQL-backed "Organization graph"). | VERIFIED | `01` (prior session) |
| **G-03 / G-04** | G2G | `OrganizationGraphController`/`DepartmentGraphController` have zero frontend callers; `SkillHeatmapController`'s 3 routes have no frontend screen at all. | VERIFIED | `04` §2.4 |
| **G-05** | G2G | Architecture doc self-contradicts the code it describes on `SKIP LOCKED` usage (doc says yes, code deliberately doesn't for MariaDB 10.1 compatibility). | VERIFIED | `01` (prior session) |

---

## Low (hygiene — carried forward unchanged, see prior-session source documents for full detail)

K-05 (dead frontend graph components with false "still live" header comments) · K-06 (`GraphPathFinder` unused depth/relationship-type params) · K-07/K-07b (`pal_concept_mastery` schema — closed, no action needed) · G-06 (dead `NEO4J_LMS_*` config implying a nonexistent bridge) · G-07 (dead `createRelationship()`, unparameterized, zero callers) · G-08 (stale comment in `CommandCenterController` about a dependency already fixed) · K-11 (ULU `:Concept` dual-key risk, zero live footprint) · K-12/K-13 (CAI-CORE/framework-seed bypass `GraphSchema` validation; `writes_enabled`-gated legacy writers with a composite-vs-single-key mismatch, dormant).

---

## Informational

| # | Finding | Status |
|---|---|---|
| **G-09** | ~42,500 orphan Neo4j nodes (`:Signal`/`:Evidence`/`:Case`) belong to Enterprise Brain, a third product sharing `hp_erp`'s MySQL schema. Correctly attributed, no exposure through G2G's own governed surfaces. Residual count-reconciliation question (5 SQL rows vs. 25,783 Neo4j nodes) is BLOCKED — needs the `hp-enterprise-brain` repo. | RESOLVED (attribution); BLOCKED (count drift) |
| **K-09** | K-12's structural twin of G-09 — unattributed `AiAgent`(45)/`AiCapability`(103)/`ProductDomain`(4) orphans. **[2026-12-08]** Live property sampling found `ProductDomain`'s 4 values are literally `k12`, `people_competency`, `enterprise_brain`, `shared` — the string `enterprise_brain` appearing here is suggestive evidence (weaker than G-09's seven-point chain, but the same shape) that this may be a cross-product AI-agent registry maintained outside all three checked-out repos, not K-12's own orphaned data. **Not confirmed** — would need access to whichever system actually writes these nodes. | Strengthened hypothesis; still BLOCKED on confirmation |
| **CP-01 / CP-02** | Cross-product bridge (K-12 ↔ G2G, via Enterprise Brain identity links) is real code on both ends, mid-deployment: 3 pending migrations, no credentials configured, apparently actively worked on elsewhere (uncommitted changes + peer agent sessions observed on the adjacent EB repo, 2026-12-07). Not re-checked this session (2026-12-08) — treat as current as of 2026-12-07 unless re-verified. | CONFIRMED (architecture/state); UNKNOWN (ownership/timeline) |

---

## Risk and priority matrix (combined, both sessions)

| Finding | Severity | Urgency |
|---|---|---|
| K-10 (K-12 drain down) | **Critical** | **Immediate** |
| G-13 (G2G drain down) | **Critical** | **Immediate** |
| G-14 (`REQUIRES_SKILL` 100% missing) | High | High |
| K-01 (decentralized KG exposure) | High | High |
| G-01/G-10/G-11 (legacy endpoint pattern, untested) | High (structural) / Medium (exploit) | Medium |
| K-15 (`ASSESSES` stale edges, 17x growth) | Medium | Medium |
| K-14 (9-table undocumented drift) | Medium | Low-Medium |
| G-15 (`ProficiencyLevel` unsynced) | Medium | Low-Medium |
| G-16 (org-structure edge drift) | Medium | Low-Medium |
| K-08 (`:Result` backfill) | Medium | Low-Medium |
| G-12 (canonical→legacy edge leakage) | Low-Medium | Low |
| CP-01/CP-02 (bridge) | Informational | Low (appears owned elsewhere) |
| G-09 (Enterprise Brain orphans) | Informational | Low |
| K-09 (unattributed K-12 orphans) | Unknown | Low-Medium |
| Hygiene items | Low | Low |

See `08-final-baseline-report.md` for the recommended implementation sequence across all of these together.
