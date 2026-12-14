<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Configuration\AiConfigurationResolver;
use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Configuration\AiModuleRegistry;
use App\Domain\AI\Configuration\ModelCatalog;
use App\Domain\AI\Configuration\ModelRegistry;
use App\Domain\AI\Configuration\ModuleModelBindings;
use App\Domain\AI\Configuration\ProviderCapabilities;
use App\Domain\AI\Configuration\ProviderCatalog;
use App\Domain\AI\Configuration\ProviderFitRanker;
use App\Domain\AI\Configuration\ProviderModelDiscovery;
use App\Domain\AI\Governor\ProviderGovernor;
use App\Domain\AI\Orchestration\OrchestrationUsageContext;
use App\Domain\AI\Support\AiProviderException;
use App\Domain\AI\Support\AnthropicClient;
use App\Domain\AI\Support\FallbackChainModelClient;
use App\Domain\AI\Support\GeminiClient;
use App\Domain\AI\Support\OpenAiCompatibleClient;
use App\Domain\AI\Support\OpenRouterClient;
use App\Domain\AI\Support\ProviderKeyResolver;
use App\Domain\AI\Support\SchemaCache;
use App\Services\ContentGenerationService;
use App\Services\CoursePresentation\ModelAvailability;
use App\Services\Lms\ContentAgentService;
use App\Services\Lms\TeachLearnBranchingService;
use App\Services\QuestionGenerationService;
use App\Services\StudyDeck\ClaudeApiCompleter;
use App\Services\StudyDeck\Contracts\Completer;
use App\Services\StudyDeck\Documents\DocumentKind;
use App\Services\StudyDeck\Documents\DocumentValidator;
use App\Services\StudyDeck\Documents\Writers\ActivityWriter;
use App\Services\StudyDeck\Documents\Writers\RemedialWriter;
use App\Services\StudyDeck\Documents\Writers\TopicRevisionWriter;
use App\Services\StudyDeck\InteractionPlanner;
use App\Services\StudyDeck\Story\StoryPixelJudge;
use App\Services\lms\Content\ContentGenerationGateway;
use App\Services\GammaService;
use App\Support\KeyVault;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Isolated integration verification for Anthropic Claude across the centralized AI configuration,
 * fallback chains, and Teach/Learn generation tasks.
 *
 * Uses a throwaway in-memory SQLite database and Http::fake() — never touches the shared MySQL DB
 * or live provider APIs, and leaves Gemini untouched as the default production driver.
 */
