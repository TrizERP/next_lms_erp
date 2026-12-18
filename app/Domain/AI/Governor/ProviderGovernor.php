<?php

namespace App\Domain\AI\Governor;

use App\Domain\AI\Configuration\AiConfigurationException;
use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Support\AiProviderException;
use App\Domain\AI\Support\ProviderHttpException;
use App\Services\Queue\JobHeartbeat;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The AI provider governor: a circuit breaker and a shared concurrency limit in front of every provider request.
 *
 * Everything it knows lives in the CACHE under cache locks (see config/ai_queue.php `governor` for the policy, the cache requirement and
 * the meaning of every setting), so all web and worker processes share one view and nothing depends on PHP memory.
 *
 *   admit()    before a request: refuses when the circuit is open (or its recovery test is already running) or when the provider is at
 *              its concurrency limit; otherwise hands out an Admission (a slot, and a test ticket when half-open).
 *   success() / failure($e) / neutral()   after it: always exactly one, and it gives the slot back. failure() decides from the KIND of
 *              error whether and for how long the circuit opens: credential/billing (401, 402, 403, spent quota), rate limit (429 and
 *              its Retry-After) and server trouble (5xx, connection, timeout) have different policies.
 *
 * It never throws into a generation: if the cache cannot be locked in time it lets the request through (and says so in the log).
 */
final class ProviderGovernor
{
    private const INDEX = 'ai-gov:index';
    private const SUCCESS_WRITE_EVERY = 5;

    private static bool $warned = false;

    /** @var array{provider:string, kind:string, retry_in:int, reason:string}|null */
    private ?array $lastSkip = null;

    /** @return array{provider:string, kind:string, retry_in:int, reason:string}|null why the last admit() said no */
    public function lastSkip(): ?array
    {
        return $this->lastSkip;
    }

    // ---------------------------------------------------------------------
    // Admission
    // ---------------------------------------------------------------------

    public function admit(ResolvedAiConfiguration $config, bool $isLast = true): ?Admission
    {
        $this->lastSkip = null;
        $provider = $config->provider;
        $circuit = $this->circuitKey($config);

        if (! $this->enabled()) {
            return new Admission($provider, $circuit, null, null, true);
        }

        $probe = null;

        // 1. The circuit. A closed one needs no lock: a plain read.
        if ($this->readCircuit($circuit)['state'] !== 'closed') {
            [$ok, $verdict] = $this->mutateCircuit($circuit, function (array $rec) use ($provider) {
                $now = $this->now();
                $settings = $this->settings($provider)['half_open'];

                if ($rec['state'] === 'open') {
                    if ($now < (int) $rec['open_until']) {
                        return [$rec, ['deny', $this->skip($provider, (string) $rec['kind'], (int) $rec['open_until'] - $now)]];
                    }

                    // The cooldown is over: test the provider, carefully.
                    $rec['state'] = 'half_open';
                    $rec['probes'] = [];
                    $rec['probe_successes'] = 0;
                }

                if ($rec['state'] === 'half_open') {
                    foreach ($rec['probes'] as $id => $startedAt) {
                        // A test ticket whose request vanished (a crash) must not hold the circuit half-open for ever.
                        if ($now - (int) $startedAt > (int) $settings['probe_timeout']) {
                            unset($rec['probes'][$id]);
                        }
                    }

                    if (count($rec['probes']) < max(1, (int) $settings['max_probes'])) {
                        $id = bin2hex(random_bytes(6));
                        $rec['probes'][$id] = $now;

                        return [$rec, ['probe', $id]];
                    }

                    return [$rec, ['deny', $this->skip($provider, 'probing', 10)]];
                }

                return [$rec, ['ok', null]];
            });

            if ($ok && $verdict[0] === 'deny') {
                $this->lastSkip = $verdict[1];

                return null;
            }

            $probe = $ok && $verdict[0] === 'probe' ? $verdict[1] : null;
        }

        // 2. A concurrency slot, shared by every process.
        $lease = $this->acquireSlot($provider, $isLast);

        if ($lease === null) {
            if ($probe !== null) {
                $this->dropProbe($circuit, $probe);
            }

            $this->lastSkip = $this->skip($provider, 'busy', 5);

            return null;
        }

        return new Admission($provider, $circuit, $lease === 'unlimited' ? null : $lease, $probe);
    }

