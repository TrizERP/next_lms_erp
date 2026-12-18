<?php

use App\Http\Controllers\AI\AgentController;
use App\Http\Controllers\AI\AiAssistanceTicketController;
use App\Http\Controllers\AI\AiConfigurationController;
use App\Http\Controllers\AI\AiTemplateController;
use App\Http\Controllers\AI\AskController;
use App\Http\Controllers\AI\CapabilityController;
use App\Http\Controllers\AI\CaseController;
use App\Http\Controllers\AI\ConversationalSettingsController;
use App\Http\Controllers\AI\FeesCrossModuleInsightController;
use App\Http\Controllers\AI\FeesGraphReasoningController;
use App\Http\Controllers\AI\FeesGraphRecommendationController;
use App\Http\Controllers\AI\FeesNextBestActionController;
use App\Http\Controllers\AI\FeesPredictiveInsightController;
use App\Http\Controllers\AI\CurriculumPlanningRecommendationIntelligenceController;
use App\Http\Controllers\AI\EngagementRecommendationIntelligenceController;
use App\Http\Controllers\AI\EvidenceRagController;
use App\Http\Controllers\AI\ExamAssessmentRecommendationIntelligenceController;
use App\Http\Controllers\AI\FeesRecommendationIntelligenceController;
use App\Http\Controllers\AI\GenerationController;
use App\Http\Controllers\AI\GraphBrowserController;
use App\Http\Controllers\AI\KnowledgeGraphSettingsController;
use App\Http\Controllers\AI\KnowledgeRagController;
use App\Http\Controllers\AI\OntologyController;
use App\Http\Controllers\AI\OutcomeController;
use App\Http\Controllers\AI\PalRecommendationIntelligenceController;
use App\Http\Controllers\AI\RecommendationController;
use App\Http\Controllers\AI\ReportController;
use App\Http\Controllers\AI\WorkflowController;
use App\Http\Controllers\AI\WorkspaceController;
use App\Http\Middleware\McpAuth;
use App\Http\Middleware\McpContextHydrator;
use App\Http\Middleware\McpRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Shared intelligence API
|--------------------------------------------------------------------------
|
| Deliberately behind the same middleware stack as routes/mcp.php: McpAuth for the
| JWT, McpRateLimit for abuse, and McpContextHydrator to put a scoped
| McpRequestContext on the request. Controllers read the scope from that context and
| never from request input, so an authenticated caller cannot name another school.
|
| Loaded by AiServiceProvider, mirroring how McpServiceProvider loads routes/mcp.php.
| Nothing is registered in RouteServiceProvider, so no existing route file is touched.
|
*/

