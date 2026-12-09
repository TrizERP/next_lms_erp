<?php

namespace Tests\Unit;

use App\Console\Commands\VideoGeminiCheckCommand;
use App\Domain\AI\Configuration\AiConfigurationResolver;
use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Configuration\ProviderCatalog;
use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Support\GeminiClient;
use App\Domain\AI\Support\ProviderKeyResolver;
use App\Services\VideoGeneration\PlanCompleter;
use App\Services\VideoGeneration\VideoGeminiKey;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\VideoEngineTestCase;

/**
 * Universal video engine, Phase 1: the local development Gemini key, its guards, the ciphertext guard and `video:gemini-check`.
 * No database, no network: every Google call goes through Http::fake().
 */
class VideoGeminiKeyTest extends VideoEngineTestCase
{
    /** Not a real key: only the shape of one. */
    private const KEY = 'AIzaTestKeyNotReal0123456789abcdefghi';

    private function local(bool $enabled = true, ?string $key = self::KEY, string $env = 'local'): void
    {
        $this->environment($env);
        config(['video_generation.local_gemini' => ['enabled' => $enabled, 'key' => $key]]);
    }

    // ---- the guard ----------------------------------------------------------------------------------------------------------------

    public function test_the_local_key_is_honoured_only_in_the_local_environment_when_enabled_and_not_empty(): void
    {
        $this->local();
        $this->assertSame(self::KEY, VideoGeminiKey::local());
        $this->assertNotNull(VideoGeminiKey::localConfiguration());

        foreach (['production', 'staging', 'testing', 'development', 'Local '] as $env) {
            $this->local(true, self::KEY, $env);
            $this->assertNull(VideoGeminiKey::local(), 'ignored in ' . $env);
            $this->assertNull(VideoGeminiKey::localConfiguration());
        }

        $this->local(false);
        $this->assertNull(VideoGeminiKey::local(), 'ignored while the switch is off');
        $this->local(true, '');
        $this->assertNull(VideoGeminiKey::local());
        $this->local(true, '   ');
        $this->assertNull(VideoGeminiKey::local());
        $this->local(true, null);
        $this->assertNull(VideoGeminiKey::local());
    }

    public function test_both_the_application_environment_and_the_config_value_must_say_local(): void
    {
        $this->local();
        config(['app.env' => 'production']);
        $this->assertNull(VideoGeminiKey::local(), 'config app.env says production');

        $this->local();
        $this->laravel->instance('env', 'production');
        $this->assertNull(VideoGeminiKey::local(), 'the application says production');
    }

    public function test_the_local_configuration_is_one_gemini_leg_on_the_central_model_marked_as_local(): void
    {
        $this->local();
        $c = VideoGeminiKey::localConfiguration();

        $this->assertSame('gemini', $c->provider);
        $this->assertSame('gemini-test-model', $c->model);
        $this->assertSame(self::KEY, $c->apiKey);
        $this->assertSame(VideoGeminiKey::SOURCE, $c->source);
        $this->assertSame('video_generation', $c->module);
        $this->assertTrue($c->hasKey());
        $this->assertNull($c->keyId);
        $this->assertStringNotContainsString(self::KEY, json_encode($c->toArray()), 'the array form used by screens and logs carries no key');
    }

    public function test_a_masked_preview_never_leaks_the_key(): void
    {
        $masked = VideoGeminiKey::mask(self::KEY);

        $this->assertSame('AIza...hi (37 characters)', $masked);
        $this->assertStringNotContainsString(substr(self::KEY, 4, 20), $masked);
        $this->assertLessThanOrEqual(6 + 3, strlen(str_replace([' (37 characters)'], '', $masked)), 'at most the first four and last two characters');
        $this->assertSame('not set', VideoGeminiKey::mask(null));
        $this->assertSame('not set', VideoGeminiKey::mask('  '));
        $this->assertSame('9 characters', VideoGeminiKey::mask('abcdefghi'), 'a short key shows only its length');
    }

    // ---- the ciphertext guard -----------------------------------------------------------------------------------------------------