    public function success(Admission $admission): void
    {
        if ($admission->passthrough) {
            return;
        }

        $this->releaseSlot($admission);
        $now = $this->now();
        $rec = $this->readCircuit($admission->circuit);

        // The common case, a healthy circuit that has just been written: no lock, no write.
        if ($admission->probe === null && $rec['state'] === 'closed' && (int) $rec['consecutive_429'] === 0
            && $rec['last_success_at'] !== null && $now - (int) $rec['last_success_at'] < self::SUCCESS_WRITE_EVERY) {
            return;
        }

        $this->mutateCircuit($admission->circuit, function (array $rec) use ($admission, $now) {
            $rec['last_success_at'] = $now;
            $rec['consecutive_429'] = 0;

            if ($admission->probe !== null) {
                unset($rec['probes'][$admission->probe]);
            }

            if ($rec['state'] === 'half_open' && $admission->probe !== null) {
                $rec['probe_successes'] = (int) $rec['probe_successes'] + 1;

                if ($rec['probe_successes'] >= max(1, (int) $this->settings($admission->provider)['half_open']['probes_to_close'])) {
                    $rec = array_replace($rec, ['state' => 'closed', 'open_until' => 0, 'open_count' => 0, 'probes' => [], 'probe_successes' => 0, 'kind' => null, 'reason' => null, 'failures' => []]);
                    Log::info('AI provider circuit closed: the provider answered its test request', ['circuit' => $admission->circuit]);
                }
            }

            return [$rec, null];
        });
        $this->remember($admission->circuit);
    }

    public function failure(Admission $admission, Throwable $e): void
    {
        if ($admission->passthrough) {
            return;
        }

        $this->releaseSlot($admission);
        $info = $this->classify($e);
        $now = $this->now();
        $settings = $this->settings($admission->provider);

        $this->mutateCircuit($admission->circuit, function (array $rec) use ($admission, $info, $now, $settings) {
            $rec['last_failure_at'] = $now;
            $rec['last_failure_kind'] = $info['kind'];
            $rec['last_failure_http'] = $info['http'];
            $rec['last_failure_reason'] = $info['reason'];
            $rec['failures'][] = ['at' => $now, 'kind' => $info['kind'], 'http' => $info['http']];
            $rec['failures'] = array_slice($rec['failures'], -20);

            if ($admission->probe !== null) {
                unset($rec['probes'][$admission->probe]);
            }

            // The request's own problem (a 400, a missing model, an empty answer) says nothing about the provider's health.
            if ($info['kind'] === 'ignore') {
                return [$rec, null];
            }

            $wasHalfOpen = $rec['state'] === 'half_open';
            $count = (int) $rec['open_count'];

            if ($info['kind'] === 'credential') {
                $cool = min((int) $settings['credential']['cap'], (int) $settings['credential']['cooldown'] * (2 ** $count));
            } elseif ($info['kind'] === 'rate_limit') {
                $s = $settings['rate_limit'];
                $rec['consecutive_429'] = (int) $rec['consecutive_429'] + 1;
                $cool = $info['retry_after'] !== null
                    ? min((int) $s['max_retry_after'], max(1, (int) $info['retry_after']))
                    : min((int) $s['cap'], (int) $s['cooldown'] * (2 ** ((int) $rec['consecutive_429'] - 1)));
                // A little extra, random, so the workers that were all told the same time do not all come back at that second.
                $cool += (int) round($cool * max(0.0, (float) $s['jitter']) * (mt_rand() / mt_getrandmax()));
            } else {
                $s = $settings['server'];
                $recent = count(array_filter($rec['failures'], fn ($f) => $f['kind'] === 'server' && $now - (int) $f['at'] <= (int) $s['window']));

                if (! $wasHalfOpen && $recent < max(1, (int) $s['threshold'])) {
                    return [$rec, null];   // one blip, or a few, is not an outage
                }

                $cool = min((int) $s['cap'], (int) $s['cooldown'] * (2 ** $count));
            }

            $until = $now + max(1, $cool);

            if ($rec['state'] === 'open' && (int) $rec['open_until'] > $now) {
                // Already open (this request began before it opened): never lengthen or escalate for it, except to honour a longer Retry-After.
                if ($info['kind'] === 'rate_limit') {
                    $rec['open_until'] = max((int) $rec['open_until'], $until);
                }
            } else {
                $rec = array_replace($rec, ['state' => 'open', 'opened_at' => $now, 'open_until' => $until, 'open_count' => $count + 1, 'probes' => [], 'probe_successes' => 0]);
                Log::warning('AI provider circuit opened', ['circuit' => $admission->circuit, 'kind' => $info['kind'], 'http' => $info['http'], 'cooldown_seconds' => $until - $now]);
            }

            $rec['kind'] = $info['kind'];
            $rec['reason'] = $info['reason'];

            return [$rec, null];
        });
        $this->remember($admission->circuit);
    }

