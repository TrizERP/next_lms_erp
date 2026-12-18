<?php

namespace Tests\Feature\Documents;

use App\Http\Controllers\api\v1\DocumentController;
use App\Http\Controllers\api\v1\TextbookController;
use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use App\Services\Documents\Textbook\TextbookChapterOrigin;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StandaloneTextbookPipelineTest extends TestCase
{
    private string $bootDb = '';
    private string $workRoot = '';
    /** @var array<string,string|false> */
    private array $savedEnv = [];

    public function createApplication()
    {
        $this->bootDb = (string) tempnam(sys_get_temp_dir(), 'standalone-tb-db-');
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

        \Illuminate\Support\Env::enablePutenv();

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->workRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'laravel-standalone-tb-' . Str::uuid()->toString();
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
        (require base_path('database/migrations/2026_12_15_100000_add_textbook_pipeline_to_document_pdf_extractions.php'))->up();
        (require base_path('database/migrations/2026_12_17_090000_add_single_chapter_textbook_scope.php'))->up();
        CurriculumPdfPipelineService::resetTableCache();
        TextbookChapterOrigin::forgetCache();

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
        DB::table('tbluser')->insert(['id' => 10, 'first_name' => 'Asha', 'last_name' => 'Teacher', 'user_profile_id' => 1, 'department_id' => 1, 'sub_institute_id' => 7, 'is_admin' => 0]);

        Schema::create('standard', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->integer('grade_id')->nullable();
            $t->integer('sort_order')->default(1);
            $t->unsignedInteger('sub_institute_id');
        });
        DB::table('standard')->insert(['id' => 9, 'name' => 'Standard 9', 'grade_id' => 1, 'sort_order' => 9, 'sub_institute_id' => 7]);

        Schema::create('subject', function ($t) {
            $t->increments('id');
            $t->string('subject_name');
            $t->unsignedInteger('sub_institute_id');
        });
        DB::table('subject')->insert(['id' => 101, 'subject_name' => 'Mathematics', 'sub_institute_id' => 7]);

        Schema::create('sub_std_map', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('standard_id');
            $t->unsignedInteger('subject_id');
            $t->string('display_name')->nullable();
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        DB::table('sub_std_map')->insert(['id' => 1, 'standard_id' => 9, 'subject_id' => 101, 'display_name' => 'Mathematics', 'status' => 1]);

        Schema::create('document_extractions', function ($t) {
            $t->increments('id');
            $t->string('document_type')->nullable();
            $t->string('document_tittle')->nullable();
            $t->integer('chapter_number')->nullable();
            $t->integer('standard')->nullable();
            $t->unsignedInteger('standard_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->unsignedInteger('subject_id')->nullable();
            $t->unsignedInteger('chapter_id')->nullable();
            $t->unsignedInteger('sub_institute_id');
            $t->integer('syear');
            $t->string('pdf_url')->nullable();
            $t->string('content_sha256', 64)->nullable();
            $t->longText('md_content')->nullable();
            $t->timestamps();
        });

        Schema::create('chapter_master', function ($t) {
            $t->increments('id');
            $t->integer('syear');
            $t->unsignedInteger('sub_institute_id');
            $t->integer('grade_id')->nullable();
            $t->unsignedInteger('standard_id');
            $t->unsignedInteger('subject_id');
            $t->string('chapter_name');
            $t->integer('availability')->default(1);
            $t->integer('show_hide')->default(1);
            $t->integer('sort_order')->default(1);
            $t->unsignedInteger('extraction_id')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->string('source_type', 24)->nullable();
            $t->unsignedBigInteger('source_document_id')->nullable();
            $t->string('source_chapter_key', 32)->nullable();
            $t->timestamps();
        });

        Schema::create('topic_master', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('sub_institute_id');
            $t->integer('syear')->nullable();
            $t->unsignedInteger('chapter_id');
            $t->unsignedInteger('main_topic_id')->default(0);
            $t->string('name');
            $t->text('description')->nullable();
            $t->text('source_evidence')->nullable();
            $t->integer('topic_show_hide')->default(1);
            $t->integer('topic_sort_order')->default(1);
            $t->unsignedBigInteger('textbook_document_id')->nullable();
            $t->string('textbook_chapter_key', 32)->nullable();
            $t->string('textbook_item_key', 64)->nullable();
            $t->string('textbook_parent_key', 64)->nullable();
            $t->integer('textbook_order')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('lms_concept', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('sub_institute_id');
            $t->integer('syear')->nullable();
            $t->unsignedInteger('chapter_id');
            $t->unsignedInteger('topic_id');
            $t->string('name');
            $t->text('description')->nullable();
            $t->text('definition')->nullable();
            $t->text('source_evidence')->nullable();
            $t->integer('concept_show_hide')->default(1);
            $t->unsignedBigInteger('textbook_document_id')->nullable();
            $t->string('textbook_chapter_key', 32)->nullable();
            $t->string('textbook_item_key', 64)->nullable();
            $t->string('textbook_parent_key', 64)->nullable();
            $t->integer('textbook_order')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('semantic_intelligence', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('sub_institute_id');
            $t->unsignedInteger('standard_id')->nullable();
            $t->unsignedInteger('subject_id')->nullable();
            $t->unsignedInteger('chapter_id');
            $t->longText('full_intelegance_json')->nullable();
            $t->timestamps();
        });
    }

    public function test_standalone_textbook_upload_extracts_generates_intelligence_and_stores_without_curriculum(): void
    {
        session(['user_id' => 10, 'sub_institute_id' => 7]);
        $fixture = dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'pdf-engine'
            . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'step2' . DIRECTORY_SEPARATOR . 'en-textbook.pdf';
        $copy = $this->workRoot . DIRECTORY_SEPARATOR . 'iemh201.pdf';
        copy($fixture, $copy);

        $docController = app(DocumentController::class);
        $upload = new UploadedFile($copy, 'iemh201.pdf', 'application/pdf', null, true);
        $resp = $docController->store(Request::create('/api/v1/documents', 'POST', [
            'visibility' => 'organization',
            'declared_type' => 'textbook',
        ], [], ['file' => $upload]));

        $this->assertContains($resp->getStatusCode(), [200, 201, 202], $resp->getContent());
        $docId = (int) ($resp->getData(true)['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $docId);

        $ext = DocumentPdfExtraction::where('document_id', $docId)->first();
        $this->assertNotNull($ext);
        $this->assertSame('textbook', $ext->pipeline);
        $this->assertNull($ext->parent_document_id);

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3]);
        $ext->refresh();
        $this->assertSame('awaiting_review', $ext->textbook_status);

        $tbController = app(TextbookController::class);

        // Listed in standalone index immediately
        $listResp = $tbController->standaloneIndex(Request::create('/api/v1/documents/textbooks', 'GET'));
        $this->assertSame(200, $listResp->getStatusCode());
        $listData = $listResp->getData(true)['data'];
        $this->assertCount(1, $listData);
        $this->assertSame($docId, $listData[0]['id']);
        $this->assertTrue($listData[0]['can_review']);

        // Review works even before choosing standard/subject and includes 18 Concept Intelligence sections
        $revResp = $tbController->review($docId, Request::create("/api/v1/documents/{$docId}/textbook/review", 'GET'));
        $this->assertSame(200, $revResp->getStatusCode());
        $rev = $revResp->getData(true)['data'];
        $this->assertTrue($rev['standalone']);
        $this->assertNotEmpty($rev['chapters']);
        $this->assertNotEmpty($rev['target']['standard_candidates']);
        $firstConcept = $rev['chapters'][0]['topics'][0]['concepts'][0] ?? null;
        if ($firstConcept !== null) {
            $this->assertCount(18, $firstConcept['intelligence']['sections']);
        }

        // Cannot approve before standard + subject are chosen
        $badPrev = $tbController->approve($docId, Request::create("/api/v1/documents/{$docId}/textbook/approve", 'POST', [
            'preview' => true,
            'approve_all_validated' => true,
        ]));
        $this->assertSame(422, $badPrev->getStatusCode());

        // Set standard, subject and year via updateTarget
        $targetResp = $tbController->updateTarget($docId, Request::create("/api/v1/documents/{$docId}/textbook/target", 'POST', [
            'standard_id' => 9,
            'subject_id' => 101,
            'syear' => 2026,
        ]));
        $this->assertSame(200, $targetResp->getStatusCode());
        $this->assertSame(101, $targetResp->getData(true)['data']['target']['subject_id']);

        // Preview approval + store
        $prevResp = $tbController->approve($docId, Request::create("/api/v1/documents/{$docId}/textbook/approve", 'POST', [
            'preview' => true,
            'approve_all_validated' => true,
        ]));
        $this->assertSame(200, $prevResp->getStatusCode(), $prevResp->getContent());
        $fingerprint = $prevResp->getData(true)['data']['fingerprint'];

        $appResp = $tbController->approve($docId, Request::create("/api/v1/documents/{$docId}/textbook/approve", 'POST', [
            'approve_all_validated' => true,
            'preview_fingerprint' => $fingerprint,
        ]));
        $this->assertSame(200, $appResp->getStatusCode(), $appResp->getContent());

        $this->assertSame(1, DB::table('chapter_master')->where('source_document_id', $docId)->where('source_type', TextbookChapterOrigin::TYPE)->count());
        $this->assertGreaterThan(0, DB::table('topic_master')->where('textbook_document_id', $docId)->count());
        $this->assertGreaterThan(0, DB::table('lms_concept')->where('textbook_document_id', $docId)->count());
        $this->assertGreaterThan(0, DB::table('semantic_intelligence')->count());

        $treeResp = $tbController->tree($docId, Request::create("/api/v1/documents/{$docId}/textbook/tree", 'GET'));
        $this->assertSame(200, $treeResp->getStatusCode(), $treeResp->getContent());
        $this->assertCount(1, $treeResp->getData(true)['data']['chapters']);

        // Existing library PDF classified as general can also be converted to textbook extraction on demand
        $copy2 = $this->workRoot . DIRECTORY_SEPARATOR . 'iemh202.pdf';
        copy($fixture, $copy2);
        $upload2 = new UploadedFile($copy2, 'iemh202.pdf', 'application/pdf', null, true);
        $resp2 = $docController->store(Request::create('/api/v1/documents', 'POST', [
            'visibility' => 'organization',
        ], [], ['file' => $upload2]));
        $this->assertContains($resp2->getStatusCode(), [200, 201, 202], $resp2->getContent());
        $doc2Id = (int) ($resp2->getData(true)['data']['id'] ?? 0);
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3]);

        $convResp = $tbController->extractAsTextbook($doc2Id, Request::create("/api/v1/documents/{$doc2Id}/textbook/extract", 'POST', [
            'standard_id' => 9,
            'subject_id' => 101,
            'syear' => 2026,
        ]));
        $this->assertSame(200, $convResp->getStatusCode(), $convResp->getContent());
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3]);
        $ext2 = DocumentPdfExtraction::where('document_id', $doc2Id)->where('pipeline', 'textbook')->first();
        $this->assertNotNull($ext2);
        $this->assertSame('awaiting_review', $ext2->textbook_status);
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
