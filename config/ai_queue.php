<?php

/*
|--------------------------------------------------------------------------
| AI generation queue reliability (Phase 2)
|--------------------------------------------------------------------------
|
| One block per pool (config/queue.php connections ai_docs / ai_decks). Every value can be set in .env.
|
| max_attempts       How many times a job may run. Only TRANSIENT failures (provider busy, rate limited, 5xx, timeout, connection)
|                    are retried; a permanent one (validation, bad key, no balance, missing chapter) never is, so a model is
|                    not asked again for an answer it cannot give. A crashed or abandoned run counts as an attempt too.
|                    Study documents are safe to run again (a stored document is found first and the PDF is stored once, by
|                    content hash). A presentation draft is NOT (a half-written run folder), so it keeps 1 and a lost draft is
|                    failed with a clear reason instead.
| backoff_*          Exponential: base x 2^(attempt-1), capped, with +/- jitter so retries of many jobs do not arrive together.
| heartbeat_stale    Seconds without a sign of life before a RESERVED job may be judged abandoned. It MUST be longer than the
|                    longest single model call (config claude.timeout_seconds, 600), because a job cannot beat while it waits on
|                    one. On the machine that runs the worker the owner process is also checked, so a slow but live generation
|                    is never judged abandoned however long it takes.
| lock_ttl           How long the ShouldBeUnique lock lasts. The lock is taken when the job is DISPATCHED, not when it starts, so it
|                    must outlive the longest wait in the queue plus the longest run, or a second copy could be queued while
|                    the first is still waiting. A normal finish or failure releases it at once; a crash is released by
|                    `php artisan ai:queue-recover`, so the long TTL is only a last-resort ceiling.
*/
return [
    'docs' => [
        'max_attempts' => (int) env('AI_DOCS_MAX_ATTEMPTS', 3),
        'backoff_base_seconds' => (int) env('AI_DOCS_BACKOFF_BASE', 60),
        'backoff_cap_seconds' => (int) env('AI_DOCS_BACKOFF_CAP', 900),
        'backoff_jitter' => (float) env('AI_DOCS_BACKOFF_JITTER', 0.2),
        'heartbeat_stale_seconds' => (int) env('AI_DOCS_HEARTBEAT_STALE', 900),
        'lock_ttl_seconds' => (int) env('AI_DOCS_LOCK_TTL', 21600),
    ],

    'decks' => [
        'max_attempts' => (int) env('AI_DECKS_MAX_ATTEMPTS', 1),
        'backoff_base_seconds' => (int) env('AI_DECKS_BACKOFF_BASE', 120),
        'backoff_cap_seconds' => (int) env('AI_DECKS_BACKOFF_CAP', 1800),
        'backoff_jitter' => (float) env('AI_DECKS_BACKOFF_JITTER', 0.2),
        'heartbeat_stale_seconds' => (int) env('AI_DECKS_HEARTBEAT_STALE', 1800),
        'lock_ttl_seconds' => (int) env('AI_DECKS_LOCK_TTL', 21600),
    ],

    'heartbeat' => [
        // A beat closer than this to the last one is not written again (one cache write per few seconds, not per model call).
        'min_interval_seconds' => (int) env('AI_HEARTBEAT_MIN_INTERVAL', 5),
        // How long a heartbeat record is kept. Judging uses the beat time inside it, so this only bounds stale records.
        'ttl_seconds' => (int) env('AI_HEARTBEAT_TTL', 21600),
    ],

    'recovery' => [
        'enabled' => (bool) env('AI_QUEUE_RECOVERY', true),
        'max_per_sweep' => (int) env('AI_QUEUE_RECOVERY_MAX', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI provider governor (Phase 3): circuit breaker + shared concurrency limits
    |--------------------------------------------------------------------------
    |
    | Sits between the fallback chain and each provider (App\Domain\AI\Governor\ProviderGovernor). Its state lives in the CACHE, so every
    | web and worker process sees the same circuits and the same in-flight count; nothing is kept in PHP memory.
    |
    | CACHE REQUIREMENT. The state is updated under cache locks, so the store must give atomic locks that all processes share:
    |   - database, redis, memcached        shared by every host: correct everywhere.
    |   - file                              atomic (flock) but ONLY on one host. Correct when web and workers run on the same machine.
    |   - array, null                       per process: the governor refuses to run on them (pass-through, one warning in the log).
    | `cache_store` names a dedicated store from config/cache.php for it; null uses the default store.
    |
    | CIRCUIT BREAKER, one circuit per provider + credential (so one school's exhausted DeepSeek key does not stop another school's):
    |   CLOSED     requests flow.
    |   OPEN       requests skip the provider (the chain goes straight to the next one) until the cooldown ends.
    |   HALF_OPEN  after the cooldown, `max_probes` real requests are let through to test it; `probes_to_close` successes close the
    |              circuit, one failure re-opens it with a longer cooldown. Nothing is ever disabled for good.
    | What opens it, and for how long, depends on WHY it failed:
    |   credential   401 / 403 / 402 (no balance), or a spent quota/billing limit: opens at once; cooldown `cooldown`, doubling on every
    |                failed test up to `cap` (retrying in a loop cannot fix an account).
    |   rate_limit   429: opens at once for the provider's Retry-After (clamped to `max_retry_after`), else `cooldown` doubling per
    |                consecutive 429 up to `cap`; plus up to `jitter` extra so workers do not come back together.
    |   server       5xx, connection failure, timeout: opens after `threshold` failures within `window` seconds; cooldown `cooldown`
    |                doubling per re-open up to `cap`. A single blip never opens it.
    |   Anything else (400, 404, validation, an empty answer) is the request's problem, not the provider's: no effect on the circuit.
    |
    | CONCURRENCY: at most `concurrency` requests in flight per provider across ALL processes. A slot is a lease with an expiry
    | (`lease_seconds`, longer than the longest provider call) and an owner; a lease whose owner process is gone (same host) or whose time
    | is up is reclaimed by the next request, so a crashed worker never leaks a slot. A request waits up to `slot_wait_seconds` for a slot
    | (`slot_wait_last_seconds` when it is the last provider left), then moves on to the next provider.
    */
    'governor' => [
        'enabled' => (bool) env('AI_GOVERNOR', true),
        'cache_store' => env('AI_GOVERNOR_CACHE_STORE'),
        // Tests only: let an in-process array store stand in for a shared one.
        'allow_local_store' => (bool) env('AI_GOVERNOR_ALLOW_LOCAL_STORE', false),
        'lock_wait_seconds' => (int) env('AI_GOVERNOR_LOCK_WAIT', 3),

        'providers' => [
            // Every provider starts from `default`; a provider's own block overrides just the keys it names.
            'default' => [
                'concurrency' => (int) env('AI_GOV_CONCURRENCY', 4),
                'lease_seconds' => (int) env('AI_GOV_LEASE_SECONDS', 660),
                'slot_wait_seconds' => (int) env('AI_GOV_SLOT_WAIT', 15),
                'slot_wait_last_seconds' => (int) env('AI_GOV_SLOT_WAIT_LAST', 120),
                'credential' => ['cooldown' => (int) env('AI_GOV_CRED_COOLDOWN', 900), 'cap' => (int) env('AI_GOV_CRED_CAP', 3600)],
                'rate_limit' => [
                    'cooldown' => (int) env('AI_GOV_429_COOLDOWN', 20),
                    'cap' => (int) env('AI_GOV_429_CAP', 600),
                    'max_retry_after' => (int) env('AI_GOV_429_MAX_RETRY_AFTER', 900),
                    'jitter' => (float) env('AI_GOV_429_JITTER', 0.2),
                ],
                'server' => [
                    'threshold' => (int) env('AI_GOV_SERVER_THRESHOLD', 5),
                    'window' => (int) env('AI_GOV_SERVER_WINDOW', 60),
                    'cooldown' => (int) env('AI_GOV_SERVER_COOLDOWN', 30),
                    'cap' => (int) env('AI_GOV_SERVER_CAP', 300),
                ],
                'half_open' => [
                    'max_probes' => (int) env('AI_GOV_PROBES', 1),
                    'probes_to_close' => (int) env('AI_GOV_PROBES_TO_CLOSE', 1),
                    'probe_timeout' => (int) env('AI_GOV_PROBE_TIMEOUT', 120),
                ],
            ],
            // Observed peak so far: 4 model calls at once across the whole estate. Raise only after checking the account's limits.
            'deepseek' => ['concurrency' => (int) env('AI_DEEPSEEK_CONCURRENCY', 4)],
            'gemini' => ['concurrency' => (int) env('AI_GEMINI_CONCURRENCY', 6)],
        ],
    ],
];