    /** The request ended without telling anything about the provider's health (an empty answer): just give the slot back. */
    public function neutral(Admission $admission): void
    {
        if ($admission->passthrough) {
            return;
        }

        $this->releaseSlot($admission);

        if ($admission->probe !== null) {
            $this->dropProbe($admission->circuit, $admission->probe);
        }
    }

    // ---------------------------------------------------------------------
    // Monitoring
    // ---------------------------------------------------------------------

    /**
     * What an operator wants to see, per provider: limit, requests in flight, and each circuit. No key, no credential, no request body.
     *
     * @return array<int, array<string,mixed>>
     */
    public function snapshot(): array
    {
        $now = $this->now();
        $index = $this->enabled() ? (array) $this->store()->get(self::INDEX, []) : [];
        $providers = array_values(array_unique(array_merge(
            array_diff(array_keys((array) config('ai_queue.governor.providers', [])), ['default']),
            array_map(fn (string $ck) => explode('#', $ck)[0], array_keys($index))
        )));
        $out = [];

        foreach ($providers as $provider) {
            $settings = $this->settings($provider);
            $leases = $this->enabled() ? (array) $this->store()->get($this->concKey($provider), []) : [];
            $live = array_filter($leases, fn ($l) => (int) $l['expires_at'] > $now);
            $circuits = [];

            foreach (array_keys($index) as $ck) {
                if (! str_starts_with($ck, $provider . '#')) {
                    continue;
                }

                $rec = $this->readCircuit($ck);
                $open = $rec['state'] === 'open';
                $circuits[] = [
                    'circuit' => $ck,
                    'state' => $open && $now >= (int) $rec['open_until'] ? 'half_open' : $rec['state'],
                    'recent_failures' => count(array_filter($rec['failures'], fn ($f) => $now - (int) $f['at'] <= 300)),
                    'last_failure_kind' => $rec['last_failure_kind'],
                    'last_failure_http' => $rec['last_failure_http'],
                    'last_failure_reason' => $rec['last_failure_reason'],
                    'last_failure_at' => $this->iso($rec['last_failure_at']),
                    'last_success_at' => $this->iso($rec['last_success_at']),
                    'cooldown_expires_at' => $open ? $this->iso($rec['open_until']) : null,
                    'retry_in_seconds' => $open ? max(0, (int) $rec['open_until'] - $now) : null,
                    'open_count' => (int) $rec['open_count'],
                ];
            }

            $out[] = [
                'provider' => $provider,
                'concurrency_limit' => (int) $settings['concurrency'],
                'in_flight' => count($live),
                'circuits' => $circuits,
            ];
        }

        return $out;
    }

    /**
     * Read-only runtime health for one provider key circuit, with no lock taken.
     *
     * @return array{state:string, kind:?string, last_failure_kind:?string, last_failure_http:?int, last_failure_reason:?string, active_failure:bool}|null
     */
    public function circuitStatus(string $provider, int|string|null $keyId): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $rec = $this->readCircuit($provider . '#' . ($keyId ?? 'env'));

