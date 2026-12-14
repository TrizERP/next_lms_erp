<?php

namespace Tests\Feature\Documents;

use App\Http\Controllers\api\v1\DocumentController;
use App\Jobs\ProcessDocumentPipelineJob;
use App\Models\Documents\DocumentHistory;
use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineException;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineLocks;
use App\Services\Documents\Extraction\TextExtractionManager;
use App\Services\Documents\Understanding\LocalCurriculumDetector;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CurriculumPdfPipelineIntegrationTest extends TestCase
{
    private string $bootDb = '';
    private string $workRoot = '';
    /** @var array<string,string|false> */
    private array $savedEnv = [];

    public function createApplication()
    {
        $this->bootDb = (string) tempnam(sys_get_temp_dir(), 'curric-pdf-db-');
        $pdo = new \PDO('sqlite:' . $this->bootDb);
        $pdo->exec('CREATE TABLE custom_module_tables (id INTEGER PRIMARY KEY, module_name TEXT, access_link TEXT)');
        unset($pdo);

        foreach ([
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->bootDb,
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '1',
            'QUEUE_CONNECTION' => 'database',
            'GEMINI_API_KEY' => '',
        ] as $k => $v) {
            $this->savedEnv[$k] = getenv($k);
            putenv("{$k}={$v}");
            $_ENV[$k] = $_SERVER[$k] = $v;
        }

        // Env keeps a static dotenv repository from the first app booted in the process. When an
        // earlier test class already booted the app, it would still hold the .env mysql values and
        // ignore the overrides above, so the route file's custom_module_tables query hit port 1.
        \Illuminate\Support\Env::enablePutenv();

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->workRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'laravel-curric-work-' . Str::uuid()->toString();
        mkdir($this->workRoot, 0770, true);

        Storage::fake('local');

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => $this->bootDb, 'prefix' => ''],
            'queue.default' => 'database',
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'sqlite', 'table' => 'failed_jobs'],
            'cache.default' => 'array',
            'logging.default' => 'null',
            'idms.disk' => 'local',
            'idms.ai_enabled' => false,
            'pdf_engine.enabled' => true,
            'pdf_engine.dir' => dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'pdf-engine',
            'pdf_engine.node' => 'node',
            'pdf_engine.work_dir' => $this->workRoot,
            'pdf_engine.artifact_disk' => 'local',
            'pdf_engine.ocr_concurrency' => 1,
            'pdf_engine.queue_connection' => null,
            'pdf_engine.progress_throttle_seconds' => 1,
        ]);
        DB::purge('sqlite');
        $this->app->forgetInstance('queue.failer');
        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'Refusing to run against non-SQLite database.');

        // Emulate MySQL's JSON_OVERLAPS() on SQLite so DocumentMaster::visibleTo() and DocumentDuplicateDetector run cleanly.
        DB::connection()->getPdo()->sqliteCreateFunction('JSON_OVERLAPS', function (?string $a, ?string $b): int {
            $arrA = json_decode((string) $a, true);
            $arrB = json_decode((string) $b, true);
            if (!is_array($arrA) || !is_array($arrB)) {
                return 0;
            }

            return array_intersect($arrA, $arrB) !== [] ? 1 : 0;
        }, 2);

        $this->createIsolatedSchema();
    }

    protected function tearDown(): void
    {
        $this->deleteDir($this->workRoot);
        parent::tearDown();

        foreach ($this->savedEnv as $k => $v) {
            if ($v === false) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv("{$k}={$v}");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }
        }
        if ($this->bootDb !== '' && is_file($this->bootDb)) {
            @unlink($this->bootDb);
        }
    }

    private function createIsolatedSchema(): void
    {
        Schema::create('document_master', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('sub_institute_id')->default(1);
            $t->string('title');
            $t->string('original_file_name');
            $t->string('mime_type');
            $t->unsignedBigInteger('size')->default(0);
            $t->string('checksum_sha256', 64);
            $t->string('storage_path', 500);
            $t->string('preview_path', 500)->nullable();
            $t->unsignedInteger('current_version')->default(1);
            $t->string('document_type', 100)->nullable();
            $t->string('declared_type', 24)->nullable();
            $t->string('category', 100)->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('subject', 255)->nullable();
            $t->date('document_date')->nullable();
            $t->string('academic_year', 20)->nullable();
            $t->string('organization', 255)->nullable();
            $t->string('project', 255)->nullable();
            $t->string('lifecycle_status', 32)->default('active');
            $t->text('summary')->nullable();
            $t->decimal('confidence', 3, 2)->nullable();
            $t->text('people')->nullable();
            $t->text('keywords')->nullable();
            $t->longText('extracted_text')->nullable();
            $t->text('tags_text')->nullable();
            $t->text('tags')->nullable();
            $t->text('tag_names')->nullable();
            $t->binary('embedding')->nullable();
            $t->unsignedBigInteger('owner_id');
            $t->string('visibility', 32)->default('organization');
            $t->text('view_principals')->nullable();
            $t->text('permissions')->nullable();
            $t->string('processing_status', 32)->default('pending');
            $t->text('processing_error')->nullable();
            $t->text('warnings')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        (require base_path('database/migrations/2026_10_02_150001_create_document_history_table.php'))->up();
        (require base_path('database/migrations/2026_12_11_000001_create_document_pdf_extractions_table.php'))->up();
        CurriculumPdfPipelineService::resetTableCache();

        Schema::create('jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });

        Schema::create('failed_jobs', function ($t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });

        Schema::create('hrms_departments', function ($t) {
            $t->increments('id');
            $t->string('department')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedInteger('sub_institute_id')->nullable();
        });
        DB::table('hrms_departments')->insert(['id' => 1, 'department' => 'Academics', 'status' => 1, 'sub_institute_id' => 7]);

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'name' => 'Teacher']);

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedInteger('user_profile_id')->default(1);
            $t->unsignedInteger('department_id')->nullable();
            $t->unsignedInteger('sub_institute_id')->default(7);
            $t->tinyInteger('is_admin')->default(0);
        });
        DB::table('tbluser')->insert([
            ['id' => 10, 'first_name' => 'Asha', 'last_name' => 'Teacher', 'user_profile_id' => 1, 'department_id' => 1, 'sub_institute_id' => 7, 'is_admin' => 0],
            ['id' => 20, 'first_name' => 'Other', 'last_name' => 'Tenant', 'user_profile_id' => 1, 'department_id' => 1, 'sub_institute_id' => 8, 'is_admin' => 0],
        ]);
    }

    private function fixture(string ...$parts): string
    {
        return dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'pdf-engine'
            . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
    }

    private function seedDocument(string $fixturePath, array $attrs = []): DocumentMaster
    {
        $bytes = (string) file_get_contents($fixturePath);
        $storage = app(DocumentStorageService::class);
        $stored = $storage->storeContent($bytes, 'pdf');

        $doc = DocumentMaster::create(array_merge([
            'sub_institute_id' => 7,
            'title' => pathinfo($fixturePath, PATHINFO_FILENAME),
            'original_file_name' => basename($fixturePath),
            'mime_type' => 'application/pdf',
            'size' => $stored['size'],
            'checksum_sha256' => $stored['checksum_sha256'],
            'storage_path' => $stored['storage_path'],
            'current_version' => 1,
            'declared_type' => 'curriculum',
            'owner_id' => 10,
            'visibility' => 'organization',
            'processing_status' => 'pending',
            'created_by' => 10,
        ], $attrs));
        $doc->recomputeViewPrincipals();
        $doc->save();

        return $doc;
    }

    public function test_end_to_end_queued_curriculum_pdf_extraction_with_real_pdf_engine(): void
    {
        $doc = $this->seedDocument($this->fixture('step4', 'mixed-multi.pdf'), [
            'sub_institute_id' => 7,
            'original_file_name' => 'Class 9 Mixed Curriculum.pdf',
        ]);
        $originalSha = $doc->checksum_sha256;

        // Dispatch onto real Laravel database queue and process with queue:work --once
        ProcessDocumentPipelineJob::dispatch($doc->id, 10);
        $this->assertSame(1, DB::table('jobs')->count());

        $exit = Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
        ]);
        $this->assertSame(0, $exit);
        $this->assertSame(0, DB::table('jobs')->count());

        $doc->refresh();
        $this->assertSame('ready_for_review', $doc->processing_status);
        $this->assertNotSame('done', $doc->processing_status, 'Technical completion must never auto-approve curriculum');
        $this->assertSame('curriculum', $doc->declared_type);
        $this->assertNull($doc->processing_error);
        $this->assertStringContainsString('ordinary text page in English', (string) $doc->extracted_text);
        $this->assertMatchesRegularExpression('/[\x{0900}-\x{097F}]{10,}/u', (string) $doc->extracted_text);
        $this->assertMatchesRegularExpression('/[\x{0A80}-\x{0AFF}]{10,}/u', (string) $doc->extracted_text);

        // Original PDF untouched in storage
        $this->assertSame($originalSha, hash('sha256', Storage::disk('local')->get($doc->storage_path)));

        // Private JSON & Markdown artifacts saved and checksum-verified
        $completed = DocumentHistory::where('document_id', $doc->id)
            ->where('action', 'pdf_extraction_completed')
            ->first();
        $this->assertNotNull($completed);
        $this->assertStringStartsWith('documents/extractions/7/' . $doc->id . '/v1/', (string) $completed->storage_path);
        $this->assertTrue(Storage::disk('local')->exists($completed->storage_path));

        $jsonRaw = Storage::disk('local')->get($completed->storage_path);
        $this->assertSame($completed->checksum_sha256, hash('sha256', $jsonRaw));
        $decoded = json_decode($jsonRaw, true);
        $this->assertSame('1.2.0', $decoded['schema']['version'] ?? null);
        $this->assertFalse((bool) ($completed->details['content_verified'] ?? true));

        $mdPath = (string) ($completed->details['markdown_storage_path'] ?? '');
        $this->assertNotEmpty($mdPath);
        $this->assertTrue(Storage::disk('local')->exists($mdPath));
        $this->assertSame($completed->details['markdown_sha256'], hash('sha256', Storage::disk('local')->get($mdPath)));

        // Progress cache & DB progress row populated
        $snap = app(CurriculumPdfPipelineService::class)->progressSnapshot($doc->id, 1);
        $this->assertSame('completed', $snap['status'] ?? null);
        $this->assertSame(100, $snap['progress_percent'] ?? null);
        $this->assertTrue(DocumentHistory::where('document_id', $doc->id)->where('action', 'pdf_extraction_progress')->exists());

        // Tenant isolation: tenant 8 user cannot see tenant 7 document
        $otherUser = DB::table('tbluser')->where('id', 20)->first();
        $this->assertNull(DocumentMaster::visibleTo($otherUser, 8)->find($doc->id));

        // Duplicate job prevention / idempotency: second run skips re-extraction
        $historyCountBefore = DocumentHistory::where('document_id', $doc->id)->count();
        ProcessDocumentPipelineJob::dispatchSync($doc->id, 10);
        $this->assertSame($historyCountBefore, DocumentHistory::where('document_id', $doc->id)->count());
    }

    public function test_non_retryable_corrupted_pdf_fails_once_without_retrying(): void
    {
        $doc = $this->seedDocument($this->fixture('step2', 'corrupted.pdf'));

        ProcessDocumentPipelineJob::dispatch($doc->id, 10);
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
        ]);

        $doc->refresh();
        $this->assertSame('failed', $doc->processing_status);
        $this->assertStringContainsString('corrupted', strtolower((string) $doc->processing_error));
        $this->assertSame(0, DB::table('jobs')->count(), 'Non-retryable input must not be retried');
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $failedAudit = DocumentHistory::where('document_id', $doc->id)->where('action', 'pdf_extraction_failed')->first();
        $this->assertNotNull($failedAudit);
        $this->assertSame('corrupted_pdf', $failedAudit->details['error_code'] ?? null);
        $this->assertFalse((bool) ($failedAudit->details['retryable'] ?? true));
    }

    public function test_retryable_timeout_requeues_with_backoff_and_fails_on_final_attempt(): void
    {
        config(['pdf_engine.limits.doc_timeout_ms' => 40]);
        $doc = $this->seedDocument($this->fixture('step2', 'large.pdf'));

        ProcessDocumentPipelineJob::dispatch($doc->id, 10);
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
        ]);

        $doc->refresh();
        $this->assertSame('pending', $doc->processing_status, 'Retryable failure on attempt 1 waits for retry');
        $this->assertSame(1, DB::table('jobs')->count());
        $queued = DB::table('jobs')->first();
        $this->assertSame(1, (int) $queued->attempts);

        // Attempt 2
        DB::table('jobs')->update(['available_at' => time() - 5]);
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
        ]);
        $doc->refresh();
        $this->assertSame('pending', $doc->processing_status);

        // Final attempt (tries=3) -> permanently failed & moved to failed_jobs
        DB::table('jobs')->update(['available_at' => time() - 5]);
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
        ]);

        $doc->refresh();
        $this->assertSame('failed', $doc->processing_status);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_partial_extraction_preserves_artifacts_separately_without_marking_completed(): void
    {
        config([
            'pdf_engine.limits.max_pages' => 2,
            'pdf_engine.limits.page_limit_mode' => 'truncate',
        ]);
        $doc = $this->seedDocument($this->fixture('step4', 'mixed-en.pdf'));

        ProcessDocumentPipelineJob::dispatchSync($doc->id, 10);

        $doc->refresh();
        $this->assertSame('failed', $doc->processing_status);
        $this->assertStringContainsString('partially completed', (string) $doc->processing_error);

        $partialAudit = DocumentHistory::where('document_id', $doc->id)->where('action', 'pdf_extraction_partial')->first();
        $this->assertNotNull($partialAudit);
        $this->assertStringContainsString('/partial/', (string) $partialAudit->storage_path);
        $this->assertTrue(Storage::disk('local')->exists($partialAudit->storage_path));
        $this->assertSame([3, 4], $partialAudit->details['not_processed_pages'] ?? null);
    }

    public function test_cancellation_and_document_lock_prevent_concurrent_runs(): void
    {
        $doc = $this->seedDocument($this->fixture('step2', 'en-textbook.pdf'));
        $svc = app(CurriculumPdfPipelineService::class);

        // Concurrent lock test
        $lock = (new PdfEngineLocks())->document($doc->id, 1, $this->workRoot);
        try {
            try {
                $svc->extract($doc, app(DocumentStorageService::class), 10);
                $this->fail('Expected job_already_running lock failure.');
            } catch (PdfEngineException $e) {
                $this->assertSame('job_already_running', $e->errorCode);
            }
        } finally {
            $lock->release();
        }

        // Pre-requested cancel stops before extraction
        $svc->requestCancel($doc->id, 1);
        ProcessDocumentPipelineJob::dispatchSync($doc->id, 10);

        $doc->refresh();
        $this->assertSame('failed', $doc->processing_status);
        $this->assertTrue(DocumentHistory::where('document_id', $doc->id)->where('action', 'pdf_extraction_cancelled')->exists());
    }

    public function test_non_curriculum_documents_keep_existing_text_extraction_manager_path(): void
    {
        $doc = $this->seedDocument($this->fixture('step2', 'en-textbook.pdf'), [
            'declared_type' => 'general',
        ]);

        // Bind a fake TextExtractionManager to confirm non-curriculum docs route through it, not pdf-engine.
        $called = false;
        $this->app->instance(TextExtractionManager::class, new class($called) extends TextExtractionManager {
            public function __construct(private bool &$called)
            {
            }

            public function extractText(string $filePath, string $mimeType, string $originalFileName, int|string|null $subInstituteId = null): array
            {
                $this->called = true;

                return ['text' => 'General policy circular text.', 'used_ocr' => false, 'is_empty' => false];
            }
        });

        ProcessDocumentPipelineJob::dispatchSync($doc->id, 10);

        $this->assertTrue($called);
        $doc->refresh();
        $this->assertSame('ready_for_review', $doc->processing_status);
        $this->assertSame('General policy circular text.', $doc->extracted_text);
        $this->assertFalse(DocumentHistory::where('document_id', $doc->id)->where('action', 'pdf_extraction_completed')->exists());
    }

    public function test_document_controller_store_queues_curriculum_pdf_and_enforces_tenant_isolation(): void
    {
        $fixture = $this->fixture('step2', 'en-textbook.pdf');
        $copy = $this->workRoot . DIRECTORY_SEPARATOR . 'upload-en.pdf';
        copy($fixture, $copy);
        $uploaded = new UploadedFile($copy, 'Class 9 Science Curriculum.pdf', 'application/pdf', null, true);

        session(['user_id' => 10, 'sub_institute_id' => 7]);
        $req = Request::create('/api/v1/documents', 'POST', [
            'declared_type' => 'curriculum',
            'visibility' => 'organization',
        ], [], ['file' => $uploaded]);

        $controller = app(DocumentController::class);
        $resp = $controller->store($req);
        $this->assertSame(201, $resp->getStatusCode());
        $payload = $resp->getData(true);
        $docId = (int) ($payload['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $docId);
        $this->assertSame('pending', $payload['data']['processing_status'] ?? null);
        $this->assertSame(1, DB::table('jobs')->count(), 'Upload HTTP request must queue extraction rather than running synchronously');

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
        ]);

        // Same tenant sees ready_for_review
        $showSame = $controller->show($docId, Request::create("/api/v1/documents/{$docId}", 'GET'));
        $this->assertSame(200, $showSame->getStatusCode());
        $this->assertSame('ready_for_review', $showSame->getData(true)['data']['processing_status'] ?? null);

        // Different tenant gets 404
        session(['user_id' => 20, 'sub_institute_id' => 8]);
        $showOther = $controller->show($docId, Request::create("/api/v1/documents/{$docId}", 'GET'));
        $this->assertSame(404, $showOther->getStatusCode());
    }

    public function test_automatic_curriculum_detection_manual_override_and_textbook_regression(): void
    {
        $detector = new LocalCurriculumDetector();
        $currCheck = $detector->detect($this->fixture('step2', 'curriculum-tables.pdf'), 'Class_9_Curriculum_Syllabus.pdf');
        $this->assertTrue($currCheck['is_curriculum']);
        $this->assertFalse($currCheck['uncertain']);

        // 1. General upload with curriculum filename/text automatically detects and routes through pdf-engine
        $autoDoc = $this->seedDocument($this->fixture('step2', 'curriculum-tables.pdf'), [
            'original_file_name' => 'NCERT_Science_Syllabus_Curriculum.pdf',
            'declared_type' => 'general',
        ]);
        ProcessDocumentPipelineJob::dispatchSync($autoDoc->id, 10);
        $autoDoc->refresh();
        $this->assertSame('curriculum', $autoDoc->declared_type);
        $this->assertSame('ready_for_review', $autoDoc->processing_status);

        $autoExt = DocumentPdfExtraction::where('document_id', $autoDoc->id)->first();
        $this->assertNotNull($autoExt);
        $this->assertSame('auto_detected', $autoExt->detection_source);
        $this->assertContains($autoExt->status, ['completed', 'needs_review']);

        // 2. Scanned Gujarati PDF uploaded as generic name "scan.pdf" under general -> uncertain, stays general until manual override
        $uncertainDoc = $this->seedDocument($this->fixture('step3', 'scan-curriculum-gu.pdf'), [
            'original_file_name' => 'scan.pdf',
            'declared_type' => 'general',
        ]);
        ProcessDocumentPipelineJob::dispatchSync($uncertainDoc->id, 10);
        $uncertainDoc->refresh();
        $this->assertSame('general', $uncertainDoc->declared_type);
        $this->assertNull(DocumentPdfExtraction::where('document_id', $uncertainDoc->id)->first());
        $this->assertTrue(collect($uncertainDoc->warnings)->contains(fn ($w) => ($w['type'] ?? '') === 'curriculum_detection_uncertain'));

        // Teacher manually corrects type to curriculum via DocumentController::update() -> queues extraction once
        session(['user_id' => 10, 'sub_institute_id' => 7]);
        $controller = app(DocumentController::class);
        $upd = $controller->update($uncertainDoc->id, Request::create("/api/v1/documents/{$uncertainDoc->id}", 'PATCH', ['declared_type' => 'curriculum']));
        $this->assertSame(200, $upd->getStatusCode());
        $this->assertSame(1, DB::table('jobs')->count());

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3]);
        $overrideExt = DocumentPdfExtraction::where('document_id', $uncertainDoc->id)->first();
        $this->assertNotNull($overrideExt);
        $this->assertSame('manual_override', $overrideExt->detection_source);
        $this->assertMatchesRegularExpression('/[\x{0A80}-\x{0AFF}]{5,}/u', (string) $uncertainDoc->fresh()->extracted_text);

        // 3. Textbook upload regression: keeps existing TextExtractionManager path, never auto-routed to pdf-engine
        $textbook = $this->seedDocument($this->fixture('step2', 'en-textbook.pdf'), [
            'original_file_name' => 'Science_Textbook.pdf',
            'declared_type' => 'textbook',
        ]);
        ProcessDocumentPipelineJob::dispatchSync($textbook->id, 10);
        $this->assertNull(DocumentPdfExtraction::where('document_id', $textbook->id)->first());
        $this->assertSame('ready_for_review', $textbook->fresh()->processing_status);
    }

    public function test_durable_api_endpoints_batch_status_raw_preview_cancel_retry_versions_and_recovery(): void
    {
        $controller = app(DocumentController::class);
        $doc = $this->seedDocument($this->fixture('step2', 'curriculum-tables.pdf'), [
            'original_file_name' => 'Class 9 Curriculum Tables.pdf',
            'declared_type' => 'curriculum',
        ]);
        $otherDoc = $this->seedDocument($this->fixture('step2', 'en-textbook.pdf'), [
            'sub_institute_id' => 8,
            'owner_id' => 20,
            'created_by' => 20,
            'declared_type' => 'curriculum',
        ]);

        // Queue record created + unique active lock prevents duplicate active rows
        $svc = app(CurriculumPdfPipelineService::class);
        $q1 = $svc->ensureQueuedRecord($doc, 10, 'explicit');
        $q2 = $svc->ensureQueuedRecord($doc, 10, 'explicit');
        $this->assertSame($q1->id, $q2->id);

        // Library index surfaces queued curriculum document before processing_status === 'done'
        session(['user_id' => 10, 'sub_institute_id' => 7]);
        $listResp = $controller->index(Request::create('/api/v1/documents', 'GET'));
        $listData = $listResp->getData(true)['data'] ?? [];
        $this->assertCount(1, $listData);
        $this->assertSame('queued', $listData[0]['pdf_extraction']['status'] ?? null);

        // Batch status returns tenant 7 doc and excludes tenant 8 doc
        $batchResp = $controller->extractionStatusBatch(Request::create('/api/v1/documents/extractions/status', 'GET', ['ids' => "{$doc->id},{$otherDoc->id}"]));
        $batchData = $batchResp->getData(true)['data'] ?? [];
        $this->assertArrayHasKey((string) $doc->id, $batchData);
        $this->assertArrayNotHasKey((string) $otherDoc->id, $batchData);

        // Duplicate retry while queued is rejected with 409
        $dupRetry = $controller->retryExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction/retry", 'POST'));
        $this->assertSame(409, $dupRetry->getStatusCode());

        // Cancel queued job immediately before worker runs
        $cancelResp = $controller->cancelExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction/cancel", 'POST'));
        $this->assertSame(200, $cancelResp->getStatusCode());
        $this->assertSame('cancelled', $cancelResp->getData(true)['data']['status'] ?? null);

        // Retry creates a new attempt row while preserving previous cancelled history
        $retryResp = $controller->retryExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction/retry", 'POST'));
        $this->assertSame(200, $retryResp->getStatusCode());
        $this->assertSame(2, DocumentPdfExtraction::where('document_id', $doc->id)->count());

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3]);
        $this->assertContains(DocumentPdfExtraction::where('document_id', $doc->id)->orderByDesc('id')->value('status'), ['completed', 'needs_review']);

        // Raw extraction preview returns structured pages, tables, integrity, and NO private storage paths
        $prevResp = $controller->showExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction", 'GET'));
        $this->assertSame(200, $prevResp->getStatusCode());
        $prev = $prevResp->getData(true)['data'];
        $this->assertSame('1.2.0', $prev['schema_version']);
        $this->assertNotEmpty($prev['pages']);
        $this->assertNotEmpty($prev['pages'][0]['tables']);
        $this->assertStringNotContainsString('documents/extractions/', json_encode($prev));

        // Cross-tenant access to preview, cancel, retry is denied (404)
        session(['user_id' => 20, 'sub_institute_id' => 8]);
        $this->assertSame(404, $controller->showExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction", 'GET'))->getStatusCode());
        $this->assertSame(404, $controller->cancelExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction/cancel", 'POST'))->getStatusCode());
        $this->assertSame(404, $controller->retryExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction/retry", 'POST'))->getStatusCode());

        // Worker restart recovery: stale processing row without held lock is safely recovered by retry
        session(['user_id' => 10, 'sub_institute_id' => 7]);
        $stale = DocumentPdfExtraction::create([
            'document_id' => $doc->id,
            'sub_institute_id' => 7,
            'user_id' => 10,
            'version_number' => 1,
            'job_uuid' => (string) Str::uuid(),
            'status' => 'processing',
            'stage' => 'performing_ocr',
            'active_lock' => 1,
            'last_heartbeat_at' => now()->subHours(2),
        ]);
        $recoverResp = $controller->retryExtraction($doc->id, Request::create("/api/v1/documents/{$doc->id}/extraction/retry", 'POST'));
        $this->assertSame(200, $recoverResp->getStatusCode());
        $this->assertSame('failed', $stale->fresh()->status);
        $this->assertNull($stale->fresh()->active_lock);

        // Multiple document versions: uploading v2 tracks v2 separately without overwriting v1 history
        $v2Copy = $this->workRoot . DIRECTORY_SEPARATOR . 'v2.pdf';
        copy($this->fixture('step2', 'en-textbook.pdf'), $v2Copy);
        $v2File = new UploadedFile($v2Copy, 'Class 9 Curriculum v2.pdf', 'application/pdf', null, true);
        $v2Resp = $controller->addVersion($doc->id, Request::create("/api/v1/documents/{$doc->id}/versions", 'POST', ['change_note' => 'v2'], [], ['file' => $v2File]));
        $this->assertSame(200, $v2Resp->getStatusCode());
        $this->assertSame(2, $v2Resp->getData(true)['current_version']);
        $this->assertSame('queued', $v2Resp->getData(true)['pdf_extraction']['status'] ?? null);
    }

    private function deleteDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
