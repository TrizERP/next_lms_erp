<?php

namespace App\Providers;

use App\Domain\AI\Agents\AgentRegistry;
use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\Decisions\DecisionGate;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Outcomes\OutcomeTracker;
use App\Domain\AI\Recommendations\RecommendationDrafter;
use App\Domain\AI\Signals\SignalStore;
use App\Domain\AI\Signals\ThresholdRegistry;
use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\AI\Workspace\AiContextService;
use App\Domain\AI\Workspace\CapabilityResolver;
use App\Domain\AI\Workspace\FlowStateResolver;
use App\Domain\AI\Workspace\OntologyViewResolver;
use App\Domain\AI\Workspace\PageTypeResolver;
use App\Domain\AI\Workspace\RouteMatcher;
use App\Domain\GenerativeAI\GenerationService;
use App\Domain\Intelligence\Auth\ServiceTokenIssuer;
use App\Domain\Intelligence\Auth\ServiceTokenVerifier;
use App\Domain\Intelligence\Generate\TaskRouter;
use App\Domain\Intelligence\Metering\QuotaGuard;
use App\Domain\Intelligence\Recommend\Adapters\CurriculumPlanningRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\EngagementRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\ExamAssessmentRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\FeesRecommendAdapter;
use App\Domain\Intelligence\Recommend\Adapters\PalRecommendAdapter;
use App\Domain\Intelligence\Recommend\RecommendAdapterRegistry;
use App\Http\Middleware\Intelligence\IntelligenceAuth;
use App\Domain\GenerativeAI\OutputValidator;
use App\Domain\GenerativeAI\SafetyChecker;
use App\Domain\Governance\EsoBindingRule;
use App\Domain\Governance\ExplainVerb;
use App\Domain\Governance\GovernanceValidator;
use App\Domain\Governance\GroundedClaims;
use App\Domain\Governance\RecommendVerb;
use App\Domain\K12\AcademicRisk\AcademicRiskAgent;
use App\Domain\K12\AcademicRisk\AssessmentDeclineDetector;
use App\Domain\K12\AcademicRisk\AttendanceRiskDetector;
use App\Domain\K12\AcademicRisk\CreateAcademicInterventionAction;
use App\Domain\K12\AcademicRisk\Metrics\AssessmentAverageResolver;
use App\Domain\K12\AcademicRisk\Metrics\AttendanceRateResolver;
use App\Domain\K12\AcademicRisk\Metrics\PalMasteryTrendResolver;
use App\Domain\K12\AcademicRisk\MissedAssignmentDetector;
use App\Domain\K12\AcademicRisk\StudentScope;
use App\Domain\K12\Fees\SendFeesReminderAction;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\Ontology\EntityResolver;
use App\Domain\Ontology\OntologyRegistry;
use App\Domain\SharedContext\ContextAssembler;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\Templates\TemplateRegistry;
use App\Domain\Workflow\Actions\ActionRegistry;
use App\Domain\Workflow\ConditionEvaluator;
use App\Domain\Workflow\StepHandlerRegistry;
use App\Domain\Workflow\Steps\ActionStepHandler;
use App\Domain\Workflow\Steps\AgentStepHandler;
use App\Domain\Workflow\Steps\ApprovalStepHandler;
use App\Domain\Workflow\Steps\GenerateStepHandler;
use App\Domain\Workflow\Steps\MeasureStepHandler;
use App\Domain\Workflow\Steps\NotifyStepHandler;
use App\Services\Neo4jService;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Wires the shared intelligence layer.
 *
 * Modelled on McpServiceProvider: singletons, tagged collections, and
 * `loadRoutesFrom`. Nothing here touches RouteServiceProvider or any existing
 * provider, so the 578 legacy controllers and 32 route files are unaffected.
 *
 * Registration is the only place step handlers, workflow actions and metric
 * resolvers are declared. That is intentional — it makes "what can this system
 * actually do?" answerable by reading one file.
 */
