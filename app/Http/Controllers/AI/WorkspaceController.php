<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Workspace\AiContextService;
use App\Domain\AI\Workspace\CapabilityResolver;
use App\Domain\AI\Workspace\FlowStateResolver;
use App\Domain\AI\Workspace\ModuleKeyAliases;
use App\Domain\AI\Workspace\OntologyViewResolver;
use App\Domain\AI\Templates\ReportTemplateResolver;
use App\Domain\AI\Workspace\PageDataResolver;
use App\Domain\GenerativeAI\GenerationRequest;
use App\Domain\GenerativeAI\GenerationService;
use App\Domain\KnowledgeGraph\KnowledgeGraphSettingsResolver;
use App\Services\Mcp\AiReportGenerator;
use App\Domain\Workflow\WorkflowEngine;
use Illuminate\Http\Request;
use App\Services\AI\ConversationalSettingsService;
use App\Services\Graph\GraphDrain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The one endpoint the AI panel opens with, plus the actions its tabs dispatch.
 *
 * The panel is a single surface, so it gets a single call: `context` returns where the
 * user is, what the assistant can do there, and anything already in flight for the
 * record on screen. Everything else on this controller is an action one of the five
 * tabs performs.
 *
 * Nothing here bypasses the layers underneath. Running an agent goes through
 * AgentRunner (verb ceiling, tenant pinning, audit); starting a workflow goes through
 * WorkflowEngine (which re-checks the human decision before any consequential step).
 */
class WorkspaceController extends AiController
{
    public function __construct(
        private readonly AiContextService $contextService,
        private readonly CapabilityResolver $capabilities,
        private readonly FlowStateResolver $flow,
        private readonly OntologyViewResolver $ontologyViews,
        private readonly PageDataResolver $pageData,
        private readonly AiReportGenerator $reports,
        private readonly ReportTemplateResolver $reportLayouts,
        private readonly AgentRunner $agents,
        private readonly WorkflowEngine $workflows,
        private readonly GenerationService $generation,
        private readonly KnowledgeGraphSettingsResolver $knowledgeGraphSettings,
        private readonly ConversationalSettingsService $conversationalSettings = new ConversationalSettingsService(),
    ) {
    }

