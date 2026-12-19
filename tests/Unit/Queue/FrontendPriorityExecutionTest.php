<?php

namespace Tests\Unit\Queue;

use App\Console\Commands\AiRunPriorityScopeCommand;
use App\Jobs\GenerateChapterAssessmentJob;
use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Jobs\Middleware\OneAfterAnother;
use App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline;
use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\AI\Pipeline\SharedPipelineStore;
use App\Services\Lms\ChapterQuestionBankFiller;
use App\Services\Mcp\McpRequestContext;
use App\Services\Mcp\QuestionPaperAssemblyService;
use App\Services\Queue\AiJobRecovery;
use App\Services\Queue\GenerationProgress;
use App\Services\Queue\GenerationRunTracker;
use App\Services\Queue\JobHeartbeat;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Verifies frontend priority execution fixes across Teach & Learn and Exam & Assessment without touching live MySQL.
 */
class FrontendPriorityExecutionTest extends TestCase
{
    private const TENANT = 1;

    private Capsule $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();

        $config = new Config([
            'queue' => [
                'default' => 'database',
                'connections' => [
                    'ai_docs' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'ai-docs', 'retry_after' => 3900],
                    'ai_decks' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'ai-decks', 'retry_after' => 7500],
                    'course_presentation' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'course-presentation', 'retry_after' => 7500],
                ],
            ],
            'ai_queue' => [
                'disable_auto_spawn' => true,
                'recovery' => ['enabled' => false],
                'docs' => ['heartbeat_stale_seconds' => 900, 'max_attempts' => 3],
                'decks' => ['heartbeat_stale_seconds' => 900, 'max_attempts' => 3],
            ],
            'exam_paper_types' => require __DIR__ . '/../../../config/exam_paper_types.php',
        ]);

        $cache = new Repository(new ArrayStore());
        $app = new Container();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $app->instance('config', $config);
        $app->instance('cache', $cache);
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
        $schema->create('ai_generation_runs', function ($t) {
            $t->increments('id');
            $t->string('run_id')->unique();
            $t->string('generation_type');
            $t->integer('sub_institute_id');
            $t->integer('chapter_id');
            $t->string('entity_kind')->nullable();
            $t->string('queue_name')->nullable();
            $t->string('queue_connection')->nullable();
            $t->string('queue_job_id')->nullable();
            $t->string('job_uuid')->nullable();
            $t->string('status')->default('queued');
            $t->integer('attempts')->default(0);
            $t->timestamp('queued_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('retry_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('failed_at')->nullable();
            $t->integer('content_id')->nullable();
            $t->string('error_kind')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
        });
        $schema->create('chapter_master', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->integer('standard_id')->default(9);
            $t->integer('subject_id')->default(10);
            $t->string('chapter_name');
        });
        $schema->create('standard', function ($t) {
            $t->increments('id');
            $t->string('name');
        });
        $schema->create('subject', function ($t) {
            $t->increments('id');
            $t->string('subject_name');
        });
        $schema->create('lms_question_master', function ($t) {
            $t->increments('id');
            $t->integer('chapter_id');
        });
        $schema->create('question_paper', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->integer('standard_id');
            $t->integer('subject_id');
            $t->string('exam_type');
            $t->text('question_ids')->nullable();
        });
        $schema->create('school_setup', function ($t) {
            $t->increments('id');
        });
        $schema->create('question_type_master', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id')->nullable();
            $t->string('question_type')->nullable();
            $t->integer('status')->default(1);
        });

        SharedPipelineStore::resetSchemaCacheForTests();
    }

    private function payloadFor(object $job): string
    {
        return (string) json_encode([
            'displayName' => get_class($job),
            'data' => ['commandName' => get_class($job), 'command' => serialize($job)],
        ]);
    }

    public function test_parse_scope_extracts_study_documents_assessments_and_decks(): void
    {
        $doc = AiJobRecovery::parseScope($this->payloadFor(new GenerateStudyDocumentJob(8632, 1, 'remedial')));
        $assessment = AiJobRecovery::parseScope($this->payloadFor(new GenerateChapterAssessmentJob(1, 8632, 10)));
        $deck = AiJobRecovery::parseScope($this->payloadFor(new GenerateCoursePresentationJob(8632, 1, 'r1234abcd')));

        $this->assertSame(['pool' => 'docs', 'tenant' => 1, 'chapter' => 8632, 'variant' => 'remedial'], array_intersect_key($doc ?? [], array_flip(['pool', 'tenant', 'chapter', 'variant'])));
        $this->assertSame(['pool' => 'docs', 'tenant' => 1, 'chapter' => 8632, 'variant' => 'assessment'], array_intersect_key($assessment ?? [], array_flip(['pool', 'tenant', 'chapter', 'variant'])));
        $this->assertSame(['pool' => 'decks', 'tenant' => 1, 'chapter' => 8632, 'variant' => 'r1234abcd'], array_intersect_key($deck ?? [], array_flip(['pool', 'tenant', 'chapter', 'variant'])));
    }

    public function test_stale_reserved_job_does_not_block_worker_launch_check(): void
    {
        $staleJob = new GenerateStudyDocumentJob(8600, self::TENANT, 'revision_notes');
        $this->db->getConnection()->table('jobs')->insert([
            'queue' => 'ai-docs',
            'payload' => $this->payloadFor($staleJob),
            'attempts' => 1,
            'reserved_at' => time() - 3600,
            'available_at' => time() - 3600,
            'created_at' => time() - 3600,
        ]);

        $method = new ReflectionMethod(BackgroundTick::class, 'hasLiveReservedWorker');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke(null, ['ai-docs']));

        (new JobHeartbeat())->claim(GenerateStudyDocumentJob::heartbeatKey(self::TENANT, 8600, 'revision_notes'), 'docs', 1);
        $this->assertTrue($method->invoke(null, ['ai-docs']));
    }

    public function test_one_after_another_skips_backlog_wait_for_priority_chapter_but_keeps_priority_order(): void
    {
        $now = time();
        $this->db->getConnection()->table('jobs')->insert([
            ['id' => 5, 'queue' => 'ai-docs', 'payload' => $this->payloadFor(new GenerateStudyDocumentJob(1001, self::TENANT, 'revision_notes')), 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 60, 'created_at' => $now - 60],
            ['id' => 199, 'queue' => 'ai-docs', 'payload' => $this->payloadFor(new GenerateStudyDocumentJob(8632, self::TENANT, 'revision_notes')), 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 10, 'created_at' => $now - 10],
        ]);
        $this->db->getConnection()->table(GenerationRunTracker::TABLE)->insert([
            ['run_id' => 'r-backlog', 'generation_type' => 'document', 'sub_institute_id' => self::TENANT, 'chapter_id' => 1001, 'entity_kind' => 'revision_notes', 'queue_connection' => 'ai_docs', 'queue_job_id' => '5', 'status' => 'queued'],
        ]);

        $middleware = new OneAfterAnother(self::TENANT, GenerateStudyDocumentJob::heartbeatKey(self::TENANT, 8632, 'remedial'));
        $method = new ReflectionMethod($middleware, 'earlierTaskWaiting');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($middleware, 200, 8632));

        BackgroundTick::markPriorityChapters(self::TENANT, [8632]);
        $this->assertFalse($method->invoke($middleware, 200, 8632));

        $this->db->getConnection()->table(GenerationRunTracker::TABLE)->insert([
            ['run_id' => 'r-prio-first', 'generation_type' => 'document', 'sub_institute_id' => self::TENANT, 'chapter_id' => 8632, 'entity_kind' => 'revision_notes', 'queue_connection' => 'ai_docs', 'queue_job_id' => '199', 'status' => 'queued'],
        ]);
        $this->assertTrue($method->invoke($middleware, 200, 8632));
    }

    public function test_generation_progress_counts_only_priority_jobs_ahead_of_priority_chapter(): void
    {
        $now = time();
        for ($i = 1; $i <= 5; $i++) {
            $this->db->getConnection()->table('jobs')->insert([
                'id' => $i,
                'queue' => 'ai-docs',
                'payload' => $this->payloadFor(new GenerateStudyDocumentJob(1000 + $i, self::TENANT, 'revision_notes')),
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $now - 100,
                'created_at' => $now - 100,
            ]);
        }

        $run = (object) ['sub_institute_id' => self::TENANT, 'chapter_id' => 8632, 'queue_job_id' => '50'];
        $progress = new GenerationProgress();
        $method = new ReflectionMethod($progress, 'jobsAhead');
        $method->setAccessible(true);

        $this->assertSame(5, $method->invoke($progress, $run));

        BackgroundTick::markPriorityChapters(self::TENANT, [8632]);
        $this->assertSame(0, $method->invoke($progress, $run));
    }

    public function test_priority_scope_runner_picks_selected_chapter_ahead_of_backlog(): void
    {
        $now = time();
        $this->db->getConnection()->table('jobs')->insert([
            ['id' => 10, 'queue' => 'ai-docs', 'payload' => $this->payloadFor(new GenerateStudyDocumentJob(1001, self::TENANT, 'revision_notes')), 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 500, 'created_at' => $now - 500],
            ['id' => 50, 'queue' => 'ai-docs', 'payload' => $this->payloadFor(new GenerateChapterAssessmentJob(self::TENANT, 8632, 1)), 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 10, 'created_at' => $now - 10],
        ]);

        $cmd = new AiRunPriorityScopeCommand();
        $method = new ReflectionMethod($cmd, 'findNextPriorityRow');
        $method->setAccessible(true);

        $picked = $method->invoke($cmd, self::TENANT, [8632], 'jobs', ['ai-docs']);
        $this->assertNotNull($picked);
        $this->assertSame(50, (int) $picked->id);
    }

    public function test_exam_assessment_allows_prioritizing_completed_loop_and_reports_active_state(): void
    {
        $this->db->getConnection()->table('standard')->insert(['id' => 9, 'name' => 'Standard 9']);
        $this->db->getConnection()->table('subject')->insert(['id' => 10, 'subject_name' => 'Hindi-A']);
        $this->db->getConnection()->table('chapter_master')->insert([
            'id' => 8632,
            'sub_institute_id' => self::TENANT,
            'standard_id' => 9,
            'subject_id' => 10,
            'chapter_name' => 'मैं और मेरा देश',
        ]);

        $pipeline = (new \ReflectionClass(ExamAssessmentSequencePipeline::class))->newInstanceWithoutConstructor();
        Cache::put('ea-queue:' . self::TENANT, [
            'status' => 'completed',
            'index' => 1,
            'chapters' => [['id' => 1001, 'name' => 'Old', 'standard_id' => 9, 'standard' => 'Standard 9', 'subject_id' => 10, 'subject' => 'Hindi-A', 'state' => 'done', 'papers' => 9]],
            'agent_statuses' => [],
        ], 3600);

        $this->assertFalse($pipeline->hasRunningQueueFor(self::TENANT));

        $state = $pipeline->prioritizeQueue(self::TENANT, 8632);
        $this->assertSame('queued', $state['priority']['state'] ?? null);
        $this->assertSame(8632, $state['priority']['chapter_id'] ?? null);
        $this->assertTrue($pipeline->hasRunningQueueFor(self::TENANT));
    }

    public function test_shared_pipeline_store_shares_state_across_cache_resets_and_serializes_locks(): void
    {
        SharedPipelineStore::put('ea-queue:1', ['status' => 'running', 'index' => 12]);
        Cache::forget('ea-queue:1');

        $loaded = SharedPipelineStore::get('ea-queue:1');
        $this->assertSame(['status' => 'running', 'index' => 12], $loaded);

        $lockA = SharedPipelineStore::lock('ea-queue-run:1', 60);
        $lockB = SharedPipelineStore::lock('ea-queue-run:1', 60);
        $this->assertTrue($lockA->get());
        $this->assertFalse($lockB->get());
        $lockA->release();
        $this->assertTrue($lockB->get());
        $lockB->release();
    }

    public function test_start_queue_hydrates_already_completed_chapters_instead_of_resetting_to_zero(): void
    {
        $this->db->getConnection()->table('standard')->insert(['id' => 9, 'name' => 'Standard 9']);
        $this->db->getConnection()->table('subject')->insert(['id' => 10, 'subject_name' => 'Hindi-A']);
        $this->db->getConnection()->table('chapter_master')->insert([
            ['id' => 101, 'sub_institute_id' => self::TENANT, 'standard_id' => 9, 'subject_id' => 10, 'chapter_name' => 'Done Chapter'],
            ['id' => 102, 'sub_institute_id' => self::TENANT, 'standard_id' => 9, 'subject_id' => 10, 'chapter_name' => 'Next Chapter'],
        ]);

        // Seed 90 questions + 9 papers (matching config exam_paper_types defaults) for chapter 101.
        $qRows = [];
        for ($i = 1; $i <= 90; $i++) {
            $qRows[] = ['id' => $i, 'chapter_id' => 101];
        }
        $this->db->getConnection()->table('lms_question_master')->insert($qRows);

        $types = app(QuestionPaperAssemblyService::class)->paperTypes(self::TENANT);
        foreach ($types as $idx => $type) {
            $slice = range($idx * 10 + 1, $idx * 10 + 10);
            $this->db->getConnection()->table('question_paper')->insert([
                'sub_institute_id' => self::TENANT,
                'standard_id' => 9,
                'subject_id' => 10,
                'exam_type' => $type,
                'question_ids' => implode(',', $slice),
            ]);
        }

        $pipeline = (new \ReflectionClass(ExamAssessmentSequencePipeline::class))->newInstanceWithoutConstructor();
        $ctx = new McpRequestContext(1, 'admin', self::TENANT, [self::TENANT], 1, 1, null, null, true, false);
        $state = $pipeline->startQueue(self::TENANT, $ctx, [101, 102], []);

        $this->assertSame('running', $state['status']);
        $this->assertSame(1, $state['index']);
        $this->assertSame('done', $state['chapters'][0]['state']);
        $this->assertSame(count($types), $state['chapters'][0]['papers']);
        $this->assertSame('pending', $state['chapters'][1]['state']);
        $this->assertSame(102, $state['current_chapter']['id'] ?? null);
        $this->assertSame(1, $state['progress']['chapters']['done']);
        $this->assertSame(count($types), $state['progress']['chapters']['papers_saved']);
    }
}