class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(config_path('ai.php'), 'ai');
        $this->mergeConfigFrom(config_path('intelligence.php'), 'intelligence');

        $this->registerFoundation();
        $this->registerGovernance();
        $this->registerIntelligence();
        $this->registerGeneration();
        $this->registerWorkflow();
        $this->registerAgents();
        $this->registerWorkspace();
        $this->registerLifecycle();
        $this->registerK12();
        $this->registerIntelligenceGateway();
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/ai.php'));

        // The v1 front door. Off with INTELLIGENCE_API_ENABLED=false, without a deploy.
        if (config('intelligence.enabled', true)) {
            $this->loadRoutesFrom(base_path('routes/intelligence_v1.php'));
        }
        RateLimiter::for('ai', function (Request $request) {
            $limit = (int) config('ai.rate_limit.per_minute', 60);
            $auth = $request->attributes->get('mcp_auth', []);

            return Limit::perMinute($limit)->by($auth['user_id'] ?? $request->ip());
        });
    }

    // ---- Intelligence API v1 gateway ---------------------------------------

    /** The retiring secrets: a list, or the comma-separated environment value; blanks are dropped. @return list<string> */
    private static function previousSecrets(mixed $configured): array
    {
        $list = is_string($configured) ? explode(',', $configured) : (array) $configured;

        return array_values(array_filter(array_map(static fn ($secret) => trim((string) $secret), $list), static fn (string $secret) => $secret !== ''));
    }

    private function registerIntelligenceGateway(): void
    {
        $products = fn (): array => array_keys((array) config('intelligence.products', []));

        $this->app->singleton(ServiceTokenVerifier::class, fn () => new ServiceTokenVerifier(
            config('intelligence.service_tokens.secret'),
            (string) config('intelligence.service_tokens.issuer'),
            (int) config('intelligence.service_tokens.max_ttl_seconds'),
            (int) config('intelligence.service_tokens.leeway_seconds'),
            $products(),
            self::previousSecrets(config('intelligence.service_tokens.previous_secrets')),
        ));

        $this->app->singleton(ServiceTokenIssuer::class, fn () => new ServiceTokenIssuer(
            config('intelligence.service_tokens.secret'),
            (string) config('intelligence.service_tokens.issuer'),
            (int) config('intelligence.service_tokens.max_ttl_seconds'),
            $products(),
        ));

        $this->app->singleton(QuotaGuard::class, fn ($app) => new QuotaGuard(
            $app->make(\Illuminate\Cache\RateLimiter::class),
            (array) config('intelligence.quota'),
        ));

        $this->app->singleton(\App\Domain\Intelligence\Metering\BillingExport::class, fn ($app) => new \App\Domain\Intelligence\Metering\BillingExport(
            $app->make(\App\Domain\Intelligence\Metering\UsageReport::class),
            (array) config('intelligence.billing.unit_prices', []),
            (string) config('intelligence.billing.currency', 'USD'),
        ));

        $this->app->when(IntelligenceAuth::class)->needs('$products')->give($products);

        // The client a product backend uses to call a gateway. Built on first use, so an app that never calls one
        // (including the gateway host itself) needs no client settings.
        $this->app->singleton(\App\Domain\Intelligence\Client\IntelligenceClient::class, fn ($app) => new \App\Domain\Intelligence\Client\IntelligenceClient(
            $app->make(\Illuminate\Http\Client\Factory::class),
            \App\Domain\Intelligence\Client\IntelligenceClientConfig::fromArray((array) config('intelligence.client', [])),
        ));

        // task_type => AI capability, from config; the gateway holds no provider or model preference of its own.
        $this->app->bind(TaskRouter::class, fn () => new TaskRouter((array) config('intelligence.task_capabilities', [])));

        // Goals go through the existing orchestration queue; JobService only knows this narrow seam.
        $this->app->bind(\App\Domain\Intelligence\Jobs\GoalEngine::class, \App\Domain\Intelligence\Jobs\OrchestrationGoalEngine::class);

        // One adapter per product module, each wrapping the resolver that module's own screen already uses.
        // bind, not singleton: the registry is cheap and holds no state worth keeping between requests.
        $this->app->bind(RecommendAdapterRegistry::class, fn ($app) => new RecommendAdapterRegistry([
            $app->make(FeesRecommendAdapter::class),
            $app->make(PalRecommendAdapter::class),
            $app->make(ExamAssessmentRecommendAdapter::class),
            $app->make(CurriculumPlanningRecommendAdapter::class),
            $app->make(EngagementRecommendAdapter::class),
        ]));
    }

    // ---- Ontology, graph, audit -------------------------------------------

    private function registerFoundation(): void
    {
        // Scoped, not singleton: the schema cannot change inside one request, so the memo
        // is always right for the life of that request — and it is rebuilt for the next
        // one, so a long-lived worker cannot keep answering from before a migration.
        // `SchemaCache` carries the measurements that made this necessary.
        $this->app->scoped(\App\Domain\AI\Support\SchemaCache::class);

        $this->app->singleton(OntologyRegistry::class);
        $this->app->singleton(AiAuditLogger::class);
        $this->app->singleton(ThresholdRegistry::class);
        $this->app->singleton(StudentScope::class);

        // Shared Context Graph (production-integration gate, Phase 2): the
        // one interface binding needed so AgentRunner/AgentContext and
        // PedagogySuggestedContentService can resolve ContextAssemblyContract
        // by type. ContextAssembler itself was already resolvable via plain
        // autowiring (SharedContextController type-hints it directly) --
        // this only ADDS the interface as a second, equally-valid way to
        // resolve the same instance; it changes no existing resolution.
        // `bind`, not singleton: ContextAssembler is stateless per call and
        // holds nothing worth keeping between requests (see its own
        // docblock -- "never persisted as its own row").
        $this->app->bind(ContextAssemblyContract::class, ContextAssembler::class);

        $this->app->singleton(
            EntityResolver::class,
            fn ($app) => new EntityResolver($app->make(OntologyRegistry::class))
        );

        // Neo4j is optional at runtime. If the driver cannot be constructed the graph
        // service falls back to SQL rather than the whole layer failing to boot.
        $this->app->singleton(GraphQueryService::class, function ($app) {
            $neo4j = null;

            if (config('ai.knowledge_graph.prefer_graph', true)) {
                try {
                    $neo4j = $app->make(Neo4jService::class);
                } catch (Throwable) {
                    $neo4j = null;
                }
            }

            return new GraphQueryService($app->make(OntologyRegistry::class), $neo4j);
        });

        // Same "nullable-with-default resolves to null unless explicitly
        // bound" trap as GraphQueryService above — without this,
        // ExamAssessmentRecommendationIntelligenceController's Graph
        // Reasoning Intelligence capability would silently report "no
        // Neo4j connection" even when Neo4j is reachable.
        $this->app->singleton(
            \App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine::class,
            function ($app) {
                $neo4j = null;

                try {
                    $neo4j = $app->make(Neo4jService::class);
                } catch (Throwable) {
                    $neo4j = null;
                }

                return new \App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine(
                    $app->make(GraphQueryService::class),
                    $app->make(OntologyRegistry::class),
                    $neo4j
                );
            }
        );

        // Same trap, same fix — see the comment above.
        $this->app->singleton(
            \App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningGraphReasoningEngine::class,
            function ($app) {
                $neo4j = null;

                try {
                    $neo4j = $app->make(Neo4jService::class);
                } catch (Throwable) {
                    $neo4j = null;
                }

                return new \App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningGraphReasoningEngine($neo4j);
            }
        );

        // Platform Services' Workflow (approval chains — platform_workflows /
        // WorkflowController) — NOT the same class as registerWorkflow()'s
        // App\Domain\Workflow\WorkflowEngine below, which is the separate
        // AI-agent execution engine. Both constructors declare their Neo4j
        // dependency as nullable-with-default, which the container resolves
        // to null unless the class is explicitly bound (see this method's own
        // GraphQueryService comment just above) — so without this block,
        // every approver resolution would silently no-op.
        $this->app->singleton(\App\Services\Platform\WorkflowApproverResolver::class, function ($app) {
            $neo4j = null;

            try {
                $neo4j = $app->make(Neo4jService::class);
            } catch (Throwable) {
                $neo4j = null;
            }

            return new \App\Services\Platform\WorkflowApproverResolver($neo4j);
        });

        $this->app->singleton(
            \App\Services\Platform\WorkflowEngine::class,
            fn ($app) => new \App\Services\Platform\WorkflowEngine(
                $app->make(\App\Services\Platform\WorkflowApproverResolver::class)
            )
        );
    }

    // ---- Governance kernel -------------------------------------------------

    private function registerGovernance(): void
    {
        $this->app->singleton(GroundedClaims::class);
        $this->app->singleton(EsoBindingRule::class);

        $this->app->singleton(
            ExplainVerb::class,
            fn ($app) => new ExplainVerb($app->make(GroundedClaims::class))
        );

        $this->app->singleton(RecommendVerb::class, fn ($app) => new RecommendVerb(
            $app->make(GroundedClaims::class),
            $app->make(EsoBindingRule::class)
        ));

        $this->app->singleton(GovernanceValidator::class, fn ($app) => new GovernanceValidator(
            $app->make(ExplainVerb::class),
            $app->make(RecommendVerb::class),
            $app->make(GroundedClaims::class),
            $app->make(EsoBindingRule::class)
        ));
    }

    // ---- Signal, evidence, case, explanation, recommendation, decision -----

    private function registerIntelligence(): void
    {
        $this->app->singleton(
            EvidenceStore::class,
            fn ($app) => new EvidenceStore($app->make(AiAuditLogger::class))
        );

        $this->app->singleton(SignalStore::class, fn ($app) => new SignalStore(
            $app->make(EvidenceStore::class),
            $app->make(AiAuditLogger::class)
        ));

        $this->app->singleton(CaseBuilder::class, fn ($app) => new CaseBuilder(
            $app->make(SignalStore::class),
            $app->make(EvidenceStore::class),
            $app->make(ThresholdRegistry::class),
            $app->make(AiAuditLogger::class)
        ));

        $this->app->singleton(ExplanationBuilder::class, fn ($app) => new ExplanationBuilder(
            $app->make(GovernanceValidator::class),
            $app->make(AiAuditLogger::class)
        ));

        $this->app->singleton(RecommendationDrafter::class, fn ($app) => new RecommendationDrafter(
            $app->make(GovernanceValidator::class),
            $app->make(AiAuditLogger::class)
        ));

        $this->app->singleton(DecisionGate::class, fn ($app) => new DecisionGate(
            $app->make(AiAuditLogger::class),
            $app->make(EsoBindingRule::class)
        ));

        // Metric resolvers: a metric with no resolver cannot be measured, so this
        // list is effectively the set of outcomes the platform can honestly score.
        $this->app->tag([
            AssessmentAverageResolver::class,
            AttendanceRateResolver::class,
            PalMasteryTrendResolver::class,
        ], 'ai.metric_resolvers');

        $this->app->singleton(OutcomeTracker::class, fn ($app) => new OutcomeTracker(
            $app->make(AiAuditLogger::class),
            $app->tagged('ai.metric_resolvers')
        ));
    }

    // ---- Templates and generation -----------------------------------------

    private function registerGeneration(): void
    {
        $this->app->singleton(TemplateRegistry::class);
        $this->app->singleton(OutputValidator::class);
        $this->app->singleton(SafetyChecker::class);

        $this->app->singleton(GenerationService::class, fn ($app) => new GenerationService(
            $app->make(TemplateRegistry::class),
            $app->make(OutputValidator::class),
            $app->make(SafetyChecker::class),
            $app->make(AiAuditLogger::class),
            $app->make(\App\Domain\AI\Support\ModelClient::class),
            $app->make(\App\Domain\AI\Configuration\AiModelClientFactory::class)
        ));
    }

    // ---- Workflow ----------------------------------------------------------

    private function registerWorkflow(): void
    {
        $this->app->singleton(ConditionEvaluator::class);

        // Everything a workflow is allowed to DO. Nothing outside this list is
        // reachable from a workflow definition, however it is written.
        $this->app->tag([
            CreateAcademicInterventionAction::class,
            SendFeesReminderAction::class,
        ], 'workflow.actions');

        $this->app->singleton(
            ActionRegistry::class,
            fn ($app) => new ActionRegistry($app->tagged('workflow.actions'))
        );

        $this->app->singleton(ActionStepHandler::class, fn ($app) => new ActionStepHandler(
            $app->make(ActionRegistry::class),
            $app->make(AiAuditLogger::class)
        ));

        $this->app->singleton(ApprovalStepHandler::class);

        $this->app->singleton(
            NotifyStepHandler::class,
            fn ($app) => new NotifyStepHandler($app->make(AiAuditLogger::class))
        );

        $this->app->singleton(
            GenerateStepHandler::class,
            fn ($app) => new GenerateStepHandler($app->make(GenerationService::class))
        );

        $this->app->singleton(
            MeasureStepHandler::class,
            fn ($app) => new MeasureStepHandler($app->make(OutcomeTracker::class))
        );

        $this->app->singleton(
            AgentStepHandler::class,
            fn ($app) => new AgentStepHandler($app->make(AgentRunner::class))
        );

        $this->app->tag([
            ActionStepHandler::class,
            ApprovalStepHandler::class,
            NotifyStepHandler::class,
            GenerateStepHandler::class,
            MeasureStepHandler::class,
            AgentStepHandler::class,
        ], 'workflow.step_handlers');

        $this->app->singleton(
            StepHandlerRegistry::class,
            fn ($app) => new StepHandlerRegistry($app->tagged('workflow.step_handlers'))
        );

        $this->app->singleton(\App\Domain\Workflow\WorkflowEngine::class, fn ($app) => new \App\Domain\Workflow\WorkflowEngine(
            $app->make(StepHandlerRegistry::class),
            $app->make(ConditionEvaluator::class),
            $app->make(GovernanceValidator::class),
            $app->make(AiAuditLogger::class)
        ));
    }

    // ---- Agents ------------------------------------------------------------

    private function registerAgents(): void
    {
        $this->app->singleton(AgentRegistry::class);

        $this->app->singleton(AgentRunner::class, fn ($app) => new AgentRunner(
            $app->make(AgentRegistry::class),
            $app,
            $app->make(GovernanceValidator::class),
            $app->make(AiAuditLogger::class),
            $app->make(EntityResolver::class),
            $app->make(GraphQueryService::class),
            $app->make(SignalStore::class),
            $app->make(EvidenceStore::class),
            $app->make(CaseBuilder::class),
            $app->make(ExplanationBuilder::class),
            $app->make(RecommendationDrafter::class),
            $app->make(ContextGraphResolver::class),
            $app->make(ContextAssemblyContract::class)
        ));

        // ---- Autonomous Development pilot (sandboxed, off by default) -------
        $this->app->singleton(\App\Domain\AI\DevPilot\DevPilotPolicy::class);
        $this->app->bind(\App\Domain\AI\DevPilot\Model\DevModel::class, \App\Domain\AI\DevPilot\Model\AiModelDevModel::class);
        // The work model (projects, requirements, tasks) reads agents from the one shared registry.
        $this->app->bind(\App\Domain\AI\DevPilot\Work\AgentDirectory::class, \App\Domain\AI\DevPilot\Work\RegistryAgentDirectory::class);

        // ---- Centralized AI Orchestration Layer ----------------------------

        $this->app->singleton(\App\Domain\AI\Orchestration\CentralAgentRegistry::class, fn ($app) => new \App\Domain\AI\Orchestration\CentralAgentRegistry(
            $app->make(AgentRegistry::class),
            $app
        ));

        $this->app->singleton(\App\Domain\AI\Orchestration\OrchestrationGraphService::class, function ($app) {
            $neo4j = null;

            try {
                $neo4j = $app->make(Neo4jService::class);
            } catch (Throwable) {
                $neo4j = null;
            }

            return new \App\Domain\AI\Orchestration\OrchestrationGraphService($neo4j);
        });

        $this->app->singleton(\App\Domain\AI\Orchestration\AgentSelector::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\TaskDecomposer::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\AgentHandoffBus::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\ExistingAgentExecutor::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\OrchestrationRunStore::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\WorkflowOrchestrator::class);
        $this->app->singleton(\App\Domain\AI\Orchestration\MasterOrchestrationAgent::class);
    }

    // ---- AI Workspace ------------------------------------------------------

    /**
     * The unified panel's resolvers. Route→module→entity mapping and per-module
     * capability config both live in the database, so these are thin services over
     * `ai_modules`, `ai_suggestions` and `ai_ontology_views` rather than logic that
     * would need a deploy to change.
     */
    private function registerWorkspace(): void
    {
        $this->app->singleton(RouteMatcher::class);

        // Stateless, and consulted on every panel open: the page-type rules come from
        // config, so a singleton just avoids re-reading them per request.
        $this->app->singleton(PageTypeResolver::class, fn ($app) => new PageTypeResolver(
            $app->make(RouteMatcher::class),
            (array) config('ai.page_types', [])
        ));

        $this->app->singleton(AiContextService::class, fn ($app) => new AiContextService(
            $app->make(RouteMatcher::class),
            $app->make(EntityResolver::class),
            $app->make(OntologyRegistry::class),
            $app->make(PageTypeResolver::class)
        ));

        $this->app->singleton(
            CapabilityResolver::class,
            fn ($app) => new CapabilityResolver(
                $app->make(AgentRegistry::class),
                $app->make(PageTypeResolver::class)
            )
        );

        // Stateless: it derives the stage from the rows on every call rather than
        // holding anything, so a singleton is safe and cheap.
        $this->app->singleton(FlowStateResolver::class);

        $this->app->singleton(OntologyViewResolver::class, fn ($app) => new OntologyViewResolver(
            $app->make(GraphQueryService::class),
            $app->make(OntologyRegistry::class)
        ));
    }

    // ---- The twelve-stage lifecycle ----------------------------------------

    /**
     * One pipeline, twelve stages, one class each.
     *
     * The tagged list below is the lifecycle. Reading it tells you every stage the
     * platform has, in one place, and the pipeline sorts them into execution order
     * itself — so a stage cannot be accidentally left out of the middle of the ladder by
     * a registration written in the wrong order.
     *
     * Everything here is additive. While `ai.lifecycle.enabled` is false these bindings
     * are constructed but never invoked, and /ask keeps using the previous service.
     */
    private function registerLifecycle(): void
    {
        $this->app->singleton(\App\Domain\AI\Support\OpenRouterClient::class);
        $this->app->singleton(\App\Domain\AI\Support\GeminiClient::class);
        $this->app->singleton(\App\Domain\AI\Support\OpenAiCompatibleClient::class);

        // Centralised AI configuration: which module calls which provider, on which
        // model, with whose key. Registries are stateless lookups, so singletons.
        $this->app->singleton(\App\Domain\AI\Configuration\AiModuleRegistry::class);
        $this->app->singleton(\App\Domain\AI\Configuration\ProviderCatalog::class);
        $this->app->singleton(\App\Domain\AI\Configuration\ModelCatalog::class);

        // Scoped, not left unbound: `ModuleModelBindings` carries a per-institute row
        // cache that a `save()` or `clear()` clears on itself, and `AiConfigurationResolver`
        // (below) holds a `ModuleModelBindings` of its own for its whole life as a
        // singleton. Left unbound, the container hands the resolver one instance and
        // anything else that asks for `ModuleModelBindings::class` — a controller saving a
        // binding, for one — a completely different one: a save's cache-clear would land
        // on an instance the resolver never consults, and a resolve straight after would
        // silently answer from before the save. One instance per request, the same
        // reasoning `SchemaCache` above gets, closes that gap; the "always call save then
        // resolve" order the one caller today happens to use is what has kept it from
        // showing up yet.
        $this->app->scoped(\App\Domain\AI\Configuration\ModuleModelBindings::class);

        $this->app->singleton(\App\Domain\AI\Configuration\AiConfigurationResolver::class);
        $this->app->singleton(\App\Domain\AI\Configuration\AiModelClientFactory::class);

        // The default when nobody asks for a module's client: the SHARED POOL chain.
        //
        // This used to be whichever driver `AI_PROVIDER` named, built straight from the
        // environment — which meant any caller that injected `ModelClient` instead of asking
        // the factory ran on a provider the administrator had never chosen and could not see.
        // It is now the same chain a module with nothing saved resolves to: the providers that
        // have an active key in `ai_api_keys`, in the order the administrator ranked them, with
        // fallback and usage recording. Nothing here reads a key from the environment.
        //
        // `bind`, not `singleton`: a chain captures the keys as they were when it was built, so
        // a long-lived worker would otherwise keep a rotated key forever. Building one is a few
        // cached lookups.
        $this->app->bind(\App\Domain\AI\Support\ModelClient::class, function ($app) {
            return $app->make(\App\Domain\AI\Configuration\AiModelClientFactory::class)->for(null);
        });

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\Modules\ModuleRegistry::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\Modules\ModuleRegistry(
                $app->make(AgentRegistry::class)
            )
        );

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\Modules\ModuleResolver::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\Modules\ModuleResolver(
                $app->make(\App\Domain\AI\Lifecycle\Modules\ModuleRegistry::class),
                $app->make(RouteMatcher::class)
            )
        );

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\Support\McpToolCaller::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\Support\McpToolCaller(
                $app->make(\App\Mcp\ToolRegistry::class),
                $app->make(\App\Services\Mcp\McpAuditService::class)
            )
        );

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\Support\CaseResolver::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\Support\CaseResolver(
                $app->make(CaseBuilder::class),
                $app->make(EntityResolver::class)
            )
        );

        // ---- planning: deterministic first, model second --------------------

        $this->app->singleton(\App\Domain\AI\Lifecycle\Plan\DeterministicPlanner::class);

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\Plan\LlmPlanner::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\Plan\LlmPlanner(
                $app->make(\App\Domain\AI\Support\ModelClient::class),
                $app->make(\App\Mcp\ToolRegistry::class),
                $app->make(\App\Domain\AI\Configuration\AiModelClientFactory::class)
            )
        );

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\Plan\HybridPlanner::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\Plan\HybridPlanner(
                $app->make(\App\Domain\AI\Lifecycle\Plan\DeterministicPlanner::class),
                $app->make(\App\Domain\AI\Lifecycle\Plan\LlmPlanner::class),
                // Third and last: reads the module's own bound tools when neither of the
                // two above can route the question, so an unmapped question on a module
                // page answers from that module's data instead of halting the turn.
                $app->make(\App\Domain\AI\Lifecycle\Plan\ModuleReadPlanner::class),
                $app->make(\App\Domain\AI\Conversation\DataAnswerAgent::class)
            )
        );

        // ---- the twelve stages ----------------------------------------------

        $this->app->tag([
            \App\Domain\AI\Lifecycle\Stages\ConversationalAiStage::class,
            \App\Domain\AI\Lifecycle\Stages\GenerativeAiStage::class,
            \App\Domain\AI\Lifecycle\Stages\AgentStage::class,
            \App\Domain\AI\Lifecycle\Stages\PlanningStage::class,
            \App\Domain\AI\Lifecycle\Stages\McpToolSelectionStage::class,
            \App\Domain\AI\Lifecycle\Stages\LaravelMcpStage::class,
            \App\Domain\AI\Lifecycle\Stages\RealDataStage::class,
            \App\Domain\AI\Lifecycle\Stages\EvidenceStage::class,
            \App\Domain\AI\Lifecycle\Stages\ReasoningStage::class,
            \App\Domain\AI\Lifecycle\Stages\RecommendationStage::class,
            \App\Domain\AI\Lifecycle\Stages\HumanApprovalStage::class,
            \App\Domain\AI\Lifecycle\Stages\ActionStage::class,
        ], 'ai.lifecycle_stages');

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\LifecyclePipeline::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\LifecyclePipeline(
                $app->tagged('ai.lifecycle_stages')
            )
        );

        $this->app->singleton(
            \App\Domain\AI\Lifecycle\LifecycleAskService::class,
            fn ($app) => new \App\Domain\AI\Lifecycle\LifecycleAskService(
                $app->make(\App\Domain\AI\Lifecycle\Modules\ModuleResolver::class),
                $app->make(\App\Domain\AI\Lifecycle\LifecyclePipeline::class),
                $app->make(\App\Domain\AI\Conversation\ConversationStore::class),
                $app->make(\App\Domain\AI\Conversation\AnswerComposer::class),
                $app->make(\App\Domain\AI\Conversation\GeneralAnswerService::class),
                $app->make(\App\Domain\AI\Workspace\ModuleSuggestions::class),
                $app->make(\App\Domain\AI\Conversation\FollowUpComposer::class),
                $app->make(\App\Domain\AI\Conversation\ConversationalNarrator::class),
                $app->make(\App\Domain\AI\Conversation\DataAnswerAgent::class)
            )
        );

        // The one place the cutover flag is read. Both the HTTP endpoint and
        // `php artisan ai:journey` go through this, so the terminal can never be
        // verifying a different pipeline than the API is serving.
        $this->app->singleton(
            \App\Domain\AI\Conversation\AskPipeline::class,
            fn ($app) => new \App\Domain\AI\Conversation\AskPipeline(
                $app->make(\App\Domain\AI\Lifecycle\LifecycleAskService::class),
                $app->make(\App\Domain\AI\Conversation\AskService::class),
                $app->make(\App\Domain\AI\Conversation\AskAuditor::class),
                // Hindi and Gujarati in, the same language out. This constructor is called by hand,
                // so the container's autowiring never fills the optional argument: leaving this out
                // silently turns the whole language layer off.
                $app->make(\App\Domain\AI\Conversation\ResponseLanguage::class)
            )
        );
    }

    // ---- K-12 domain -------------------------------------------------------

    private function registerK12(): void
    {
        $this->app->singleton(AssessmentDeclineDetector::class);
        $this->app->singleton(AttendanceRiskDetector::class);
        $this->app->singleton(MissedAssignmentDetector::class);
        $this->app->singleton(AcademicRiskAgent::class);
    }
}