    public function test_a_stored_key_that_is_still_ciphertext_is_never_sent_and_the_message_says_what_to_do(): void
    {
        $bad = new ResolvedAiConfiguration('gemini', 'm', 'enc:v1:eyJpdiI6IjEyMyJ9', 'module', 1);

        try {
            VideoGeminiKey::assertUsable([new ResolvedAiConfiguration('gemini', 'm', 'AIzaGoodKey', 'module', 2), $bad]);
            $this->fail('Expected the ciphertext to be refused.');
        } catch (\RuntimeException $e) {
            $this->assertSame("The stored Gemini key could not be decrypted with this environment's APP_KEY. Use a local development key (VIDEO_LOCAL_GEMINI_ENABLED) or run the planning on the server where the key was saved.", $e->getMessage());
            $this->assertStringNotContainsString('eyJ', $e->getMessage());
        }
        $this->assertTrue(VideoGeminiKey::isCiphertext('enc:abc'));
        $this->assertFalse(VideoGeminiKey::isCiphertext('AIzaGoodKey'));
        $this->assertFalse(VideoGeminiKey::isCiphertext(null));
    }

    public function test_usable_keys_and_other_providers_pass_the_ciphertext_guard(): void
    {
        VideoGeminiKey::assertUsable([new ResolvedAiConfiguration('gemini', 'm', 'AIzaGoodKey', 'module')]);
        VideoGeminiKey::assertUsable([new ResolvedAiConfiguration('openai', 'm', 'enc:v1:x', 'module')]);
        VideoGeminiKey::assertUsable([]);
        $this->addToAssertionCount(1);
    }

    // ---- the planning client ------------------------------------------------------------------------------------------------------

    /** A factory whose resolver (the database lookup) is deliberately not built: touching it fails the test. */
    private function factoryWithoutDatabaseLookup(): AiModelClientFactory
    {
        $resolver = (new \ReflectionClass(AiConfigurationResolver::class))->newInstanceWithoutConstructor();
        $factory = new AiModelClientFactory($this->laravel, $resolver, new ProviderCatalog());
        $this->laravel->instance(AiModelClientFactory::class, $factory);

        return $factory;
    }

    public function test_video_planning_uses_the_local_key_and_never_consults_the_database_lookup(): void
    {
        $this->local();
        $this->factoryWithoutDatabaseLookup();

        $this->assertTrue(PlanCompleter::configured(7));
        $client = (new \ReflectionMethod(PlanCompleter::class, 'client'))->invoke(null, 7);
        $legs = $client->configurations();

        $this->assertCount(1, $legs);
        $this->assertSame(VideoGeminiKey::SOURCE, $legs[0]->source);
        $this->assertSame(self::KEY, $legs[0]->apiKey);
        $this->assertSame('video_generation', $legs[0]->module);
    }

