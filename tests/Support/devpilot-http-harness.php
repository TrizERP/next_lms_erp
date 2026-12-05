<?php

/**
 * Router script for `php -S`: serves the REAL Autonomous Development controllers over HTTP so the LMS K12 frontend client
 * can be exercised end to end. Test support only; it is never loaded by the application.
 *
 *   DEVPILOT_HARNESS_DIR=<temp dir> php -S 127.0.0.1:<port> tests/Support/devpilot-http-harness.php
 *
 * Real:    DevPilotController (start / show / decide), OrchestrationGoalController::resume, the orchestrator, the seven
 *          agents, the registry rows (written by the registrar), the sandbox (real git/php child processes), approvals.
 * Faked:   the language model (a stateless script), GitHub (the recorded client), the database (a SQLite file in the
 *          harness dir, never the shared MySQL), and authentication (identity comes from X-Harness-* headers).
 * Not covered here: the McpAuth / rate-limit / hydrator middleware. Those are existing, shared code.
 */

use App\Domain\AI\Agents\AgentRegistry;
use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Cases\CaseBuilder;
use App\Domain\AI\DevPilot\Approval\DevApprovalService;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\DevPilotRegistrar;
use App\Domain\AI\DevPilot\DevPilotWorkflow;
use App\Domain\AI\DevPilot\GitHub\GitHubClientFactory;
use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\Evidence\EvidenceStore;
use App\Domain\AI\Explanations\ExplanationBuilder;
use App\Domain\AI\Orchestration\AgentHandoffBus;
use App\Domain\AI\Orchestration\AgentSelector;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\ParallelWaveRunner;
use App\Domain\AI\Orchestration\TaskAttemptRunner;
use App\Domain\AI\Orchestration\TaskDecomposer;
use App\Domain\AI\Orchestration\TaskExecutionService;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Domain\AI\Recommendations\RecommendationDrafter;
use App\Domain\AI\Signals\SignalStore;
use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Governance\GovernanceReport;
use App\Domain\Governance\GovernanceValidator;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\Ontology\EntityResolver;
use App\Domain\Workflow\ConditionEvaluator;
use App\Http\Controllers\AI\DevPilotController;
use App\Http\Controllers\AI\OrchestrationGoalController;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\ContextGraph\ContextGraphResolver;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$base = dirname(__DIR__, 2);
require $base . '/vendor/autoload.php';

$dir = getenv('DEVPILOT_HARNESS_DIR');
if (! $dir || ! is_dir($dir)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'DEVPILOT_HARNESS_DIR is not set.']);
    exit;
}

/** Stateless model: each prompt kind has one fixed answer. The "code" step is deliberately wrong; the "fix" step repairs it. */
final class HarnessModel implements DevModel
{
    private const GOOD = "<?php\n\nfinal class Calculator\n{\n    public function add(int|float \$a, int|float \$b): int|float\n    {\n        return \$a + \$b;\n    }\n\n    public function subtract(int|float \$a, int|float \$b): int|float\n    {\n        return \$a - \$b;\n    }\n\n    public function multiply(int|float \$a, int|float \$b): int|float\n    {\n        return \$a * \$b;\n    }\n\n    public function divide(int|float \$a, int|float \$b): int|float\n    {\n        if (\$b == 0) {\n            throw new InvalidArgumentException('Division by zero');\n        }\n\n        return \$a / \$b;\n    }\n}\n";

    public function json(McpRequestContext $scope, string $system, string $user, int $maxTokens = 3000): ?array
    {
        if (str_contains($system, 'analyse a software requirement')) {
            return ['summary' => 'Add multiply and divide.', 'goals' => ['multiply', 'divide'], 'affected_files' => ['src/Calculator.php'], 'risks' => [], 'needs_clarification' => false, 'questions' => []];
        }
        if (str_contains($system, 'plan the implementation')) {
            return ['steps' => [['id' => 's1', 'title' => 'Implement', 'files' => ['src/Calculator.php'], 'depends_on' => []]]];
        }
        if (str_contains($system, 'write code for one step')) {
            $buggy = str_replace("        if (\$b == 0) {\n            throw new InvalidArgumentException('Division by zero');\n        }\n\n", '', self::GOOD);

            return ['files' => [['path' => 'src/Calculator.php', 'content' => $buggy]]];
        }
        if (str_contains($system, 'fix failing tests')) {
            return ['files' => [['path' => 'src/Calculator.php', 'content' => self::GOOD]]];
        }
        if (str_contains($system, 'review a code change')) {
            return ['verdict' => 'approve', 'findings' => []];
        }

        throw new LogicException('Unscripted model call.');
    }
}

// ---- container -------------------------------------------------------------------------------------------------------
$db = $dir . DIRECTORY_SEPARATOR . 'harness.sqlite';
$fresh = ! file_exists($db);
touch($db);