final class AnthropicTeachLearnIntegrationTest extends TestCase
{
    private \Illuminate\Foundation\Application $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $this->app->instance('config', new \Illuminate\Config\Repository([
            'app' => [
                'env' => 'testing',
                'timezone' => 'UTC',
                'key' => 'base64:' . base64_encode(str_repeat('k', 32)),
                'cipher' => 'AES-256-CBC',
            ],
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => [
                        'driver' => 'sqlite',
                        'database' => ':memory:',
                        'prefix' => '',
                        'foreign_key_constraints' => false,
                    ],
                ],
            ],
            'cache' => [
                'default' => 'array',
                'stores' => ['array' => ['driver' => 'array', 'serialize' => false]],
                'prefix' => 'test_claude',
            ],
            'ai' => [
                'allow_env_credentials' => false,
                'provider' => [
                    'driver' => 'gemini',
                    'gemini' => [
                        'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
                        'model' => 'gemini-2.5-flash',
                        'timeout' => 30,
                        'max_output_tokens' => 8192,
                        'api_type' => 'gemini',
                    ],
                    'anthropic' => [
                        'base_url' => 'https://api.anthropic.com/v1',
                        'model' => 'claude-sonnet-4-20250514',
                        'timeout' => 30,
                        'max_output_tokens' => 8192,
                        'api_type' => 'anthropic',
                    ],
                ],
            ],
            'claude' => [
                'executor' => 'api',
                'max_output_tokens' => 32000,
                'timeout_seconds' => 120,
                'source_label' => 'Claude AI',
            ],
            'gemini' => [
                'request_timeout' => 30,
            ],
        ]));

        foreach ([
            \Illuminate\Filesystem\FilesystemServiceProvider::class,
            \Illuminate\Database\DatabaseServiceProvider::class,
            \Illuminate\Cache\CacheServiceProvider::class,
            \Illuminate\Encryption\EncryptionServiceProvider::class,
            \Illuminate\Log\LogServiceProvider::class,
        ] as $provider) {
            $this->app->register(new $provider($this->app));
        }

        \Illuminate\Container\Container::setInstance($this->app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($this->app);

        $this->app->singleton(SchemaCache::class);
        $this->app->singleton(ProviderCatalog::class);
        $this->app->singleton(ModelRegistry::class);
        $this->app->singleton(AiModuleRegistry::class);
        $this->app->singleton(ProviderCapabilities::class);
        $this->app->singleton(ModelCatalog::class);
        $this->app->singleton(ModuleModelBindings::class);
        $this->app->singleton(ProviderKeyResolver::class);
        $this->app->singleton(ProviderFitRanker::class);
        $this->app->singleton(ProviderGovernor::class);
        $this->app->singleton(AiConfigurationResolver::class);
        $this->app->singleton(AiModelClientFactory::class);
        $this->app->singleton(AnthropicClient::class);
        $this->app->singleton(GeminiClient::class);
        $this->app->singleton(OpenRouterClient::class);
        $this->app->singleton(OpenAiCompatibleClient::class);

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('ai_api_keys', function ($t) {
            $t->id();
            $t->string('account_email')->nullable();
            $t->string('api_type');
            $t->string('ai_module')->nullable();
            $t->string('model')->nullable();
            $t->unsignedSmallInteger('priority')->nullable();
            $t->text('api_key')->nullable();
            $t->string('api_limit')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });

        Schema::create('ai_models', function ($t) {
            $t->id();
            $t->string('provider');
            $t->string('model_id');
            $t->string('label');
            $t->unsignedInteger('max_output_tokens')->nullable();
            $t->decimal('input_cost_per_1k', 12, 6)->nullable();
            $t->decimal('output_cost_per_1k', 12, 6)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });

        Schema::create('ai_module_model_bindings', function ($t) {
            $t->id();
            $t->string('product_module');
            $t->string('capability');
            $t->string('provider');
            $t->string('model')->nullable();
            $t->unsignedBigInteger('api_key_id')->nullable();
            $t->unsignedInteger('max_output_tokens')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        Schema::create('ai_usage_events', function ($t) {
            $t->id();
            $t->string('product')->nullable();
            $t->string('ai_module')->nullable();
            $t->string('provider')->nullable();
            $t->string('model')->nullable();
            $t->string('source')->nullable();
            $t->integer('input_tokens')->nullable();
            $t->integer('output_tokens')->nullable();
            $t->integer('latency_ms')->nullable();
            $t->decimal('estimated_cost_usd', 10, 6)->nullable();
            $t->string('outcome')->nullable();
            $t->text('error')->nullable();
            $t->string('related_type')->nullable();
            $t->unsignedBigInteger('related_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });

        Http::preventStrayRequests();
    }

    private function seedKey(array $attrs): int
    {
        $raw = $attrs['api_key'] ?? 'sk-ant-test-' . bin2hex(random_bytes(4));
        $attrs['api_key'] = KeyVault::seal($raw);
        $id = (int) DB::table('ai_api_keys')->insertGetId($attrs + [
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app->make(SchemaCache::class)->flush();
        $this->app->make(AiConfigurationResolver::class)->flush();

        return $id;
    }

    private function seedClaudeModels(): void
    {
        DB::table('ai_models')->insert([
            [
                'provider' => 'anthropic',
                'model_id' => 'claude-sonnet-4-20250514',
                'label' => 'Claude Sonnet 4',
                'max_output_tokens' => 64000,
                'input_cost_per_1k' => 0.003,
                'output_cost_per_1k' => 0.015,
                'sort_order' => 1,
                'status' => 1,
            ],
            [
                'provider' => 'anthropic',
                'model_id' => 'claude-3-5-sonnet-20241022',
                'label' => 'Claude 3.5 Sonnet',
                'max_output_tokens' => 8192,
                'input_cost_per_1k' => 0.003,
                'output_cost_per_1k' => 0.015,
                'sort_order' => 2,
                'status' => 1,
            ],
        ]);
    }

    // ---------------------------------------------------------------------
    // 1. Database-driven config, selection, legacy alias, Gemini preserved
    // ---------------------------------------------------------------------

    public function test_gemini_remains_default_and_admin_can_rank_claude_as_primary_from_db(): void
    {
        $this->seedClaudeModels();
        $this->seedKey(['api_type' => 'gemini', 'ai_module' => 'content_generation', 'model' => 'gemini-2.5-flash', 'api_key' => 'AIzaTestGemini123', 'priority' => 1, 'sub_institute_id' => 1]);
        $this->seedKey(['api_type' => 'anthropic', 'ai_module' => 'content_generation', 'model' => 'claude-sonnet-4-20250514', 'api_key' => 'sk-ant-test-key-1', 'priority' => 2, 'sub_institute_id' => 1]);

        $factory = $this->app->make(AiModelClientFactory::class);
        $chain = $factory->chainFor('content_generation', 1);

        $this->assertSame(['gemini', 'anthropic'], array_map(fn ($c) => $c->provider, $chain));
        $this->assertSame('gemini-2.5-flash', $chain[0]->model);

        // Admin switches priority to make Claude primary for this school.
        DB::table('ai_api_keys')->where('api_type', 'anthropic')->update(['priority' => 1]);
        DB::table('ai_api_keys')->where('api_type', 'gemini')->update(['priority' => 2]);
        $this->app->make(AiConfigurationResolver::class)->flush('1');

        $reordered = $factory->chainFor('content_generation', 1);
        $this->assertSame(['anthropic', 'gemini'], array_map(fn ($c) => $c->provider, $reordered));
        $this->assertSame('claude-sonnet-4-20250514', $reordered[0]->model);
        $this->assertSame('sk-ant-test-key-1', $reordered[0]->apiKey);
    }

    public function test_legacy_anthropic_api_key_type_resolves_and_module_binding_overrides(): void
    {
        $this->seedClaudeModels();
        $keyId = $this->seedKey(['api_type' => 'ANTHROPIC_API_KEY', 'api_key' => 'sk-ant-legacy-pool', 'sub_institute_id' => 7]);
        $this->seedKey(['api_type' => 'gemini', 'api_key' => 'AIzaGeminiPool', 'sub_institute_id' => 7]);

        DB::table('ai_module_model_bindings')->insert([
            'product_module' => 'teach_learn',
            'capability' => 'content_generation',
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-20250514',
            'api_key_id' => $keyId,
            'status' => 1,
            'sub_institute_id' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $factory = $this->app->make(AiModelClientFactory::class);
        $resolved = $factory->configurationFor('content_generation', 7, 'teach_learn');
        $this->assertSame('anthropic', $resolved->provider);
        $this->assertSame('claude-sonnet-4-20250514', $resolved->model);
        $this->assertSame('sk-ant-legacy-pool', $resolved->apiKey);
    }

    // ---------------------------------------------------------------------
    // 2. AnthropicClient transport: formatting, retries, max_tokens cap, JSON, vision
    // ---------------------------------------------------------------------

    public function test_anthropic_client_retries_529_overload_caps_max_tokens_and_reports_usage(): void
    {
        $this->seedClaudeModels();
        $this->seedKey([
            'api_type' => 'anthropic',
            'ai_module' => 'content_generation',
            'model' => 'claude-3-5-sonnet-20241022',
            'api_key' => 'sk-ant-live-test',
            'sub_institute_id' => 1,
        ]);

        $attempts = 0;
        $capturedBody = null;
        Http::fake([
            'https://api.anthropic.com/v1/messages' => function (Request $req) use (&$attempts, &$capturedBody) {
                $attempts++;
                $capturedBody = $req->data();
                $this->assertSame('sk-ant-live-test', $req->header('x-api-key')[0] ?? null);
                $this->assertSame('2023-06-01', $req->header('anthropic-version')[0] ?? null);

                if ($attempts === 1) {
                    return Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529);
                }

                return Http::response([
                    'id' => 'msg_1',
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [['type' => 'text', 'text' => 'Claude answered cleanly.']],
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 45],
                ], 200);
            },
        ]);

        $client = $this->app->make(AiModelClientFactory::class)->for('content_generation', 1);
        // Request 24000 tokens (like ContentGenerationGateway) against an 8192-cap model -> must clamp to 8192.
        $answer = $client->chat([
            ['role' => 'system', 'content' => 'System prompt'],
            ['role' => 'user', 'content' => 'User prompt'],
        ], null, 24000, 0.3);

        $this->assertSame('Claude answered cleanly.', $answer);
        $this->assertSame(2, $attempts);
        $this->assertSame(8192, $capturedBody['max_tokens']);
        $this->assertSame('System prompt', $capturedBody['system']);
        $this->assertSame('anthropic', $client->lastUsed()?->provider);

        $usageRow = DB::table('ai_usage_events')->orderByDesc('id')->first();
        $this->assertSame('anthropic', $usageRow->provider);
        $this->assertSame('ok', $usageRow->outcome);
        $this->assertSame(120, (int) $usageRow->input_tokens);
        $this->assertSame(45, (int) $usageRow->output_tokens);
    }

    public function test_fallback_chain_moves_from_claude_to_gemini_and_from_gemini_to_claude(): void
    {
        $this->seedClaudeModels();
        $this->seedKey(['api_type' => 'anthropic', 'ai_module' => 'content_generation', 'model' => 'claude-sonnet-4-20250514', 'api_key' => 'sk-ant-1', 'priority' => 1, 'sub_institute_id' => 1]);
        $this->seedKey(['api_type' => 'gemini', 'ai_module' => 'content_generation', 'model' => 'gemini-2.5-flash', 'api_key' => 'AIzaGem1', 'priority' => 2, 'sub_institute_id' => 1]);

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'type' => 'error',
                'error' => ['type' => 'rate_limit_error', 'message' => 'Rate limited'],
            ], 429, ['Retry-After' => '30']),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Fallback from Gemini']]]]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
            ], 200),
        ]);

        $factory = $this->app->make(AiModelClientFactory::class);
        $reply = $factory->for('content_generation', 1)->chat([['role' => 'user', 'content' => 'Hello']]);
        $this->assertSame('Fallback from Gemini', $reply);

        // Now reverse: Gemini primary 429 -> Claude fallback succeeds.
        DB::table('ai_api_keys')->where('api_type', 'gemini')->update(['priority' => 1]);
        DB::table('ai_api_keys')->where('api_type', 'anthropic')->update(['priority' => 2]);
        $this->app->make(AiConfigurationResolver::class)->flush('1');
        \Illuminate\Support\Facades\Cache::flush();

        // Reset Http facade factory so new stubs replace the first-half stubs cleanly.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Quota exceeded'],
            ], 429),
            'https://api.anthropic.com/v1/messages' => Http::response([
                'content' => [['type' => 'text', 'text' => 'Fallback from Claude']],
                'usage' => ['input_tokens' => 14, 'output_tokens' => 7],
            ], 200),
        ]);

        $client2 = $factory->for('content_generation', 1);
        $reply2 = $client2->chat([['role' => 'user', 'content' => 'Hello again']]);
        $this->assertSame('Fallback from Claude', $reply2);
        $this->assertSame('anthropic', $client2->lastUsed()?->provider);
    }

    public function test_provider_discovery_parses_claude_4_capabilities_and_model_access_errors(): void
    {
        Http::fake([
            'https://api.anthropic.com/v1/models' => Http::response([
                'data' => [
                    ['id' => 'claude-sonnet-4-20250514'],
                    ['id' => 'claude-haiku-4-5-20251001'],
                    ['id' => 'claude-opus-4-20250514'],
                ],
            ], 200),
            'https://api.anthropic.com/v1/models/claude-sonnet-4-20250514' => Http::response(['id' => 'claude-sonnet-4-20250514'], 200),
        ]);

        $discovery = new ProviderModelDiscovery($this->app->make(ProviderCatalog::class));
        $list = $discovery->models('anthropic', 'sk-ant-verify');

        $this->assertSame('ok', $list['status']);
        $this->assertCount(3, $list['models']);
        $this->assertSame(64000, $list['models'][0]['max_output_tokens']);
        $this->assertTrue($list['models'][1]['vision_input']);
        $this->assertSame(32000, $list['models'][2]['max_output_tokens']);

        $access = $discovery->verifyModelAccess('anthropic', 'sk-ant-verify', 'claude-sonnet-4-20250514');
        $this->assertTrue($access['ok']);
    }

    // ---------------------------------------------------------------------
    // 3. Teach/Learn Generation Tasks with Claude
    // ---------------------------------------------------------------------

    public function test_teach_learn_assessment_questions_run_through_claude(): void
    {
        $this->seedClaudeModels();
        $this->seedKey([
            'api_type' => 'anthropic',
            'ai_module' => 'assessment_ai',
            'model' => 'claude-sonnet-4-20250514',
            'api_key' => 'sk-ant-assess',
            'sub_institute_id' => 1,
        ]);

        $payloadJson = json_encode([
            'questions' => [
                [
                    'question_title' => 'What is the SI unit of force?',
                    'question_type' => 'Multiple Choice',
                    'options' => [
                        ['option' => 'Newton', 'is_correct' => true],
                        ['option' => 'Joule', 'is_correct' => false],
                        ['option' => 'Watt', 'is_correct' => false],
                        ['option' => 'Pascal', 'is_correct' => false],
                    ],
                    'bloom' => 'Remember',
                    'difficulty' => 'easy',
                ],
            ],
        ]);

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'content' => [['type' => 'text', 'text' => $payloadJson]],
                'usage' => ['input_tokens' => 250, 'output_tokens' => 110],
            ], 200),
        ]);

        $svc = new class extends QuestionGenerationService {
            public function __construct()
            {
                $this->temperature = 0.2;
                $this->maxTokens = 4096;
                $this->timeout = 30;
            }
            public function testCall(string $sys, string $user): array
            {
                $this->subInstituteId = 1;

                return $this->callDeepSeek($sys, $user, []);
            }
        };

        $res = $svc->testCall('You are an examiner.', 'Generate 1 MCQ.');
        $this->assertTrue($res['ok']);
        $this->assertSame('anthropic', $res['provider']);
        $this->assertSame('claude-sonnet-4-20250514', $res['model']);
        $decoded = json_decode((string) $res['content'], true);
        $this->assertSame('What is the SI unit of force?', $decoded['questions'][0]['question_title']);
    }

    public function test_teach_learn_revision_notes_activities_remedial_via_content_generation_claude(): void
    {
        $this->seedClaudeModels();
        $this->seedKey([
            'api_type' => 'anthropic',
            'ai_module' => 'content_generation',
            'model' => 'claude-sonnet-4-20250514',
            'api_key' => 'sk-ant-docs',
            'sub_institute_id' => 1,
        ]);

        Http::fake([
            'https://api.anthropic.com/v1/messages' => function (Request $req) {
                $user = (string) ($req->data()['messages'][0]['content'] ?? '');
                if (str_contains($user, 'Revision')) {
                    $json = json_encode(['big_idea' => 'Force changes motion or shape.', 'essentials' => ['F = m * a']]);
                } elseif (str_contains($user, 'Activity')) {
                    $json = json_encode(['activity_title' => 'Spring Balance Push Lab', 'steps' => ['Pull block', 'Read Newton scale']]);
                } else {
                    $json = json_encode(['diagnostic' => 'Check unit confusion between mass and weight.', 'scaffold' => 'Use 1 kg mass example.']);
                }

                return Http::response([
                    'content' => [['type' => 'text', 'text' => $json]],
                    'usage' => ['input_tokens' => 90, 'output_tokens' => 40],
                ], 200);
            },
        ]);

        // 1. ContentGenerationGateway path (notes / activities)
        $gateway = new ContentGenerationGateway(
            $this->createMock(GammaService::class),
            $this->createMock(QuestionGenerationService::class),
        );
        $gwRes = $gateway->generate('gemini', ['prompt' => 'Write Revision Notes for Force and Laws of Motion'], 1);
        $this->assertSame('anthropic', $gwRes['provider']);
        $this->assertSame('claude-sonnet-4-20250514', $gwRes['model']);

        // 2. ContentGenerationService::callClaude -> ClaudeApiCompleter (used by StudyDocumentService for Revision Notes, Classroom Activities, Remedial Classes & Study Deck Presentations)
        $contentService = new class extends ContentGenerationService {
            public function __construct() {}
            public function makeCompleter(int $tenant): ClaudeApiCompleter
            {
                $this->useAiTenant($tenant);

                return $this->studyCompleter();
            }
            public function resolvedModelUsed(): string
            {
                return $this->modelUsed();
            }
        };

        $completer = $contentService->makeCompleter(1);
        $revOut = json_decode($completer->complete('System', 'Draft Revision Notes JSON'), true);
        $actOut = json_decode($completer->complete('System', 'Draft Classroom Activity JSON'), true);
        $remOut = json_decode($completer->complete('System', 'Draft Remedial Class JSON'), true);

        $this->assertSame('Force changes motion or shape.', $revOut['big_idea']);
        $this->assertSame('Spring Balance Push Lab', $actOut['activity_title']);
        $this->assertSame('Check unit confusion between mass and weight.', $remOut['diagnostic']);
        $this->assertSame('claude-sonnet-4-20250514', $contentService->resolvedModelUsed());
    }

    public function test_teach_learn_presentations_and_branching_scenarios_availability_and_vision_judge_with_claude(): void
    {
        $this->seedClaudeModels();
        $this->seedKey([
            'api_type' => 'anthropic',
            'ai_module' => 'content_generation',
            'model' => 'claude-sonnet-4-20250514',
            'api_key' => 'sk-ant-decks',
            'sub_institute_id' => 5,
        ]);

        $availability = new ModelAvailability();
        $this->assertTrue($availability->available(5));
        $this->assertTrue($availability->availableFor('interactive_slides', 5));
        $this->assertTrue($availability->availableFor('branching_scenario', 5));
        $this->assertSame('api', $availability->slidesExecutor(5));

        // TeachLearnBranchingService::configuredClients() picks up Claude via content_generation
        $branching = new TeachLearnBranchingService();
        $clients = $branching->configuredClients(5);
        $this->assertCount(1, $clients);
        $this->assertSame('claude-sonnet-4-20250514', $clients[0]['model']);
        $this->assertSame('anthropic', $clients[0]['client']->configurations()[0]->provider);

        // StoryPixelJudge works with FallbackChainModelClient backed by AnthropicClient Vision API
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'content' => [[
                    'type' => 'text',
                    'text' => json_encode([
                        'matches' => true,
                        'shows' => 'Spring balance measuring force',
                        'reason' => 'Clearly shows the scale and hook.',
                        'focus' => ['x' => 10, 'y' => 15, 'w' => 50, 'h' => 40],
                        'label' => 'Newton scale',
                        'notice' => 'Read the force value at eye level.',
                        'parts' => [],
                    ]),
                ]],
                'usage' => ['input_tokens' => 300, 'output_tokens' => 60],
            ], 200),
        ]);

        $judge = new StoryPixelJudge($this->app->make(AiModelClientFactory::class)->for('content_generation', 5));
        $verdict = $judge(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='), 'image/png', 'spring balance', 'Measuring force', 'Force');

        $this->assertTrue($verdict['ok']);
        $this->assertSame('Spring balance measuring force', $verdict['shows']);
    }

    public function test_topic_level_pedagogical_content_is_provider_independent_template_output(): void
    {
        Schema::create('content_master', function ($t) {
            $t->id();
            $t->integer('grade_id')->nullable();
            $t->integer('standard_id')->nullable();
            $t->integer('subject_id')->nullable();
            $t->integer('chapter_id')->nullable();
            $t->integer('concept_id')->nullable();
            $t->integer('topic_id')->nullable();
            $t->integer('sub_topic_id')->nullable();
            $t->string('lo_master_ids')->nullable();
            $t->string('lo_indicator_ids')->nullable();
            $t->integer('lo_category_id')->nullable();
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->string('file_folder')->nullable();
            $t->string('filename')->nullable();
            $t->string('file_type')->nullable();
            $t->string('file_size')->nullable();
            $t->string('url')->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('show_hide')->nullable();
            $t->string('meta_tags')->nullable();
            $t->string('content_category')->nullable();
            $t->string('source')->nullable();
            $t->integer('syear')->nullable();
            $t->integer('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->integer('created_by')->nullable();
        });
        Schema::create('academic_year', function ($t) {
            $t->id();
            $t->integer('syear');
            $t->integer('sub_institute_id');
        });
        Schema::create('standard', function ($t) {
            $t->id();
            $t->integer('grade_id')->default(9);
            $t->string('name')->default('Standard 9');
        });
        DB::table('academic_year')->insert(['syear' => 2026, 'sub_institute_id' => 1]);
        DB::table('standard')->insert(['id' => 9, 'grade_id' => 9, 'name' => 'Standard 9']);
        $agent = $this->app->make(ContentAgentService::class);
        $agent->actingUserId = 1;
        $res = $agent->processTopicIntelligence(1, [
            'standard_id' => 9,
            'standard_name' => 'Standard 9',
            'subject_id' => 10,
            'subject_name' => 'Science',
            'chapter_id' => 100,
            'chapter_name' => 'Force and Laws of Motion',
            'topic_id' => 1001,
            'topic_name' => 'Balanced and Unbalanced Forces',
        ]);

        // Zero HTTP requests made: topic-level pedagogical content uses deterministic HTML template generation.
        Http::assertNothingSent();
        $this->assertSame('completed', $res['status']);
        $this->assertSame('generated_content', $res['action']);
        $row = DB::table('content_master')->where('id', $res['content_id'])->first();
        $this->assertStringContainsString('Balanced and Unbalanced Forces', $row->description);
        $this->assertSame('ai_content_agent', $row->source);
    }

    public function test_anthropic_json_mode_parses_fenced_json_and_falls_back_on_swallowed_failure(): void
    {
        $this->seedClaudeModels();
        $this->seedKey(['api_type' => 'anthropic', 'ai_module' => 'agent_reasoning', 'model' => 'claude-sonnet-4-20250514', 'api_key' => 'sk-ant-json', 'priority' => 1, 'sub_institute_id' => 1]);
        $this->seedKey(['api_type' => 'gemini', 'ai_module' => 'agent_reasoning', 'model' => 'gemini-2.5-flash', 'api_key' => 'AIzaGemJson', 'priority' => 2, 'sub_institute_id' => 1]);

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'content' => [['type' => 'text', 'text' => "```json\n{\"plan\": [\"step1\"]}\n```"]],
                'usage' => ['input_tokens' => 20, 'output_tokens' => 10],
            ], 200),
        ]);

        $factory = $this->app->make(AiModelClientFactory::class);
        $parsed = $factory->for('agent_reasoning', 1)->json([['role' => 'user', 'content' => 'Plan']]);
        $this->assertSame(['plan' => ['step1']], $parsed);

        // If Anthropic returns 401 on json(), RemembersSwallowedFailure triggers FallbackChainModelClient fallback to Gemini.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'type' => 'error',
                'error' => ['type' => 'authentication_error', 'message' => 'Invalid API key'],
            ], 401),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '{"plan": ["gemini_step"]}']]]]],
                'usageMetadata' => ['promptTokenCount' => 15, 'candidatesTokenCount' => 8],
            ], 200),
        ]);

        $fallbackClient = $factory->for('agent_reasoning', 1);
        $fallbackParsed = $fallbackClient->json([['role' => 'user', 'content' => 'Plan']]);
        $this->assertSame(['plan' => ['gemini_step']], $fallbackParsed);
        $this->assertSame('gemini', $fallbackClient->lastUsed()?->provider);
        $this->assertSame('HTTP 401 authentication_error', $fallbackClient->lastFailures()[0]['reason']);
    }

    public function test_ai_module_registry_and_capabilities_match_supported_and_unsupported_claude_features(): void
    {
        $registry = $this->app->make(AiModuleRegistry::class);
        $caps = $this->app->make(ProviderCapabilities::class);

        $claudeCaps = $caps->forProvider('anthropic');
        $this->assertContains(ProviderCapabilities::CHAT, $claudeCaps);
        $this->assertContains(ProviderCapabilities::JSON, $claudeCaps);
        $this->assertContains(ProviderCapabilities::STREAM, $claudeCaps);
        $this->assertContains(ProviderCapabilities::VISION, $claudeCaps);
        $this->assertNotContains(ProviderCapabilities::EMBEDDING, $claudeCaps);
        $this->assertNotContains(ProviderCapabilities::IMAGE_GENERATION, $claudeCaps);

        // Supported for Teach/Learn chat/json/vision modules
        $this->assertTrue($registry->isOffered('assessment_ai', 'anthropic'));
        $this->assertTrue($registry->isOffered('content_generation', 'anthropic'));
        $this->assertTrue($registry->isOffered('lesson_planning', 'anthropic'));
        $this->assertTrue($registry->isOffered('pal_content_model', 'anthropic'));
        $this->assertTrue($registry->isOffered('pal_intelligence', 'anthropic'));

        // Excluded by capability (Anthropic has no embedding, image generation, or native tool_calling client)
        $this->assertNotEmpty($caps->missing('anthropic', $registry->requires('content_embeddings')));
        $this->assertNotEmpty($caps->missing('anthropic', $registry->requires('image_generation')));
        $this->assertNotEmpty($caps->missing('anthropic', [ProviderCapabilities::TOOL_CALLING]));
    }
}