    /**
     * Everything the panel needs to render itself for the current page.
     *
     * Reachable by GET (the shape §23 documents, and convenient to inspect in a
     * browser) and by POST, which is what the panel uses because `selected_records`
     * and `page_data` can be larger than a query string should carry. Both land here.
     */
    public function context(Request $request)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'module' => 'nullable|string|max:100',
                'entity_type' => 'nullable|string|max:100',
                'entity_id' => 'nullable',
                'selected_records' => 'nullable|array|max:100',
                'page_data' => 'nullable|array',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);
            $suggestions = $this->capabilities->resolve($context);

            $projectId = $request->header('x-project-id') ?: 'lms_k12';
            $channelSettings = $this->conversationalSettings->getCentralizedSettings($projectId);

            // Centralized management, decentralized execution: this module reads
            // the central decision rather than keeping a Knowledge Graph switch of
            // its own. A product's frontend uses this to decide whether its
            // Knowledge Graph tab renders at all, the same way `channel_settings`
            // already decides whether the voice button does.
            $knowledgeGraphEnabled = $this->knowledgeGraphSettings->isEnabledFor(
                $context->moduleKey,
                $scope->selectedInstituteId
            );

            return $this->success('AI workspace context resolved.', [
                'context' => $context->toArray(),
                'suggestions' => $suggestions,
                'channel_settings' => $channelSettings,
                'knowledge_graph_settings' => ['enabled' => $knowledgeGraphEnabled],
                // Anything already running or waiting on this record, so the panel can
                // show progress instead of offering to start something twice.
                'active' => [
                    'workflow_runs' => $context->hasEntity() ? $this->entityWorkflowRuns($context, 5) : [],
                    'pending_recommendations' => $context->hasEntity()
                        ? $this->entityPendingRecommendations($context)
                        : [],
                ],
                'ontology_views' => ($context->supports('ontology') && $knowledgeGraphEnabled)
                    ? $this->ontologyViews->available($context)
                    : [],
                // Where this record sits in Signal → … → Outcome, derived from the
                // rows themselves. Drives the stage strip and the single next action.
                'flow' => $this->flow->resolve($context),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The flow on its own, for refreshing the strip after an action without
     * re-resolving every suggestion.
     */
    public function flowState(Request $request)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'entity_type' => 'nullable|string|max:100',
                'entity_id' => 'nullable',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);

            return $this->success('Flow state resolved.', [
                'flow' => $this->flow->resolve($context),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Step-by-step status of the workflows attached to the record on screen.
     *
     * This is the "✓ Risk identified · ✓ Teacher approved · → Activity assigned"
     * view: every step of the pinned version, in order, marked with what has actually
     * happened. Steps that have not been reached yet are listed as pending rather than
     * omitted, because a progress view that only shows the past is not progress.
     */
    public function workflowStatus(Request $request)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'entity_type' => 'nullable|string|max:100',
                'entity_id' => 'nullable',
                'run_id' => 'nullable|integer|min:1',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);

            if (isset($validated['run_id'])) {
                $status = $this->workflows->status((int) $validated['run_id'], $scope);

                if (! $status) {
                    return $this->failure('No such workflow run.', 404);
                }

                return $this->success('Workflow run loaded.', [
                    'runs' => [$this->withPlannedSteps($status, $scope)],
                ]);
            }

            if (! $context->hasEntity()) {
                return $this->success('No record is selected.', ['runs' => []]);
            }

            $runs = [];

            foreach ($this->entityWorkflowRuns($context, 10) as $summary) {
                $status = $this->workflows->status((int) $summary['id'], $scope);

                if ($status) {
                    $runs[] = $this->withPlannedSteps($status, $scope);
                }
            }

            return $this->success('Workflow status loaded.', ['runs' => $runs]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Run an agent for the current context. The subject is taken from the resolved
     * context, not from the request, so the agent analyses the record the user is
     * actually looking at.
     */
    public function runAgent(Request $request, string $agent)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'entity_type' => 'nullable|string|max:100',
                'entity_id' => 'nullable',
                'limit' => 'nullable|integer|min:1|max:200',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);

            $input = array_filter([
                'subject_entity_key' => $context->entityKey,
                'subject_id' => $context->hasEntity() && is_numeric($context->entityId)
                    ? (int) $context->entityId
                    : null,
                'limit' => $validated['limit'] ?? null,
            ], fn ($value) => $value !== null);

            $result = $this->agents->run(
                $agent,
                $scope,
                $input,
                'conversation',
                'workspace:' . ($context->moduleKey ?? 'unknown')
            );

            if ($result['status'] === 'rejected') {
                return $this->failure($result['summary'], 403);
            }

            return $this->success($result['summary'], $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Generate content for the current context. Variables are filled from the
     * resolved entity so a teacher does not retype what is already on screen.
     */
    public function generate(Request $request)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'template_key' => 'required|string|max:120',
                'entity_type' => 'nullable|string|max:100',
                'entity_id' => 'nullable',
                'variables' => 'nullable|array',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);

            if ($scope->isStudent) {
                return $this->failure('Screen analysis is not available to this account.', 403);
            }

            // Caller-supplied variables go FIRST so the values built on the server from
            // the screen's own data always win; a client must not be able to overwrite
            // `records`, `entity_label` or `module` with its own.
            $variables = array_merge(
                $validated['variables'] ?? [],
                array_filter([
                    'entity_label' => $context->entityLabel,
                    'module' => $context->moduleLabel,
                ], fn ($value) => $value !== null),
                $this->scalarAttributes($context->entityAttributes),
                // What is on the screen. Without this an analysis template has nothing
                // to analyse and the model would fall back on general knowledge, which
                // is exactly the failure the grounding rules exist to prevent.
                $this->pageVariables($context)
            );

            $result = $this->generation->generate(
                new GenerationRequest(
                    templateKey: $validated['template_key'],
                    purpose: 'workspace:' . ($context->moduleKey ?? 'unknown'),
                    variables: $variables,
                    domain: 'k12',
                    subjectEntityKey: $context->entityKey,
                    subjectId: $context->hasEntity() ? $context->entityId : null,
                    context: ['route' => $context->route, 'module' => $context->moduleKey],
                ),
                $scope
            );

            if (! $result->succeeded) {
                return $this->failure($result->error ?? 'Generation failed.', 422, $result->safetyReport);
            }

            if (! $result->isUsable()) {
                return $this->failure(
                    $result->safetyPassed
                        ? 'The generated content did not match the expected format.'
                        : 'The generated content did not pass safety checks.',
                    422,
                    ['schema_errors' => $result->schemaErrors, 'safety_report' => $result->safetyReport]
                );
            }

            return $this->success('Content generated.', $result->toArray());
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Build a saved report for the module on screen.
     *
     * Distinct from `generate()`, which writes prose for someone to read and copy.
     * This writes a *document*: a row with an id, a title and an HTML table of live
     * figures, which `/ai-reports/{id}` then previews, edits, refreshes, prints and
     * sends. Those four actions were already built on that page and were unreachable
     * from the assistant, because nothing in the panel ever produced a report to open.
     *
     * Nothing new decides what a report contains: `AiReportGenerator` resolves the
     * module's published layout and reads its rows through the module's own tool, the
     * same way the generate tool does when the chat calls it.
     */
    public function report(Request $request)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                // Optional filters the layout understands. Omitted means the default view.
                'arguments' => 'nullable|array',
                // Which published report to build when the module has several. Omitted
                // keeps the module's default, exactly as before.
                'template_id' => 'nullable|integer|min:1',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);
            $module = $context->moduleKey;

            if ($module === null || $module === 'general') {
                return $this->failure('This page is not a module a report can be built from.', 422);
            }

            $result = $this->reports->generate($scope, array_merge(
                (array) ($validated['arguments'] ?? []),
                ['module' => $module],
                isset($validated['template_id']) ? ['layout_template_id' => (int) $validated['template_id']] : []
            ));

            if (($result['success'] ?? false) !== true) {
                return $this->failure(
                    (string) ($result['message'] ?? 'The report could not be built.'),
                    422,
                    $result['error'] ?? null
                );
            }

            return $this->success((string) $result['message'], $result['data'] ?? []);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The reports and templates the Create tab can offer for the module on screen.
     *
     * Everything returned is a real row: published report layouts and prompt templates
     * from `ai_templates` (the school's own beating the platform baseline), and the
     * `ai_suggestions` rows that already offer them. Nothing is listed that could not
     * be run, and nothing is invented.
     *
     * "Suggested templates" for a report are matched from the rows' own names, keys and
     * category — words they share, such as "pending" or "collection" — and each match
     * says why. It is a suggestion, not a binding: any listed template can be run
     * against the module, and the data each one reads is unchanged.
     */
    public function createOptions(Request $request)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate(['route' => 'required|string|max:500']);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);
            $module = $context->moduleKey;

            if ($module === null || $module === 'general' || ! Schema::hasTable('ai_templates')) {
                return $this->success('No reports or templates for this page.', [
                    'module' => $module,
                    'reports' => [],
                    'templates' => [],
                ]);
            }

            $institute = $scope->selectedInstituteId;
            $role = $scope->role ?? null;

            // Where each template is already offered, from the same rows the Create tab reads.
            $offered = [];
            if (Schema::hasTable('ai_suggestions')) {
                $rows = DB::table('ai_suggestions')
                    ->where('module_key', $module)
                    ->where('capability', 'generative')
                    ->where('status', 1)
                    ->where(function ($inner) use ($institute) {
                        $inner->whereNull('sub_institute_id');
                        if ($institute !== null && $institute !== '') {
                            $inner->orWhere('sub_institute_id', $institute);
                        }
                    })
                    ->orderBy('sort_order')
                    ->get(['label', 'action_type', 'action_ref', 'allowed_roles']);

                foreach ($rows as $row) {
                    $roles = is_string($row->allowed_roles) ? json_decode($row->allowed_roles, true) : null;
                    if (is_array($roles) && $roles !== [] && ! in_array($role, $roles, true)) {
                        continue;
                    }
                    if ($row->action_type === 'generate' && $row->action_ref) {
                        $offered[(string) $row->action_ref][] = (string) $row->label;
                    }
                }
            }

            $defaultLayout = $this->reportLayouts->find($module, $institute);
            $layouts = $this->reportLayouts->listForModule($module, $institute);

            $promptQuery = DB::table('ai_templates')
                ->where('status', 'published')
                ->where(function ($inner) use ($module, $offered) {
                    $inner->where('module_key', $module);
                    if ($offered !== []) {
                        $inner->orWhereIn('template_key', array_keys($offered));
                    }
                })
                ->where(function ($inner) use ($institute) {
                    $inner->whereNull('sub_institute_id');
                    if ($institute !== null && $institute !== '') {
                        $inner->orWhere('sub_institute_id', $institute);
                    }
                });

            if (Schema::hasColumn('ai_templates', 'kind')) {
                $promptQuery->where(fn ($inner) => $inner->whereNull('kind')->orWhere('kind', 'prompt'));
            }

            $byKey = [];
            foreach ($promptQuery->orderByRaw('sub_institute_id IS NULL ASC')->orderByDesc('version')->get() as $row) {
                $byKey[(string) $row->template_key] ??= $row;
            }
            $templates = array_values($byKey);

            $stop = array_merge(
                ['k12', 'report', 'reports', 'summary', 'summarise', 'summarize', 'analysis', 'analyse', 'template', 'the', 'and', 'for'],
                $this->tokens((string) $module)
            );

            $reportsOut = [];
            $suggestedFor = [];

            foreach ($layouts as $layout) {
                $reportTokens = array_values(array_diff(
                    $this->tokens($layout->name . ' ' . $layout->template_key),
                    $stop
                ));

                $matches = [];
                foreach ($templates as $template) {
                    $shared = array_values(array_intersect(
                        $reportTokens,
                        array_diff($this->tokens($template->name . ' ' . $template->template_key), $stop)
                    ));

                    if ($shared === []) {
                        continue;
                    }

                    $score = count($shared)
                        + (($template->category ?? null) !== null && $template->category === $layout->category ? 0.5 : 0);

                    $matches[] = [
                        'template_key' => (string) $template->template_key,
                        'name' => (string) $template->name,
                        'score' => $score,
                        'reason' => 'Both cover: ' . implode(', ', $shared),
                    ];
                    $suggestedFor[(string) $template->template_key][] = (string) $layout->name;
                }

                usort($matches, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));
                if ($matches !== []) {
                    $matches[0]['best'] = true;
                }

                $reportsOut[] = [
                    'id' => (int) $layout->id,
                    'template_key' => (string) $layout->template_key,
                    'name' => (string) $layout->name,
                    'description' => $layout->description,
                    'data_source' => $layout->data_source,
                    'scope' => $layout->sub_institute_id === null ? 'platform' : 'school',
                    'is_default' => $defaultLayout !== null && (int) $defaultLayout->id === (int) $layout->id,
                    'suggested_templates' => $matches,
                ];
            }

            $templatesOut = array_map(fn ($row) => [
                'template_key' => (string) $row->template_key,
                'name' => (string) $row->name,
                'description' => $row->description,
                'category' => $row->category,
                'scope' => $row->sub_institute_id === null ? 'platform' : 'school',
                // Where it is already offered on this module's Create tab.
                'offered_as' => $offered[(string) $row->template_key] ?? [],
                'suggested_for_reports' => array_values(array_unique($suggestedFor[(string) $row->template_key] ?? [])),
                // What the person must supply. The page fills the rest itself; a template
                // about one student's receipt cannot be generated from a school-wide page.
                'inputs' => $this->templateInputs($row),
            ], $templates);

            return $this->success('Create options loaded.', [
                'module' => $module,
                'module_label' => $context->moduleLabel,
                'reports' => $reportsOut,
                'templates' => $templatesOut,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The variables of a template that the page cannot fill, so the person must.
     *
     * The page supplies a fixed set (see pageVariables()): the rows, the figures, the
     * filters and the page's own labels. Anything else a template declares — a student's
     * name, an amount — has to come from the user, or the grounding check rightly
     * refuses to generate from an empty prompt.
     *
     * @return array<int, array{key: string, label: string, required: bool, type: string}>
     */
    private function templateInputs(object $template): array
    {
        $supplied = [
            'records', 'metrics', 'page_title', 'page_type', 'record_count', 'filters',
            'search_query', 'data_source', 'rows_shown', 'is_partial', 'entity_label', 'module',
        ];

        $variables = is_string($template->variables ?? null)
            ? json_decode($template->variables, true)
            : ($template->variables ?? []);

        if (! is_array($variables)) {
            return [];
        }

        $inputs = [];

        foreach ($variables as $variable) {
            $key = (string) ($variable['key'] ?? '');

            if ($key === '' || in_array($key, $supplied, true)) {
                continue;
            }

            $inputs[] = [
                'key' => $key,
                'label' => (string) ($variable['label'] ?? $key),
                'required' => (bool) ($variable['required'] ?? false),
                'type' => (string) ($variable['type'] ?? 'string'),
            ];
        }

        return $inputs;
    }

    /** @return array<int, string> Lower-case alphanumeric words longer than two characters. */
    private function tokens(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', mb_strtolower($text)) ?: [];

        return array_values(array_unique(array_filter($words, fn ($word) => strlen($word) > 2)));
    }

    /**
     * Walk a relationship view for the record on screen.
     */
    public function ontologyView(Request $request, string $view)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'entity_type' => 'nullable|string|max:100',
                'entity_id' => 'nullable',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);

            // Same gate context()/moduleViews() already apply before showing
            // the tab or listing its views — enforced here too so the walk
            // itself cannot be reached by calling this route directly once a
            // module's Knowledge Graph has been switched off.
            if (! $this->knowledgeGraphSettings->isEnabledFor($context->moduleKey, $scope->selectedInstituteId)) {
                return $this->failure('That relationship view is not available here.', 404);
            }

            $result = $this->ontologyViews->resolve($view, $context);

            if (! $result['found']) {
                return $this->failure('That relationship view is not available here.', 404);
            }

            return $this->success('Relationships loaded.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The relationship views available for the module on screen, before any record
     * is selected — what the decentralized Knowledge Graph tab shows before the
     * user has picked one to drill into. Mirrors ontologyView()'s context
     * resolution, but lists by module rather than walking one view for one record.
     *
     * `module`, when sent, names the module directly rather than leaving it to
     * route-pattern matching. The generic /modules/<slug>/<category> family (every
     * module's own Knowledge Graph tab lives there) is not covered by ai_modules'
     * route_patterns, which were written for each module's native routes
     * (/fees/**, /attendance/**, ...) — so for this family the page's own slug is
     * the only reliable signal. Same trust level as AiContextService's entity
     * hints: it steers which module's views are listed, never what is read, since
     * availableForModule() only ever returns view metadata for a matching
     * module_key and a mismatched or unknown key just returns no views.
     */
    public function moduleViews(Request $request)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'module' => 'nullable|string|max:100',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope);
            $moduleKey = $validated['module'] ?? $context->moduleKey;

            if ($moduleKey === null) {
                return $this->success('No module resolved for this page.', [
                    'module' => null,
                    'module_label' => null,
                    'views' => [],
                ]);
            }

            $moduleKey = ModuleKeyAliases::canonicalize($moduleKey);
            $moduleLabel = $context->moduleKey === $moduleKey ? $context->moduleLabel : null;

            if (! $this->knowledgeGraphSettings->isEnabledFor($moduleKey, $scope->selectedInstituteId)) {
                return $this->success('Knowledge Graph is turned off for this module.', [
                    'module' => $moduleKey,
                    'module_label' => $moduleLabel,
                    'views' => [],
                    'knowledge_graph_enabled' => false,
                ]);
            }

            return $this->success('Module views loaded.', [
                'module' => $moduleKey,
                'module_label' => $moduleLabel,
                'views' => $this->ontologyViews->availableForModule($moduleKey, $scope),
                'knowledge_graph_enabled' => true,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Expand one node's real connections in every direction — the
     * click-to-expand backend for the decentralized Knowledge Graph canvas.
     * Unlike `ontologyView()`, this isn't anchored to a page route or a
     * pre-authored view path: the frontend already has `entity`/`id` from
     * whatever was just rendered (the view's root, or an item inside a
     * previous expand response) and asks "what is actually connected to
     * THIS specific node".
     */
    public function expandNode(Request $request, string $entity, string $id)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'limit' => 'nullable|integer|min:1|max:50',
            ]);

            $result = $this->ontologyViews->expandNode($entity, $id, $scope, (int) ($validated['limit'] ?? 10));

            if (! $result['found']) {
                return $this->failure('That node is not available here.', 404);
            }

            return $this->success('Node expanded.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Non-blocking sync health for both Knowledge Graph surfaces — the
     * Centralized explorer and every decentralized module tab.
     *
     * Deliberately MySQL-only: reads `sync_log`/`neo4j_sync_queue` (the
     * outbox tables `GraphDrain::depth()` already reports from) and never
     * opens a Neo4j connection itself, so this stays fast and reliable even
     * while a heavy drain/backfill is actively competing for the graph
     * connection — the exact situation this endpoint exists to be checked
     * during, not around.
     *
     * Reports only what these tables actually record. There is no durable,
     * named "backfill job" concept in this architecture (the outbox is a
     * continuous queue, not a tracked job row), so this never fabricates a
     * percentage or a job id — `status` is derived from real pending/failed
     * counts, and a caller running its own one-off backfill script has no
     * way to be reflected here beyond the rows it writes to these same
     * tables.
     */
    public function graphSyncStatus(Request $request)
    {
        try {
            if (! Schema::hasTable('sync_log') || ! Schema::hasTable('neo4j_sync_queue')) {
                return $this->success('Sync status unavailable.', ['available' => false]);
            }

            $depth = GraphDrain::depth();

            $failedNodes = DB::table('sync_log')->where('status', 'FAILED')->count();
            $failedRels = DB::table('neo4j_sync_queue')->where('status', 'failed')->count();

            $lastNodeSync = DB::table('sync_log')->where('status', 'SUCCESS')->max('processed_at');
            $lastRelSync = DB::table('neo4j_sync_queue')->where('status', 'done')->max('processed_at');
            $lastSync = max(array_filter([$lastNodeSync, $lastRelSync])) ?: null;

            $status = match (true) {
                $failedNodes > 0 || $failedRels > 0 => 'attention',
                $depth['nodes'] > 0 || $depth['rels'] > 0 => 'draining',
                default => 'idle',
            };

            return $this->success('Sync status loaded.', [
                'available' => true,
                'status' => $status,
                'pending_nodes' => $depth['nodes'],
                'pending_relationships' => $depth['rels'],
                'failed_nodes' => $failedNodes,
                'failed_relationships' => $failedRels,
                'last_successful_sync_at' => $lastSync,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Start a workflow from the workspace.
     *
     * Only permitted for definitions whose trigger is manual. A workflow triggered by
     * `recommendation_approved` must be reached by approving its recommendation, so
     * that starting it cannot skip the decision record it depends on.
     */
    public function startWorkflow(Request $request, string $workflow)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'route' => 'required|string|max:500',
                'entity_type' => 'nullable|string|max:100',
                'entity_id' => 'nullable',
                'input' => 'nullable|array',
            ]);

            $context = $this->contextService->resolve($validated['route'], $scope, $validated);

            $definition = Schema::hasTable('workflow_definitions')
                ? DB::table('workflow_definitions')
                    ->where('workflow_key', $workflow)
                    ->where('status', 1)
                    ->first()
                : null;

            if (! $definition) {
                return $this->failure('No such workflow.', 404);
            }

            if ($definition->trigger_type === 'recommendation_approved') {
                return $this->failure(
                    'This process starts when its recommendation is approved, not from here.',
                    422
                );
            }

            $input = array_merge($validated['input'] ?? [], array_filter([
                'entity_type' => $context->entityKey,
                'entity_id' => $context->entityId,
                'entity_label' => $context->entityLabel,
            ], fn ($value) => $value !== null));

            $result = $this->workflows->start($workflow, $scope, $input, array_filter([
                'trigger_type' => 'manual',
                'subject_entity_key' => $context->entityKey,
                'subject_id' => $context->hasEntity() && is_numeric($context->entityId)
                    ? (int) $context->entityId
                    : null,
            ], fn ($value) => $value !== null));

            if ($result['status'] === 'rejected') {
                return $this->failure($result['message'], 403);
            }

            return $this->success($result['message'], $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    // ---------------------------------------------------------------- internals

    /**
     * Merge the run's recorded steps with the version's planned steps, so the panel
     * can render the whole journey rather than only the part already executed.
     */
    private function withPlannedSteps(array $status, $scope): array
    {
        $run = Schema::hasTable('workflow_runs')
            ? DB::table('workflow_runs')->where('id', $status['id'])->first()
            : null;

        $planned = [];

        if ($run && Schema::hasTable('workflow_versions')) {
            $version = DB::table('workflow_versions')->where('id', $run->version_id)->first();
            $planned = $version ? $this->decode($version->steps) : [];
        }

        $executed = collect($status['steps'] ?? [])->keyBy('step_key');
        $steps = [];
        $reachedCurrent = false;

        foreach ($planned as $index => $step) {
            if (! is_array($step) || empty($step['key'])) {
                continue;
            }

            $key = (string) $step['key'];
            $record = $executed->get($key);
            $isCurrent = ($status['current_step_key'] ?? null) === $key;

            if ($isCurrent) {
                $reachedCurrent = true;
            }

            $steps[] = [
                'key' => $key,
                'label' => $step['label'] ?? $this->humanize($key),
                'type' => $step['type'] ?? null,
                'sequence' => $index,
                // A step with no record that sits after the current one has not run yet.
                'status' => $record['status'] ?? ($isCurrent ? 'current' : ($reachedCurrent ? 'pending' : 'pending')),
                'is_current' => $isCurrent,
                'started_at' => $record['started_at'] ?? null,
                'finished_at' => $record['finished_at'] ?? null,
                'error_message' => $record['error_message'] ?? null,
                'output' => $record['output'] ?? null,
                'requires_approval' => ($step['type'] ?? null) === 'approval',
            ];
        }

        // Anything executed that the version no longer declares (an edited definition
        // after this run started) is appended rather than dropped.
        foreach ($executed as $key => $record) {
            if (! collect($steps)->firstWhere('key', $key)) {
                $steps[] = [
                    'key' => $key,
                    'label' => $record['label'] ?? $this->humanize((string) $key),
                    'type' => $record['step_type'] ?? null,
                    'sequence' => count($steps),
                    'status' => $record['status'],
                    'is_current' => false,
                    'started_at' => $record['started_at'] ?? null,
                    'finished_at' => $record['finished_at'] ?? null,
                    'error_message' => $record['error_message'] ?? null,
                    'output' => $record['output'] ?? null,
                    'requires_approval' => false,
                ];
            }
        }

        $status['planned_steps'] = $steps;
        $status['progress'] = [
            'total' => count($steps),
            'completed' => count(array_filter($steps, fn ($step) => $step['status'] === 'completed')),
        ];

        return $status;
    }

    /**
     * Workflow runs attached to the record on screen.
     */
    private function entityWorkflowRuns($context, int $limit): array
    {
        if (! Schema::hasTable('workflow_runs') || ! $context->hasEntity()) {
            return [];
        }

        return DB::table('workflow_runs')
            ->where('sub_institute_id', $context->scope->selectedInstituteId)
            ->where('subject_entity_key', $context->entityKey)
            ->where('subject_id', $context->entityId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'reference' => $row->run_reference,
                'workflow_key' => $row->workflow_key,
                'status' => $row->status,
                'current_step_key' => $row->current_step_key,
                'started_at' => $row->started_at,
                'finished_at' => $row->finished_at,
            ])
            ->all();
    }

    /**
     * Recommendations waiting on a decision for this record — the "Approval required"
     * state the panel surfaces before anything can proceed.
     */
    private function entityPendingRecommendations($context): array
    {
        if (! Schema::hasTable('ai_recommendations') || ! $context->hasEntity()) {
            return [];
        }

        return DB::table('ai_recommendations')
            ->where('sub_institute_id', $context->scope->selectedInstituteId)
            ->where('subject_entity_key', $context->entityKey)
            ->where('subject_id', $context->entityId)
            ->where('status', 'pending_approval')
            ->where('governance_passed', true)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'reference' => $row->recommendation_reference,
                'title' => $row->title,
                'action_type' => $row->action_type,
                'risk_level' => $row->risk_level,
                'confidence' => $row->confidence === null ? null : (float) $row->confidence,
                'requires_approval' => true,
                'case_id' => $row->case_id ? (int) $row->case_id : null,
            ])
            ->all();
    }

    /**
     * The page snapshot, flattened into template variables.
     *
     * This is what lets one shared template — `k12.analyse.list` — produce an analysis
     * of fee defaulters on one page and library loans on another. The template never
     * names a module; it renders whatever the page reported.
     *
     * Rows are rendered as a compact list rather than JSON: the model reads them
     * better, and it keeps a serialised object from ever reaching a prompt that might
     * echo it back to the user.
     */
    private function pageVariables($context): array
    {
        $page = $context->page;

        // Where the page reported nothing, ask the module. A page that stays silent is
        // not evidence of an empty module, and treating it as such is what produced
        // "this catalogue currently shows no courses" for a school with 208 of them.
        $fallback = $this->pageData->resolve($context);

        $records = $page->records !== [] ? $page->records : $fallback['records'];
        $metrics = $page->metrics !== [] ? $page->metrics : $fallback['metrics'];
        $recordCount = $page->hasRecords() ? $page->recordCount : $fallback['record_count'];

        $filters = $page->describeFilters();

        if ($filters === null && $fallback['filters'] !== []) {
            $filters = implode(', ', array_map(
                fn (array $filter) => $filter['label'] . ': ' . $filter['value'],
                $fallback['filters']
            ));
        }

        $variables = [
            'page_title' => $page->title ?? $context->moduleLabel ?? 'this page',
            'page_type' => $context->pageType,
            'record_count' => (string) $recordCount,
            'filters' => $filters ?? 'none',
            'search_query' => $page->searchQuery ?? '',
            // So a template — and anyone reading the stored request — can tell whether
            // the rows came from the screen or from the module behind it.
            'data_source' => $page->records !== []
                ? 'the page'
                : ($fallback['resolved'] ? ($fallback['source'] ?? 'the module') : 'none'),
        ];

        $variables['metrics'] = $metrics === []
            ? 'none reported'
            : implode('; ', array_map(
                fn (array $metric) => $metric['label'] . ': ' . $metric['value']
                    . ($metric['unit'] ? ' ' . $metric['unit'] : '')
                    . ($metric['trend'] ? ' (' . $metric['trend'] . ')' : ''),
                $metrics
            ));

        $variables['records'] = $records === []
            ? 'none listed'
            : implode("\n", array_map(function (array $record) {
                $attributes = implode(', ', array_map(
                    fn ($key, $value) => "{$key}: {$value}",
                    array_keys($record['attributes']),
                    $record['attributes']
                ));

                $label = $record['label'] ?? ('#' . ($record['id'] ?? '?'));

                return '- ' . $label . ($attributes !== '' ? " ({$attributes})" : '');
            }, $records));

        // Stated explicitly so the template can tell the model when it is looking at a
        // window rather than the whole set.
        $variables['is_partial'] = $recordCount > count($records) ? 'yes' : 'no';
        $variables['rows_shown'] = (string) count($records);

        return $variables;
    }

    private function scalarAttributes(array $attributes): array
    {
        $scalars = [];

        foreach ($attributes as $key => $value) {
            if (is_scalar($value)) {
                $scalars[$key] = $value;
            }
        }

        return $scalars;
    }

    private function humanize(string $value): string
    {
        return ucfirst(str_replace('_', ' ', $value));
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
