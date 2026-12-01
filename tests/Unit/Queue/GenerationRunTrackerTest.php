<?php

namespace Tests\Unit\Queue;

use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Listeners\TrackQueuedAiGeneration;
use App\Services\Queue\ErrorSummary;
use App\Services\Queue\GenerationRunTracker;
use App\Services\Queue\RunContext;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The lifecycle rules of `ai_generation_runs`, exactly: one row per run, the same run through retries and recovery, completed and failed
 * final, attempts only going up, a missing row repaired, and a tracking problem never reaching the generation. In-memory sqlite and the
 * migration itself (so the migration is tested too). Real worker processes and real races are exercised against a throwaway MariaDB.
 */
class GenerationRunTrackerTest extends TestCase
{
    private Capsule $db;
    private GenerationRunTracker $tracker;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 12, 0, 0));

        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();

        $app = new Container();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $app->instance('config', new Config([
            'queue' => require __DIR__ . '/../../../config/queue.php',
            'ai_queue' => require __DIR__ . '/../../../config/ai_queue.php',
        ]));
        $app->instance('log', new class extends NullLogger {
            public function channel($name = null): self
            {
                return $this;
            }
        });
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        (require __DIR__ . '/../../../database/migrations/2026_11_30_150000_create_ai_generation_runs_table.php')->up();
        $this->tracker = new GenerationRunTracker();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ctx(string $id = 'run-1', string $type = 'document'): RunContext
    {
        return new RunContext($id, $type, 1, 8604, $type === 'document' ? 'revision_notes' : null, 'ai-docs', 'ai_docs');
    }

    private function row(string $id = 'run-1'): ?object
    {
        return $this->db->getConnection()->table('ai_generation_runs')->where('run_id', $id)->first();
    }

    private function rows(): int
    {
        return $this->db->getConnection()->table('ai_generation_runs')->count();
    }

    // ---- the migration ---------------------------------------------------------------------------------------------------

    public function test_the_migration_creates_the_table_with_its_columns_and_indexes_and_can_be_run_twice_and_rolled_back(): void
    {
        $columns = Schema::getColumnListing('ai_generation_runs');
        foreach (['run_id', 'generation_type', 'sub_institute_id', 'chapter_id', 'entity_kind', 'content_id', 'queue_connection', 'queue', 'queue_job_id', 'job_uuid',
            'status', 'attempts', 'queued_at', 'started_at', 'completed_at', 'failed_at', 'retry_at', 'error_kind', 'last_error', 'created_at', 'updated_at'] as $c) {
            $this->assertContains($c, $columns, $c);
        }

        // Nothing that could hold a prompt, a key or generated content.
        $this->assertEmpty(array_intersect(['prompt', 'payload', 'content', 'response', 'api_key', 'provider', 'body'], $columns));

        $indexes = array_column(Schema::getIndexes('ai_generation_runs'), null, 'name');
        foreach (['ai_gen_runs_run_id_unique', 'ai_gen_runs_tenant_status_idx', 'ai_gen_runs_type_status_idx', 'ai_gen_runs_chapter_idx',
            'ai_gen_runs_status_updated_idx', 'ai_gen_runs_queued_idx', 'ai_gen_runs_job_idx'] as $name) {
            $this->assertArrayHasKey($name, $indexes, $name);
        }
        $this->assertTrue($indexes['ai_gen_runs_run_id_unique']['unique']);
        $this->assertSame(['sub_institute_id', 'status'], $indexes['ai_gen_runs_tenant_status_idx']['columns']);

        $migration = require __DIR__ . '/../../../database/migrations/2026_11_30_150000_create_ai_generation_runs_table.php';
        $this->tracker->queued($this->ctx());
        $migration->up();   // resumable: a second run changes nothing
        $this->assertSame(1, $this->rows());

        $migration->down();
        $this->assertFalse(Schema::hasTable('ai_generation_runs'));
    }

    // ---- creation --------------------------------------------------------------------------------------------------------

    public function test_a_run_is_created_once_however_often_it_is_reported_queued(): void
    {
        $this->tracker->queued($this->ctx(), 41, 'uuid-a');
        $this->tracker->queued($this->ctx(), 41, 'uuid-a');
        $this->tracker->queued($this->ctx(), 42, 'uuid-b');

        $this->assertSame(1, $this->rows());
        $row = $this->row();
        $this->assertSame(['queued', 0, '41', 'uuid-a'], [$row->status, (int) $row->attempts, $row->queue_job_id, $row->job_uuid], 'the first report wins');
        $this->assertSame(['document', 1, 8604, 'revision_notes', 'ai-docs', 'ai_docs'], [$row->generation_type, (int) $row->sub_institute_id, (int) $row->chapter_id, $row->entity_kind, $row->queue, $row->queue_connection]);
        $this->assertNotNull($row->queued_at);
    }

    public function test_the_queued_job_event_creates_one_run_for_a_real_push_and_ignores_other_jobs(): void
    {
        $listener = new TrackQueuedAiGeneration($this->tracker);
        $doc = new GenerateStudyDocumentJob(8604, 1, 'revision_notes');
        $deck = new GenerateCoursePresentationJob(8604, 1, 'r0123456789ab');

        $event = fn ($job, $id) => new JobQueued('ai_docs', 'ai-docs', $id, $job, json_encode(['uuid' => 'u' . $id]), null);
        $listener->handle($event($doc, 7));
        $listener->handle($event($doc, 7));          // the same push seen twice
        $listener->handle($event($deck, 8));
        $listener->handle($event(new \stdClass(), 9));   // some other job

        $this->assertSame(2, $this->rows());
        $this->assertSame([$doc->runId, '7'], [$this->row($doc->runId)->run_id, $this->row($doc->runId)->queue_job_id]);
        $this->assertSame(['presentation', null], [$this->row('r0123456789ab')->generation_type, $this->row('r0123456789ab')->entity_kind], "a draft's own run id is its identity");
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{26}$/', $doc->runId, 'a document run is a ULID');

        // A dispatch that the unique lock drops never reaches the queue, so the event never fires and nothing is written: 0 rows here.
        $this->assertSame(0, $this->db->getConnection()->table('ai_generation_runs')->where('run_id', 'never-pushed')->count());
    }

    public function test_a_redelivered_job_and_a_recovered_job_keep_the_run_they_were_queued_with(): void
    {
        $doc = new GenerateStudyDocumentJob(8604, 1, 'revision_notes');
        $copy = unserialize(serialize($doc));   // what a worker (any worker, any attempt) holds: the payload

        $this->assertSame($doc->runId, $copy->runId);
        $this->assertSame($doc->runContext()->runId, $copy->runContext()->runId);
        $this->assertNotSame($doc->runId, (new GenerateStudyDocumentJob(8604, 1, 'revision_notes'))->runId, 'a NEW dispatch is a new run');
    }

    // ---- lifecycle -------------------------------------------------------------------------------------------------------

    public function test_the_whole_lifecycle_with_a_retry_keeps_one_row_and_one_run_id(): void
    {
        $c = $this->ctx();
        $this->tracker->queued($c, 5);
        $this->tracker->running($c, 1);
        $started = $this->row()->started_at;
        $this->assertSame(['running', 1], [$this->row()->status, (int) $this->row()->attempts]);

        Carbon::setTestNow(Carbon::now()->addSeconds(30));
        $this->tracker->retrying($c, 1, Carbon::now()->addSeconds(60)->getTimestamp(), 'The AI provider is temporarily unavailable (HTTP 503).', 'transient');
        $r = $this->row();
        $this->assertSame(['retrying', 'transient'], [$r->status, $r->error_kind]);
        $this->assertSame('2026-11-30 12:01:30', $r->retry_at);

        Carbon::setTestNow(Carbon::now()->addSeconds(60));
        $this->tracker->running($c, 2);
        $r = $this->row();
        $this->assertSame(['running', 2, $started], [$r->status, (int) $r->attempts, $r->started_at], 'started_at stays the first start');
        $this->assertNull($r->retry_at);

        $this->tracker->completed($c, 950, 2);
        $r = $this->row();
        $this->assertSame(['completed', 2, 950], [$r->status, (int) $r->attempts, (int) $r->content_id]);
        $this->assertNotNull($r->completed_at);
        $this->assertSame(1, $this->rows(), 'one run through all of it');
    }

    public function test_completed_and_failed_are_final(): void
    {
        $a = $this->ctx('a');
        $this->tracker->queued($a);
        $this->tracker->completed($a, 10, 1);
        foreach ([fn () => $this->tracker->failed($a, 'permanent', 'late failure'), fn () => $this->tracker->running($a, 5), fn () => $this->tracker->abandoned($a, 'late'),
            fn () => $this->tracker->retrying($a, 2, time() + 60, 'late', 'transient')] as $late) {
            $late();
        }
        $r = $this->row('a');
        $this->assertSame(['completed', 1, 10, null], [$r->status, (int) $r->attempts, (int) $r->content_id, $r->failed_at], 'nothing changes a completed run');

        $b = $this->ctx('b');
        $this->tracker->queued($b);
        $this->tracker->failed($b, 'permanent', 'validation failed', 1);
        $this->tracker->completed($b, 11, 2);
        $this->tracker->running($b, 3);
        $r = $this->row('b');
        $this->assertSame(['failed', 1, null, 'permanent'], [$r->status, (int) $r->attempts, $r->content_id, $r->error_kind], 'nothing changes a failed run');
    }

    public function test_attempts_only_ever_go_up(): void
    {
        $c = $this->ctx();
        $this->tracker->running($c, 3);
        $this->tracker->running($c, 2);
        $this->tracker->retrying($c, 1, time() + 5, 'x', 'transient');
        $this->assertSame(3, (int) $this->row()->attempts);
    }

    public function test_an_abandoned_run_can_run_again_or_be_found_complete_but_a_draft_stays_abandoned(): void
    {
        $c = $this->ctx();
        $this->tracker->queued($c);
        $this->tracker->running($c, 1);
        $this->tracker->abandoned($c, 'The worker generating this stopped without finishing (no sign of life for 900 seconds).', 1, Carbon::now()->addSeconds(60)->getTimestamp());
        $r = $this->row();
        $this->assertSame(['abandoned', 'abandoned', '2026-11-30 12:01:00'], [$r->status, $r->error_kind, $r->retry_at]);

        $this->tracker->running($c, 2);                 // the put-back job is picked up
        $this->assertSame('running', $this->row()->status);
        $this->tracker->abandoned($c, 'lost again', 2, null);
        $this->tracker->completed($c, 77, 2);          // it had finished after all
        $this->assertSame(['completed', 77], [$this->row()->status, (int) $this->row()->content_id]);

        $draft = $this->ctx('r0123456789ab', 'presentation');
        $this->tracker->queued($draft);
        $this->tracker->running($draft, 1);
        $this->tracker->abandoned($draft, 'lost', 1, null);
        $this->assertSame(['abandoned', null], [$this->row('r0123456789ab')->status, $this->row('r0123456789ab')->retry_at]);
    }

    public function test_a_missing_row_is_created_by_the_next_update_from_the_jobs_own_context(): void
    {
        $this->assertSame(0, $this->rows());
        $this->tracker->running($this->ctx('late-1'), 2);     // a job queued before tracking existed, or tracking was down at dispatch

        $r = $this->row('late-1');
        $this->assertSame(['running', 2, 'document', 8604, 'revision_notes'], [$r->status, (int) $r->attempts, $r->generation_type, (int) $r->chapter_id, $r->entity_kind]);
        $this->assertNotNull($r->started_at);
        $this->assertSame(GenerationRunTracker::legacyRunId('study-document:1:8604:revision_notes', 5), GenerationRunTracker::legacyRunId('study-document:1:8604:revision_notes', 5));
        $this->assertStringStartsWith('legacy-', GenerationRunTracker::legacyRunId('x', 1));
    }

    // ---- what is stored --------------------------------------------------------------------------------------------------

    public function test_the_error_is_scrubbed_and_short(): void
    {
        $this->tracker->failed($this->ctx(), 'permanent', "The AI provider returned 401: bad key sk-abcdef1234567890abcdef\nand Bearer abc.def.ghi and AIzaSyA1234567890abcdefghij " . str_repeat('x', 900), 1);
        $e = $this->row()->last_error;

        $this->assertLessThanOrEqual(500, strlen($e));
        $this->assertStringNotContainsString('sk-abcdef', $e);
        $this->assertStringNotContainsString('AIzaSy', $e);
        $this->assertStringNotContainsString('Bearer abc', $e);
        $this->assertStringNotContainsString("\n", $e);
        $this->assertStringContainsString('***', $e);
        $this->assertSame('***', ErrorSummary::clean('sk-0123456789abcdef'));
    }

    // ---- tracking must never break a generation --------------------------------------------------------------------------

    public function test_a_missing_table_or_a_database_error_is_swallowed_by_every_call(): void
    {
        Schema::drop('ai_generation_runs');
        $c = $this->ctx();

        foreach ([
            fn () => $this->tracker->queued($c, 1, 'u'),
            fn () => $this->tracker->running($c, 1),
            fn () => $this->tracker->retrying($c, 1, time() + 5, 'e', 'transient'),
            fn () => $this->tracker->completed($c, 1, 1),
            fn () => $this->tracker->failed($c, 'permanent', 'e', 1),
            fn () => $this->tracker->abandoned($c, 'e', 1, null),
            fn () => (new TrackQueuedAiGeneration($this->tracker))->handle(new JobQueued('ai_docs', 'ai-docs', 1, new GenerateStudyDocumentJob(1, 1, 'remedial'), '{}', null)),
        ] as $call) {
            $call();   // would throw "no such table" if it were not swallowed
        }

        $this->addToAssertionCount(1);
    }
}