    public function test_outside_the_local_environment_the_local_key_is_ignored_and_the_normal_lookup_is_used(): void
    {
        $this->local(true, self::KEY, 'production');
        $this->factoryWithoutDatabaseLookup();

        try {
            PlanCompleter::configured(7);
            $this->fail('The database lookup should have been consulted.');
        } catch (\Error $e) {
            // The un-built resolver was reached: the normal AI Providers lookup is what runs in production.
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }
    // ---- GeminiClient key rotation is scoped ---------------------------------------------------------------------------------------

    /** @return list<array{api_key:string,id:mixed}> */
    private function rotation(ResolvedAiConfiguration $configuration, array $pool): array
    {
        $this->laravel->instance('cache', new Repository(new ArrayStore()));
        $resolver = new class extends ProviderKeyResolver {
            public array $pool = [];

            public function __construct()
            {
            }

            public function resolveAll(string $apiType, int|string|null $subInstituteId = null, ?string $envExtras = null): array
            {
                return $this->pool;
            }
        };
        $resolver->pool = $pool;
        $this->laravel->instance(ProviderKeyResolver::class, $resolver);
        $client = (new GeminiClient())->withConfiguration($configuration);
        $m = new \ReflectionMethod($client, 'rotationKeys');

        return $m->invoke($client, ['api_key' => $configuration->apiKey, 'id' => $configuration->keyId]);
    }

    public function test_the_local_key_never_rotates_to_keys_from_the_database(): void
    {
        $this->local();
        $keys = $this->rotation(VideoGeminiKey::localConfiguration(), [['api_key' => 'AIzaFromDatabase', 'id' => 5]]);

        $this->assertSame([['api_key' => self::KEY, 'id' => null]], $keys);
    }

    public function test_video_planning_skips_stored_ciphertext_when_rotating_but_other_modules_are_unchanged(): void
    {
        $pool = [['api_key' => 'enc:v1:abc', 'id' => 7], ['api_key' => 'AIzaSecond', 'id' => 8]];

        $video = $this->rotation(new ResolvedAiConfiguration('gemini', 'm', 'AIzaFirst', 'module', 1, 'platform', null, null, null, 'video_generation'), $pool);
        $this->assertSame(['AIzaFirst', 'AIzaSecond'], array_column($video, 'api_key'));

        $other = $this->rotation(new ResolvedAiConfiguration('gemini', 'm', 'AIzaFirst', 'module', 1, 'platform', null, null, null, 'assessment_ai'), $pool);
        $this->assertSame(['AIzaFirst', 'enc:v1:abc', 'AIzaSecond'], array_column($other, 'api_key'), 'other AI features behave exactly as before');
    }

    // ---- video:gemini-check -------------------------------------------------------------------------------------------------------

    /** @return array{0:int,1:string} exit code and everything the command printed */
    private function runCheck(): array
    {
        $command = new VideoGeminiCheckCommand();
        $command->setLaravel($this->laravel);
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput([]), $output);

        return [$code, $output->fetch()];
    }

    private function fakeGoogle(int $listStatus = 200, int $generateStatus = 200, array $models = null, array $errorBody = []): void
    {
        // a fresh client each time: stubs registered earlier would otherwise answer first
        Http::swap(new HttpFactory());
        $models ??= [['name' => 'models/gemini-test-model', 'supportedGenerationMethods' => ['generateContent', 'countTokens']]];
        Http::fake([
            'gemini.test/v1beta/models?*' => Http::response($listStatus === 200 ? ['models' => $models] : $errorBody, $listStatus),
            'gemini.test/v1beta/models/gemini-test-model:generateContent' => Http::response($generateStatus === 200 ? ['candidates' => [['content' => ['parts' => [['text' => 'OK']]]]]] : $errorBody, $generateStatus),
        ]);
    }

    public function test_the_check_refuses_to_run_outside_the_local_environment_and_sends_nothing(): void
    {
        $this->local(true, self::KEY, 'production');
        Http::fake();

        [$code, $out] = $this->runCheck();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('only in the local environment', $out);
        $this->assertStringNotContainsString(self::KEY, $out);
        Http::assertNothingSent();
    }

    public function test_the_check_says_what_is_missing_when_no_local_key_is_in_use_and_sends_nothing(): void
    {
        $this->local(false);
        Http::fake();

        [$code, $out] = $this->runCheck();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No local Gemini key is in use', $out);
        $this->assertStringContainsString('VIDEO_LOCAL_GEMINI_API_KEY', $out);
        Http::assertNothingSent();
    }

