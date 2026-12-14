# Module automation generation (Autonomous Development, modules without agents)

Code: `app/Domain/AI/ModuleAutomation/`, controller `AutonomousDevModuleAutomationController`, routes `/api/ai/autonomous-dev/module-automation/*`
(administrators only; needs `ai.dev_pilot.enabled`). UI: `/ai/system?tab=dev`.

Flow: analyze -> propose -> validate -> isolated test -> approve -> activate (register) -> start.

| Step | What it does | Writes to |
|---|---|---|
| analyze | `ModuleAnalyzer` reads the module's registered routes, the source of the controllers behind them, the models they import and the live table/column names. Tables that the code mentions but the schema lacks are listed as unresolved and never used. | nothing |
| propose | `BlueprintPlanner`: reuses existing agents that already cover the instruction (no duplicate generated); otherwise Reader -> Analyst -> Drafter -> (Approval -> Writer when the module has a report/draft table). Only tenant-scoped tables are used. | cache (7 days) |
| validate | `BlueprintValidator`: ordered dependencies, every hand-off produced upstream, tenant column on every table, approval before any write, no key already registered. | nothing |
| test | `BlueprintSandboxTester`: private in-memory SQLite + its own array cache store; drives the blueprint through the real `PipelineStageRunner` (sequence, hand-offs, no write before approval, single write, duplicate write blocked, tenant isolation, failure -> resume from checkpoint without repeating finished agents, missing data diagnosed). | nothing shared |
| approve | refused unless validation passed AND the isolated test passed | cache |
| activate | one `ai_agents` row per agent for the institute (runner `GeneratedAgent`); refuses if a key exists | `ai_agents` |
| start | `WorkflowOrchestrator::orchestrate` with agent key `generated:{module}`; `StatePipelineCatalog::run` -> `GeneratedAutomationRunner` -> `PipelineStageRunner` + `BlueprintStageEngine` | the module's output table, only after the draft is approved |

Limits: generated agents are rule-based (counts, missing values, breakdown by a status-like column the instruction names); they do not reproduce
module business rules that are not visible in routes/queries. No schedule is attached to a generated automation (start it from the UI/queue).
The draft is stored only if the module has a table whose name says report/summary/draft/insight/recommend/note/digest with a title/summary-type column.

Tests (all in-memory, no shared DB): `tests/Feature/AI/Orchestration/ModuleAutomationInMemoryTest.php`, `GeneratedAutomationEndToEndInMemoryTest.php`;
frontend `lib/intelligence/module-automation-ui.test.tsx`, `workflow-board.test.ts`.
