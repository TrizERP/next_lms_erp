<?php

namespace Tests\Unit\Queue;

use App\Jobs\GenerateStudyDocumentJob;
use App\Services\Queue\QueuedJobWatch;
use App\Services\StudyDeck\Documents\DocumentKind;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/**
 * A study document that never reached a worker must say so; one a worker holds, however long, must not.
 *
 * NO LIVE DATABASE: plain PHPUnit TestCase plus an in-memory sqlite with only the tables the watch reads. The queue payloads are made
 * by serialising the real job class, so the matching is tested against the format Laravel really stores.
 */
class QueuedJobWatchTest extends TestCase
{
    private const TENANT = 1;
    private const CHAPTER = 8604;

    private Capsule $db;
    private QueuedJobWatch $watch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();

        $app = new Container();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $app->instance('config', new Config([
            'queue' => [
                'default' => 'database',
                'connections' => [
                    'ai_docs' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'ai-docs', 'retry_after' => 3700],
                    'ai_decks' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'ai-decks', 'retry_after' => 7300],
                    'course_presentation' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'course-presentation', 'retry_after' => 7300],
                ],
            ],
        ]));
        $app->instance('cache', new Repository(new ArrayStore()));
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
        $schema->create('failed_jobs', function ($t) {
            $t->increments('id');
            $t->string('queue');
            $t->text('payload');
            $t->string('failed_at');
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

        $this->watch = new QueuedJobWatch();
    }

    private function payload(int $chapter = self::CHAPTER, string $kind = 'revision_notes', int $tenant = self::TENANT): string
    {
        $job = new GenerateStudyDocumentJob($chapter, $tenant, $kind);

        return json_encode([
            'displayName' => GenerateStudyDocumentJob::class,
            'data' => ['commandName' => GenerateStudyDocumentJob::class, 'command' => serialize($job)],
        ]);
    }

    private function queue(array $over = []): int
    {
        return (int) $this->db->getConnection()->table('jobs')->insertGetId($over + [
            'queue' => 'ai-docs',
            'payload' => $this->payload(),
            'attempts' => 0,
            'reserved_at' => null,
            // A job nobody has touched became available when it was created.
            'available_at' => $over['created_at'] ?? time(),
            'created_at' => time(),
        ]);
    }

    public function test_a_job_queued_minutes_ago_is_queued_not_failed(): void
    {
        $this->queue(['created_at' => time() - 5 * 60]);

        $this->assertSame('queued', $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes)['state']);
    }

    public function test_the_pools_and_the_legacy_queue_are_routed_and_watched(): void
    {
        $doc = new GenerateStudyDocumentJob(self::CHAPTER, self::TENANT, 'revision_notes');
        $this->assertSame('ai_docs', $doc->connection);
        $this->assertSame('ai-docs', $doc->queue);
        $this->assertGreaterThan($doc->timeout, (int) config('queue.connections.ai_docs.retry_after'));

        $deck = new \App\Jobs\GenerateCoursePresentationJob(self::CHAPTER, self::TENANT, 'r0123456789ab');
        $this->assertSame('ai_decks', $deck->connection);
        $this->assertSame('ai-decks', $deck->queue);
        $this->assertGreaterThan($deck->timeout, (int) config('queue.connections.ai_decks.retry_after'));

        // A job queued before the pools existed still sits in the legacy queue and must keep its true status.
        $this->queue(['queue' => 'course-presentation', 'created_at' => time() - 31 * 60]);
        $this->assertSame('failed', $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes)['state']);
    }

    public function test_an_unreserved_job_older_than_thirty_minutes_fails_with_the_worker_message_and_can_be_retried(): void
    {
        $this->queue(['created_at' => time() - 31 * 60]);

        $status = $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes);

        $this->assertSame('failed', $status['state']);
        $this->assertSame(QueuedJobWatch::WORKER_NOT_RUNNING, $status['error']);
        $this->assertTrue($status['retryable']);
        $this->assertTrue(QueuedJobWatch::isWorkerFailure($status['error']));
    }

    public function test_a_reserved_job_is_never_failed_however_long_it_has_run(): void
    {
        $this->queue(['created_at' => time() - 3 * 3600, 'reserved_at' => time() - 2 * 3600, 'attempts' => 1]);

        $this->assertSame('running', $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes)['state']);
    }

    public function test_a_stored_document_wins_over_an_old_queued_job(): void
    {
        $this->queue(['created_at' => time() - 3 * 3600]);
        $this->db->getConnection()->table('content_master')->insert([
            'chapter_id' => self::CHAPTER,
            'sub_institute_id' => self::TENANT,
            'content_category' => DocumentKind::RevisionNotes->category(),
            'filename' => 'study_revision_notes_chapter_all_0123456789ab.pdf',
        ]);

        $stored = $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes);

        $this->assertSame('stored', $stored['state']);
        $this->assertArrayHasKey('content_id', $stored);
    }

    public function test_the_jobs_own_failure_note_wins(): void
    {
        $this->queue(['created_at' => time() - 3 * 3600]);
        \Illuminate\Support\Facades\Cache::put(GenerateStudyDocumentJob::failureKey(self::TENANT, self::CHAPTER, 'revision_notes'), 'The AI provider returned 402.');

        $status = $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes);

        $this->assertSame('failed', $status['state']);
        $this->assertSame('The AI provider returned 402.', $status['error']);
        $this->assertTrue($status['retryable'], 'the teacher may retry a failure the job itself reported');
    }

    public function test_another_chapter_kind_or_school_is_not_matched(): void
    {
        $this->queue(['created_at' => time() - 31 * 60, 'payload' => $this->payload(9999)]);
        $this->queue(['created_at' => time() - 31 * 60, 'payload' => $this->payload(self::CHAPTER, 'remedial')]);
        $this->queue(['created_at' => time() - 31 * 60, 'payload' => $this->payload(self::CHAPTER, 'revision_notes', 2)]);

        // None of those is THIS document's job, and nothing is stored or reported for it: it is lost, not "generating for ever".
        $status = $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes);
        $this->assertSame('failed', $status['state']);
        $this->assertTrue($status['retryable']);
        $this->assertStringContainsString('no longer queued', $status['error']);
    }

    public function test_a_job_that_left_the_queue_through_failed_jobs_is_a_retryable_failure(): void
    {
        $this->db->getConnection()->table('failed_jobs')->insert([
            'queue' => 'course-presentation',
            'payload' => $this->payload(),
            'failed_at' => date('Y-m-d H:i:s'),
        ]);

        $status = $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes);

        $this->assertSame('failed', $status['state']);
        $this->assertTrue($status['retryable']);
    }

    public function test_retry_keeps_the_queued_job_and_only_restarts_its_wait(): void
    {
        $id = $this->queue(['created_at' => time() - 31 * 60]);

        $after = $this->watch->retryStudyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes, 1, '2026', null);

        $this->assertSame('queued', $after['state']);
        $this->assertSame(1, $this->db->getConnection()->table('jobs')->count(), 'no second copy, nothing deleted');
        $this->assertGreaterThan(time() - 60, (int) $this->db->getConnection()->table('jobs')->where('id', $id)->value('created_at'));
    }

    public function test_retry_ignores_a_job_still_inside_its_wait_and_retries_one_that_failed_for_another_reason(): void
    {
        $id = $this->queue(['created_at' => time() - 5 * 60]);
        $created = (int) $this->db->getConnection()->table('jobs')->where('id', $id)->value('created_at');

        $young = $this->watch->retryStudyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes, 1, '2026', null);
        $this->assertSame('queued', $young['state']);
        $this->assertSame($created, (int) $this->db->getConnection()->table('jobs')->where('id', $id)->value('created_at'));

        \Illuminate\Support\Facades\Cache::put(GenerateStudyDocumentJob::failureKey(self::TENANT, self::CHAPTER, 'revision_notes'), 'Validation failed.');
        // A failure the job reported is retryable now; the job that is waiting stays the only one (no second copy) and the old note clears.
        $other = $this->watch->retryStudyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes, 1, '2026', null);
        $this->assertSame('queued', $other['state']);
        $this->assertSame(1, $this->db->getConnection()->table('jobs')->count());
    }

    public function test_retry_does_not_touch_a_job_a_worker_holds(): void
    {
        $id = $this->queue(['created_at' => time() - 3 * 3600, 'reserved_at' => time() - 600]);
        $created = (int) $this->db->getConnection()->table('jobs')->where('id', $id)->value('created_at');

        $after = $this->watch->retryStudyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes, 1, '2026', null);

        $this->assertSame('running', $after['state']);
        $this->assertSame($created, (int) $this->db->getConnection()->table('jobs')->where('id', $id)->value('created_at'));
    }

    public function test_failed_run_in_tracking_table_reports_failed_even_without_cache_note(): void
    {
        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('ai_generation_runs', function ($t) {
            $t->increments('id');
            $t->string('generation_type');
            $t->integer('sub_institute_id');
            $t->integer('chapter_id');
            $t->string('entity_kind')->nullable();
            $t->string('status');
            $t->text('last_error')->nullable();
        });
        $this->db->getConnection()->table('ai_generation_runs')->insert([
            'generation_type' => 'document',
            'sub_institute_id' => self::TENANT,
            'chapter_id' => self::CHAPTER,
            'entity_kind' => 'revision_notes',
            'status' => 'failed',
            'last_error' => 'This chapter has no extracted textbook text yet.',
        ]);

        $status = $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes);

        $this->assertSame('failed', $status['state']);
        $this->assertSame('This chapter has no extracted textbook text yet.', $status['error']);
    }

    public function test_missing_curriculum_text_reports_failed_instead_of_running(): void
    {
        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('semantic_intelligence', function ($t) {
            $t->increments('id');
            $t->integer('chapter_id');
            $t->integer('extraction_id')->nullable();
        });
        $schema->create('document_extractions', function ($t) {
            $t->increments('id');
            $t->text('md_content')->nullable();
        });

        $status = $this->watch->studyDocument(self::TENANT, self::CHAPTER, DocumentKind::RevisionNotes);

        $this->assertSame('failed', $status['state']);
        $this->assertFalse($status['retryable']);
        $this->assertStringContainsString('Curriculum / textbook content is not available', $status['error']);
    }
}