    public function test_a_working_key_lists_the_model_and_makes_one_one_token_request(): void
    {
        $this->local();
        $this->fakeGoogle();

        [$code, $out] = $this->runCheck();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Local Gemini key: configured, AIza...hi (37 characters)', $out);
        $this->assertStringContainsString('Planning model: gemini-test-model', $out);
        $this->assertStringContainsString('Model list: HTTP 200 (2xx)', $out);
        $this->assertStringContainsString('Model available: yes', $out);
        $this->assertStringContainsString('Test request: HTTP 200 (2xx)', $out);
        $this->assertStringNotContainsString(self::KEY, $out);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-goog-api-key', self::KEY) && !str_contains($r->url(), self::KEY));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), ':generateContent')
            && $r['generationConfig']['maxOutputTokens'] === 1
            && $r['contents'][0]['parts'][0]['text'] === 'Reply with OK');
    }

    public function test_a_model_that_the_key_cannot_see_is_reported_as_not_available(): void
    {
        $this->local();
        $this->fakeGoogle(models: [['name' => 'models/another-model', 'supportedGenerationMethods' => ['generateContent']], ['name' => 'models/gemini-test-model', 'supportedGenerationMethods' => ['embedContent']]]);

        [$code, $out] = $this->runCheck();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Model available: no', $out);
    }

    public function test_failures_are_categorised_and_no_response_text_or_key_is_printed(): void
    {
        $cases = [
            [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'SECRET-BODY-TEXT API key not valid', 'details' => [['reason' => 'API_KEY_INVALID']]]], 'the key is invalid', 'API_KEY_INVALID'],
            [403, ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'SECRET-BODY-TEXT', 'details' => [['reason' => 'SERVICE_DISABLED']]]], 'not enabled', 'SERVICE_DISABLED'],
            [403, ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'SECRET-BODY-TEXT']], 'permission denied', 'PERMISSION_DENIED'],
            [404, ['error' => ['status' => 'NOT_FOUND', 'message' => 'SECRET-BODY-TEXT']], 'model was not found', 'NOT_FOUND'],
            [429, ['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'SECRET-BODY-TEXT', 'details' => [['violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel-FreeTier']]]]]], 'free tier quota', 'RESOURCE_EXHAUSTED'],
            [429, ['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'SECRET-BODY-TEXT']], 'quota or rate limit', 'RESOURCE_EXHAUSTED'],
            [503, ['error' => ['status' => 'UNAVAILABLE', 'message' => 'SECRET-BODY-TEXT']], 'unavailable or overloaded', 'UNAVAILABLE'],
        ];
        foreach ($cases as [$status, $body, $label, $code]) {
            $this->local();
            $this->fakeGoogle($status, $status, null, $body);

            [$exit, $out] = $this->runCheck();

            $this->assertSame(1, $exit);
            $this->assertStringContainsString('HTTP ' . $status . ' (' . intdiv($status, 100) . 'xx)', $out);
            $this->assertStringContainsString($label, $out, 'HTTP ' . $status);
            $this->assertStringContainsString('[' . $code . ']', $out);
            $this->assertStringNotContainsString('SECRET-BODY-TEXT', $out);
            $this->assertStringNotContainsString(self::KEY, $out);
        }
    }

    public function test_an_unreachable_google_is_a_short_message(): void
    {
        $this->local();
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host with ' . self::KEY));

        [$code, $out] = $this->runCheck();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not reach Google (network error or timeout)', $out);
        $this->assertStringNotContainsString(self::KEY, $out, 'an exception message is never printed');
    }

    public function test_categories_by_status(): void
    {
        $this->assertSame('ok', VideoGeminiCheckCommand::categorise(200)['category']);
        $this->assertSame('invalid_key', VideoGeminiCheckCommand::categorise(401)['category']);
        $this->assertSame('invalid_key', VideoGeminiCheckCommand::categorise(400, ['error' => ['details' => [['reason' => 'API_KEY_INVALID']]]])['category']);
        $this->assertSame('bad_request', VideoGeminiCheckCommand::categorise(400, ['error' => ['status' => 'INVALID_ARGUMENT']])['category']);
        $this->assertSame('api_disabled', VideoGeminiCheckCommand::categorise(403, ['error' => ['details' => [['reason' => 'SERVICE_DISABLED']]]])['category']);
        $this->assertSame('permission_denied', VideoGeminiCheckCommand::categorise(403)['category']);
        $this->assertSame('model_not_found', VideoGeminiCheckCommand::categorise(404)['category']);
        $this->assertSame('quota_or_rate_limit', VideoGeminiCheckCommand::categorise(429)['category']);
        $this->assertSame('google_unavailable', VideoGeminiCheckCommand::categorise(500)['category']);
        // only a short upper-case code can pass through, never free text
        $this->assertSame('', VideoGeminiCheckCommand::categorise(404, ['error' => ['status' => 'a long message with spaces AIzaSecret']])['code']);
    }
}