        if ($rec['state'] === 'closed' && $rec['last_failure_at'] === null) {
            return null;
        }

        $now = $this->now();
        $state = $rec['state'] === 'open' && $now >= (int) $rec['open_until'] ? 'half_open' : (string) $rec['state'];
        $activeCredentialFailure = $rec['last_failure_kind'] === 'credential'
            && ($rec['last_success_at'] === null || (int) $rec['last_failure_at'] >= (int) $rec['last_success_at']);

        return [
            'state' => $state,
            'kind' => $rec['kind'],
            'last_failure_kind' => $rec['last_failure_kind'],
            'last_failure_http' => $rec['last_failure_http'],
            'last_failure_reason' => $rec['last_failure_reason'],
            'active_failure' => $activeCredentialFailure,
        ];
    }

    // ---------------------------------------------------------------------
    // Error classification
    // ---------------------------------------------------------------------

    /**
     * kind: credential (401/402/403, spent quota or billing), rate_limit (429), server (5xx, connection, timeout) or ignore.
     *
     * @return array{kind:string, http:?int, retry_after:?int, reason:string}
     */
    public function classify(Throwable $e): array
    {
        $http = null;
        $retryAfter = null;
        $message = $e->getMessage();

        if ($e instanceof AiProviderException) {
            $http = $e->status;
            $retryAfter = $e->retryAfter;

            // A 429 that is a spent DAILY/billing quota will not clear by waiting a little: it is a credential-grade problem.
            if ($http === 429 && $e->quotaMetric !== null && ! str_contains($e->quotaMetric, 'PerMinute')) {
                return ['kind' => 'credential', 'http' => $http, 'retry_after' => null, 'reason' => $this->clean('quota or billing limit used up (' . $e->quotaMetric . ')')];
            }
        } elseif ($e instanceof ProviderHttpException) {
            $http = $e->status;
            $retryAfter = $e->retryAfter;
        } elseif (preg_match('/returned (\d{3})|HTTP (\d{3})/', $message, $m) === 1) {
            $http = (int) ($m[1] !== '' ? $m[1] : $m[2]);
        }

        $kind = 'ignore';

        if ($http !== null) {
            $kind = match (true) {
                in_array($http, [401, 402, 403], true) => 'credential',
                $http === 400 && preg_match('/API_KEY_INVALID|API_KEY_EXPIRED|api key expired/i', $message) === 1 => 'credential',
                $http === 429 => 'rate_limit',
                $http >= 500 || $http === 408 => 'server',
                default => 'ignore',
            };
        } elseif ($e instanceof ConnectionException || preg_match('/timed? ?out|timeout|cURL error|connection (refused|reset)|could not resolve/i', $message) === 1) {
            $kind = 'server';
        } elseif ($e instanceof AiConfigurationException) {
            $kind = 'ignore';
        }

        return ['kind' => $kind, 'http' => $http, 'retry_after' => $retryAfter, 'reason' => $this->clean($message)];
    }

    // ---------------------------------------------------------------------
    // Settings, store and keys
    // ---------------------------------------------------------------------

    /** @return array<string,mixed> the provider's settings: `default` overridden by the provider's own block. */
    public function settings(string $provider): array
    {
        $all = (array) config('ai_queue.governor.providers', []);

        return array_replace_recursive((array) ($all['default'] ?? []), (array) ($all[$provider] ?? []));
    }

    /** One circuit per provider AND credential: another school's key (another key id) has its own. */
    public function circuitKey(ResolvedAiConfiguration $config): string
    {
        return $config->provider . '#' . ($config->keyId ?? 'env');
    }

    public function enabled(): bool
    {
        if (! (bool) config('ai_queue.governor.enabled', true)) {
            return false;
        }

        $inner = $this->store()->getStore();

        if (! $inner instanceof LockProvider
            || (($inner instanceof ArrayStore || $inner instanceof NullStore) && ! (bool) config('ai_queue.governor.allow_local_store', false))) {
            if (! self::$warned) {
                self::$warned = true;
                Log::warning('AI provider governor is OFF: the cache store is per-process or has no atomic locks. Use a shared store (database, redis, memcached; file on a single host) via AI_GOVERNOR_CACHE_STORE.', ['store' => $inner::class]);
            }

            return false;
        }

        return true;
    }

    public function store(): Repository
    {
        $name = config('ai_queue.governor.cache_store');

        return Cache::store($name !== null && $name !== '' ? (string) $name : null);
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    // ---------------------------------------------------------------------
    // Circuit storage
    // ---------------------------------------------------------------------

    private function circuitCacheKey(string $circuit): string
    {
        return 'ai-gov:circuit:' . $circuit;
    }

    /** @return array<string,mixed> */
    private function readCircuit(string $circuit): array
    {
        try {
            $rec = $this->store()->get($this->circuitCacheKey($circuit));
        } catch (Throwable) {
            $rec = null;
        }

        return is_array($rec) ? array_replace($this->blank(), $rec) : $this->blank();
    }

    /** @return array<string,mixed> */
    private function blank(): array
    {
        return [
            'state' => 'closed', 'opened_at' => null, 'open_until' => 0, 'open_count' => 0, 'kind' => null, 'reason' => null,
            'consecutive_429' => 0, 'failures' => [], 'probes' => [], 'probe_successes' => 0,
            'last_success_at' => null, 'last_failure_at' => null, 'last_failure_kind' => null, 'last_failure_http' => null, 'last_failure_reason' => null,
        ];
    }

    /**
     * Read-modify-write one circuit under its lock. $fn(record) returns [new record, result].
     *
     * @return array{0:bool, 1:mixed} [ran, result]; ran is false when the lock could not be taken in time (the caller then fails OPEN)
     */
    private function mutateCircuit(string $circuit, callable $fn): array
    {
        [$ran, $result] = $this->locked('circuit:' . $circuit, function () use ($circuit, $fn) {
            [$rec, $result] = $fn($this->readCircuit($circuit));
            $this->store()->put($this->circuitCacheKey($circuit), $rec, 86400);

            return $result;
        });

        return [$ran, $result];
    }

    private function dropProbe(string $circuit, string $probe): void
    {
        $this->mutateCircuit($circuit, function (array $rec) use ($probe) {
            unset($rec['probes'][$probe]);

            return [$rec, null];
        });
    }

    private function remember(string $circuit): void
    {
        try {
            $known = (array) $this->store()->get(self::INDEX, []);

            if (isset($known[$circuit])) {
                return;
            }

            $this->locked('index', function () use ($circuit) {
                $index = (array) $this->store()->get(self::INDEX, []);
                $index[$circuit] = true;
                $this->store()->put(self::INDEX, $index, 86400 * 30);
            });
        } catch (Throwable) {
        }
    }

    // ---------------------------------------------------------------------
    // Concurrency slots
    // ---------------------------------------------------------------------

    private function concKey(string $provider): string
    {
        return 'ai-gov:conc:' . $provider;
    }

    private function acquireSlot(string $provider, bool $isLast): ?string
    {
        $settings = $this->settings($provider);

        if ((int) $settings['concurrency'] <= 0) {
            return 'unlimited';
        }

        $deadline = microtime(true) + ($isLast ? (int) $settings['slot_wait_last_seconds'] : (int) $settings['slot_wait_seconds']);

        do {
            [$ran, $lease, $why] = $this->locked('conc:' . $provider, fn () => $this->tryTakeSlot($provider, $settings));

            if (! $ran && $why === 'failure') {
                // The cache itself is broken: do not wedge a generation on the governor. (Contention is NOT this: it just waits its turn.)
                return 'unlimited';
            }

            if ($lease !== null) {
                return $lease;
            }

            if (microtime(true) >= $deadline) {
                return null;
            }

            usleep(random_int(150_000, 400_000));   // jittered, so waiting workers do not poll in step
        } while (true);
    }

    /** @param array<string,mixed> $settings */
    private function tryTakeSlot(string $provider, array $settings): ?string
    {
        $now = $this->now();
        $leases = (array) $this->store()->get($this->concKey($provider), []);
        $limit = (int) $settings['concurrency'];
        $before = count($leases);

        // 1. Leases whose time is up.
        foreach ($leases as $id => $lease) {
            if ((int) $lease['expires_at'] <= $now) {
                unset($leases[$id]);
            }
        }

        // 2. Still full? Then also free leases whose owner process is gone (a crashed worker), without waiting for the time to be up.
        if (count($leases) >= $limit) {
            $heartbeat = new JobHeartbeat();

            foreach ($leases as $id => $lease) {
                if ($heartbeat->ownerAlive($lease) === false) {
                    unset($leases[$id]);
                }
            }
        }

        $taken = null;

        if (count($leases) < $limit) {
            $taken = bin2hex(random_bytes(8));
            $leases[$taken] = ['pid' => getmypid(), 'host' => gethostname(), 'at' => $now, 'expires_at' => $now + max(30, (int) $settings['lease_seconds'])];
        }

        if ($taken !== null || count($leases) !== $before) {
            $this->store()->put($this->concKey($provider), $leases, 86400);
        }

        return $taken;
    }

    private function releaseSlot(Admission $admission): void
    {
        if ($admission->lease === null) {
            return;
        }

        $this->locked('conc:' . $admission->provider, function () use ($admission) {
            $leases = (array) $this->store()->get($this->concKey($admission->provider), []);

            if (isset($leases[$admission->lease])) {
                unset($leases[$admission->lease]);
                $this->store()->put($this->concKey($admission->provider), $leases, 86400);
            }
        }, 15);
        // If even that lock could not be taken, the lease simply expires: slots cannot leak for ever.
    }

    // ---------------------------------------------------------------------

    /**
     * Run $fn under the named cache lock.
     *
     * The lock is taken by a short jittered spin (not the framework's fixed 250 ms sleep): many workers contend for the same few locks
     * and a long fixed sleep starves them. `why` says what happened when it did not run: 'timeout' (contention, the caller may try
     * again) or 'failure' (the cache itself is broken: the caller must not wedge on it).
     *
     * @return array{0:bool, 1:mixed, 2:?string} [ran, result, why]
     */
    private function locked(string $name, callable $fn, ?int $waitSeconds = null): array
    {
        $wait = $waitSeconds ?? max(1, (int) config('ai_queue.governor.lock_wait_seconds', 3));

        try {
            $lock = $this->store()->lock('ai-gov:lock:' . $name, 10);
            $deadline = microtime(true) + $wait;

            while (! $lock->get()) {
                if (microtime(true) >= $deadline) {
                    return [false, null, 'timeout'];
                }

                usleep(random_int(15_000, 70_000));
            }
        } catch (Throwable $e) {
            Log::warning('AI provider governor: cache lock failed', ['error' => mb_substr($e->getMessage(), 0, 120)]);

            return [false, null, 'failure'];
        }

        try {
            return [true, $fn(), null];
        } finally {
            $lock->release();
        }
    }

    /** @return array{provider:string, kind:string, retry_in:int, reason:string} */
    private function skip(string $provider, string $kind, int $retryIn): array
    {
        return [
            'provider' => $provider,
            'kind' => $kind,
            'retry_in' => max(1, $retryIn),
            'reason' => match ($kind) {
                'credential' => 'credentials or credit need attention',
                'rate_limit' => 'rate limited',
                'server' => 'service unstable',
                'probing' => 'recovery test in progress',
                'busy' => 'at its concurrency limit',
                default => 'paused',
            },
        ];
    }

    private function iso(mixed $timestamp): ?string
    {
        return $timestamp === null ? null : date('c', (int) $timestamp);
    }

    /** A short reason with anything that looks like a key or token removed; this text reaches logs and the health report. */
    private function clean(string $text): string
    {
        return \App\Services\Queue\ErrorSummary::clean($text, 160);
    }
}
