<?php

namespace Tests\Unit\Queue;

use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Services\Queue\AiJobRecovery;
use App\Services\Queue\FailureClassifier;
use App\Services\Queue\JobHeartbeat;
use App\Services\Queue\JobOutcome;
use App\Services\StudyDeck\Documents\DocumentKind;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheContract;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/**
 * The reliability rules of the AI queues, with no live database and no model: retry classification, backoff, the safety margins of the
 * two pools, the heartbeat, and what recovery may and may not do to a reserved job. Worker crashes and real concurrency are exercised
 * against real worker processes in the throwaway-database run (see the Phase 2 report); these are the fast, exact checks of the rules.
 */
class AiQueueReliabilityTest extends TestCase
{
    private Capsule $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();

        $config = new Config([
            'queue' => require __DIR__ . '/../../../config/queue.php',
            'ai_queue' => require __DIR__ . '/../../../config/ai_queue.php',
            'claude' => ['timeout_seconds' => 600],
        ]);
        $config->set('queue.default', 'database');

        $cache = new Repository(new ArrayStore());
        $app = new Container();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $app->instance('config', $config);
        $app->instance('cache', $cache);
        $app->instance(CacheContract::class, $cache);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('jobs', function ($t) {
            $t->increments('id');
            $t->string('queue');
            $t->text('payload');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $schema->create('content_master', function ($t) {
            $t->increments('id');
            $t->integer('chapter_id');
            $t->integer('sub_institute_id');
            $t->string('content_category')->nullable();
            $t->integer('show_hide')->nullable();
            $t->string('title')->nullable();
            $t->string('filename')->nullable();
        });
    }

    // ---- classification ----------------------------------------------------------------------------------------------------

    /** @dataProvider failures */
    public function test_which_failures_are_retried(?int $http, string $message, string $expected): void
    {
        $this->assertSame($expected, FailureClassifier::classify($http, $message));
    }

    public static function failures(): array
    {
        $t = FailureClassifier::TRANSIENT;
        $p = FailureClassifier::PERMANENT;

        return [
            'provider rate limited' => [502, 'The AI provider is rate limiting this account. Try again shortly.', $t],
            '429' => [429, '', $t],
            'provider unavailable' => [502, 'The AI provider is temporarily unavailable (HTTP 503). Try again shortly.', $t],
            'generic 500 with a 5xx inside' => [500, 'The revision notes could not be written: The AI provider returned 503: overloaded', $t],
            'generic 500 timeout' => [500, 'The remedial class could not be written: cURL error 28: Operation timed out', $t],
            'connection refused' => [500, 'could not be written: cURL error 7: Failed to connect (connection refused)', $t],
            'no balance' => [500, 'could not be written: The AI provider returned 402: {"error":{"message":"Insufficient Balance"}}', $p],
            'bad key' => [502, 'The AI provider rejected its API key. Check the Content Generation settings.', $p],
            'key not permitted' => [502, 'The configured AI key is not permitted to use the configured model.', $p],
            'validation failed' => [422, 'The revision notes failed validation and was not stored.', $p],
            'no textbook text' => [422, 'This chapter has no extracted textbook text yet.', $p],
            'chapter missing' => [500, 'The chapter was not found for this school.', $p],
            'nothing configured' => [500, 'No usable AI API key is configured.', $p],
            'unknown error is not retried' => [500, 'Something strange happened', $p],
            'bare 400' => [400, 'bad request', $p],
        ];
    }

    public function test_backoff_is_exponential_capped_and_jittered(): void
    {
        // random 0.5 = no jitter
        $this->assertSame(60, FailureClassifier::backoffSeconds('docs', 1, 0.5));
        $this->assertSame(120, FailureClassifier::backoffSeconds('docs', 2, 0.5));
        $this->assertSame(240, FailureClassifier::backoffSeconds('docs', 3, 0.5));
        $this->assertSame(900, FailureClassifier::backoffSeconds('docs', 10, 0.5), 'capped');
        // jitter is +/- 20 %
        $this->assertSame(48, FailureClassifier::backoffSeconds('docs', 1, 0.0));
        $this->assertSame(72, FailureClassifier::backoffSeconds('docs', 1, 1.0));
    }

    public function test_a_document_job_gets_its_retries_and_a_draft_only_one_attempt(): void
    {
        $doc = new GenerateStudyDocumentJob(1, 1, 'revision_notes');
        $this->assertSame(3, $doc->tries);
        $this->assertCount(2, $doc->backoff());

        $deck = new GenerateCoursePresentationJob(1, 1, 'r0123456789ab');
        $this->assertSame(1, $deck->tries, 'a half-written draft is not run again: it is failed and a teacher starts a new one');
    }

    // ---- timeouts and margins ---------------------------------------------------------------------------------------------

    public function test_each_pool_keeps_its_safety_margins(): void
    {
        $docs = new GenerateStudyDocumentJob(1, 1, 'revision_notes');
        $deck = new GenerateCoursePresentationJob(1, 1, 'r0123456789ab');

        foreach (['ai_docs' => [$docs, 'docs'], 'ai_decks' => [$deck, 'decks']] as $connection => [$job, $pool]) {
            $retryAfter = (int) config("queue.connections.$connection.retry_after");
            $stale = (int) config("ai_queue.$pool.heartbeat_stale_seconds");

            $this->assertGreaterThanOrEqual($job->timeout + 300, $retryAfter, "$pool: a running job is never handed to a second worker (timeout + 5 min)");
            $this->assertLessThan($job->timeout, $stale, "$pool: a lost worker is found long before the job's own timeout");
            $this->assertGreaterThanOrEqual($retryAfter + $job->timeout, $job->uniqueFor, "$pool: the unique lock outlives the longest wait plus the longest run");
        }

        $this->assertGreaterThan((int) config('claude.timeout_seconds') + 120, (int) config('ai_queue.docs.heartbeat_stale_seconds'), 'longer than one model call: a job cannot beat while it waits on one');
        $this->assertGreaterThan(0, (int) config('queue.connections.course_presentation.retry_after'), 'the legacy queue is still drained');
    }

    // ---- heartbeat -------------------------------------------------------------------------------------------------------

    public function test_the_heartbeat_tells_a_live_owner_from_a_dead_one(): void
    {
        $hb = new JobHeartbeat();
        $this->assertTrue($hb->claim('doc:1:1:revision_notes', 'docs', 1));
        $mine = $hb->read('doc:1:1:revision_notes');
        $this->assertTrue($hb->ownerAlive($mine));

        $dead = ['pid' => 999999, 'host' => gethostname(), 'beat_at' => time() - 3600] + $mine;
        $this->assertFalse($hb->ownerAlive($dead), 'a process that no longer exists');
        $this->assertNull($hb->ownerAlive(['host' => 'another-host'] + $dead), 'another host: unknown, never "alive"');
    }

    public function test_a_second_worker_cannot_take_a_job_another_live_worker_holds(): void
    {
        $hb = new JobHeartbeat();
        $key = 'doc:1:2:remedial';
        // Held by ANOTHER process (this test runner's own pid is "mine"; use a different pid that does not need to exist) and fresh.
        Cache::put(JobHeartbeat::key($key), ['pid' => 424242, 'host' => 'elsewhere', 'pool' => 'docs', 'attempt' => 1, 'stage' => 'model:before', 'started_at' => time(), 'beat_at' => time()], 600);
        $this->assertFalse($hb->claim($key, 'docs', 2), 'fresh heartbeat of another owner: refused');
        $this->assertTrue($hb->activeElsewhere($key, 'docs'));

        // The same record gone stale (and its host unknown): taken over.
        Cache::put(JobHeartbeat::key($key), ['beat_at' => time() - 3600] + Cache::get(JobHeartbeat::key($key)), 600);
        $this->assertTrue($hb->claim($key, 'docs', 2), 'an old heartbeat from another host is taken over');
    }

    // ---- recovery ---------------------------------------------------------------------------------------------------------

    private function reservedDocJob(int $chapter, string $kind, int $attempts, int $reservedAgo = 1200): object
    {
        $payload = json_encode(['displayName' => GenerateStudyDocumentJob::class, 'data' => ['command' => serialize(new GenerateStudyDocumentJob($chapter, 1, $kind))]]);
        $id = $this->db->getConnection()->table('jobs')->insertGetId([
            'queue' => 'ai-docs', 'payload' => $payload, 'attempts' => $attempts,
            'reserved_at' => time() - $reservedAgo, 'available_at' => time() - $reservedAgo, 'created_at' => time() - $reservedAgo,
        ]);

        return $this->db->getConnection()->table('jobs')->find($id);
    }

    private function heartbeatOf(int $chapter, string $kind, int $pid, int $beatAgo, string $host = null): void
    {
        Cache::put(JobHeartbeat::key("doc:1:$chapter:$kind"), [
            'pid' => $pid, 'host' => $host ?? gethostname(), 'pool' => 'docs', 'attempt' => 1, 'stage' => 'model:before', 'started_at' => time() - 2000, 'beat_at' => time() - $beatAgo,
        ], 600);
    }

    public function test_only_a_stale_heartbeat_with_a_gone_owner_is_abandoned(): void
    {
        $recovery = new AiJobRecovery();

        $none = $this->reservedDocJob(1, 'revision_notes', 1);
        $this->assertSame('no_heartbeat', $recovery->inspect($none)['state'], 'older code: not judged');
        $this->assertFalse($recovery->inspect($none)['abandoned']);

        $fresh = $this->reservedDocJob(2, 'revision_notes', 1);
        $this->heartbeatOf(2, 'revision_notes', 424242, 30, 'other-host');
        $this->assertSame('active', $recovery->inspect($fresh)['state']);

        $slow = $this->reservedDocJob(3, 'revision_notes', 1);
        $this->heartbeatOf(3, 'revision_notes', getmypid(), 4000);   // last beat over an hour ago, but the process is alive
        $meta = $recovery->inspect($slow);
        $this->assertSame('slow_but_alive', $meta['state']);
        $this->assertFalse($meta['abandoned'], 'a slow but live generation is never judged abandoned');

        $dead = $this->reservedDocJob(4, 'revision_notes', 1);
        $this->heartbeatOf(4, 'revision_notes', 999999, 4000);
        $this->assertTrue($recovery->inspect($dead)['abandoned']);

        $otherHost = $this->reservedDocJob(5, 'revision_notes', 1);
        $this->heartbeatOf(5, 'revision_notes', 1, 4000, 'other-host');
        $this->assertTrue($recovery->inspect($otherHost)['abandoned'], 'another host and silent for far longer than one model call');
    }

    public function test_an_abandoned_document_job_is_put_back_once_with_a_backoff_and_keeps_its_lock(): void
    {
        $row = $this->reservedDocJob(10, 'revision_notes', 1);
        $this->heartbeatOf(10, 'revision_notes', 999999, 4000);
        $lockKey = 'laravel_unique_job:' . GenerateStudyDocumentJob::class . ':study-document:1:10:revision_notes';
        $this->assertTrue(Cache::lock($lockKey, 600)->get(), 'the dispatch took the unique lock');

        $report = (new AiJobRecovery())->sweep();

        $this->assertSame('released_for_retry', $report[0]['result']);
        $after = $this->db->getConnection()->table('jobs')->find($row->id);
        $this->assertNull($after->reserved_at, 'the SAME row is run again: no copy was made');
        $this->assertSame(1, $this->db->getConnection()->table('jobs')->count());
        $this->assertGreaterThan(time(), (int) $after->available_at, 'after a backoff');
        $this->assertSame(1, (int) $after->attempts);
        $this->assertFalse(Cache::lock($lockKey, 600)->get(), 'the job is still waiting to run: its lock must stay');
        $this->assertSame('retrying', JobOutcome::get('doc:1:10:revision_notes')['state']);
    }

    public function test_an_abandoned_job_that_used_its_attempts_is_failed_and_its_lock_released(): void
    {
        $row = $this->reservedDocJob(11, 'remedial', 3);   // max_attempts is 3
        $this->heartbeatOf(11, 'remedial', 999999, 4000);
        $lockKey = 'laravel_unique_job:' . GenerateStudyDocumentJob::class . ':study-document:1:11:remedial';
        $this->assertTrue(Cache::lock($lockKey, 600)->get());

        $report = (new AiJobRecovery())->sweep();

        $this->assertSame('failed', $report[0]['result']);
        $this->assertNull($this->db->getConnection()->table('jobs')->find($row->id));
        $this->assertTrue(Cache::lock($lockKey, 600)->get(), 'lock released: the document can be asked for again');
        $this->assertStringContainsString('stopped without finishing', (string) Cache::get(GenerateStudyDocumentJob::failureKey(1, 11, 'remedial')));
        $outcome = JobOutcome::get('doc:1:11:remedial');
        $this->assertSame('failed', $outcome['state']);
        $this->assertNotEmpty($outcome['at'], 'the time is recorded');
    }

    public function test_a_job_whose_worker_died_after_storing_is_finished_not_run_again(): void
    {
        $row = $this->reservedDocJob(12, 'activities', 1);
        $this->heartbeatOf(12, 'activities', 999999, 4000);
        $this->db->getConnection()->table('content_master')->insert([
            'chapter_id' => 12, 'sub_institute_id' => 1, 'content_category' => DocumentKind::Activities->category(),
            'filename' => 'study_classroom_activity_chapter_all_0123456789ab.pdf',
        ]);

        $report = (new AiJobRecovery())->sweep();

        $this->assertSame('completed_already', $report[0]['result']);
        $this->assertNull($this->db->getConnection()->table('jobs')->find($row->id));
        $this->assertSame(1, $this->db->getConnection()->table('content_master')->count(), 'no second document');
    }

    public function test_dry_run_changes_nothing_and_a_live_job_is_untouched(): void
    {
        $dead = $this->reservedDocJob(20, 'revision_notes', 1);
        $this->heartbeatOf(20, 'revision_notes', 999999, 4000);
        $slow = $this->reservedDocJob(21, 'revision_notes', 1);
        $this->heartbeatOf(21, 'revision_notes', getmypid(), 4000);

        $dry = (new AiJobRecovery())->sweep(true);
        $this->assertContains('would_recover', array_column($dry, 'result'));
        $this->assertNotNull($this->db->getConnection()->table('jobs')->find($dead->id)->reserved_at, 'dry run changes nothing');

        (new AiJobRecovery())->sweep();
        $this->assertNotNull($this->db->getConnection()->table('jobs')->find($slow->id)->reserved_at, 'the slow but live job was not touched');
    }

    public function test_recovery_does_not_act_when_the_row_changed_under_it(): void
    {
        $row = $this->reservedDocJob(30, 'revision_notes', 1);
        $this->heartbeatOf(30, 'revision_notes', 999999, 4000);
        $recovery = new AiJobRecovery();
        $meta = $recovery->inspect($row);
        // A worker re-reserves the job between the inspection and the recovery.
        $this->db->getConnection()->table('jobs')->where('id', $row->id)->update(['reserved_at' => time() + 5]);

        $this->assertSame('skipped_changed', $recovery->recover($row, $meta));
        $this->assertSame(1, $this->db->getConnection()->table('jobs')->count());
    }
}