$app = new Illuminate\Foundation\Application($base);
$app->instance('config', new Illuminate\Config\Repository([
    'app' => ['env' => 'testing', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en'],
    'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '', 'foreign_key_constraints' => false]]],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
    'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']], 'failed' => ['driver' => 'null']],
    'view' => ['paths' => [], 'compiled' => sys_get_temp_dir()],
    'ai' => ['orchestration' => [
        'queue_store' => 'database',
        'retry' => ['default_retries' => 1, 'max_retries_cap' => 3, 'base_delay' => 0, 'factor' => 2, 'max_delay' => 0, 'jitter_pct' => 0],
        'timeouts' => ['task_timeout' => 300, 'run_timeout' => 120],
        'parallel' => ['enabled' => false, 'queue' => 'orchestration', 'claim_wait' => 0, 'poll_ms' => 50],
        'lease' => ['seconds' => 900, 'max_attempts' => 3],
        'goal' => ['enabled' => false, 'max_iterations' => 3, 'max_tasks' => 12, 'max_delegations' => 4, 'ai_module' => 'agent_reasoning'],
        'chat_mode' => 'off', 'chat_timeout' => 30,
    ]],
]));
foreach ([
    Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Bus\BusServiceProvider::class, Illuminate\Queue\QueueServiceProvider::class, Illuminate\Translation\TranslationServiceProvider::class,
    Illuminate\Validation\ValidationServiceProvider::class, Illuminate\Events\EventServiceProvider::class, Illuminate\View\ViewServiceProvider::class,
] as $provider) {
    $app->register(new $provider($app));
}
$app->instance('request', Request::create('/'));
$app->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements Illuminate\Contracts\Debug\ExceptionHandler {
    public function report(Throwable $e) { throw $e; }
    public function shouldReport(Throwable $e) { return true; }
    public function render($request, Throwable $e) { throw $e; }
    public function renderForConsole($output, Throwable $e) { throw $e; }
});
Container::setInstance($app);
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->register(new Illuminate\Routing\RoutingServiceProvider($app));
Request::macro('validate', function (array $rules, ...$params) {
    return validator()->validate($this->all(), $rules, ...$params);
});

if (DB::connection()->getDriverName() !== 'sqlite') {
    exit('refusing to run against anything but SQLite');
}

