<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Configuration\AiConfigurationException;
use App\Domain\AI\Configuration\ProviderCatalog;
use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Support\AiProviderException;
use App\Domain\AI\Support\FallbackChainModelClient;
use App\Domain\AI\Support\ModelClient;
use App\Domain\AI\Support\ProviderKeyResolver;
use App\Domain\AI\Support\SchemaCache;
use App\Support\KeyVault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * AI Models & Providers: the fallback chain, credential resolution and credential handling, on a throwaway in-memory SQLite
 * database with fake provider clients. No shared database, no network, no paid API call.
 */
final class ModelsProvidersInMemoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC', 'key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'cipher' => 'AES-256-CBC'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
            'ai' => ['allow_env_credentials' => false],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class, \Illuminate\Encryption\EncryptionServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'This test must never touch the shared database.');

        Schema::create('ai_api_keys', function ($t) {
            $t->id();
            $t->string('api_type');
            $t->text('api_key')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sub_institute_id')->nullable();
            $t->string('ai_module')->nullable();
            $t->integer('priority')->nullable();
            $t->string('api_limit')->nullable();
        });
        Schema::create('ai_usage_events', function ($t) {
            $t->id();
            $t->string('product')->nullable();
            $t->string('ai_module')->nullable();
            $t->string('provider')->nullable();
            $t->string('model')->nullable();
            $t->string('source')->nullable();
            $t->unsignedInteger('input_tokens')->nullable();
            $t->unsignedInteger('output_tokens')->nullable();
            $t->decimal('estimated_cost_usd', 10, 6)->nullable();
            $t->string('related_type')->nullable();
            $t->unsignedBigInteger('related_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('outcome')->nullable();
            $t->text('error')->nullable();
            $t->integer('latency_ms')->nullable();
            $t->integer('sub_institute_id')->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function key(string $type, ?string $key, ?int $inst = null, array $extra = []): int
    {
        return DB::table('ai_api_keys')->insertGetId(['api_type' => $type, 'api_key' => $key, 'sub_institute_id' => $inst] + $extra);
    }

    private function resolver(): ProviderKeyResolver
    {
        return new ProviderKeyResolver(new SchemaCache());
    }

    private function cfg(string $provider, string $model = 'm'): ResolvedAiConfiguration
    {
        return new ResolvedAiConfiguration($provider, $model, 'key-' . $provider, 'test', null, 'platform', null, null, null, 'assessment_ai');
    }

    /** A provider leg that does what it is told and remembers what it was asked. */
    private function leg(string $name, \Closure $answer): array
    {
        $client = new class($answer) implements ModelClient {
            public array $asked = [];

            public function __construct(private \Closure $answer)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function forInstitute(int|string|null $subInstituteId): static
            {
                return $this;
            }

            public function withConfiguration(ResolvedAiConfiguration $configuration): static
            {
                return $this;
            }

            public function defaultModel(): string
            {
                return 'default';
            }

            public function chat(array $messages, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null, bool $expectJson = false, ?int $timeout = null): ?string
            {
                $this->asked[] = $model;

                return ($this->answer)($model);
            }

            public function stream(array $messages, callable $onDelta, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null): ?string
            {
                $this->asked[] = $model;

                return ($this->answer)($model, $onDelta);
            }

            public function json(array $messages, ?string $model = null, int $maxTokens = 900, float $temperature = 0.0): ?array
            {
                $this->asked[] = $model;
                $r = ($this->answer)($model);

                return is_array($r) ? $r : null;
            }
        };

        return ['config' => $this->cfg($name, $name . '-model'), 'client' => $client];
    }

    private function chain(array $legs, ?int $inst = 259): FallbackChainModelClient
    {
        return new FallbackChainModelClient($legs, 'assessment_ai', null, $inst, null, null);
    }

    // ---- Fallback chain: what counts as a failure worth falling back on ----

    public function test_only_failures_another_provider_could_fix_trigger_a_fallback(): void
    {
        $fall = static fn (\Throwable $e) => FallbackChainModelClient::shouldFallBack($e);
        foreach ([429, 500, 502, 503, 401, 402, 403, 404, 408] as $status) {
            $this->assertTrue($fall(new AiProviderException('x', $status)), (string) $status);
        }
        $this->assertFalse($fall(new AiProviderException('malformed request', 400)), 'a malformed request would fail identically elsewhere');
        $this->assertTrue($fall(new AiProviderException('API_KEY_INVALID', 400)), "Google's invalid-key answer is a credential problem");
        $this->assertTrue($fall(new ConnectionException('timed out')));
        $this->assertTrue($fall(new AiConfigurationException('none', 'm', 'x')));
        $this->assertTrue($fall(new RuntimeException('Provider returned 503 overloaded')), 'older clients report status in words');
        $this->assertFalse($fall(new RuntimeException('something unrelated')));
    }

    public function test_the_second_provider_answers_when_the_first_is_out_of_quota_and_the_failure_is_recorded_per_attempt(): void
    {
        $a = $this->leg('gemini', fn () => throw new AiProviderException('quota', 429));
        $b = $this->leg('deepseek', fn () => 'answer from deepseek');
        $chain = $this->chain([$a, $b]);

        $this->assertSame('answer from deepseek', $chain->chat([['role' => 'user', 'content' => 'hi']]));
        $this->assertSame('deepseek', $chain->lastUsed()->provider);
        $this->assertSame('gemini', $chain->lastFailures()[0]['provider']);

        $rows = DB::table('ai_usage_events')->orderBy('id')->get();
        $this->assertSame(['error', 'ok'], $rows->pluck('outcome')->all(), 'the failed attempt is recorded too');
        $this->assertSame(['gemini', 'deepseek'], $rows->pluck('provider')->all());
        $this->assertSame([259, 259], $rows->pluck('sub_institute_id')->all(), 'usage is attributed to the calling institute');
        $this->assertStringContainsString('429', $rows[0]->error);
    }

    public function test_a_malformed_request_is_surfaced_and_never_sent_to_the_next_provider(): void
    {
        $a = $this->leg('gemini', fn () => throw new AiProviderException('bad request', 400));
        $b = $this->leg('deepseek', fn () => 'should not be reached');
        $chain = $this->chain([$a, $b]);

        $this->expectException(AiProviderException::class);
        try {
            $chain->chat([['role' => 'user', 'content' => 'hi']]);
        } finally {
            $this->assertSame([], $b['client']->asked, 'the second provider was never called');
        }
    }

    public function test_an_empty_answer_is_passed_over_and_the_next_provider_is_tried(): void
    {
        $a = $this->leg('gemini', fn () => '   ');
        $b = $this->leg('deepseek', fn () => 'real answer');
        $chain = $this->chain([$a, $b]);

        $this->assertSame('real answer', $chain->chat([]));
        $this->assertSame('empty answer', $chain->lastFailures()[0]['reason']);
    }

    public function test_an_explicit_model_belongs_to_the_first_provider_only(): void
    {
        $a = $this->leg('gemini', fn () => throw new AiProviderException('down', 503));
        $b = $this->leg('deepseek', fn () => 'ok');
        $chain = $this->chain([$a, $b]);

        $chain->chat([], 'gemini-pinned');
        $this->assertSame(['gemini-pinned'], $a['client']->asked);
        $this->assertSame([null], $b['client']->asked, 'a Gemini model name is never sent to DeepSeek');
    }

    public function test_when_every_provider_fails_the_last_error_is_raised_and_nothing_is_silently_swallowed(): void
    {
        $a = $this->leg('gemini', fn () => throw new AiProviderException('quota', 429));
        $b = $this->leg('deepseek', fn () => throw new AiProviderException('overloaded', 503));
        $chain = $this->chain([$a, $b]);

        try {
            $chain->chat([]);
            $this->fail('expected an exception');
        } catch (AiProviderException $e) {
            $this->assertSame(503, $e->status);
        }
        $this->assertCount(2, $chain->lastFailures());
        $this->assertSame(2, DB::table('ai_usage_events')->where('outcome', 'error')->count());
    }

    public function test_a_stream_that_has_already_emitted_text_is_never_retried_on_another_provider(): void
    {
        $got = [];
        $a = $this->leg('gemini', function ($model, $onDelta = null) {
            $onDelta('partial ');
            throw new AiProviderException('dropped', 503);
        });
        $b = $this->leg('deepseek', fn () => 'full text');
        $chain = $this->chain([$a, $b]);

        try {
            $chain->stream([], function (string $d) use (&$got): void { $got[] = $d; });
            $this->fail('expected the failure to surface');
        } catch (AiProviderException) {
        }
        $this->assertSame(['partial '], $got, 'the caller is not given the answer twice');
        $this->assertSame([], $b['client']->asked);
    }

    public function test_a_module_with_no_usable_provider_says_so_instead_of_reaching_for_the_environment(): void
    {
        $why = new AiConfigurationException('Nothing is configured for this module.', 'assessment_ai', 'no_credential');
        $chain = new FallbackChainModelClient([], 'assessment_ai', null, 259, $why, null);

        $this->assertFalse($chain->isConfigured());
        $this->expectException(AiConfigurationException::class);
        $chain->chat([]);
    }


    // ---- json(): a swallowed provider failure is a failure, not an "empty answer" ----

    /** A JSON-only leg that returns null and, like the real clients, remembers why. */
    private function jsonLeg(string $name, ?\Throwable $failure, ?array $answer = null): array
    {
        $client = new class($failure, $answer) implements ModelClient {
            public array $asked = [];

            public function __construct(private ?\Throwable $failure, private ?array $answer)
            {
            }

            public function lastFailure(): ?\Throwable
            {
                return $this->failure;
            }

            public function isConfigured(): bool { return true; }
            public function forInstitute(int|string|null $subInstituteId): static { return $this; }
            public function withConfiguration(ResolvedAiConfiguration $configuration): static { return $this; }
            public function defaultModel(): string { return 'default'; }
            public function chat(array $messages, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null, bool $expectJson = false, ?int $timeout = null): ?string { return null; }
            public function stream(array $messages, callable $onDelta, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null): ?string { return null; }

            public function json(array $messages, ?string $model = null, int $maxTokens = 900, float $temperature = 0.0): ?array
            {
                $this->asked[] = $model;

                return $this->answer;
            }
        };

        return ['config' => $this->cfg($name, $name . '-model'), 'client' => $client];
    }

    public function test_a_json_call_that_failed_at_the_provider_is_recorded_with_its_real_reason_and_the_next_provider_answers(): void
    {
        $a = $this->jsonLeg('deepseek', new AiProviderException('Insufficient Balance', 402));
        $b = $this->jsonLeg('gemini', null, ['ok' => true]);
        $chain = $this->chain([$a, $b]);

        $this->assertSame(['ok' => true], $chain->json([]));
        $this->assertSame('HTTP 402', $chain->lastFailures()[0]['reason'], 'not "empty answer"');
        $rows = DB::table('ai_usage_events')->orderBy('id')->get();
        $this->assertSame(['error', 'ok'], $rows->pluck('outcome')->all());
        $this->assertStringContainsString('402', $rows[0]->error);
    }

    public function test_when_every_provider_fails_a_json_call_still_returns_null_exactly_as_before(): void
    {
        $chain = $this->chain([
            $this->jsonLeg('deepseek', new AiProviderException('Insufficient Balance', 402)),
            $this->jsonLeg('gemini', new AiProviderException('quota', 429)),
        ]);
        $this->assertNull($chain->json([]), 'callers of json() keep getting null, never a new exception');
        $this->assertSame(['HTTP 402', 'HTTP 429'], array_column($chain->lastFailures(), 'reason'));
        $this->assertSame(2, DB::table('ai_usage_events')->where('outcome', 'error')->count());
    }

    public function test_a_json_provider_that_answered_but_gave_nothing_is_still_an_empty_answer(): void
    {
        $chain = $this->chain([$this->jsonLeg('gemini', null, null), $this->jsonLeg('deepseek', null, ['x' => 1])]);
        $this->assertSame(['x' => 1], $chain->json([]));
        $this->assertSame('empty answer', $chain->lastFailures()[0]['reason']);
    }

    public function test_the_real_clients_keep_the_failure_json_swallowed_and_still_return_null(): void
    {
        foreach ([\App\Domain\AI\Support\GeminiClient::class, \App\Domain\AI\Support\OpenRouterClient::class, \App\Domain\AI\Support\OpenAiCompatibleClient::class, \App\Domain\AI\Support\AnthropicClient::class] as $class) {
            $src = file_get_contents((new \ReflectionClass($class))->getFileName());
            $this->assertStringContainsString('use RemembersSwallowedFailure;', $src, $class);
            $this->assertStringContainsString('$this->forgetFailure();', $src, "$class resets it at the start of json()");
            $this->assertStringContainsString('$this->rememberFailure(', $src, "$class remembers what json() swallowed");
            $this->assertTrue(method_exists($class, 'lastFailure'), $class);
        }
    }

    public function test_openai_compatible_json_returns_null_on_a_402_and_remembers_it_without_any_network_call(): void
    {
        // report() in the client needs an exception handler; this one swallows silently.
        \Illuminate\Container\Container::getInstance()->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(\Throwable $e): void {}
            public function shouldReport(\Throwable $e): bool { return false; }
            public function render($request, \Throwable $e) { return null; }
            public function renderForConsole($output, \Throwable $e): void {}
        });
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Insufficient Balance']], 402)]);
        $client = (new \App\Domain\AI\Support\OpenAiCompatibleClient(new ProviderCatalog()))->withConfiguration($this->cfg('deepseek', 'deepseek-chat'));

        $this->assertNull($client->json([['role' => 'user', 'content' => 'hi']]));
        $failure = $client->lastFailure();
        $this->assertInstanceOf(\RuntimeException::class, $failure);
        $this->assertStringContainsString('402', $failure->getMessage());
        $this->assertTrue(FallbackChainModelClient::shouldFallBack($failure), 'a 402 is a reason to try the next provider');
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    // ---- Credentials: tenant isolation, ranking, and what is never handed out ----

    public function test_a_school_gets_its_own_key_then_the_platform_key_and_never_another_schools(): void
    {
        $this->key('gemini', 'platform-key');
        $this->key('gemini', 'school-259-key', 259);
        $this->key('gemini', 'school-1-key', 1);
        $r = $this->resolver();

        $this->assertSame('school-259-key', $r->resolve('gemini', 259)['api_key']);
        $this->assertSame('school-1-key', $r->resolve('gemini', 1)['api_key']);
        $this->assertSame('platform-key', $r->resolve('gemini', 777)['api_key'], 'a school with no key of its own uses the platform key');
        $this->assertSame('platform-key', $r->resolve('gemini', null)['api_key'], 'no institute named: platform keys only');
        $all = array_column($r->resolveAll('gemini', 777), 'api_key');
        $this->assertNotContains('school-259-key', $all);
        $this->assertNotContains('school-1-key', $all);
    }

    public function test_a_module_bound_credential_and_a_switched_off_one_are_never_handed_to_anyone_else(): void
    {
        $this->key('gemini', 'bound-to-a-module', 259, ['ai_module' => 'fees_ai']);
        $this->key('gemini', 'switched-off', 259, ['status' => 0]);
        $this->assertNull($this->resolver()->resolve('gemini', 259));
    }

    public function test_the_environment_key_is_not_a_fallback_unless_that_was_deliberately_switched_on(): void
    {
        $this->assertNull($this->resolver()->resolve('gemini', 259, 'ENV-KEY'));
        config(['ai.allow_env_credentials' => true]);
        $this->assertSame('env', $this->resolver()->resolve('gemini', 259, 'ENV-KEY')['scope']);
    }

    public function test_ranked_credentials_come_first_and_the_newest_wins_among_equals(): void
    {
        $this->key('gemini', 'old', null);
        $this->key('gemini', 'newer', null);
        $this->key('gemini', 'ranked-second', null, ['priority' => 2]);
        $this->key('gemini', 'ranked-first', null, ['priority' => 1]);
        $this->assertSame(['ranked-first', 'ranked-second', 'newer', 'old'], array_column($this->resolver()->resolveAll('gemini', null), 'api_key'));
    }

    public function test_a_sealed_key_is_decrypted_and_an_undecryptable_one_is_no_key_never_the_ciphertext(): void
    {
        $this->key('gemini', KeyVault::seal('real-secret-key'), 259);
        $this->assertSame('real-secret-key', $this->resolver()->resolve('gemini', 259)['api_key']);

        DB::table('ai_api_keys')->delete();
        $this->key('gemini', 'enc:v1:not-a-valid-ciphertext', 259);
        $this->key('gemini', 'enc:also-broken', 259);
        $this->assertNull($this->resolver()->resolve('gemini', 259), 'ciphertext must never be sent to a provider as a key');
        $this->assertSame([], $this->resolver()->resolveAll('gemini', 259));
        $this->assertSame('', ProviderKeyResolver::decryptIfEncrypted('enc:v1:garbage'));
        $this->assertSame('plain-key', ProviderKeyResolver::decryptIfEncrypted(' plain-key '), 'a key saved before sealing existed still works');
        $this->assertSame('x', ProviderKeyResolver::decryptIfEncrypted('enc:' . Crypt::encryptString('x')), 'the older enc: form still opens');
    }

    // ---- Providers and the surfaces that write credentials ----

    public function test_every_listed_provider_is_either_callable_or_openly_unavailable_and_gemini_and_deepseek_are_callable(): void
    {
        $c = new ProviderCatalog();
        foreach ($c->keys() as $p) {
            $driver = $c->driver($p);
            $this->assertTrue($driver === null || class_exists($driver), "$p names a driver class that does not exist: $driver");
            $this->assertSame($driver !== null, $c->isDriveable($p));
        }
        $this->assertSame(\App\Domain\AI\Support\GeminiClient::class, $c->driver('gemini'));
        $this->assertSame(\App\Domain\AI\Support\OpenAiCompatibleClient::class, $c->driver('deepseek'));
    }

    public function test_provider_configuration_writes_use_controller_authorization_and_module_binding_writes_keep_the_route_gate(): void
    {
        $routes = file_get_contents(dirname(__DIR__, 3) . '/routes/ai.php');
        $controller = file_get_contents(dirname(__DIR__, 3) . '/app/Http/Controllers/AI/AiConfigurationController.php');
        $providerWrites = [
            "'/configuration'", "'/configuration/reorder'", "'/configuration/{id}/verify'", "'/configuration/{id}'", "'/configuration-models'", "'/configuration-models/{id}'",
        ];
        $moduleWrites = [
            "'/modules/{module}/models'", "'/modules/{module}/models/credentials'", "'/modules/{module}/models/credentials/{credential}'",
        ];
        foreach ($providerWrites as $path) {
            preg_match_all('~Route::(post|put|delete)\(' . preg_quote($path, '~') . '.*?;~s', $routes, $m);
            $this->assertNotEmpty($m[0], "no write route found for $path");
            foreach ($m[0] as $declaration) {
                $this->assertStringNotContainsString("middleware('admin.only')", $declaration, "$path still uses the incomplete admin.only role flag");
            }
        }
        $this->assertSame(7, substr_count($controller, '$this->administrators->isAdministrator($scope)'), 'every provider/model write action performs the ERP administrator check');

        foreach ($moduleWrites as $path) {
            preg_match_all('~Route::(post|put|delete)\(' . preg_quote($path, '~') . '.*?;~s', $routes, $m);
            $this->assertNotEmpty($m[0], "no write route found for $path");
            foreach ($m[0] as $declaration) {
                $this->assertStringContainsString("middleware('admin.only')", $declaration, "$path is a write route without admin.only: $declaration");
            }
        }
    }

    public function test_the_module_credential_screen_seals_keys_exactly_as_the_central_console_does(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/app/Http/Controllers/AI/AiModuleModelController.php');
        $this->assertSame(2, substr_count($src, 'KeyVault::seal('), 'both the create and the update path seal the key');
        $this->assertStringNotContainsString("'api_key' => trim(", $src, 'no plain-text key write remains');
        $this->assertStringNotContainsString("\$update['api_key'] = trim(", $src);
        $this->assertSame('real', KeyVault::reveal(KeyVault::seal('real')));
        $this->assertTrue(KeyVault::isSealed(KeyVault::seal('real')));
    }
}
