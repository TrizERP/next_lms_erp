<?php

namespace Tests\Unit\Queue;

use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Governor\ProviderGovernor;
use App\Domain\AI\Support\ProviderHttpException;
use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Services\Queue\AiQueueStatusReport;
use App\Services\Queue\GenerationRunTracker;
use App\Services\Queue\JobHeartbeat;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What `ai:queue-status` reports, exactly, from mocked queue rows, run rows, cache state and provider state (frozen clock, in-memory
 * sqlite, an array cache). The real command, on real processes and a throwaway MariaDB, is exercised separately.
 */
class AiQueueStatusReportTest extends TestCase
{
    private Capsule $db;
    private Repository $cache;
    private Config $config;
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 12, 0, 0));
        $this->now = Carbon::now()->getTimestamp();

        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();

        $this->config = new Config([
            'queue' => require __DIR__ . '/../../../config/queue.php',
            'ai_queue' => require __DIR__ . '/../../../config/ai_queue.php',
            'claude' => ['timeout_seconds' => 600],
            'cache' => ['default' => 'array'],
        ]);
        $this->config->set('queue.default', 'database');
        $this->config->set('ai_queue.governor.allow_local_store', true);
        $this->config->set('ai_queue.governor.providers.default.rate_limit.jitter', 0.0);
        $this->config->set('ai_queue.governor.providers.default.slot_wait_seconds', 0);
        $this->config->set('ai_queue.governor.providers.default.slot_wait_last_seconds', 0);
        $this->config->set('ai_queue.governor.providers.deepseek.concurrency', 3);
        $this->config->set('ai_queue.governor.providers.gemini.concurrency', 2);

        $this->useStore(new ArrayStore());

        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('jobs', function ($t) {
            $t->increments('id');
            $t->string('queue')->index();
            $t->text('payload');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $schema->create('failed_jobs', function ($t) {
            $t->increments('id');
            $t->string('queue');
            $t->text('payload');
            $t->string('failed_at');
        });
        (require __DIR__ . '/../../../database/migrations/2026_11_30_150000_create_ai_generation_runs_table.php')->up();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Point the application's cache (the facade) at $store. */
    private function useStore(object $store): void
    {
        $this->cache = new Repository($store);
        $manager = new class($this->cache) {
            public function __construct(private Repository $repo)
            {
            }

            public function store($name = null): Repository
            {
                return $this->repo;
            }

            public function __call($method, $args)
            {
                return $this->repo->$method(...$args);
            }
        };

        $app = new Container();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $app->instance('config', $this->config);
        $app->instance('cache', $manager);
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

    /** A schedule that holds the recovery command (the bare test container has none). */
    private function withRecoveryScheduled(): void
    {
        $event = new class {
            public string $command = "'php' 'artisan' ai:queue-recover";
        };
        Container::getInstance()->instance(\Illuminate\Console\Scheduling\Schedule::class, new class($event) {
            public function __construct(private object $e)
            {
            }

            public function events(): array
            {
                return [$this->e];
            }
        });
    }

    private function report(): array
    {
        return (new AiQueueStatusReport())->build();
    }

    private function q(array $report, string $pool): array
    {
        return array_values(array_filter($report['queues']['items'], fn ($i) => $i['pool'] === $pool))[0];
    }

    private function job(string $queue, array $over = [], ?object $payloadJob = null): int
    {
        $payloadJob ??= new GenerateStudyDocumentJob(8604, 1, 'revision_notes');

        return (int) $this->db->getConnection()->table('jobs')->insertGetId($over + [
            'queue' => $queue,
            'payload' => json_encode(['displayName' => $payloadJob::class, 'data' => ['command' => serialize($payloadJob), 'prompt' => 'SECRET-PROMPT-TEXT']]),
            'attempts' => 0, 'reserved_at' => null, 'available_at' => $this->now, 'created_at' => $this->now,
        ]);
    }

    private function addRun(string $id, string $type, string $status, array $over = []): void
    {
        $at = Carbon::now()->format('Y-m-d H:i:s');
        $this->db->getConnection()->table('ai_generation_runs')->insert($over + [
            'run_id' => $id, 'generation_type' => $type, 'sub_institute_id' => 1, 'chapter_id' => 8604, 'entity_kind' => $type === 'document' ? 'revision_notes' : null,
            'status' => $status, 'attempts' => 1, 'queued_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function cfg(string $provider = 'deepseek', int $keyId = 11): ResolvedAiConfiguration
    {
        return new ResolvedAiConfiguration(provider: $provider, model: 'm', apiKey: 'dummy-secret-key', source: 'module', keyId: $keyId, module: 'content_generation');
    }

    private function provider(array $report, string $name, ?string $circuit = null): array
    {
        foreach ($report['providers']['items'] as $i) {
            if ($i['provider'] === $name && ($circuit === null || $i['circuit'] === $circuit)) {
                return $i;
            }
        }
        $this->fail("no $name item");
    }

    // ---- queues ----------------------------------------------------------------------------------------------------------

    public function test_empty_queues_report_zeros_and_ok(): void
    {
        $r = $this->report();

        $this->assertSame(['ai-docs', 'ai-decks', 'course-presentation'], array_column($r['queues']['items'], 'pool'));
        foreach ($r['queues']['items'] as $i) {
            $this->assertSame([0, 0, 0, 0], [$i['pending'], $i['delayed_for_retry'], $i['reserved'], $i['failed']]);
            $this->assertNull($i['oldest_pending_age_seconds']);
            $this->assertNull($i['oldest_reserved_age_seconds']);
            $this->assertSame(AiQueueStatusReport::OK, $i['status']);
        }
        $this->assertTrue($r['queues']['available']);
        $this->assertSame(['ai_docs', 'ai-docs'], [$this->q($r, 'ai-docs')['connection'], $this->q($r, 'ai-docs')['queue']]);
        $this->assertTrue($this->q($r, 'course-presentation')['legacy']);
        $this->assertStringContainsString('retired', $this->q($r, 'course-presentation')['notes'][0], 'an empty legacy queue says it can go');
    }

    public function test_pending_waiting_and_reserved_jobs_are_counted_with_their_ages(): void
    {
        $this->job('ai-docs', ['available_at' => $this->now - 300, 'created_at' => $this->now - 300]);
        $this->job('ai-docs', ['available_at' => $this->now - 60]);
        $this->job('ai-docs', ['available_at' => $this->now + 120, 'attempts' => 1]);                 // released with a backoff: waiting for retry
        $this->job('ai-docs', ['reserved_at' => $this->now - 700, 'attempts' => 1]);
        $this->job('ai-docs', ['reserved_at' => $this->now - 90, 'attempts' => 1]);
        $this->job('ai-decks', ['available_at' => $this->now - 10], new GenerateCoursePresentationJob(8604, 1, 'r0123456789ab'));

        $r = $this->report();
        $docs = $this->q($r, 'ai-docs');
        $this->assertSame([2, 1, 2], [$docs['pending'], $docs['delayed_for_retry'], $docs['reserved']]);
        $this->assertSame([300, 700], [$docs['oldest_pending_age_seconds'], $docs['oldest_reserved_age_seconds']]);
        $this->assertSame([1, 0], [$this->q($r, 'ai-decks')['pending'], $this->q($r, 'ai-decks')['reserved']], 'each pool on its own');
    }

    public function test_the_legacy_queue_is_visible_while_it_still_holds_jobs(): void
    {
        $this->job('course-presentation', ['available_at' => $this->now - 3 * 3600]);
        $this->job('course-presentation', ['available_at' => $this->now - 100], new GenerateCoursePresentationJob(8604, 1, 'r0123456789ab'));

        $legacy = $this->q($this->report(), 'course-presentation');
        $this->assertSame([2, 3 * 3600], [$legacy['pending'], $legacy['oldest_pending_age_seconds']]);
        $this->assertSame(AiQueueStatusReport::WARNING, $legacy['status']);
        $this->assertStringContainsString('no worker may be running', implode(' ', $legacy['notes']));
    }

    public function test_failed_jobs_are_counted_per_queue(): void
    {
        $f = fn (string $q) => $this->db->getConnection()->table('failed_jobs')->insert(['queue' => $q, 'payload' => '{}', 'failed_at' => '2026-11-30 11:00:00']);
        $f('ai-docs');
        $f('ai-docs');
        $f('default');   // some other queue: not ours

        $r = $this->report();
        $this->assertSame([2, 0], [$this->q($r, 'ai-docs')['failed'], $this->q($r, 'ai-decks')['failed']]);
        $this->assertSame(AiQueueStatusReport::WARNING, $this->q($r, 'ai-docs')['status']);
        $this->assertSame('2026-11-30 11:00:00', $this->q($r, 'ai-docs')['last_failed_at']);
    }

    public function test_worker_activity_comes_from_heartbeats_and_flags_a_lost_worker(): void
    {
        $hb = fn (int $chapter, int $pid, int $ageSeconds, string $host = null) => $this->cache->put(JobHeartbeat::key("doc:1:$chapter:revision_notes"), [
            'pid' => $pid, 'host' => $host ?? gethostname(), 'pool' => 'docs', 'attempt' => 1, 'stage' => 'x', 'started_at' => time() - 4000, 'beat_at' => time() - $ageSeconds,
        ], 86400);
        $reserve = fn (int $chapter) => $this->job('ai-docs', ['reserved_at' => $this->now - 2000, 'attempts' => 1], new GenerateStudyDocumentJob($chapter, 1, 'revision_notes'));

        $reserve(1); $hb(1, 424242, 30, 'elsewhere');                 // beating
        $reserve(2); $hb(2, getmypid(), 4000);                        // silent but its process is alive
        $reserve(3); $hb(3, 999999, 4000);                            // silent and gone
        $reserve(4);                                                  // never beat (older code)

        $w = $this->q($this->report(), 'ai-docs')['workers'];
        $this->assertSame([4, 3, 1, 1, 1, 1], [$w['reserved_scanned'], $w['with_heartbeat'], $w['active'], $w['stale_owner_alive'], $w['stale_owner_gone'], $w['no_heartbeat']]);
        $this->assertSame(AiQueueStatusReport::ERROR, $this->q($this->report(), 'ai-docs')['status'], 'an abandoned job is an error');
    }

    public function test_an_old_pending_job_or_an_overlong_reserved_job_is_a_warning(): void
    {
        $this->job('ai-docs', ['available_at' => $this->now - 1900]);
        $this->assertSame(AiQueueStatusReport::WARNING, $this->q($this->report(), 'ai-docs')['status']);

        $this->db->getConnection()->table('jobs')->delete();
        $this->job('ai-docs', ['reserved_at' => $this->now - 3700, 'attempts' => 1]);
        $this->assertSame(AiQueueStatusReport::WARNING, $this->q($this->report(), 'ai-docs')['status']);
    }

    // ---- runs ------------------------------------------------------------------------------------------------------------

    public function test_runs_are_counted_by_type_and_status_with_retries_and_recent_failures(): void
    {
        foreach (['a' => 'queued', 'b' => 'running', 'c' => 'completed', 'd' => 'completed', 'e' => 'retrying'] as $id => $s) {
            $this->addRun($id, 'document', $s);
        }
        $this->addRun('f', 'document', 'failed', ['error_kind' => 'permanent', 'last_error' => 'validation failed', 'failed_at' => '2026-11-30 11:55:00', 'updated_at' => '2026-11-30 11:55:00']);
        $this->addRun('r0123456789ab', 'presentation', 'abandoned', ['error_kind' => 'abandoned', 'last_error' => 'lost', 'updated_at' => '2026-11-30 11:50:00']);
        $this->addRun('g', 'presentation', 'completed', ['updated_at' => '2026-11-28 12:00:00']);   // older than 24 h
        $this->addRun('h', 'document', 'abandoned', ['retry_at' => '2026-11-30 12:30:00']);         // waiting to run again, on time
        $this->addRun('i', 'document', 'retrying', ['retry_at' => '2026-11-30 11:00:00']);          // should have started an hour ago

        $r = $this->report()['runs'];
        $this->assertTrue($r['available']);
        $this->assertSame(['queued' => 1, 'running' => 1, 'retrying' => 2, 'completed' => 2, 'failed' => 1, 'abandoned' => 1], $r['by_type_status']['document']);
        $this->assertSame(['queued' => 0, 'running' => 0, 'retrying' => 0, 'completed' => 1, 'failed' => 0, 'abandoned' => 1], $r['by_type_status']['presentation']);
        $this->assertSame(['queued' => 1, 'running' => 1, 'retrying' => 2, 'completed' => 3, 'failed' => 1, 'abandoned' => 2], $r['totals']);
        $this->assertSame([2, 1], [$r['waiting_for_retry'], $r['retry_overdue']]);
        $this->assertSame(10 - 1, $r['updated_last_24h'], 'every run except the one updated two days ago');
        $this->assertSame(['h', 'f', 'r0123456789ab'], array_column($r['recent_failures'], 'run_id'), 'failed and abandoned runs, newest first');
        $this->assertSame('permanent', $r['recent_failures'][1]['error_kind']);
        $this->assertSame(AiQueueStatusReport::WARNING, $r['status'], 'an overdue retry is a warning');
    }

    public function test_recent_failures_are_limited_and_scrubbed_even_if_a_secret_reached_the_table(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $this->addRun("x$i", 'document', 'failed', ['last_error' => "boom $i with key sk-abcdef1234567890abcdef and Bearer tok.en.value", 'updated_at' => sprintf('2026-11-30 11:%02d:00', $i)]);
        }

        $r = (new AiQueueStatusReport())->build(3)['runs'];
        $this->assertCount(3, $r['recent_failures']);
        $this->assertSame('x8', $r['recent_failures'][0]['run_id']);
        $json = json_encode($r);
        $this->assertStringNotContainsString('sk-abcdef', $json);
        $this->assertStringNotContainsString('Bearer tok', $json);
        $this->assertStringContainsString('***', $json);
    }

    public function test_running_runs_with_a_stale_or_missing_heartbeat_are_detected(): void
    {
        $this->addRun('live', 'document', 'running', ['chapter_id' => 1]);
        $this->addRun('stale', 'document', 'running', ['chapter_id' => 2]);
        $this->addRun('none', 'document', 'running', ['chapter_id' => 3]);
        $this->addRun('r0123456789ab', 'presentation', 'running', ['chapter_id' => 4]);
        $beat = fn (string $key, int $age) => $this->cache->put(JobHeartbeat::key($key), ['pid' => 1, 'host' => 'x', 'pool' => 'docs', 'attempt' => 1, 'stage' => '', 'started_at' => 1, 'beat_at' => time() - $age], 86400);
        $beat('doc:1:1:revision_notes', 20);
        $beat('doc:1:2:revision_notes', 5000);
        $beat('deck:1:4:r0123456789ab', 100);

        $r = $this->report()['runs'];
        $this->assertSame([1, 1], [$r['running_stale_heartbeat'], $r['running_without_heartbeat']]);
        $this->assertSame(AiQueueStatusReport::WARNING, $r['status']);
    }

    public function test_a_missing_tracking_table_is_reported_not_a_crash(): void
    {
        $this->db->getConnection()->getSchemaBuilder()->drop(GenerationRunTracker::TABLE);

        $r = $this->report();
        $this->assertFalse($r['runs']['available']);
        $this->assertSame(AiQueueStatusReport::UNKNOWN, $r['runs']['status']);
        $this->assertStringContainsString('unavailable', $r['runs']['error']);
        $this->assertSame(0, $r['runs']['totals']['completed']);
        $this->assertSame([], $r['runs']['recent_failures']);
        $this->assertTrue($r['queues']['available'], 'the other sections are unaffected');

        $check = array_values(array_filter($r['infrastructure']['checks'], fn ($c) => $c['key'] === 'generation_tracking_table'))[0];
        $this->assertSame(AiQueueStatusReport::WARNING, $check['status']);
    }

    // ---- providers -------------------------------------------------------------------------------------------------------

    public function test_circuit_states_closed_open_half_open_and_an_expired_cooldown(): void
    {
        $g = new ProviderGovernor();

        // CLOSED, with a success on record
        $a = $g->admit($this->cfg('gemini', 8));
        $g->success($a);
        // OPEN: a 402
        $d = $g->admit($this->cfg('deepseek', 11));
        $g->failure($d, new ProviderHttpException('The AI provider returned 402: Insufficient Balance key sk-abcdef1234567890abcdef', 402));

        $r = $this->report();
        $gem = $this->provider($r, 'gemini', 'gemini#8');
        $this->assertSame(['CLOSED', AiQueueStatusReport::OK, 0], [$gem['state'], $gem['status'], $gem['cooldown_remaining_seconds']]);
        $this->assertNotNull($gem['last_success_at']);

        $ds = $this->provider($r, 'deepseek', 'deepseek#11');
        $this->assertSame(['OPEN', AiQueueStatusReport::WARNING, 900, 'credential', 402], [$ds['state'], $ds['status'], $ds['cooldown_remaining_seconds'], $ds['last_failure_kind'], $ds['last_failure_http']]);
        $this->assertStringNotContainsString('sk-abcdef', json_encode($r), 'the key in the error text is scrubbed');

        // The cooldown passes: the circuit is due its test request (HALF-OPEN), with no cooldown left. Reading it changed nothing.
        Carbon::setTestNow(Carbon::now()->addSeconds(901));
        $due = $this->provider($this->report(), 'deepseek', 'deepseek#11');
        $this->assertSame(['HALF-OPEN', 0], [$due['state'], $due['cooldown_remaining_seconds']]);

        // A real half-open: a test request is admitted and is in flight.
        $probe = $g->admit($this->cfg('deepseek', 11));
        $this->assertNotNull($probe->probe);
        $this->assertSame('HALF-OPEN', $this->provider($this->report(), 'deepseek', 'deepseek#11')['state']);
    }

    public function test_in_flight_requests_and_limits_per_provider(): void
    {
        $g = new ProviderGovernor();
        $held = [$g->admit($this->cfg('deepseek')), $g->admit($this->cfg('deepseek'))];
        $gem = [$g->admit($this->cfg('gemini', 8)), $g->admit($this->cfg('gemini', 8))];

        $r = $this->report();
        $byProvider = [];
        foreach ($r['providers']['items'] as $i) { $byProvider[$i['provider']] ??= $i; }
        $this->assertSame([2, 3, AiQueueStatusReport::OK], [$byProvider['deepseek']['in_flight'], $byProvider['deepseek']['concurrency_limit'], $byProvider['deepseek']['status']]);
        $this->assertSame([2, 2, AiQueueStatusReport::WARNING], [$byProvider['gemini']['in_flight'], $byProvider['gemini']['concurrency_limit'], $byProvider['gemini']['status']], 'at its limit is worth a warning');
        $this->assertSame('on', $r['providers']['governor']);
        $this->assertSame(['deepseek', 'gemini'], array_slice(array_column($r['providers']['items'], 'provider'), 0, 2), 'DeepSeek then Gemini');
        $g->success($held[0]);
    }

    public function test_with_the_governor_off_every_circuit_reads_off(): void
    {
        $this->config->set('ai_queue.governor.enabled', false);
        $r = $this->report();

        $this->assertSame('off', $r['providers']['governor']);
        foreach ($r['providers']['items'] as $i) {
            $this->assertSame(['OFF', null, AiQueueStatusReport::WARNING], [$i['state'], $i['in_flight'], $i['status']]);
        }
        $this->assertSame(AiQueueStatusReport::WARNING, array_values(array_filter($r['infrastructure']['checks'], fn ($c) => $c['key'] === 'governor_enabled'))[0]['status']);
    }

    public function test_an_unreadable_cache_leaves_the_providers_section_unknown_and_the_rest_working(): void
    {
        $this->useStore(new class extends ArrayStore {
            public function get($key)
            {
                throw new \RuntimeException('cache backend is down: connection refused');
            }
        });

        $r = $this->report();
        $this->assertFalse($r['providers']['available']);
        $this->assertSame(AiQueueStatusReport::UNKNOWN, $r['providers']['status']);
        $this->assertStringContainsString('Could not be read', $r['providers']['error']);
        $this->assertTrue($r['queues']['available'] && $r['runs']['available'], 'the database sections still report');
        $cache = array_values(array_filter($r['infrastructure']['checks'], fn ($c) => $c['key'] === 'cache_driver'))[0];
        $this->assertSame(AiQueueStatusReport::ERROR, $cache['status']);
    }

    // ---- infrastructure --------------------------------------------------------------------------------------------------

    private function check(array $r, string $key): array
    {
        return array_values(array_filter($r['infrastructure']['checks'], fn ($c) => $c['key'] === $key))[0];
    }

    public function test_the_cache_is_judged_by_what_it_can_safely_share(): void
    {
        // file: atomic on one host only -> a WARNING that says multi-host cannot be confirmed
        $this->useStore(new FileStore(new Filesystem(), sys_get_temp_dir() . '/ai-status-test-cache'));
        $file = $this->check($this->report(), 'cache_atomic_locks');
        $this->assertSame([AiQueueStatusReport::WARNING, 'file'], [$file['status'], $file['value']]);
        $this->assertStringContainsString('ONE host only', $file['detail']);
        $this->assertStringContainsString('cannot be confirmed', $file['detail']);
        $this->assertStringNotContainsString('shared by every host', strtolower($file['detail']), 'file cache is never described as shared across hosts');

        // database: shared by whoever uses the same server
        $this->db->getConnection()->getSchemaBuilder()->create('cache', function ($t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        $this->useStore(new DatabaseStore($this->db->getConnection(), 'cache'));
        $this->assertSame([AiQueueStatusReport::OK, 'database'], [$this->check($this->report(), 'cache_atomic_locks')['status'], $this->check($this->report(), 'cache_atomic_locks')['value']]);

        // array: per process
        $this->config->set('ai_queue.governor.allow_local_store', false);
        $this->useStore(new ArrayStore());
        $array = $this->check($this->report(), 'cache_atomic_locks');
        $this->assertSame(AiQueueStatusReport::ERROR, $array['status']);
        $this->assertSame(AiQueueStatusReport::ERROR, $this->check($this->report(), 'governor_enabled')['status'], 'enabled in config but off for this store');
    }

    public function test_pool_settings_are_checked_against_each_other_and_the_unverifiable_is_unknown(): void
    {
        $r = $this->report();
        $this->assertSame(AiQueueStatusReport::OK, $this->check($r, 'pool_docs_settings')['status']);
        $this->assertSame(AiQueueStatusReport::OK, $this->check($r, 'pool_decks_settings')['status']);
        $this->assertSame(AiQueueStatusReport::UNKNOWN, $this->check($r, 'pool_docs_worker_timeout')['status'], "the worker's own --timeout is not visible from here");
        $this->assertSame(AiQueueStatusReport::UNKNOWN, $this->check($r, 'scheduler_running')['status']);

        $this->config->set('queue.connections.ai_docs.retry_after', 3600);   // not above the job timeout
        $bad = $this->check($this->report(), 'pool_docs_settings');
        $this->assertSame(AiQueueStatusReport::ERROR, $bad['status']);
        $this->assertStringContainsString('second worker', $bad['detail']);

        $this->config->set('queue.connections.ai_docs.retry_after', 3700);   // above, but with less than 300 s to spare
        $this->assertSame(AiQueueStatusReport::WARNING, $this->check($this->report(), 'pool_docs_settings')['status']);
    }

    public function test_unknown_items_do_not_stop_an_otherwise_healthy_system_reading_ok(): void
    {
        // A healthy world: a shared (database) cache, the recovery command scheduled, tracking present, nothing waiting or failed.
        $this->db->getConnection()->getSchemaBuilder()->create('cache', function ($t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        $this->useStore(new DatabaseStore($this->db->getConnection(), 'cache'));
        $this->withRecoveryScheduled();

        $r = $this->report();

        $this->assertSame(AiQueueStatusReport::OK, $r['overall'], json_encode(array_column(array_filter($r['infrastructure']['checks'], fn ($c) => $c['status'] === 'WARNING' || $c['status'] === 'ERROR'), 'detail')));
        // ...although these two can never be known from here, and say so:
        $this->assertSame(AiQueueStatusReport::UNKNOWN, $this->check($r, 'scheduler_running')['status']);
        $this->assertSame(AiQueueStatusReport::UNKNOWN, $this->check($r, 'pool_decks_worker_timeout')['status']);
        $this->assertSame(AiQueueStatusReport::OK, $r['infrastructure']['status']);
    }

    // ---- the shape of the output -----------------------------------------------------------------------------------------

    /** @return array<string,mixed> the keys only (a skeleton), so two reports can be compared for shape. */
    private function shape(mixed $v): mixed
    {
        if (! is_array($v)) {
            return 'v';
        }

        if ($v === [] || array_is_list($v)) {
            return $v === [] ? [] : [$this->shape($v[0])];
        }

        ksort($v);

        return array_map(fn ($x) => $this->shape($x), $v);
    }

    public function test_the_json_shape_is_the_same_whatever_the_state(): void
    {
        $empty = $this->report();

        $this->job('ai-docs');
        $this->job('course-presentation');
        $this->addRun('a', 'document', 'failed', ['last_error' => 'x', 'error_kind' => 'permanent']);
        $g = new ProviderGovernor();
        $g->failure($g->admit($this->cfg()), new ProviderHttpException('The AI provider returned 402: x', 402));
        $busy = $this->report();

        $this->db->getConnection()->getSchemaBuilder()->drop(GenerationRunTracker::TABLE);
        $noTracking = $this->report();

        foreach (['queues', 'providers', 'infrastructure'] as $section) {
            $this->assertSame(array_keys($empty[$section]), array_keys($busy[$section]), $section);
        }
        $this->assertSame($this->shape($empty['queues']['items'][0]), $this->shape($busy['queues']['items'][0]));
        $this->assertSame($this->shape($empty['infrastructure']['checks'][0]), $this->shape($busy['infrastructure']['checks'][0]));
        $this->assertSame(array_keys($empty['runs']), array_keys($noTracking['runs']), 'the runs keys are there even when the table is not');
        $this->assertSame(array_keys($empty['runs']['by_type_status']), array_keys($noTracking['runs']['by_type_status']));
        $this->assertSame(['generated_at', 'overall', 'read_only', 'queues', 'runs', 'providers', 'infrastructure'], array_keys($busy));

        $encoded = json_encode($busy);
        $this->assertNotFalse($encoded);
        $this->assertIsArray(json_decode($encoded, true));
        $this->assertTrue($busy['read_only']);
        $this->assertContains($busy['overall'], ['OK', 'WARNING', 'ERROR', 'UNKNOWN']);
    }

    public function test_no_secret_prompt_or_payload_appears_anywhere_in_the_report(): void
    {
        $this->job('ai-docs');                                            // its payload carries SECRET-PROMPT-TEXT
        $this->job('ai-docs', ['reserved_at' => $this->now - 50, 'attempts' => 1]);
        $this->addRun('a', 'document', 'failed', ['last_error' => 'AIzaSyA1234567890abcdefghij leaked']);
        $g = new ProviderGovernor();
        $g->failure($g->admit($this->cfg('deepseek', 11)), new ProviderHttpException('The AI provider returned 401: Bearer abc.def.ghi', 401));

        $json = json_encode($this->report());

        foreach (['SECRET-PROMPT-TEXT', 'dummy-secret-key', 'AIzaSy', 'Bearer abc', '"payload"', 'serialize', 'O:44:'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json, $forbidden);
        }
    }

    // ---- read-only -------------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function worldState(): array
    {
        $dump = fn (string $t) => $this->db->getConnection()->table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $store = new \ReflectionProperty(ArrayStore::class, 'storage');

        return ['jobs' => $dump('jobs'), 'failed' => $dump('failed_jobs'), 'runs' => $dump('ai_generation_runs'), 'cache' => $store->getValue($this->cache->getStore())];
    }

    public function test_building_the_report_changes_nothing(): void
    {
        // A busy, messy world: waiting, reserved and abandoned jobs, runs in every state, an open circuit, a held slot, an expired lease.
        $this->job('ai-docs', ['available_at' => $this->now - 4000]);
        $this->job('ai-docs', ['reserved_at' => $this->now - 2000, 'attempts' => 1], new GenerateStudyDocumentJob(3, 1, 'revision_notes'));
        $this->job('ai-decks', ['reserved_at' => $this->now - 2000, 'attempts' => 1], new GenerateCoursePresentationJob(4, 1, 'r0123456789ab'));
        $this->job('course-presentation', ['available_at' => $this->now + 500]);
        $this->cache->put(JobHeartbeat::key('doc:1:3:revision_notes'), ['pid' => 999999, 'host' => gethostname(), 'pool' => 'docs', 'attempt' => 1, 'stage' => '', 'started_at' => 1, 'beat_at' => time() - 5000], 86400);
        foreach (['queued', 'running', 'retrying', 'failed', 'abandoned', 'completed'] as $i => $s) {
            $this->addRun("r$i", 'document', $s, ['retry_at' => '2026-11-30 11:00:00']);
        }
        $this->db->getConnection()->table('failed_jobs')->insert(['queue' => 'ai-docs', 'payload' => '{}', 'failed_at' => '2026-11-30 10:00:00']);
        $g = new ProviderGovernor();
        $g->failure($g->admit($this->cfg('deepseek', 11)), new ProviderHttpException('returned 402', 402));
        Carbon::setTestNow(Carbon::now()->addSeconds(901));      // its cooldown has expired: a read must NOT turn it half-open
        $held = $g->admit($this->cfg('gemini', 8));
        $this->cache->put('ai-gov:conc:gemini', ($this->cache->get('ai-gov:conc:gemini') ?? []) + ['stale' => ['pid' => 999999, 'host' => gethostname(), 'at' => 1, 'expires_at' => 2]], 600);

        $before = $this->worldState();
        $first = $this->report();
        $second = $this->report();
        $after = $this->worldState();

        $this->assertSame($before, $after, 'no job, run, lock, circuit, lease or cache entry was touched');
        $this->assertSame($first['queues'], $second['queues']);
        $this->assertSame('HALF-OPEN', $this->provider($first, 'deepseek', 'deepseek#11')['state'], 'reported as due, but the stored state is still the same record');
        $this->assertSame('open', $this->cache->get('ai-gov:circuit:deepseek#11')['state'], 'the circuit record was not advanced by the read');
        $this->assertArrayHasKey('stale', $this->cache->get('ai-gov:conc:gemini'), 'an expired lease was not pruned by the read');
        $g->success($held);
    }

    public function test_the_report_uses_a_bounded_number_of_queries(): void
    {
        $this->job('ai-docs');
        $log = [];
        $this->db->getConnection()->listen(function ($q) use (&$log) { $log[] = $q->sql; });

        $this->report();

        $jobsQueries = array_filter($log, fn ($s) => str_contains($s, '"jobs"') || str_contains($s, 'from `jobs`'));
        $this->assertLessThanOrEqual(2, count($jobsQueries), 'one grouped count and one bounded look at the reserved rows: never a scan per job');
        $this->assertLessThan(25, count($log));
        foreach ($log as $sql) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma)/i', $sql, 'only reads: ' . $sql);
        }
    }
}