if ($fresh || ! \Illuminate\Support\Facades\Schema::hasTable('ai_agents')) {
    (require $base . '/database/migrations/2026_08_20_000004_create_ai_agent_tables.php')->up();
    (require $base . '/database/migrations/2026_08_20_000005_create_workflow_tables.php')->up();
    DB::table('workflow_definitions')->insert(['workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY, 'name' => 'Master', 'domain' => 'k12', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
}

$policy = new DevPilotPolicy([
    'enabled' => getenv('DEVPILOT_HARNESS_ENABLED') !== '0',
    'sandbox_root' => $dir . DIRECTORY_SEPARATOR . 'sandbox',
    'seed_path' => $base . '/resources/dev-pilot/sample-repo',
    'command_timeout' => 30,
    'fix_attempts' => 2,
]);
$audit = Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing();
$app->instance(DevPilotPolicy::class, $policy);
$app->instance(DevModel::class, new HarnessModel());
$app->instance(GitHubClientFactory::class, new GitHubClientFactory());
$app->instance(AiAuditLogger::class, $audit);

$governance = Mockery::mock(GovernanceValidator::class);
$governance->shouldReceive('authorizeRole')->andReturnUsing(
    fn (McpRequestContext $s, array $roles) => in_array($s->role, $roles, true) ? GovernanceReport::pass(['governance.role_permitted']) : GovernanceReport::fail([['rule' => 'governance.role_permitted', 'message' => 'no', 'context' => []]])
);
$m = fn (string $c) => Mockery::mock($c);
$agentRegistry = new AgentRegistry();
$runner = new AgentRunner($agentRegistry, $app, $governance, $audit, $m(EntityResolver::class), $m(GraphQueryService::class), $m(SignalStore::class), $m(EvidenceStore::class), $m(CaseBuilder::class), $m(ExplanationBuilder::class), $m(RecommendationDrafter::class), $m(ContextGraphResolver::class));
$executor = new ExistingAgentExecutor($runner, $app, $m(AdministratorCheck::class), $m(EntityResolver::class), $m(GraphQueryService::class), $m(SignalStore::class), $m(EvidenceStore::class), $m(CaseBuilder::class), $m(ExplanationBuilder::class), $m(RecommendationDrafter::class));
$registry = new CentralAgentRegistry($agentRegistry, $app);
$store = new OrchestrationRunStore($registry, Mockery::mock(AiAuditLogger::class)->shouldIgnoreMissing());
$orchPolicy = OrchestrationPolicy::fromConfig();
$tasks = new TaskExecutionService($registry, $executor, new TaskAttemptRunner($orchPolicy, fn () => null, fn () => 0.0));
// Neo4j is OFF unless you opt in with DEVPILOT_HARNESS_NEO4J=1 (plus NEO4J_URI / NEO4J_USERNAME / NEO4J_PASSWORD in the
// environment of this process). Opting in WRITES OrchestrationRun / OrchestrationTask nodes to that graph.
if (getenv('DEVPILOT_HARNESS_NEO4J') === '1') {
    config(['neo4j' => ['uri' => getenv('NEO4J_URI'), 'username' => getenv('NEO4J_USERNAME'), 'password' => getenv('NEO4J_PASSWORD')]]);
    $graph = new OrchestrationGraphService(new \App\Services\Neo4jService());
} else {
    $graph = Mockery::mock(OrchestrationGraphService::class);
    $graph->shouldReceive('recordRunGraph')->andReturn(false);
    $graph->shouldReceive('readRunGraph')->andReturn(['knowledge_graph_used' => false, 'nodes' => [], 'edges' => []]);
}
$selector = (new ReflectionClass(AgentSelector::class))->newInstanceWithoutConstructor();
$orch = new WorkflowOrchestrator($registry, new TaskDecomposer($registry, $selector), new AgentHandoffBus(), $tasks, new ConditionEvaluator(), $store, $graph, new ParallelWaveRunner($store, $orchPolicy, $tasks), $orchPolicy);

$adminCheck = new class () extends AdministratorCheck {
    public function __construct() {}
    public function isAdministrator(McpRequestContext $scope): bool { return $scope->role === 'admin'; }
};

// ---- request ---------------------------------------------------------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, X-MCP-Institute-Id, X-Harness-Role, X-Harness-User');
header('Access-Control-Allow-Methods: *');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$institute = (int) ($headers['x-mcp-institute-id'] ?? 0);
$role = (string) ($headers['x-harness-role'] ?? 'admin');
$userId = (int) ($headers['x-harness-user'] ?? 7);
if (($headers['authorization'] ?? '') === '' || $institute === 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthenticated.', 'data' => null, 'errors' => null]);
    exit;
}

// Seven agents are registered (in the harness's own SQLite) for whichever institute is calling.
if (! DB::table('ai_agents')->where('sub_institute_id', $institute)->where('domain', 'autonomous_dev')->exists()) {
    (new DevPilotRegistrar())->apply($institute);
}

$scope = new McpRequestContext($userId, $role, $institute, [$institute], null, null, null, null, $role === 'admin', $role === 'student');
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$request = Request::create($path, $method, $method === 'GET' ? $_GET : $body);
$request->attributes->set('mcp_context', $scope);

$dev = new DevPilotController($policy, new DevPilotWorkflow($policy, $orch), new DevApprovalService(), $adminCheck);
$respond = function ($response) {
    http_response_code($response->status());
    echo $response->getContent();
};

try {
    if ($method === 'POST' && $path === '/api/ai/dev-pilot/start') {
        $respond($dev->start($request));
    } elseif ($method === 'GET' && preg_match('#^/api/ai/dev-pilot/([a-z0-9_\-]+)$#', $path, $x)) {
        $respond($dev->show($request, $x[1]));
    } elseif ($method === 'POST' && preg_match('#^/api/ai/dev-pilot/([a-z0-9_\-]+)/approvals/([a-z_]+-[a-f0-9]{16})$#', $path, $x)) {
        $respond($dev->decide($request, $x[1], $x[2]));
    } elseif ($method === 'GET' && $path === '/api/ai/orchestration/runs') {
        echo json_encode(['success' => true, 'message' => 'Orchestration runs loaded.', 'data' => ['runs' => $store->listRuns($scope->selectedInstituteId, 30)], 'errors' => null]);
    } elseif ($method === 'GET' && preg_match('#^/api/ai/orchestration/runs/([A-Za-z0-9_\-]+)$#', $path, $x)) {
        $run = $store->find($x[1], $scope->selectedInstituteId);
        http_response_code($run ? 200 : 404);
        echo json_encode(['success' => (bool) $run, 'message' => $run ? 'Orchestration run loaded.' : 'No such orchestration run in your scope.', 'data' => $run ? ['run' => $run, 'usage' => null, 'neo4j_graph' => $graph->readRunGraph($x[1], $scope->selectedInstituteId)] : null, 'errors' => null]);
    } elseif ($method === 'POST' && preg_match('#^/api/ai/orchestration/runs/([A-Za-z0-9_\-]+)/resume$#', $path, $x)) {
        $make = fn (string $c) => (new ReflectionClass($c))->newInstanceWithoutConstructor();
        $resume = new OrchestrationGoalController(
            $make(\App\Domain\AI\Orchestration\GoalOrchestrator::class), $orch, $make(\App\Domain\AI\Orchestration\OrchestrationQueue::class), $store,
            $make(\App\Domain\AI\Orchestration\OrchestrationMetrics::class), $orchPolicy, $adminCheck
        );
        $respond($resume->resume($request, $x[1]));
    } else {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'No such harness route.', 'data' => null, 'errors' => null]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => get_class($e) . ': ' . $e->getMessage(), 'data' => null, 'errors' => null]);
}