Route::prefix(config('ai.route_prefix', 'api/ai'))
    ->middleware(['api'])
    ->group(function () {
        Route::middleware([McpAuth::class, McpRateLimit::class, McpContextHydrator::class])->group(function () {

            /*
            | AI Workspace — the unified panel.
            |
            | `context` is the single call the assistant makes when it opens: it returns
            | the resolved module and entity, the suggestions for each of the five tabs,
            | and anything already in flight for the record on screen. Every other route
            | here is an action one of those tabs dispatches, and each still runs through
            | the layer that governs it — AgentRunner, WorkflowEngine, GenerationService.
            */
            // GET is the shape §23 documents and is handy to inspect by hand; POST is
            // what the panel uses, because selected records and page data do not
            // belong in a query string. Same handler either way.
            // The generate route is intentionally callable by either verb.
            /*
            | AI & Intelligence console.
            |
            | The twelve capabilities behind the AI & Intelligence menu, each reported
            | for the school in the caller's own token. Read-only: this is where an
            | administrator sees what is configured and what the AI has done, and the
            | screens that change any of it are the existing per-capability routes
            | below (agents, recommendations, workflows, generation).
            */
            Route::get('/capabilities', [CapabilityController::class, 'index']);
            Route::get('/capabilities/{capability}', [CapabilityController::class, 'show'])
                ->where('capability', '[a-z0-9\-]+');

            /*
            | Knowledge & RAG — the one real capability behind the
            | `knowledge-rag` console entry: ask a free-text question and get
            | back an answer grounded in this institute's own ingested
            | curriculum content, or an honest `insufficient_evidence` /
            | `model_unavailable` when it cannot. See KnowledgeRagController.
            */
            Route::post('/knowledge-rag/ask', [KnowledgeRagController::class, 'ask']);

            /*
            | Shared Evidence Contract — the evidence-backed "ask" endpoint.
            |
            | Retrieves over ContentEmbeddingService::searchChunks() (+ the
            | PAL coherence map when concept_id/student_id are given), wraps
            | the result in the shared RagEvidenceItem contract, and answers
            | only from what was actually retrieved, with citations
            | validated against it. Additive alongside KnowledgeRagController
            | above, which stays unmodified.
            */
            Route::post('/evidence/ask', [EvidenceRagController::class, 'ask']);

            /*
            | AI Provider & Model Management — the write half of the console.
            |
            | The capability routes above report what is configured; these change it.
            | `configuration/options` is the one call the Add/Edit form makes to
            | populate its three dropdowns (module → provider → model), and the rest
            | are the CRUD behind them. Writes are stamped with the institute from the
            | caller's token, never from input.
            |
            | Model Management writes to the same catalogue the provider screen's model
            | dropdown reads, so a model added here is immediately selectable there —
            | one list, not two.
            */
            // A text completion for the web frontend's server routes, through AI Providers — so the
            // frontend holds no provider key. See AiCompletionController.
            Route::post('/complete', [\App\Http\Controllers\AI\AiCompletionController::class, 'complete']);

            Route::get('/configuration/options',[AiConfigurationController::class, 'options']);
            // Which providers and models can really serve one module, ranked — what the form
            // shows the moment a module is picked. Registered before `/configuration/{id}`
            // routes so the word is never read as an id.
            Route::get('/configuration/compatibility', [AiConfigurationController::class, 'compatibility']);
            Route::post('/configuration/reorder', [AiConfigurationController::class, 'reorder']);
            Route::get('/configuration', [AiConfigurationController::class, 'index']);
            Route::post('/configuration', [AiConfigurationController::class, 'store']);
            Route::post('/configuration/{id}/verify', [AiConfigurationController::class, 'verify'])
                ->where('id', '[0-9]+');
            Route::put('/configuration/{id}', [AiConfigurationController::class, 'update'])
                ->where('id', '[0-9]+');
            Route::delete('/configuration/{id}', [AiConfigurationController::class, 'destroy'])
                ->where('id', '[0-9]+');

            Route::get('/configuration-models', [AiConfigurationController::class, 'models']);
            Route::post('/configuration-models', [AiConfigurationController::class, 'storeModel']);
            Route::put('/configuration-models/{id}', [AiConfigurationController::class, 'updateModel'])
                ->where('id', '[0-9]+');

            /*
            | Template Management — module-wise AI templates, managed centrally.
            |
            | One set of routes for every module. `index` filters by `module_key` and
            | nothing else here mentions a module at all, because the module is a field
            | on the record rather than a branch in the code — which is what lets a
            | module added to `ai_modules` show up in the selector without a route, a
            | controller or a screen of its own.
            |
            | Saving a published template against a module also writes its
            | `ai_suggestions` binding, so the module's AI panel offers it on the next
            | open. That pairing used to take two hand-written migrations.
            */
            Route::get('/templates/options', [AiTemplateController::class, 'options']);
            // `/templates/catalog` rather than `/templates`, because `GET /templates`
            // is already the generation layer's "which templates can I render" list
            // further down this file. Two routes with one URI is not an error in
            // Laravel — the later registration silently wins the lookup — so taking
            // that URI here would have removed an endpoint instead of adding one.
            // The two answer different questions anyway: that one lists published
            // templates to render, this one lists every version and draft to manage.
            Route::get('/templates/catalog', [AiTemplateController::class, 'index']);
            // Before `/{id}`, or "preview" is matched as an id and rejected by the
            // numeric constraint rather than reaching the handler.
            Route::post('/templates/preview', [AiTemplateController::class, 'preview']);
            Route::post('/templates', [AiTemplateController::class, 'store'])->middleware('admin.only');
            Route::get('/templates/{id}', [AiTemplateController::class, 'show'])
                ->where('id', '[0-9]+');
            Route::put('/templates/{id}', [AiTemplateController::class, 'update'])
                ->where('id', '[0-9]+')->middleware('admin.only');
            Route::delete('/templates/{id}', [AiTemplateController::class, 'destroy'])
                ->where('id', '[0-9]+')->middleware('admin.only');

            /*
            | One module's own AI usage and guardrails.
            |
            | Both are reads, and both answer a question the capability routes above
            | cannot: not "how much of this does the school have" but "how much of it
            | was Fees". The module dimension comes from columns that already exist —
            | `ai_conversations.module_key`, `ai_templates.module_key`,
            | `ai_api_keys.ai_module` — so nothing was added to the schema to serve a
            | module's AI Stack screens. See AiModuleController.
            |
            | Registered before `/policies` and the rest so the `{module}` segment can
            | never shadow a fixed path; the constraint keeps it to a module key shape.
            */
            Route::get('/modules/{module}/usage', [\App\Http\Controllers\AI\AiModuleController::class, 'usage'])
                ->where('module', '[a-z0-9_\-]+');
            Route::get('/modules/{module}/guardrails', [\App\Http\Controllers\AI\AiModuleController::class, 'guardrails'])
                ->where('module', '[a-z0-9_\-]+');

            /*
            | A module's OWN model configuration, managed inside that module.
            |
            | The AI Stack inside a module is decentralised: choosing a model on Fees →
            | AI Stack → Models applies to Fees and to nothing else, and doing it never
            | leaves the module. These three routes are what that screen calls, and they
            | read and write `ai_module_model_bindings` — keyed on the PRODUCT module.
            |
            | The central console under AI & Intelligence keeps its own routes below,
            | writing `ai_api_keys` and `ai_models`, which are keyed on the AI CAPABILITY.
            | The two never touch the same row: a module with no binding inherits what the
            | centre decided, and a module with one overrides it for itself.
            |
            | `AiConfigurationResolver` consults the binding before anything else, so a
            | save here changes what the module's next call does rather than only what a
            | screen shows.
            */
            Route::get('/modules/{module}/models', [\App\Http\Controllers\AI\AiModuleModelController::class, 'index'])
                ->where('module', '[a-z0-9_\-]+');
            // Writes change which provider and key a module calls, so they are admin-only like the central console's.
            Route::put('/modules/{module}/models', [\App\Http\Controllers\AI\AiModuleModelController::class, 'update'])
                ->where('module', '[a-z0-9_\-]+')->middleware('admin.only');
            Route::delete('/modules/{module}/models', [\App\Http\Controllers\AI\AiModuleModelController::class, 'destroy'])
                ->where('module', '[a-z0-9_\-]+')->middleware('admin.only');

            /*
            | "Add New Model" — a module adding its OWN credential rather than picking one
            | that already exists centrally. Still writes `ai_api_keys`/`ai_models`
            | (estate-wide tables by nature — a credential is an estate resource whichever
            | screen creates it), always `sub_institute_id` = the caller's own school,
            | never the platform default. See the controller for why this sits beside the
            | picker rather than sending anyone to AI & Intelligence.
            */
            Route::post('/modules/{module}/models/credentials', [\App\Http\Controllers\AI\AiModuleModelController::class, 'storeCredential'])
                ->where('module', '[a-z0-9_\-]+')->middleware('admin.only');
            Route::put('/modules/{module}/models/credentials/{credential}', [\App\Http\Controllers\AI\AiModuleModelController::class, 'updateCredential'])
                ->where('module', '[a-z0-9_\-]+')
                ->where('credential', '[0-9]+')->middleware('admin.only');

            /*
            | The module execution ledger.
            |
            | `activity` reads what a module's AI has done; the POST writes one entry.
            | Both are `ai_audit_logs` rows under an event type of
            | `module.<module>.<operation>` — the same table the agent runs, generation
            | requests and governance refusals already write to, so one investigation
            | reads them together instead of joining two vocabularies. Nothing was added
            | to the schema to hold a module's activity.
            */
            Route::get('/modules/{module}/activity', [\App\Http\Controllers\AI\AiModuleController::class, 'activity'])
                ->where('module', '[a-z0-9_\-]+');
            Route::post('/modules/{module}/activity', [\App\Http\Controllers\AI\AiModuleController::class, 'recordActivity'])
                ->where('module', '[a-z0-9_\-]+');

            Route::get('/policies/options', [\App\Http\Controllers\AI\AiPolicyController::class, 'options']);
            Route::get('/policies', [\App\Http\Controllers\AI\AiPolicyController::class, 'index']);
            Route::post('/policies', [\App\Http\Controllers\AI\AiPolicyController::class, 'store']);
            Route::put('/policies/{id}', [\App\Http\Controllers\AI\AiPolicyController::class, 'update'])
                ->where('id', '[0-9]+');
            Route::delete('/policies/{id}', [\App\Http\Controllers\AI\AiPolicyController::class, 'destroy'])
                ->where('id', '[0-9]+');

            // Centralized Conversational AI Settings (Voice & Language synchronization)
            Route::match(['get'], '/conversation/settings', [ConversationalSettingsController::class, 'getSettings']);
            Route::match(['put', 'post'], '/conversation/settings', [ConversationalSettingsController::class, 'saveSettings']);

            Route::match(['get', 'post'], '/workspace/context', [WorkspaceController::class, 'context']);
            Route::match(['get', 'post'], '/workspace/flow', [WorkspaceController::class, 'flowState']);
            Route::post('/workspace/workflow-status', [WorkspaceController::class, 'workflowStatus']);
            Route::match(['get', 'post'], '/workspace/generate', [WorkspaceController::class, 'generate']);
            // Prose and documents are different things. `generate` writes text to read;
            // `report` writes a saved report with an id, which /ai-reports/{id} already
            // previews, edits, refreshes, prints and sends.
            Route::post('/workspace/report', [WorkspaceController::class, 'report']);
            Route::match(['get', 'post'], '/workspace/create-options', [WorkspaceController::class, 'createOptions']);
            Route::post('/workspace/agents/{agent}/run', [WorkspaceController::class, 'runAgent'])
                ->where('agent', '[a-z0-9_\-]+');
            Route::post('/workspace/workflows/{workflow}/start', [WorkspaceController::class, 'startWorkflow'])
                ->where('workflow', '[a-z0-9_\-]+');
            Route::post('/workspace/ontology-views/{view}', [WorkspaceController::class, 'ontologyView'])
                ->where('view', '[a-z0-9_\-]+');
            // The module-level sibling of the route above: views for a module before
            // any record is selected, for the decentralized Knowledge Graph tab.
            Route::match(['get', 'post'], '/workspace/module-views', [WorkspaceController::class, 'moduleViews']);
            // Non-blocking sync health for both Knowledge Graph surfaces (centralized
            // and decentralized) — real GraphDrain/outbox state, never a fabricated
            // progress figure. Read-only, platform-wide (not tenant-scoped): the
            // outbox tables carry no per-request tenant boundary of their own.
            Route::match(['get', 'post'], '/workspace/graph-sync-status', [WorkspaceController::class, 'graphSyncStatus']);
            // Click-to-expand for the decentralized Knowledge Graph canvas: every
            // real connection of one node, in every direction, not a fixed hop path.
            Route::match(['get', 'post'], '/workspace/nodes/{entity}/{id}/expand', [WorkspaceController::class, 'expandNode'])
                ->where('entity', '[a-z0-9_\-]+');

            /*
            | Ask — the conversational front door.
            |
            | `ask` is the only route that runs the whole architecture from a sentence,
            | and the only one that returns the fifteen-stage trace of what each layer
            | did. `interpret` is its read-only half, for confirming that a rephrasing
            | still lands on the intent you expect without running anything.
            */
            Route::post('/ask', [AskController::class, 'ask']);
            // Same question, same result shape, delivered as it happens. A separate
            // route rather than a flag on /ask so the JSON contract stays exactly what
            // it was for tests, the interpret route and any existing caller.
            Route::post('/ask/stream', [AskController::class, 'stream']);
            Route::post('/ask/interpret', [AskController::class, 'interpret']);
            // A sentence in Hindi or Gujarati, in English, for the screen's own page navigation.
            Route::post('/ask/translate', [AskController::class, 'translate']);
            // Fixed wording the screen builds itself, in the answer's language.
            Route::post('/ask/localize', [AskController::class, 'localize']);
            Route::get('/ask/intents', [AskController::class, 'intents']);
            // Which modules the lifecycle serves and how deep each one reaches — the
            // honest inventory behind "what can this thing actually answer?".
            Route::get('/ask/modules', [AskController::class, 'modules']);
            Route::get('/conversations/{conversation}', [AskController::class, 'conversation'])
                ->whereNumber('conversation');

            /*
            | Signals, cases and the evidence chain — all reads.
            */
            Route::get('/signals', [CaseController::class, 'signals']);
            Route::get('/cases', [CaseController::class, 'index']);
            Route::get('/cases/{case}', [CaseController::class, 'show'])->whereNumber('case');
            Route::get('/cases/{case}/evidence', [CaseController::class, 'evidence'])->whereNumber('case');
            Route::get('/cases/{case}/explanation', [CaseController::class, 'explanation'])->whereNumber('case');
            Route::get('/cases/{case}/recommendations', [CaseController::class, 'recommendations'])->whereNumber('case');
            Route::post('/cases/{case}/status', [CaseController::class, 'updateStatus'])->whereNumber('case');

            // Everything the intelligence layer knows about one record — the payload
            // behind the AI tabs on a student or teacher profile.
            Route::get('/subjects/{entity}/{id}', [CaseController::class, 'forSubject'])
                ->where('entity', '[a-z_]+')
                ->whereNumber('id');

            /*
            | Recommendations and the human approval gate.
            */
            Route::get('/recommendations/pending', [RecommendationController::class, 'pending']);
            Route::get('/recommendations/{recommendation}', [RecommendationController::class, 'show'])
                ->whereNumber('recommendation');
            Route::post('/recommendations/{recommendation}/approve', [RecommendationController::class, 'approve'])
                ->whereNumber('recommendation');
            Route::post('/recommendations/{recommendation}/reject', [RecommendationController::class, 'reject'])
                ->whereNumber('recommendation');
            Route::post('/recommendations/{recommendation}/defer', [RecommendationController::class, 'defer'])
                ->whereNumber('recommendation');

            /*
            | Agents.
            */
            Route::get('/agents', [AgentController::class, 'index']);
            Route::get('/agent-runs', [AgentController::class, 'runs']);
            Route::get('/agents/{agent}', [AgentController::class, 'show'])->where('agent', '[a-z0-9_\-]+');
            Route::post('/agents/{agent}/run', [AgentController::class, 'run'])->where('agent', '[a-z0-9_\-]+');

            /*
            | Centralized AI Orchestration (Master Agent, Central Registry, Neo4j, DAG execution).
            */
            Route::prefix('orchestration')->group(function () {
                Route::get('/agents', [\App\Http\Controllers\AI\OrchestrationController::class, 'agents']);
                Route::post('/plan', [\App\Http\Controllers\AI\OrchestrationController::class, 'plan']);
                Route::post('/execute', [\App\Http\Controllers\AI\OrchestrationController::class, 'execute']);
                Route::post('/stream', [\App\Http\Controllers\AI\OrchestrationController::class, 'stream']);
                Route::get('/runs', [\App\Http\Controllers\AI\OrchestrationController::class, 'runs']);
                Route::get('/runs/{runReference}', [\App\Http\Controllers\AI\OrchestrationController::class, 'show'])
                    ->where('runReference', '[A-Za-z0-9_\-]+');
                Route::post('/graph/sync', [\App\Http\Controllers\AI\OrchestrationController::class, 'syncGraph']);
                Route::get('/fleet', [\App\Http\Controllers\AI\OrchestrationController::class, 'fleet']);
                Route::post('/submit', [\App\Http\Controllers\AI\OrchestrationController::class, 'submit']);
                Route::get('/queue', [\App\Http\Controllers\AI\OrchestrationController::class, 'queue']);
                Route::post('/queue/{ticket}/cancel', [\App\Http\Controllers\AI\OrchestrationController::class, 'cancel'])->where('ticket', '[A-Za-z0-9_\-]+');
                Route::post('/queue/run', [\App\Http\Controllers\AI\OrchestrationController::class, 'runNow']);
                Route::get('/autonomous', [\App\Http\Controllers\AI\OrchestrationController::class, 'autonomous']);
                Route::get('/module-workflow/{module}', [\App\Http\Controllers\AI\OrchestrationController::class, 'moduleWorkflow'])->where('module', '[A-Za-z0-9_\-]+');
                Route::get('/agent-detail/{agentKey}', [\App\Http\Controllers\AI\OrchestrationController::class, 'agentDetail'])->where('agentKey', '[A-Za-z0-9_:\-]+');
                Route::post('/autonomous/start', [\App\Http\Controllers\AI\OrchestrationController::class, 'startAutonomous']);
                Route::post('/autonomous/stop', [\App\Http\Controllers\AI\OrchestrationController::class, 'stopAutonomous']);
                // Goal mode (off unless ai.orchestration.goal.enabled), checkpoint resume and monitoring.
                Route::post('/goal', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'goal']);
                Route::post('/goal/stream', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'goalStream']);
                Route::post('/runs/{runReference}/resume', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'resume'])->where('runReference', '[A-Za-z0-9_\-]+');
                Route::post('/runs/{runReference}/answer', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'answer'])->where('runReference', '[A-Za-z0-9_\-]+');
                Route::post('/automations/answer', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'answerAutomation']);
                Route::post('/automations/recover', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'recoverAutomation']);
                Route::get('/automations/{target}/state', [\App\Http\Controllers\AI\OrchestrationController::class, 'automationState'])->where('target', '[A-Za-z0-9_:\-]+');
                Route::post('/automations/{target}/start', [\App\Http\Controllers\AI\OrchestrationController::class, 'startAutomation'])->where('target', '[A-Za-z0-9_:\-]+');
                Route::post('/automations/{target}/pause', [\App\Http\Controllers\AI\OrchestrationController::class, 'pauseAutomation'])->where('target', '[A-Za-z0-9_:\-]+');
                Route::post('/automations/{target}/stop', [\App\Http\Controllers\AI\OrchestrationController::class, 'pauseAutomation'])->where('target', '[A-Za-z0-9_:\-]+');
                Route::post('/automations/{target}/resume', [\App\Http\Controllers\AI\OrchestrationController::class, 'resumeAutomation'])->where('target', '[A-Za-z0-9_:\-]+');
                Route::get('/runs/{runReference}/usage', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'usage'])->where('runReference', '[A-Za-z0-9_\-]+');
                Route::get('/metrics', [\App\Http\Controllers\AI\OrchestrationGoalController::class, 'metrics']);
            });

            /*
            | Autonomous Development pilot (sandboxed, approval-gated; off unless ai.dev_pilot.enabled).
            */
            Route::prefix('dev-pilot')->group(function () {
                Route::post('/start', [\App\Http\Controllers\AI\DevPilotController::class, 'start']);
                Route::get('/{workspace}', [\App\Http\Controllers\AI\DevPilotController::class, 'show'])->where('workspace', '[a-z0-9_\-]+');
                Route::post('/{workspace}/approvals/{approvalId}', [\App\Http\Controllers\AI\DevPilotController::class, 'decide'])
                    ->where(['workspace' => '[a-z0-9_\-]+', 'approvalId' => '[a-z_]+-[a-f0-9]{16}']);
            });

            /*
            | Autonomous Development: projects, repositories, requirements, tasks, agent assignments, execution history,
            | approvals and the requirement-to-task workflow. Administrators only; off unless ai.dev_pilot.enabled.
            | `start` and `advance` are the only calls that run agents.
            */
            Route::prefix('autonomous-dev')
                ->where(['project' => '[0-9]+', 'repository' => '[0-9]+', 'requirement' => '[0-9]+', 'task' => '[0-9]+', 'dependsOn' => '[0-9]+', 'approval' => '[0-9]+'])
                ->group(function () {
                    $projects = \App\Http\Controllers\AI\AutonomousDevProjectController::class;
                    $requirements = \App\Http\Controllers\AI\AutonomousDevRequirementController::class;
                    $tasks = \App\Http\Controllers\AI\AutonomousDevTaskController::class;
                    $approvals = \App\Http\Controllers\AI\AutonomousDevApprovalController::class;
                    $contract = \App\Http\Controllers\AI\AutonomousDevContractController::class;

                    // Module automation: analyse a module that has no agents, propose, test in isolation, approve, activate, start.
                    $moduleAuto = \App\Http\Controllers\AI\AutonomousDevModuleAutomationController::class;
                    Route::get('/module-automation/modules', [$moduleAuto, 'modules']);
                    Route::get('/module-automation/proposals', [$moduleAuto, 'proposals']);
                    Route::post('/module-automation/advise', [$moduleAuto, 'advise']);
                    Route::post('/module-automation/analyze', [$moduleAuto, 'analyze']);
                    Route::post('/module-automation/draft-approval', [$moduleAuto, 'approveDraft']);
                    Route::get('/module-automation/{id}', [$moduleAuto, 'show'])->where('id', 'MA-[A-Z0-9]+');
                    Route::post('/module-automation/{id}/test', [$moduleAuto, 'test'])->where('id', 'MA-[A-Z0-9]+');
                    Route::post('/module-automation/{id}/approve', [$moduleAuto, 'approve'])->where('id', 'MA-[A-Z0-9]+');
                    Route::post('/module-automation/{id}/activate', [$moduleAuto, 'activate'])->where('id', 'MA-[A-Z0-9]+');
                    Route::post('/module-automation/{id}/start', [$moduleAuto, 'start'])->where('id', 'MA-[A-Z0-9]+');

                    Route::get('/workflow', [$contract, 'workflow']);
                    Route::get('/agents', [$contract, 'agents']);

                    Route::get('/projects', [$projects, 'index']);
                    Route::post('/projects', [$projects, 'store']);
                    Route::get('/projects/{project}', [$projects, 'show']);
                    Route::patch('/projects/{project}', [$projects, 'update']);
                    Route::delete('/projects/{project}', [$projects, 'destroy']);
                    Route::get('/projects/{project}/repositories', [$projects, 'repositories']);
                    Route::post('/projects/{project}/repositories', [$projects, 'storeRepository']);
                    Route::post('/projects/{project}/requirements', [$requirements, 'store']);
                    Route::get('/repositories/{repository}', [$projects, 'showRepository']);
                    Route::patch('/repositories/{repository}', [$projects, 'updateRepository']);

                    Route::get('/requirements', [$requirements, 'index']);
                    Route::get('/requirements/{requirement}', [$requirements, 'show']);
                    Route::post('/requirements/{requirement}/clarifications', [$requirements, 'clarifications']);
                    Route::post('/requirements/{requirement}/start', [$requirements, 'start']);
                    Route::post('/requirements/{requirement}/advance', [$requirements, 'advance']);
                    Route::get('/requirements/{requirement}/progress', [$requirements, 'progress']);
                    Route::post('/requirements/{requirement}/cancel', [$requirements, 'cancel']);
                    Route::post('/module-requirements', [$requirements, 'forModule']);
                    Route::get('/requirements/{requirement}/migrations', [$requirements, 'migrationsFor']);
                    Route::post('/requirements/{requirement}/apply-migrations', [$requirements, 'applyMigrations']);
                    Route::get('/requirements/{requirement}/live-changes', [$requirements, 'liveChanges']);
                    Route::post('/requirements/{requirement}/apply-live', [$requirements, 'applyLive']);
                    Route::get('/requirements/{requirement}/publish-preview', [$requirements, 'publishPreview']);
                    Route::post('/requirements/{requirement}/publish', [$requirements, 'publish']);
                    Route::get('/requirements/{requirement}/tasks', [$requirements, 'tasks']);
                    Route::post('/requirements/{requirement}/tasks', [$tasks, 'store']);

                    Route::get('/tasks/{task}', [$tasks, 'show']);
                    Route::patch('/tasks/{task}', [$tasks, 'update']);
                    Route::post('/tasks/{task}/status', [$tasks, 'status']);
                    Route::post('/tasks/{task}/dependencies', [$tasks, 'addDependency']);
                    Route::delete('/tasks/{task}/dependencies/{dependsOn}', [$tasks, 'removeDependency']);
                    Route::post('/tasks/{task}/assignment', [$tasks, 'assign']);
                    Route::delete('/tasks/{task}/assignment', [$tasks, 'release']);
                    Route::get('/tasks/{task}/executions', [$tasks, 'executions']);

                    Route::get('/approvals', [$approvals, 'index']);
                    Route::get('/approvals/{approval}', [$approvals, 'show']);
                    Route::post('/approvals/{approval}/decision', [$approvals, 'decide']);
                });

            /*
            | Teach/Learn Course Catalogue Reader Agent - Web Interface Management
            | Start, stop, interval configuration, and continuous loop state without CLI.
            */
            Route::prefix('exam-assessment/agent')->group(function () {
                Route::get('state', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'state']);
                Route::post('start', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'start']);
                Route::post('stop', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'stop']);
                Route::post('run-now', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'runNow']);
                Route::post('interval', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'setInterval']);
                Route::post('pipeline', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'pipeline']);
                Route::get('question-paper/pool', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'questionPaperPool']);
                Route::get('question-paper/runs', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'questionPaperRuns']);
                Route::post('question-paper', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'questionPaper']);
                Route::get('eso', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'eso']);
                Route::get('history', [\App\Http\Controllers\AI\ExamAssessmentAgentController::class, 'history']);
            });

            Route::prefix('engagement/agent')->group(function () {
                Route::get('state', [\App\Http\Controllers\AI\EngagementAgentController::class, 'state']);
                Route::post('start', [\App\Http\Controllers\AI\EngagementAgentController::class, 'start']);
                Route::post('stop', [\App\Http\Controllers\AI\EngagementAgentController::class, 'stop']);
                Route::post('run-now', [\App\Http\Controllers\AI\EngagementAgentController::class, 'runNow']);
                Route::post('interval', [\App\Http\Controllers\AI\EngagementAgentController::class, 'setInterval']);
                Route::post('pipeline', [\App\Http\Controllers\AI\EngagementAgentController::class, 'pipeline']);
                Route::get('eso', [\App\Http\Controllers\AI\EngagementAgentController::class, 'eso']);
            });

            Route::prefix('teach-learn/catalogue-agent')->group(function () {
                Route::get('state', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'state']);
                Route::get('content-tasks', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'contentTasks']);
                Route::get('standards', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'standards']);
                Route::match(['get', 'post'], 'subjects', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'subjects']);
                Route::match(['get', 'post'], 'chapters', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'chapters']);
                Route::post('check-content', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'checkContent']);
                Route::post('resource-status', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'resourceStatus']);
                Route::post('resource-retry', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'retryResource']);
                Route::post('start', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'start']);
                Route::post('stop', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'stop']);
                Route::post('run-now', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'runNow']);
                Route::post('interval', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'setInterval']);
                Route::post('auto-generate/toggle', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'toggleAutoGenerate']);
                Route::post('auto-generate/batch', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'runContentBatch']);
                Route::post('pipeline', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'pipeline']);
                Route::get('eso', [\App\Http\Controllers\AI\TeachLearnCatalogueAgentController::class, 'eso']);
            });
            Route::prefix('curriculum-planning/agent')->group(function () {
                Route::get('state', [\App\Http\Controllers\AI\CurriculumPlanningAgentController::class, 'state']);
                Route::post('start', [\App\Http\Controllers\AI\CurriculumPlanningAgentController::class, 'start']);
                Route::post('stop', [\App\Http\Controllers\AI\CurriculumPlanningAgentController::class, 'stop']);
                Route::post('run-now', [\App\Http\Controllers\AI\CurriculumPlanningAgentController::class, 'runNow']);
                Route::post('interval', [\App\Http\Controllers\AI\CurriculumPlanningAgentController::class, 'setInterval']);
                Route::post('pipeline', [\App\Http\Controllers\AI\CurriculumPlanningAgentController::class, 'pipeline']);
                Route::get('eso', [\App\Http\Controllers\AI\CurriculumPlanningAgentController::class, 'eso']);
            });

            Route::prefix('pal/agent')->group(function () {
                Route::get('state', [\App\Http\Controllers\AI\PalAgentController::class, 'state']);
                Route::get('memory', [\App\Http\Controllers\AI\PalAgentController::class, 'memory']);
                Route::post('start', [\App\Http\Controllers\AI\PalAgentController::class, 'start']);
                Route::post('stop', [\App\Http\Controllers\AI\PalAgentController::class, 'stop']);
                Route::post('run-now', [\App\Http\Controllers\AI\PalAgentController::class, 'runNow']);
                Route::post('interval', [\App\Http\Controllers\AI\PalAgentController::class, 'setInterval']);
                Route::post('pipeline', [\App\Http\Controllers\AI\PalAgentController::class, 'pipeline']);
                Route::get('eso', [\App\Http\Controllers\AI\PalAgentController::class, 'eso']);
            });

            /*
            | Fees — Agentic Intelligence capability: operational control over
            | the two governed Fees agents (k12_fees, k12_fees_predictive) via
            | FeesAgentPipelineService. No "execute" route exists or ever will
            | — every recommendation these produce stays human-approved via
            | RecommendationController::approve(). The scheduled tick this
            | enables is added separately to app/Console/Kernel.php, pending
            | confirmation.
            */
            Route::prefix('fees/agent')->group(function () {
                Route::get('state', [\App\Http\Controllers\AI\FeesAgentController::class, 'state']);
                Route::get('history', [\App\Http\Controllers\AI\FeesAgentController::class, 'history']);
                Route::post('start', [\App\Http\Controllers\AI\FeesAgentController::class, 'start']);
                Route::post('stop', [\App\Http\Controllers\AI\FeesAgentController::class, 'stop']);
                Route::post('run-now', [\App\Http\Controllers\AI\FeesAgentController::class, 'runNow']);
                Route::post('interval', [\App\Http\Controllers\AI\FeesAgentController::class, 'setInterval']);
                Route::post('pipeline', [\App\Http\Controllers\AI\FeesAgentController::class, 'pipeline']);
                Route::get('eso', [\App\Http\Controllers\AI\FeesAgentController::class, 'eso']);
                Route::get('standards', [\App\Http\Controllers\AI\FeesAgentController::class, 'standards']);
                Route::get('students', [\App\Http\Controllers\AI\FeesAgentController::class, 'students']);
                Route::post('send', [\App\Http\Controllers\AI\FeesAgentController::class, 'send']);
                Route::match(['get', 'post'], 'channels', [\App\Http\Controllers\AI\FeesAgentController::class, 'channels']);
                Route::post('approve-delivery', [\App\Http\Controllers\AI\FeesAgentController::class, 'approveDelivery']);
                Route::get('delivery-history', [\App\Http\Controllers\AI\FeesAgentController::class, 'deliveryHistory']);
                Route::get('delivery-run', [\App\Http\Controllers\AI\FeesAgentController::class, 'deliveryRun']);
                Route::get('message-activity', [\App\Http\Controllers\AI\FeesAgentController::class, 'messageActivity']);
            });

            /*
            | Users and Attendance — gated sequential agent pipelines (AI Stack → Automations).
            | Read / analyse / draft only. start/stop switch the continuous automation on and off; there
            | is deliberately no route that executes, sends or writes a business record.
            */
            foreach (['users', 'attendance', 'fees-flow', 'exam-flow', 'exam-assessment-flow', 'timetable', 'admission-flow', 'transport-flow', 'inventory-flow'] as $pipelineModule) {
                Route::prefix($pipelineModule . '/agent')->group(function () use ($pipelineModule) {
                    Route::get('state', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'state'])->defaults('module', $pipelineModule);
                    Route::get('eso', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'eso'])->defaults('module', $pipelineModule);
                    Route::post('start', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'start'])->defaults('module', $pipelineModule);
                    Route::post('stop', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'stop'])->defaults('module', $pipelineModule);
                    Route::post('interval', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'interval'])->defaults('module', $pipelineModule);
                    Route::get('outputs', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'outputs'])->defaults('module', $pipelineModule);
                    Route::get('run', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'run'])->defaults('module', $pipelineModule);
                    Route::get('history', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'history'])->defaults('module', $pipelineModule);
                    Route::post('pipeline', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'pipeline'])->defaults('module', $pipelineModule);
                    if ($pipelineModule === 'exam-assessment-flow') {
                        // The chapter queue: runs on the server (worker / scheduler), so it carries on with no page open.
                        Route::get('queue', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'queueState'])->defaults('module', $pipelineModule);
                        Route::post('queue/start', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'queueStart'])->defaults('module', $pipelineModule);
                        Route::post('queue/backfill', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'queueBackfill'])->defaults('module', $pipelineModule);
                        Route::post('queue/priority', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'queuePrioritize'])->defaults('module', $pipelineModule);
                        Route::post('queue/stop', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'queueStop'])->defaults('module', $pipelineModule);
                        Route::post('queue/approve', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'queueApprove'])->defaults('module', $pipelineModule);
                    }
                    if (in_array($pipelineModule, ['admission-flow', 'transport-flow', 'inventory-flow'], true)) {
                        // The action ledger: read it, and let an administrator approve or reject a pending action.
                        Route::get('actions', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'actions'])->defaults('module', $pipelineModule);
                        Route::post('actions/decide', [\App\Http\Controllers\AI\ModuleAgentPipelineController::class, 'decideAction'])->defaults('module', $pipelineModule);
                    }
                });
            }

            /*
            | Workflows. Note there is no "run this step" route: a run advances only
            | through the engine or by resolving an approval.
            */
            Route::get('/workflows', [WorkflowController::class, 'index']);
            Route::post('/workflows/{workflow}/execute', [WorkflowController::class, 'execute'])
                ->where('workflow', '[a-z0-9_\-]+');
            Route::get('/workflow-runs', [WorkflowController::class, 'runs']);
            Route::get('/workflow-runs/{run}', [WorkflowController::class, 'status'])->whereNumber('run');
            Route::get('/approvals/pending', [WorkflowController::class, 'pendingApprovals']);
            Route::post('/approvals/{approval}/resolve', [WorkflowController::class, 'resolveApproval'])
                ->whereNumber('approval');

            /*
            | Ontology and Knowledge Graph.
            */
            Route::get('/ontology/entities', [OntologyController::class, 'entities']);
            Route::get('/ontology/relationships', [OntologyController::class, 'relationships']);
            Route::post('/ontology/resolve', [OntologyController::class, 'resolve']);
            Route::post('/ontology/candidates', [OntologyController::class, 'candidates']);
            Route::get('/knowledge-graph/relations/{entity}', [OntologyController::class, 'relations'])
                ->where('entity', '[a-z_]+');
            Route::post('/knowledge-graph/query', [OntologyController::class, 'query']);

            /*
            | Centralized Knowledge Graph browser — Modules (GraphVocabulary
            | families) -> Submodules (GraphSchema labels) -> the real connected
            | subgraph for one label, read straight from Neo4j. See
            | GraphModuleBrowser/GraphBrowserController; deliberately separate
            | from the ontology-hybrid routes just above.
            */
            Route::get('/knowledge-graph/browser/modules', [GraphBrowserController::class, 'modules']);
            Route::get('/knowledge-graph/browser/modules/{family}/submodules', [GraphBrowserController::class, 'submodules'])
                ->where('family', '[a-zA-Z0-9_\-]+');
            Route::get('/knowledge-graph/browser/submodules/{label}/graph', [GraphBrowserController::class, 'graph'])
                ->where('label', '[a-zA-Z0-9_\-]+');

            /*
            | The real ERP module/submodule navigation (tblmenumaster-backed),
            | layered on the same GraphModuleBrowser/Neo4j path as the three
            | routes above. "All Modules" shows Institute ERP/LMS + PAL/etc.
            | exactly as the rest of the app's own menus do, not GraphVocabulary's
            | 10 engineering-facing families.
            */
            Route::get('/knowledge-graph/browser/erp-modules', [GraphBrowserController::class, 'erpModules']);
            Route::get('/knowledge-graph/browser/erp-modules/{moduleId}/graph', [GraphBrowserController::class, 'erpModuleGraph'])
                ->whereNumber('moduleId');
            Route::get('/knowledge-graph/browser/erp-modules/{moduleId}/submodules', [GraphBrowserController::class, 'erpSubmodules'])
                ->whereNumber('moduleId');
            Route::get('/knowledge-graph/browser/erp-submodules/{submoduleId}/graph', [GraphBrowserController::class, 'erpSubmoduleGraph'])
                ->whereNumber('submoduleId');

            /*
            | Rebuild additions: global search, path-finder, full node
            | drill-down, and Organization Management's own staff/
            | department/role graph (PR #988, reused via GraphModuleBrowser
            | rather than duplicated). Same GraphBrowserController, same
            | pure-Neo4j rule as the routes just above.
            */
            Route::get('/knowledge-graph/browser/search', [GraphBrowserController::class, 'search']);
            Route::post('/knowledge-graph/browser/path', [GraphBrowserController::class, 'path']);
            Route::get('/knowledge-graph/browser/node/{label}/{id}', [GraphBrowserController::class, 'nodeDetail'])
                ->where('label', '[A-Za-z]+')
                ->whereNumber('id');
            Route::get('/knowledge-graph/browser/organization/staff-graph', [GraphBrowserController::class, 'organizationStaff']);

            /*
            | Fees — graph-only recommendation cards. Every answer is read
            | straight from Neo4j via FeesGraphRecommendationRepository; no
            | SQL fallback. See FeesGraphRecommendationEngine for the
            | honesty-ladder available/reason contract per card.
            */
            Route::get('/knowledge-graph/fees/recommendations', [FeesGraphRecommendationController::class, 'index']);

            /*
            | Fees — the five-capability aggregator. Ties Cross-Module,
            | Graph Reasoning, Predictive, Recommendation and Agentic
            | Intelligence into one payload for the Recommendation panel.
            | See FeesRecommendationIntelligenceController.
            */
            Route::get('/fees/recommendation-intelligence', [FeesRecommendationIntelligenceController::class, 'index']);

            /*
            | Teach/Learn (PAL) — the five-capability aggregator, same shape
            | as FeesRecommendationIntelligenceController. Ties PAL's own
            | Coherence Map / CoherenceRecommender graph reasoning,
            | pal_coherence_risk's governed signals, and
            | PalNextBestActionResolver's ranked-or-real-time recommendation
            | into one payload for Teach/Learn's Recommendation panel. See
            | PalRecommendationIntelligenceController.
            */
            Route::get('/pal/recommendation-intelligence', [PalRecommendationIntelligenceController::class, 'index']);

            /*
            | Exam & Assessment — the five-capability aggregator, same shape
            | as PalRecommendationIntelligenceController /
            | FeesRecommendationIntelligenceController. Ties the governed
            | exam_assessment_low_score signal, its Neo4j Assessment/
            | Question/Chapter/Concept coverage, and
            | ExamAssessmentNextBestActionResolver's ranked recommendation
            | into one payload for the Exam & Assessment Recommendation
            | panel. See ExamAssessmentRecommendationIntelligenceController.
            */
            Route::get('/exam-assessment/recommendation-intelligence', [ExamAssessmentRecommendationIntelligenceController::class, 'index']);

            /*
            | Curriculum Planning — the five-capability aggregator, same
            | shape as the other four. Ties the real Curriculum->Unit->
            | Chapter Neo4j chain, behind-schedule-standard SQL
            | correlations, and CurriculumPlanningNextBestActionResolver's
            | ranked recommendation into one payload. See
            | CurriculumPlanningRecommendationIntelligenceController.
            */
            Route::get('/curriculum-planning/recommendation-intelligence', [CurriculumPlanningRecommendationIntelligenceController::class, 'index']);

            /*
            | Engagement — the five-capability aggregator. graph_reasoning
            | is unconditionally unavailable here (no usable Engagement
            | graph substrate exists — see EngagementGraphReasoningEngine).
            | Ties real attendance/homework SQL correlations and the
            | pipeline's own flagged-student findings into one payload. See
            | EngagementRecommendationIntelligenceController.
            */
            Route::get('/engagement/recommendation-intelligence', [EngagementRecommendationIntelligenceController::class, 'index']);

            /*
            | Fees — Graph Reasoning capability (multi-hop/transitive
            | inference, not direct-edge lookups). Re-tags three of
            | FeesGraphRecommendationEngine's own cards plus one genuinely
            | new cross-standard chain card. See FeesGraphReasoningEngine.
            */
            Route::get('/knowledge-graph/fees/reasoning', [FeesGraphReasoningController::class, 'index']);

            /*
            | Fees — Cross-Module Intelligence capability (fees <-> attendance,
            | fees <-> admissions enquiries, fees <-> PAL engagement/mastery).
            | See FeesCrossModuleInsightEngine for which KG layer backs each pair.
            */
            Route::get('/knowledge-graph/fees/cross-module', [FeesCrossModuleInsightController::class, 'index']);

            /*
            | Fees — Predictive Intelligence capability. Read-only reshaping of
            | what FeesPredictiveAgent (k12_fees_predictive) has already
            | persisted; never runs the agent itself. See
            | FeesPredictiveInsightController.
            */
            Route::get('/fees/predictive', [FeesPredictiveInsightController::class, 'index']);

            /*
            | Fees — Recommendation Intelligence capability: the single most
            | relevant next action for one subject, ranked over already-
            | governed ai_recommendations/ai_cases output. See
            | FeesNextBestActionResolver.
            */
            Route::get('/fees/recommendation-intelligence/next-action', [FeesNextBestActionController::class, 'index']);

            /*
            | Centralized management for the Knowledge Graph — one switch per
            | module, per school, or for the whole platform. `settings` is the
            | admin screen (index/update/destroy); `settings/resolved` is the
            | decentralized read every module calls instead of keeping a
            | Knowledge Graph setting of its own. See
            | KnowledgeGraphSettingsResolver/KnowledgeGraphSettingsController.
            |
            | Deliberately NOT `admin.only`: that middleware trusts
            | McpRequestContext::$isAdmin, which mirrors tbluser.is_admin — empty
            | for every real administrator in this estate (see
            | AdministratorCheck's docblock). The controller checks
            | AdministratorCheck itself instead, the same opt-in GraphBrowserController
            | already uses, so this feature works for real admins without
            | touching the shared gate every other admin.only route still relies on.
            */
            Route::get('/knowledge-graph/settings', [KnowledgeGraphSettingsController::class, 'index']);
            Route::post('/knowledge-graph/settings', [KnowledgeGraphSettingsController::class, 'update']);
            Route::delete('/knowledge-graph/settings', [KnowledgeGraphSettingsController::class, 'destroy']);
            Route::get('/knowledge-graph/settings/resolved', [KnowledgeGraphSettingsController::class, 'resolved']);

            /*
            | The Explorer's own browse tree — module -> submodule -> node
            | types, mirroring GraphModuleBrowser::erpModules()/erpSubmodules()
            | exactly. A different table/concern from settings above (see
            | KnowledgeGraphSettingsResolver's tree methods); feeds the same
            | gate GraphBrowserController's erp* endpoints enforce.
            */
            Route::get('/knowledge-graph/settings/tree', [KnowledgeGraphSettingsController::class, 'tree']);
            Route::post('/knowledge-graph/settings/tree', [KnowledgeGraphSettingsController::class, 'updateTree']);
            Route::delete('/knowledge-graph/settings/tree', [KnowledgeGraphSettingsController::class, 'destroyTree']);

            /*
            | The live Neo4j inventory — every node label the graph actually
            | holds right now, with its real count, whether GraphSchema
            | recognises it. "What we actually know", unfiltered by
            | ModuleGraphMapper's curated per-submodule subset above.
            */
            Route::get('/knowledge-graph/settings/live-inventory', [KnowledgeGraphSettingsController::class, 'liveInventory']);

            /*
            | Generative AI.
            */
            Route::get('/templates', [GenerationController::class, 'templates']);
            Route::post('/generate', [GenerationController::class, 'generate']);
            Route::post('/generated-outputs/{output}/review', [GenerationController::class, 'review'])
                ->whereNumber('output');

            /*
            | Stuck-user assistance — the "are you stuck?" popup's decline path.
            |
            | The "yes, help me" path has no route of its own: it proxies to the
            | /generate route above, naming the k12.stuck_user_help template. Only the
            | "no, I'm fine" path needs a route, since only it writes anything.
            */
            Route::post('/assistance/tickets', [AiAssistanceTicketController::class, 'store']);
            Route::get('/assistance/tickets', [AiAssistanceTicketController::class, 'index']);
            Route::get('/assistance/tickets/{ticket}/screenshot', [AiAssistanceTicketController::class, 'screenshot'])
                ->whereNumber('ticket');

            Route::prefix('live-chat')->group(function () {
                Route::get('session', [\App\Http\Controllers\AI\AiLiveChatController::class, 'sessionGet']);
                Route::post('session', [\App\Http\Controllers\AI\AiLiveChatController::class, 'sessionPost']);
                Route::get('messages', [\App\Http\Controllers\AI\AiLiveChatController::class, 'messagesGet']);
                Route::post('messages', [\App\Http\Controllers\AI\AiLiveChatController::class, 'messagesPost']);
                Route::get('presence', [\App\Http\Controllers\AI\AiLiveChatController::class, 'presenceGet']);
                Route::post('presence', [\App\Http\Controllers\AI\AiLiveChatController::class, 'presencePost']);
                Route::get('slots', [\App\Http\Controllers\AI\AiLiveChatController::class, 'slotsGet']);
                Route::post('slots', [\App\Http\Controllers\AI\AiLiveChatController::class, 'slotsPost']);
                Route::delete('slots', [\App\Http\Controllers\AI\AiLiveChatController::class, 'slotsDelete']);
                Route::get('bookings', [\App\Http\Controllers\AI\AiLiveChatController::class, 'bookingsGet']);
                Route::post('bookings', [\App\Http\Controllers\AI\AiLiveChatController::class, 'bookingsPost']);
                Route::post('meet', [\App\Http\Controllers\AI\AiLiveChatController::class, 'meetPost']);
            });

            /*
            | Saved reports — the documents `ai.templates.generate` writes.
            |
            | These back one page, `/ai-reports/{id}`, which is where the link the
            | generate tool returns actually goes. `regenerate` re-reads the live rows
            | and replaces only the generated table, so it is a write and behaves like
            | one; the rest are the read and the save behind that page's editor.
            */
            Route::get('/reports/{report}', [ReportController::class, 'show'])->whereNumber('report');
            Route::get('/reports/{report}/export', [ReportController::class, 'export'])->whereNumber('report');
            Route::post('/reports/{report}', [ReportController::class, 'save'])->whereNumber('report');
            Route::post('/reports/{report}/regenerate', [ReportController::class, 'regenerate'])
                ->whereNumber('report');
            // Sending is two calls on purpose. `recipients` is a read that names every
            // person a send would reach and shows one of their notices; `send` acts only
            // on the count that read returned. Approving one list and dispatching a
            // different one is the failure this shape exists to make impossible.
            Route::get('/reports/{report}/recipients', [ReportController::class, 'recipients'])
                ->whereNumber('report');
            Route::post('/reports/{report}/send', [ReportController::class, 'send'])
                ->whereNumber('report');

            /*
            | Outcomes, effectiveness and audit.
            */
            Route::get('/outcomes', [OutcomeController::class, 'index']);
            Route::post('/outcomes/measure-due', [OutcomeController::class, 'measureDue']);
            Route::get('/outcomes/effectiveness', [OutcomeController::class, 'effectiveness']);
            Route::get('/audit-logs', [OutcomeController::class, 'auditLogs']);
        });
    });
