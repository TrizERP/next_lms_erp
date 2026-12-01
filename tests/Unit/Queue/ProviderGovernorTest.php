<?php

namespace Tests\Unit\Queue;

use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Governor\ProviderGovernor;
use App\Domain\AI\Governor\ProviderUnavailableException;
use App\Domain\AI\Support\AiProviderException;
use App\Domain\AI\Support\FallbackChainModelClient;
use App\Domain\AI\Support\ModelClient;
use App\Domain\AI\Support\ProviderHttpException;
use App\Services\Queue\FailureClassifier;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The provider governor's rules, exactly, with a frozen clock and an in-process array store standing in for the shared cache. Several
 * ProviderGovernor objects over ONE store play the part of several worker processes; real processes are exercised separately against a
 * throwaway database (see the Phase 3 report).
 */
class ProviderGovernorTest extends TestCase
{
    private Repository $cache;
    private Config $config;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 12, 0, 0));

        $this->config = new Config([
            'ai_queue' => require __DIR__ . '/../../../config/ai_queue.php',
            'claude' => ['timeout_seconds' => 600],
        ]);
        // No randomness, no waiting: the rules are tested, not the dice.
        $this->config->set('ai_queue.governor.allow_local_store', true);
        $this->config->set('ai_queue.governor.providers.default.rate_limit.jitter', 0.0);
        $this->config->set('ai_queue.governor.providers.default.slot_wait_seconds', 0);
        $this->config->set('ai_queue.governor.providers.default.slot_wait_last_seconds', 0);
        $this->config->set('ai_queue.governor.providers.deepseek.concurrency', 2);
        $this->config->set('ai_queue.governor.providers.gemini.concurrency', 3);

        $this->cache = new Repository(new ArrayStore());
        $cacheManager = new class($this->cache) {
            public function __construct(private Repository $repo)
            {
            }

            public function store($name = null): Repository
            {
                return $this->repo;
            }
        };

        $app = new Container();
        $app->instance('config', $this->config);
        $app->instance('cache', $cacheManager);
        $app->instance('log', new class extends NullLogger {
            public function channel($name = null): self
            {
                return $this;
            }
        });
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The frozen clock, as the governor reads it. */
    private function ts(): int
    {
        return Carbon::now()->getTimestamp();
    }

    private function cfg(string $provider = 'deepseek', int $keyId = 11): ResolvedAiConfiguration
    {
        return new ResolvedAiConfiguration(provider: $provider, model: 'm', apiKey: 'dummy', source: 'module', keyId: $keyId, module: 'content_generation');
    }

    private function http(int $status, ?int $retryAfter = null): ProviderHttpException
    {
        return new ProviderHttpException("The AI provider returned $status: {\"error\":{\"message\":\"x\"}}", $status, $retryAfter);
    }

    /** One request that fails with $e. */
    private function failWith(ProviderGovernor $g, \Throwable $e, ?ResolvedAiConfiguration $c = null): void
    {
        $a = $g->admit($c ?? $this->cfg());
        $this->assertNotNull($a, 'the request was admitted');
        $g->failure($a, $e);
    }

    private function state(ProviderGovernor $g, string $circuit = 'deepseek#11'): string
    {
        foreach ($g->snapshot() as $p) {
            foreach ($p['circuits'] as $c) {
                if ($c['circuit'] === $circuit) {
                    return $c['state'];
                }
            }
        }

        return 'none';
    }

    // ---- credential errors: 402 / 401 / 403 --------------------------------------------------------------------------------

    public function test_a_402_opens_the_circuit_at_once_and_later_requests_skip_the_provider(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, $this->http(402));

        $this->assertSame('open', $this->state($g));
        $this->assertNull($g->admit($this->cfg()), 'no request is made to an open circuit');
        $skip = $g->lastSkip();
        $this->assertSame(['deepseek', 'credential'], [$skip['provider'], $skip['kind']]);
        $this->assertSame(900, $skip['retry_in'], 'the credential cooldown');

        // Another worker process (another governor object over the same cache) sees the same open circuit.
        $this->assertNull((new ProviderGovernor())->admit($this->cfg()));
    }

    public function test_401_and_403_are_credential_failures_too(): void
    {
        foreach ([401, 403] as $status) {
            $g = new ProviderGovernor();
            $this->cache->flush();
            $this->failWith($g, $this->http($status));
            $this->assertSame('open', $this->state($g), "HTTP $status");
        }
    }

    public function test_a_spent_daily_quota_429_is_credential_grade_not_a_short_rate_limit(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, new AiProviderException('quota', 429, 30, 'GenerateRequestsPerDayPerProjectPerModel-FreeTier'), $this->cfg('gemini', 8));

        $skip = null;
        $this->assertNull($g->admit($this->cfg('gemini', 8)));
        $skip = $g->lastSkip();
        $this->assertSame('credential', $skip['kind']);
        $this->assertSame(900, $skip['retry_in'], 'waiting 30 s will not bring a daily quota back');
    }

    public function test_a_per_minute_429_is_a_rate_limit_not_a_credential_problem(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, new AiProviderException('slow down', 429, 12, 'GenerateRequestsPerMinutePerProjectPerModel'), $this->cfg('gemini', 8));
        $this->assertNull($g->admit($this->cfg('gemini', 8)));
        $this->assertSame(['rate_limit', 12], [$g->lastSkip()['kind'], $g->lastSkip()['retry_in']]);
    }

    // ---- half-open, recovery ----------------------------------------------------------------------------------------------

    public function test_after_the_cooldown_one_test_request_is_let_through_and_success_closes_the_circuit(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, $this->http(402));
        Carbon::setTestNow(Carbon::now()->addSeconds(901));

        $probe = $g->admit($this->cfg());
        $this->assertNotNull($probe, 'the cooldown is over: a controlled test request');
        $this->assertNotNull($probe->probe);
        $this->assertSame('half_open', $this->state($g));

        $this->assertNull($g->admit($this->cfg()), 'only ONE test request at a time: the others still skip');
        $this->assertSame('probing', $g->lastSkip()['kind']);

        $g->success($probe);
        $this->assertSame('closed', $this->state($g));
        $this->assertNotNull($g->admit($this->cfg()), 'healthy again: requests flow');
    }

    public function test_a_failed_test_request_reopens_the_circuit_with_a_longer_cooldown(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, $this->http(402));                       // cooldown 900
        Carbon::setTestNow(Carbon::now()->addSeconds(901));
        $this->failWith($g, $this->http(402));                       // the test request fails too

        $this->assertSame('open', $this->state($g));
        $this->assertNull($g->admit($this->cfg()));
        $this->assertSame(1800, $g->lastSkip()['retry_in'], 'doubled');

        Carbon::setTestNow(Carbon::now()->addSeconds(1801));
        $this->failWith($g, $this->http(402));                       // and once more: 3600 is the cap
        $this->assertNull($g->admit($this->cfg()));
        $this->assertSame(3600, $g->lastSkip()['retry_in']);
    }

    public function test_a_test_ticket_lost_in_a_crash_does_not_hold_the_circuit_half_open_for_ever(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, $this->http(402));
        Carbon::setTestNow(Carbon::now()->addSeconds(901));
        $lost = $g->admit($this->cfg());                         // the worker holding this ticket now dies: never reported back
        $this->assertNotNull($lost);
        $this->assertNull($g->admit($this->cfg()));

        Carbon::setTestNow(Carbon::now()->addSeconds(121));      // probe_timeout
        $this->assertNotNull($g->admit($this->cfg()), 'a new test request is allowed');
    }

    // ---- 429 and Retry-After -----------------------------------------------------------------------------------------------

    public function test_a_429_waits_for_retry_after_clamped_and_without_it_backs_off_exponentially(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, $this->http(429, 45));
        $this->assertNull($g->admit($this->cfg()));
        $this->assertSame(45, $g->lastSkip()['retry_in'], "the provider's own Retry-After");

        // An absurd Retry-After is clamped (max_retry_after 900).
        $this->cache->flush();
        $this->failWith($g, $this->http(429, 86400));
        $g->admit($this->cfg());
        $this->assertSame(900, $g->lastSkip()['retry_in']);

        // No header: 20 s, then 40, then 80 (each consecutive 429 doubles it).
        $this->cache->flush();
        $seen = [];
        for ($i = 0; $i < 3; $i++) {
            $this->failWith($g, $this->http(429));
            $g->admit($this->cfg());
            $seen[] = $g->lastSkip()['retry_in'];
            Carbon::setTestNow(Carbon::now()->addSeconds($seen[$i] + 1));   // cooldown over; the next test request fails again
        }
        $this->assertSame([20, 40, 80], $seen);
    }

    public function test_a_retry_after_given_as_an_http_date_is_understood(): void
    {
        $this->assertSame(0, ProviderHttpException::retryAfterOf('garbage') ?? 0);
        $this->assertSame(30, ProviderHttpException::retryAfterOf('30'));
        $this->assertNull(ProviderHttpException::retryAfterOf(''));
        $inTwoMinutes = gmdate('D, d M Y H:i:s \G\M\T', time() + 120);
        $this->assertEqualsWithDelta(120, ProviderHttpException::retryAfterOf($inTwoMinutes), 2);
    }

    public function test_a_success_clears_the_run_of_429s(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, $this->http(429));
        Carbon::setTestNow(Carbon::now()->addSeconds(21));
        $probe = $g->admit($this->cfg());
        $g->success($probe);
        $this->failWith($g, $this->http(429));
        $g->admit($this->cfg());
        $this->assertSame(20, $g->lastSkip()['retry_in'], 'back to the first step, not the third');
    }

    // ---- 5xx, connection, timeout: thresholds ----------------------------------------------------------------------------

    public function test_server_trouble_opens_only_at_the_threshold_within_the_window(): void
    {
        $g = new ProviderGovernor();
        for ($i = 1; $i <= 4; $i++) {
            $this->failWith($g, $this->http(503));
            $this->assertSame('closed', $this->state($g), "$i failure(s): not an outage yet");
        }
        $this->failWith($g, new ConnectionException('cURL error 28: Operation timed out'));    // the 5th, of a different kind of server trouble
        $this->assertSame('open', $this->state($g));
        $g->admit($this->cfg());
        $this->assertSame(['server', 30], [$g->lastSkip()['kind'], $g->lastSkip()['retry_in']]);
    }

    public function test_failures_spread_over_more_than_the_window_do_not_open_it(): void
    {
        $g = new ProviderGovernor();
        for ($i = 0; $i < 6; $i++) {
            $this->failWith($g, $this->http(500));
            Carbon::setTestNow(Carbon::now()->addSeconds(20));   // window is 60 s: never 5 inside it
        }
        $this->assertSame('closed', $this->state($g));
    }

    public function test_connection_refused_and_timeouts_count_as_server_trouble(): void
    {
        $g = new ProviderGovernor();
        $this->assertSame('server', $g->classify(new ConnectionException('cURL error 7: Failed to connect'))['kind']);
        $this->assertSame('server', $g->classify(new \RuntimeException('cURL error 28: Operation timed out after 45000 ms'))['kind']);
        $this->assertSame('server', $g->classify($this->http(504))['kind']);
    }

    public function test_the_requests_own_problems_never_touch_the_circuit(): void
    {
        $g = new ProviderGovernor();
        foreach ([400, 404, 422] as $status) {
            for ($i = 0; $i < 10; $i++) {
                $this->failWith($g, $this->http($status));
            }
        }
        $this->assertSame('closed', $this->state($g));
        $this->assertSame('ignore', $g->classify(new \RuntimeException('something odd'))['kind']);
    }

    public function test_a_failure_of_a_request_started_before_the_circuit_opened_does_not_escalate_it(): void
    {
        $g = new ProviderGovernor();
        $inFlight = $g->admit($this->cfg());
        $this->failWith($g, $this->http(402));                        // opens: cooldown 900
        $g->failure($inFlight, $this->http(402));                 // the older request fails too, later
        $g->admit($this->cfg());
        $this->assertSame(900, $g->lastSkip()['retry_in'], 'not doubled');
    }

    public function test_circuits_are_per_credential_so_another_schools_key_is_unaffected(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, $this->http(402), $this->cfg('deepseek', 11));
        $this->assertNull($g->admit($this->cfg('deepseek', 11)));
        $this->assertNotNull($g->admit($this->cfg('deepseek', 99)), 'another key id: its own circuit');
        $this->assertNotNull($g->admit($this->cfg('gemini', 8)), 'another provider');
    }

    // ---- concurrency -----------------------------------------------------------------------------------------------------

    public function test_each_provider_has_its_own_limit_shared_by_every_process(): void
    {
        $workers = [new ProviderGovernor(), new ProviderGovernor(), new ProviderGovernor()];

        $d = [$workers[0]->admit($this->cfg()), $workers[1]->admit($this->cfg())];
        $this->assertNotContains(null, $d, 'deepseek limit is 2');
        $this->assertNull($workers[2]->admit($this->cfg()), 'a third process cannot exceed the limit');
        $this->assertSame('busy', $workers[2]->lastSkip()['kind']);

        // Gemini is independent: its own 3, untouched by deepseek being full.
        $gem = [];
        foreach ($workers as $w) {
            $gem[] = $w->admit($this->cfg('gemini', 8));
        }
        $this->assertNotContains(null, $gem);
        $this->assertNull((new ProviderGovernor())->admit($this->cfg('gemini', 8)), 'gemini is full at 3');

        $workers[0]->success($d[0]);
        $this->assertNotNull($workers[2]->admit($this->cfg()), 'a released slot is reusable at once');
    }

    public function test_slots_come_back_after_success_failure_and_a_neutral_end(): void
    {
        $g = new ProviderGovernor();
        $a = $g->admit($this->cfg());
        $b = $g->admit($this->cfg());
        $g->success($a);
        $g->neutral($b);
        $c = $g->admit($this->cfg());
        $d = $g->admit($this->cfg());
        $this->assertNotNull($c);
        $this->assertNotNull($d);
        $g->failure($c, $this->http(400));
        $g->failure($d, $this->http(400));
        $this->assertSame(0, $g->snapshot()[0]['in_flight']);
    }

    public function test_a_crashed_workers_slot_is_reclaimed_never_leaked(): void
    {
        $g = new ProviderGovernor();
        $store = $this->cache;
        // Two leases that will never be released: one whose owner process no longer exists (this host), one whose time ran out.
        $store->put('ai-gov:conc:deepseek', [
            'dead' => ['pid' => 999999, 'host' => gethostname(), 'at' => $this->ts(), 'expires_at' => $this->ts() + 600],
            'old' => ['pid' => 1, 'host' => 'another-host', 'at' => $this->ts() - 900, 'expires_at' => $this->ts() - 5],
        ], 600);

        $this->assertNotNull($g->admit($this->cfg()), 'the dead owner and the expired lease were reclaimed');
        $this->assertNotNull($g->admit($this->cfg()));
        $this->assertNull($g->admit($this->cfg()), 'and the limit still holds afterwards');
    }

    public function test_a_live_workers_lease_on_another_host_is_not_stolen_before_it_expires(): void
    {
        $g = new ProviderGovernor();
        $this->cache->put('ai-gov:conc:deepseek', [
            'a' => ['pid' => 10, 'host' => 'host-a', 'at' => $this->ts(), 'expires_at' => $this->ts() + 600],
            'b' => ['pid' => 11, 'host' => 'host-b', 'at' => $this->ts(), 'expires_at' => $this->ts() + 600],
        ], 600);

        $this->assertNull($g->admit($this->cfg()), 'owners on other hosts cannot be looked up: only their time can end the lease');
        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        $this->assertNotNull($g->admit($this->cfg()));
    }

    // ---- safety, monitoring, config ---------------------------------------------------------------------------------------

    public function test_on_a_per_process_cache_the_governor_refuses_to_pretend(): void
    {
        $this->config->set('ai_queue.governor.allow_local_store', false);
        $g = new ProviderGovernor();

        $this->assertFalse($g->enabled());
        $a = $g->admit($this->cfg());
        $this->assertTrue($a->passthrough, 'pass-through: nothing is tracked, nothing blocked');
        $g->failure($a, $this->http(402));
        $this->assertNotNull($g->admit($this->cfg()), 'no state was kept');
    }

    public function test_the_health_snapshot_reports_state_without_any_secret(): void
    {
        $g = new ProviderGovernor();
        $this->failWith($g, new ProviderHttpException('The AI provider returned 401: bad key sk-abcdef1234567890abcdef and Bearer abc.def.ghi AIzaSyA1234567890abcdefghij', 401));
        $ok = $g->admit($this->cfg('gemini', 8));
        $g->success($ok);
        $held = $g->admit($this->cfg('gemini', 8));

        $json = json_encode($g->snapshot());
        $this->assertStringNotContainsString('sk-abcdef', $json);
        $this->assertStringNotContainsString('AIzaSy', $json);
        $this->assertStringNotContainsString('Bearer abc', $json);
        $this->assertStringNotContainsString('dummy', $json, 'the api key');

        $byProvider = array_column($g->snapshot(), null, 'provider');
        $ds = $byProvider['deepseek']['circuits'][0];
        $this->assertSame(['open', 401, 'credential', 1], [$ds['state'], $ds['last_failure_http'], $ds['last_failure_kind'], $ds['recent_failures']]);
        $this->assertNotNull($ds['cooldown_expires_at']);
        $this->assertSame(900, $ds['retry_in_seconds']);
        $this->assertSame(2, $byProvider['deepseek']['concurrency_limit']);
        $this->assertSame([1, 3], [$byProvider['gemini']['in_flight'], $byProvider['gemini']['concurrency_limit']]);
        $this->assertNotNull($byProvider['gemini']['circuits'][0]['last_success_at']);
        $g->success($held);
    }

    public function test_the_defaults_are_consistent_with_the_rest_of_the_queue_settings(): void
    {
        $s = (new ProviderGovernor())->settings('deepseek');
        $this->assertGreaterThan((int) config('claude.timeout_seconds') + 30, $s['lease_seconds'], 'a slot lease outlives the longest provider call');
        $this->assertGreaterThan($s['probe_timeout'] ?? 0, $s['lease_seconds']);
        $this->assertGreaterThan(0, $s['credential']['cooldown']);
        $this->assertLessThanOrEqual($s['credential']['cap'], $s['credential']['cooldown'] * 4);
    }

    // ---- the fallback chain with the governor --------------------------------------------------------------------------------

    private function client(callable $chat, string $name): ModelClient
    {
        return new class($chat, $name) implements ModelClient {
            public int $calls = 0;

            public function __construct(private $chat, private string $name)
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
                return $this->name;
            }

            public function chat(array $messages, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null, bool $expectJson = false, ?int $timeout = null): ?string
            {
                $this->calls++;

                return ($this->chat)();
            }

            public function stream(array $messages, callable $onDelta, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null): ?string
            {
                return $this->chat($messages);
            }

            public function json(array $messages, ?string $model = null, int $maxTokens = 900, float $temperature = 0.0): ?array
            {
                return null;
            }
        };
    }

    public function test_deepseek_402_then_every_later_request_goes_straight_to_gemini_and_deepseek_recovers_by_itself(): void
    {
        $deepseekHealthy = false;
        $deepseek = $this->client(function () use (&$deepseekHealthy) {
            if (! $deepseekHealthy) {
                throw new ProviderHttpException('The AI provider returned 402: {"error":{"message":"Insufficient Balance"}}', 402);
            }

            return 'from-deepseek';
        }, 'deepseek');
        $gemini = $this->client(fn () => 'from-gemini', 'gemini');
        $chain = fn () => new FallbackChainModelClient(
            [['config' => $this->cfg('deepseek', 11), 'client' => $deepseek], ['config' => $this->cfg('gemini', 8), 'client' => $gemini]],
            'content_generation', null, 1, null, new ProviderGovernor()
        );
        $ask = fn () => $chain()->chat([['role' => 'user', 'content' => 'hi']]);

        $this->assertSame('from-gemini', $ask(), 'the 402 is answered by Gemini, as before');
        $this->assertSame(1, $deepseek->calls);

        $this->assertSame('from-gemini', $ask());
        $this->assertSame('from-gemini', $ask());
        $this->assertSame(1, $deepseek->calls, 'DeepSeek is NOT called again while its circuit is open');
        $this->assertSame(3, $gemini->calls);

        // The account is topped up; after the cooldown the next request is the controlled test.
        $deepseekHealthy = true;
        Carbon::setTestNow(Carbon::now()->addSeconds(901));
        $this->assertSame('from-deepseek', $ask(), 'recovered: DeepSeek is the primary again');
        $this->assertSame('from-deepseek', $ask());
        $this->assertSame(3, $deepseek->calls);
    }

    public function test_when_every_provider_is_paused_the_error_says_so_and_no_provider_is_called(): void
    {
        $deepseek = $this->client(fn () => throw new ProviderHttpException('The AI provider returned 402: Insufficient Balance', 402), 'deepseek');
        $gemini = $this->client(fn () => throw new AiProviderException('quota', 429, 40, 'GenerateRequestsPerMinutePerProjectPerModel'), 'gemini');
        $chain = fn () => new FallbackChainModelClient(
            [['config' => $this->cfg('deepseek', 11), 'client' => $deepseek], ['config' => $this->cfg('gemini', 8), 'client' => $gemini]],
            'content_generation', null, 1, null, new ProviderGovernor()
        );

        try {
            $chain()->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('both providers failed');
        } catch (AiProviderException $e) {
            $this->assertSame(429, $e->status, 'the first call reports the last provider, as it always did');
        }

        try {
            $chain()->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('both are paused');
        } catch (ProviderUnavailableException $e) {
            $this->assertSame(['deepseek', 'gemini'], array_column($e->skips, 'provider'));
            $this->assertSame(40, $e->retryAfterSeconds(), 'the soonest recovery');
            $this->assertStringContainsString('temporarily paused', $e->getMessage());
        }

        $this->assertSame([1, 1], [$deepseek->calls, $gemini->calls], 'nobody was called the second time');

        // The job layer reads it as temporary and waits as long as the pause says.
        $message = $e->getMessage();
        $this->assertSame(FailureClassifier::TRANSIENT, FailureClassifier::classify(500, 'The revision notes could not be written: ' . $message));
        $this->assertSame(40, FailureClassifier::retryAfterSeconds($message));
    }

    public function test_a_failure_while_the_other_provider_is_only_being_tested_is_a_temporary_pause_not_a_permanent_looking_error(): void
    {
        $deepseek = $this->client(fn () => throw new ProviderHttpException('The AI provider returned 402: Insufficient Balance', 402), 'deepseek');
        $gemini = $this->client(fn () => 'from-gemini', 'gemini');
        $g = new ProviderGovernor();
        $chain = fn () => new FallbackChainModelClient(
            [['config' => $this->cfg('deepseek', 11), 'client' => $deepseek], ['config' => $this->cfg('gemini', 8), 'client' => $gemini]],
            'content_generation', null, 1, null, new ProviderGovernor()
        );

        // Gemini's circuit is half-open and another worker holds its only test ticket.
        $this->failWith($g, $this->http(503), $this->cfg('gemini', 8));
        for ($i = 0; $i < 4; $i++) {
            $this->failWith($g, $this->http(503), $this->cfg('gemini', 8));
        }
        Carbon::setTestNow(Carbon::now()->addSeconds(31));
        $this->assertNotNull($g->admit($this->cfg('gemini', 8)), 'the other worker is testing Gemini');

        try {
            $chain()->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('DeepSeek failed and Gemini was busy');
        } catch (ProviderUnavailableException $e) {
            $this->assertStringContainsString('temporarily paused', $e->getMessage());
            $this->assertInstanceOf(ProviderHttpException::class, $e->getPrevious(), 'the DeepSeek 402 is not lost');
            $this->assertSame(402, $e->getPrevious()->status);
            $this->assertSame(FailureClassifier::TRANSIENT, FailureClassifier::classify(500, $e->getMessage()), 'a job retries instead of failing for good');
        }
    }

    public function test_a_chain_without_a_governor_behaves_exactly_as_before(): void
    {
        $deepseek = $this->client(fn () => throw new ProviderHttpException('The AI provider returned 402: Insufficient Balance', 402), 'deepseek');
        $gemini = $this->client(fn () => 'from-gemini', 'gemini');
        $chain = fn () => new FallbackChainModelClient(
            [['config' => $this->cfg('deepseek', 11), 'client' => $deepseek], ['config' => $this->cfg('gemini', 8), 'client' => $gemini]],
            'content_generation'
        );

        $this->assertSame('from-gemini', $chain()->chat([['role' => 'user', 'content' => 'hi']]));
        $this->assertSame('from-gemini', $chain()->chat([['role' => 'user', 'content' => 'hi']]));
        $this->assertSame(2, $deepseek->calls, 'no governor: DeepSeek is asked every time, as before');
    }

    public function test_a_400_still_does_not_fall_back_and_does_not_open_a_circuit(): void
    {
        $deepseek = $this->client(fn () => throw new ProviderHttpException('The AI provider returned 400: bad request', 400), 'deepseek');
        $gemini = $this->client(fn () => 'from-gemini', 'gemini');
        $g = new ProviderGovernor();
        $chain = new FallbackChainModelClient(
            [['config' => $this->cfg('deepseek', 11), 'client' => $deepseek], ['config' => $this->cfg('gemini', 8), 'client' => $gemini]],
            'content_generation', null, 1, null, $g
        );

        $this->expectException(ProviderHttpException::class);
        try {
            $chain->chat([['role' => 'user', 'content' => 'hi']]);
        } finally {
            $this->assertSame(0, $gemini->calls);
            $this->assertSame('closed', $this->state($g));
        }
    }
}
