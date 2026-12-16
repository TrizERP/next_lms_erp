<?php

namespace Tests\Feature\Documents;

use App\Http\Controllers\api\v1\DocumentController;
use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\Curriculum\CurriculumPersistenceService;
use App\Services\Documents\Curriculum\CurriculumStoreException;
use App\Services\Documents\Curriculum\CurriculumStructureBuilder;
use App\Services\Documents\Curriculum\CurriculumStructureService;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Runs ONLY against a throwaway database named iso_* on 127.0.0.1 (see the header of the report / README):
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=iso_curr DB_USERNAME=root DB_PASSWORD= \
 *   php vendor/phpunit/phpunit/phpunit tests/Feature/Documents/CurriculumPersistenceIsolatedTest.php
 *
 * The database must hold the tables copied from the live schema plus the rows for standard 42 (Class 9, school 1)
 * and documents 66-68. Every test runs inside a transaction that is rolled back; phpunit.xml points at the
 * shared database by default, so anything else is skipped rather than risked.
 */
class CurriculumPersistenceIsolatedTest extends TestCase
{
    private const TABLES = ['document_extractions', 'lms_curriculum', 'lms_units', 'chapter_master', 'topic_master', 'lms_learning_outcomes', 'lms_concept', 'lms_concept_outcome'];

    private array $proposal;
    private string $markdown;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) DB::connection()->getDatabaseName();
        $host = (string) config('database.connections.' . config('database.default') . '.host');
        if (!in_array($host, ['127.0.0.1', 'localhost'], true) || !str_starts_with($db, 'iso_')) {
            $this->markTestSkipped("Not an isolated database ($host / $db); these tests never run against the shared one.");
        }
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/curriculum/social_science_ix_engine.json'), true);
        $this->proposal = (new CurriculumStructureBuilder())->build($fixture, 'SocialScience_SecP1IX_2026-27.pdf');
        $this->markdown = (string) file_get_contents(__DIR__ . '/../../Fixtures/curriculum/social_science_ix.md');

        DB::unprepared('DROP TRIGGER IF EXISTS tr_fail_topic');
        DB::unprepared("CREATE TRIGGER tr_fail_topic BEFORE INSERT ON topic_master FOR EACH ROW BEGIN IF NEW.name = '__FAIL__' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'; END IF; END");
        DB::beginTransaction();
        Storage::fake('local');
        config(['idms.disk' => 'local']);
        CurriculumPdfPipelineService::resetTableCache();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        try {
            DB::unprepared('DROP TRIGGER IF EXISTS tr_fail_topic');
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    private function counts(): array
    {
        $out = [];
        foreach (self::TABLES as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    private function doc(): DocumentMaster
    {
        return DocumentMaster::findOrFail(66);
    }

    private function svc(): CurriculumPersistenceService
    {
        return new CurriculumPersistenceService();
    }

    // ------------------------------------------------------------ resolution

    public function test_standard_subject_year_and_the_mapping_are_resolved_from_the_document(): void
    {
        $t = $this->svc()->resolveTarget(1, $this->proposal);

        $this->assertTrue($t['ok'], json_encode($t['errors']));
        $this->assertSame(42, $t['standard']['id']);
        $this->assertSame(4064, $t['subject']['id']);
        $this->assertSame(2026, $t['syear']);
        $this->assertSame(1, DB::table('sub_std_map')->where(['standard_id' => 42, 'subject_id' => 4064, 'status' => 1])->whereNull('deleted_at')->count());
    }

    public function test_a_subject_that_is_not_mapped_to_the_standard_is_refused(): void
    {
        $t = $this->svc()->resolveTarget(1, $this->proposal, ['subject_id' => 41815]);

        $this->assertFalse($t['ok']);
        $this->assertStringContainsString('not mapped', implode(' ', $t['errors']));
    }

    public function test_another_schools_standard_cannot_be_used(): void
    {
        $t = $this->svc()->resolveTarget(2, $this->proposal);

        $this->assertFalse($t['ok']);
        $this->assertNull($t['standard']);
    }

    // ------------------------------------------------------------ preview and first approval

    public function test_preview_reports_the_plan_and_writes_nothing(): void
    {
        $before = $this->counts();
        $unitRows = DB::table('lms_units')->where('curriculum_id', 93)->get()->toArray();

        $plan = $this->svc()->preview($this->doc(), $this->proposal, [], 7013);

        $this->assertTrue($plan['preview']);
        $this->assertSame(['detected' => 16, 'matched' => 9, 'created' => 7, 'failed' => 0], array_diff_key($plan['chapters'], ['items' => 1]));
        $this->assertSame($before, $this->counts());
        $this->assertEquals($unitRows, DB::table('lms_units')->where('curriculum_id', 93)->get()->toArray());
    }

    public function test_first_approval_stores_the_seven_missing_chapters_and_matches_the_nine_existing_ones(): void
    {
        $existingIds = DB::table('chapter_master')->whereIn('unit_id', DB::table('lms_units')->where('curriculum_id', 93)->pluck('id'))->pluck('id')->all();
        $unitIds = DB::table('lms_units')->where('curriculum_id', 93)->pluck('id')->all();
        $before = $this->counts();

        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);
        $after = $this->counts();

        $this->assertSame(93, $r['target']['curriculum_id']);
        $this->assertFalse($r['target']['curriculum_created']);
        $this->assertSame(9, $r['chapters']['matched']);
        $this->assertSame(7, $r['chapters']['created']);
        $this->assertSame($before['chapter_master'] + 7, $after['chapter_master']);
        $this->assertSame($before['lms_units'], $after['lms_units'], 'the 16 existing units are reused');
        $this->assertSame($before['lms_curriculum'], $after['lms_curriculum']);
        $this->assertSame($before['document_extractions'] + 1, $after['document_extractions']);
        $this->assertSame($before['topic_master'] + $r['topics']['created'], $after['topic_master']);
        $this->assertSame($before['lms_concept'], $after['lms_concept'], 'no concepts are invented');
        $this->assertSame($before['lms_concept_outcome'], $after['lms_concept_outcome']);

        $this->assertSame($unitIds, DB::table('lms_units')->where('curriculum_id', 93)->orderBy('id')->pluck('id')->all());
        foreach ($existingIds as $id) {
            $this->assertNotNull(DB::table('chapter_master')->find($id), "existing chapter $id kept");
        }
        $this->assertSame(16, count(array_filter(array_column($r['chapters']['items'], 'chapter_id'), fn ($i) => $i > 0)));
        $this->assertSame(0, DB::table('chapter_master')->whereIn('id', array_column($r['chapters']['items'], 'chapter_id'))->where('sub_institute_id', '!=', 1)->count());
    }

    public function test_every_chapter_belongs_to_exactly_one_unit_of_the_curriculum_and_nothing_is_duplicated(): void
    {
        $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);

        $perUnit = DB::table('chapter_master as c')->join('lms_units as u', 'u.id', '=', 'c.unit_id')->where('u.curriculum_id', 93)
            ->selectRaw('c.unit_id, count(*) n')->groupBy('c.unit_id')->get();
        $this->assertCount(16, $perUnit);
        $this->assertSame(0, $perUnit->where('n', '!=', 1)->count());
        $this->assertSame(0, DB::table('topic_master')->selectRaw('chapter_id, name, count(*) n')->whereIn('chapter_id', DB::table('chapter_master')->where('extraction_id', DB::table('document_extractions')->max('id'))->pluck('id'))->groupBy('chapter_id', 'name')->having('n', '>', 1)->get()->count());
        $this->assertSame(0, DB::table('lms_learning_outcomes')->selectRaw('curriculum_id, chapter_id, type, code, count(*) n')->where('curriculum_id', 93)->where('type', 'competency')->groupBy('curriculum_id', 'chapter_id', 'type', 'code')->having('n', '>', 1)->get()->count());
    }

    public function test_extraction_references_are_valid_and_existing_ones_are_kept(): void
    {
        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);
        $ex = DB::table('document_extractions')->find($r['extraction_id']);

        $this->assertSame('Curriculum', $ex->document_type);
        $this->assertSame(42, (int) $ex->standard_id);
        $this->assertSame(4064, (int) $ex->subject_id);
        $this->assertSame($this->proposal['source']['sha256'], $ex->content_sha256);
        $this->assertGreaterThan(30000, strlen((string) $ex->md_content));
        $this->assertSame(66, (int) DB::table('lms_curriculum')->where('id', 93)->value('extraction_id'), 'the curriculum keeps its original extraction');
        foreach (['chapter_master', 'topic_master', 'lms_learning_outcomes'] as $t) {
            $orphans = DB::table($t)->whereNotNull('extraction_id')->where('extraction_id', '>', 0)->whereNotIn('extraction_id', DB::table('document_extractions')->select('id'))->count();
            $this->assertSame(0, $orphans, "$t has no dangling extraction_id");
        }
    }

    // ------------------------------------------------------------ repeat approval, duplicates

    public function test_approving_twice_creates_nothing_the_second_time(): void
    {
        $first = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);
        $afterFirst = $this->counts();
        $second = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);

        $this->assertSame($afterFirst, $this->counts());
        $this->assertSame(16, $second['chapters']['matched']);
        $this->assertSame(0, $second['chapters']['created']);
        $this->assertSame($first['extraction_id'], $second['extraction_id']);
        $this->assertSame(array_column($first['chapters']['items'], 'chapter_id'), array_column($second['chapters']['items'], 'chapter_id'));
    }

    public function test_the_same_file_uploaded_as_another_document_stores_nothing_new(): void
    {
        $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);
        $afterFirst = $this->counts();

        // Documents 67 and 68 are copies of 66: same checksum, same school.
        $this->svc()->persist(DocumentMaster::findOrFail(67), $this->proposal, $this->markdown, [], 7013);
        $this->svc()->persist(DocumentMaster::findOrFail(68), $this->proposal, $this->markdown, [], 7013);

        $this->assertSame($afterFirst, $this->counts());
        $this->assertSame(1, DB::table('document_extractions')->where('document_type', 'Curriculum')->where('content_sha256', $this->proposal['source']['sha256'])->count());
    }

    // ------------------------------------------------------------ safety

    public function test_a_failure_part_way_through_leaves_the_database_exactly_as_it_was(): void
    {
        $before = $this->counts();
        $bad = $this->proposal;
        $bad['chapters'][15]['topics'][] = ['name' => '__FAIL__', 'order' => 99, 'page' => 14];

        try {
            $this->svc()->persist($this->doc(), $bad, $this->markdown, [], 7013);
            $this->fail('expected the forced failure');
        } catch (CurriculumStoreException $e) {
            $this->assertStringContainsString('nothing was saved', $e->getMessage());
        }

        $this->assertSame($before, $this->counts(), 'six chapters, units, topics and the extraction row were rolled back');
    }

    public function test_the_existing_chapters_subject_is_left_alone_unless_the_reviewer_asks_to_align_it(): void
    {
        $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);
        $this->assertSame(9, DB::table('chapter_master')->where('standard_id', 42)->where('subject_id', 4469)->whereIn('unit_id', DB::table('lms_units')->where('curriculum_id', 93)->pluck('id'))->count());

        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, ['align_subject' => true], 7013);

        $this->assertSame(0, DB::table('chapter_master')->where('subject_id', 4469)->whereIn('unit_id', DB::table('lms_units')->where('curriculum_id', 93)->pluck('id'))->count());
        $this->assertSame(16, DB::table('chapter_master')->where('subject_id', 4064)->whereIn('unit_id', DB::table('lms_units')->where('curriculum_id', 93)->pluck('id'))->count());
        $this->assertSame(9, count(array_filter($r['chapters']['items'], fn ($i) => !empty($i['subject_mismatch']['aligned']))));
    }

    /** @return list<int> the chapters of curriculum 93 that exist before any approval */
    private function nineChapters(): array
    {
        return DB::table('chapter_master')->whereIn('unit_id', DB::table('lms_units')->where('curriculum_id', 93)->pluck('id'))->where('standard_id', 42)->orderBy('id')->pluck('id')->all();
    }

    /** @param list<int> $chapters @return array<string,int> rows per table that carry the given subject, for those chapters */
    private function subjectRows(int $subject, array $chapters): array
    {
        $out = ['chapter_master' => DB::table('chapter_master')->whereIn('id', $chapters)->where('subject_id', $subject)->count()];
        foreach (['content_master', 'lms_concept', 'lms_question_master', 'lms_catalogue_content_tasks', 'semantic_intelligence', 'lms_learning_outcomes', 'document_extractions'] as $t) {
            $out[$t] = DB::table($t)->whereIn('chapter_id', $chapters)->where('subject_id', $subject)->count();
        }

        return $out;
    }

    public function test_aligning_the_subject_moves_the_chapters_and_everything_that_hangs_off_them_together(): void
    {
        $nine = $this->nineChapters();
        $this->assertCount(9, $nine);
        $old = $this->subjectRows(4469, $nine);
        $new = $this->subjectRows(4064, $nine);
        $this->assertGreaterThan(0, $old['content_master'], 'fixture: classroom content on the old subject');
        $this->assertGreaterThan(0, $old['lms_concept']);
        $this->assertGreaterThan(0, $old['lms_question_master']);
        $counts = $this->counts();
        $contentCount = DB::table('content_master')->count();
        // Decoys that must not move: the same chapter on a third subject, on another standard, in another school.
        $decoys = [
            DB::table('content_master')->insertGetId($this->contentRow($nine[0], 9999, 42, 1)),
            DB::table('content_master')->insertGetId($this->contentRow($nine[0], 4469, 41, 1)),
            DB::table('content_master')->insertGetId($this->contentRow($nine[0], 4469, 42, 2)),
        ];

        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, ['align_subject' => true], 7013);

        // The only rows left on the old subject are the two decoys (other standard, other school).
        $this->assertEquals(['content_master' => 2] + array_fill_keys(array_keys($old), 0), $this->subjectRows(4469, $nine), 'nothing else of the nine chapters is left on the old subject');
        foreach (array_keys($old) as $table) {
            $this->assertSame($new[$table] + $old[$table], $this->subjectRows(4064, $nine)[$table], "$table moved with its chapter");
        }
        $this->assertSame($nine, DB::table('chapter_master')->whereIn('id', $nine)->orderBy('id')->pluck('id')->all(), 'chapter ids are kept');
        $this->assertSame([9999, 4469, 4469], array_map(fn ($i) => (int) DB::table('content_master')->where('id', $i)->value('subject_id'), $decoys), 'rows on another subject, standard or school stay');
        $this->assertSame($contentCount + 3, DB::table('content_master')->count(), 'no content rows added or removed');
        foreach (['lms_concept', 'lms_concept_outcome', 'lms_units', 'lms_curriculum'] as $t) {
            $this->assertSame($counts[$t], $this->counts()[$t], "$t unchanged");
        }
        $this->assertNotEmpty($r['alignment']['journal']);
        $this->assertSame($old['content_master'], $r['alignment']['dependent_rows']['content_master']);
    }

    private function contentRow(int $chapterId, int $subject, int $standard, int $tenant): array
    {
        $cols = array_column(DB::select('show columns from content_master'), 'Field');
        $row = (array) DB::table('content_master')->where('chapter_id', $chapterId)->first();
        unset($row['id']);
        $row['subject_id'] = $subject;
        if (in_array('standard_id', $cols, true)) {
            $row['standard_id'] = $standard;
        }
        if (in_array('sub_institute_id', $cols, true)) {
            $row['sub_institute_id'] = $tenant;
        }

        return $row;
    }

    public function test_preview_with_align_reports_the_dependent_rows_and_writes_nothing(): void
    {
        $nine = $this->nineChapters();
        $rows = $this->subjectRows(4469, $nine);
        $counts = $this->counts();

        $plan = $this->svc()->preview($this->doc(), $this->proposal, ['align_subject' => true], 7013);

        $this->assertSame($rows, $this->subjectRows(4469, $nine));
        $this->assertSame($counts, $this->counts());
        $this->assertSame($rows['content_master'], $plan['alignment']['dependent_rows']['content_master']);
        $this->assertSame($rows['lms_question_master'], $plan['alignment']['dependent_rows']['lms_question_master']);
    }

    public function test_without_the_align_option_nothing_changes_subject(): void
    {
        $nine = $this->nineChapters();
        $rows = $this->subjectRows(4469, $nine);

        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);

        $this->assertSame($rows, $this->subjectRows(4469, $nine));
        $this->assertNull($r['alignment']);
    }

    public function test_the_alignment_can_be_undone_from_its_journal_without_touching_later_edits(): void
    {
        $nine = $this->nineChapters();
        $old = $this->subjectRows(4469, $nine);
        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, ['align_subject' => true], 7013);
        // A row edited to a third subject after the move must not be pulled back.
        $edited = (int) DB::table('content_master')->whereIn('chapter_id', $nine)->where('subject_id', 4064)->value('id');
        DB::table('content_master')->where('id', $edited)->update(['subject_id' => 8888]);

        $restored = $this->svc()->undoAlignment($r['alignment']['journal']);

        $back = $this->subjectRows(4469, $nine);
        $this->assertSame($old['chapter_master'], $back['chapter_master'], 'chapters are back on the old subject');
        $this->assertSame($old['lms_concept'], $back['lms_concept']);
        $this->assertSame($old['lms_question_master'], $back['lms_question_master']);
        $this->assertSame($old['content_master'] - 1, $back['content_master']);
        $this->assertSame(8888, (int) DB::table('content_master')->where('id', $edited)->value('subject_id'));
        $this->assertArrayHasKey('content_master', $restored);
    }

    public function test_a_chapter_with_the_same_name_in_another_subject_or_school_is_never_matched(): void
    {
        $base = (array) DB::table('chapter_master')->where('standard_id', 42)->where('subject_id', 4469)->first();
        unset($base['id']);
        $decoys = [];
        foreach ([['subject_id' => 3975], ['sub_institute_id' => 2], ['standard_id' => 43]] as $change) {
            $row = array_merge($base, ['chapter_name' => 'Oceans and Life', 'unit_id' => null, 'extraction_id' => null], $change);
            $decoys[] = DB::table('chapter_master')->insertGetId($row);
        }

        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);

        $ocean = collect($r['chapters']['items'])->firstWhere('name', 'Oceans and Life');
        $this->assertSame('created', $ocean['status'], 'a new chapter is stored instead of borrowing an unrelated one');
        $this->assertNotContains($ocean['chapter_id'], $decoys);
        foreach ($decoys as $id) {
            $this->assertNull(DB::table('chapter_master')->where('id', $id)->value('unit_id'), "decoy $id untouched");
        }
    }

    public function test_outcomes_are_attached_without_guessing_which_outcome_belongs_to_which_competency(): void
    {
        $before = DB::table('lms_learning_outcomes')->where('curriculum_id', 93)->count();
        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);
        $o = $r['outcomes'];

        $this->assertSame(132, $o['rows_before']);
        $this->assertSame($before + $o['goals_created'] + $o['competency_links_created'] + $o['learning_outcomes_created'], DB::table('lms_learning_outcomes')->where('curriculum_id', 93)->count());
        $this->assertSame(0, $o['goals_created'], 'all nine goals already exist');
        $this->assertSame(0, $o['learning_outcomes_unmapped'], 'outcomes of a chapter with several or no competencies are kept on the chapter, not dropped');
        $this->assertGreaterThan(0, $o['learning_outcomes_chapter_level']);
        // Chapter-level outcomes hang under the one goal the chapter cites, or under none; never under a guessed competency.
        foreach (DB::table('lms_learning_outcomes')->where('curriculum_id', 93)->where('code', 'like', 'LO-%')->get() as $lo) {
            $this->assertSame('learning_outcome', $lo->type);
            $this->assertGreaterThan(0, (int) $lo->chapter_id);
            if ($lo->parent_id !== null) {
                $this->assertSame('goal', DB::table('lms_learning_outcomes')->where('id', $lo->parent_id)->value('type'));
            }
        }
        $total = DB::table('lms_learning_outcomes')->where('curriculum_id', 93)->count();
        $again = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013)['outcomes'];
        $this->assertSame(0, $again['learning_outcomes_chapter_level'], 'a second run creates no duplicate');
        $this->assertSame($total, DB::table('lms_learning_outcomes')->where('curriculum_id', 93)->count());
        foreach (DB::table('lms_learning_outcomes')->where('curriculum_id', 93)->where('type', 'competency')->get() as $c) {
            $this->assertNotNull($c->parent_id, "competency {$c->code} has a goal");
        }
    }

    public function test_textbook_extraction_is_reported_for_the_chapters_that_have_none(): void
    {
        $r = $this->svc()->persist($this->doc(), $this->proposal, $this->markdown, [], 7013);

        $this->assertContains($r['textbook']['status'], ['pending', 'partial', 'available']);
        $this->assertSame(0, DB::table('lms_concept')->whereIn('chapter_id', array_column(array_filter($r['chapters']['items'], fn ($i) => $i['status'] === 'created'), 'chapter_id'))->count());
    }

    // ------------------------------------------------------------ the workflow around it

    private function stageExtraction(array $proposal): DocumentPdfExtraction
    {
        $json = json_encode($proposal, JSON_UNESCAPED_UNICODE);
        $path = 'documents/extractions/1/66/v1/jobx/structure.json';
        Storage::disk('local')->put($path, $json);
        Storage::disk('local')->put('documents/extractions/1/66/v1/jobx/extraction.md', $this->markdown);
        DocumentPdfExtraction::where('document_id', 66)->delete();

        return DocumentPdfExtraction::create([
            'document_id' => 66, 'sub_institute_id' => 1, 'version_number' => 1, 'job_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'needs_review', 'stage' => 'completed', 'active_lock' => null, 'progress_percent' => 100,
            'curriculum_status' => 'detected', 'structure_storage_path' => $path, 'structure_sha256' => hash('sha256', $json),
            'markdown_storage_path' => 'documents/extractions/1/66/v1/jobx/extraction.md',
        ]);
    }

    public function test_the_approval_workflow_ends_completed_only_when_every_chapter_is_stored(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('document_pdf_extractions'));
        $rec = $this->stageExtraction($this->proposal);
        $service = new CurriculumStructureService();
        $storage = new DocumentStorageService();

        $this->assertSame('awaiting_review', CurriculumStructureService::uiStage($rec->fresh(), 'ready_for_review'));
        $summary = $service->approve($this->doc(), $storage, [], 7013);

        $rec = $rec->fresh();
        $this->assertSame('stored', $rec->curriculum_status);
        $this->assertSame('completed', CurriculumStructureService::uiStage($rec, 'done'));
        $this->assertSame('done', DB::table('document_master')->where('id', 66)->value('processing_status'));
        $this->assertSame(['detected' => 16, 'matched' => 9, 'stored' => 7, 'pending' => 0, 'failed' => 0], array_intersect_key($rec->curriculum_summary, array_flip(['detected', 'matched', 'stored', 'pending', 'failed'])));
        $this->assertCount(16, $rec->curriculum_summary['chapter_ids']);
        $this->assertSame(7, $summary['chapters']['created']);
    }

    public function test_a_failed_approval_keeps_the_extraction_and_a_retry_after_the_fix_succeeds(): void
    {
        $bad = $this->proposal;
        $bad['chapters'][15]['topics'][] = ['name' => '__FAIL__', 'order' => 99, 'page' => 14];
        $rec = $this->stageExtraction($bad);
        $service = new CurriculumStructureService();
        $storage = new DocumentStorageService();
        $before = $this->counts();

        try {
            $service->approve($this->doc(), $storage, [], 7013);
            $this->fail('expected failure');
        } catch (CurriculumStoreException) {
        }
        $rec = $rec->fresh();
        $this->assertSame('store_failed', $rec->curriculum_status);
        $this->assertSame('failed', CurriculumStructureService::uiStage($rec, 'ready_for_review'));
        $this->assertNotEmpty($rec->curriculum_summary['error']);
        $this->assertNotSame('done', DB::table('document_master')->where('id', 66)->value('processing_status'));
        $this->assertSame($before, $this->counts());
        $this->assertNotNull($rec->structure_storage_path, 'the extracted structure is preserved for the retry');

        $this->stageExtraction($this->proposal);   // the corrected extraction
        $service->approve($this->doc(), $storage, [], 7013);
        $this->assertSame('stored', DocumentPdfExtraction::where('document_id', 66)->latest('id')->first()->curriculum_status);
    }

    public function test_repeated_approvals_leave_the_workflow_completed_and_the_data_unchanged(): void
    {
        $this->stageExtraction($this->proposal);
        $service = new CurriculumStructureService();
        $storage = new DocumentStorageService();
        $service->approve($this->doc(), $storage, [], 7013);
        $after = $this->counts();
        $again = $service->approve($this->doc(), $storage, [], 7013);

        $this->assertSame($after, $this->counts());
        $this->assertSame(0, $again['chapters']['created']);
        $rec = DocumentPdfExtraction::where('document_id', 66)->first();
        $this->assertSame('stored', $rec->curriculum_status);
        // The tab keeps the first run's split instead of reporting "16 matched, 0 new" after a repeat.
        $this->assertSame(7, $rec->curriculum_summary['stored']);
        $this->assertSame(9, $rec->curriculum_summary['matched']);
    }

    public function test_an_unfinished_extraction_cannot_be_approved(): void
    {
        $rec = $this->stageExtraction($this->proposal);
        $rec->forceFill(['status' => 'processing', 'stage' => 'ocr'])->save();

        $this->expectException(CurriculumStoreException::class);
        (new CurriculumStructureService())->approve($this->doc(), new DocumentStorageService(), [], 7013);
    }

    public function test_a_tampered_structure_artifact_is_refused(): void
    {
        $rec = $this->stageExtraction($this->proposal);
        Storage::disk('local')->put($rec->structure_storage_path, '{"chapters":[]}');

        $this->expectException(CurriculumStoreException::class);
        (new CurriculumStructureService())->approve($this->doc(), new DocumentStorageService(), [], 7013);
    }

    // ------------------------------------------------------------ upload duplicates and the queue

    public function test_uploading_the_same_curriculum_pdf_again_returns_the_existing_document(): void
    {
        $content = 'curriculum-duplicate-test-' . uniqid();
        DB::table('document_master')->where('id', 66)->update(['checksum_sha256' => hash('sha256', $content)]);
        session()->put(['user_id' => 7013, 'sub_institute_id' => 1]);
        $before = DB::table('document_master')->count();

        $request = Request::create('/api/v1/documents', 'POST', ['declared_type' => 'curriculum'], [], ['file' => UploadedFile::fake()->createWithContent('same.pdf', $content)]);
        $response = app(DocumentController::class)->store($request);

        $this->assertSame(409, $response->status(), (string) $response->getContent());
        $body = $response->getData(true);
        $this->assertTrue($body['duplicate']);
        $this->assertSame(66, $body['data']['duplicate_of']);
        $this->assertSame($before, DB::table('document_master')->count());
        $this->assertSame([], Storage::disk('local')->allFiles(), 'the duplicate file was not stored');
    }

    public function test_the_same_bytes_in_another_school_or_as_another_type_are_not_blocked(): void
    {
        $content = 'curriculum-other-scope-' . uniqid();
        DB::table('document_master')->where('id', 66)->update(['checksum_sha256' => hash('sha256', $content)]);
        session()->put(['user_id' => 7013, 'sub_institute_id' => 1]);
        $request = Request::create('/api/v1/documents', 'POST', ['declared_type' => 'general'], [], ['file' => UploadedFile::fake()->createWithContent('same.pdf', $content)]);

        $response = app(DocumentController::class)->store($request);

        $this->assertSame(201, $response->status(), (string) $response->getContent());
    }

    public function test_curriculum_extraction_jobs_go_to_the_dedicated_queue_only(): void
    {
        $job = new \App\Jobs\ProcessDocumentPipelineJob(66, 7013);

        $this->assertSame('pdf_extraction', $job->connection);
        $this->assertSame('pdf-extraction', $job->queue);
        $retryAfter = (int) config('queue.connections.pdf_extraction.retry_after');
        $this->assertGreaterThan($job->timeout, $retryAfter, 'retry_after must exceed the job timeout or a running job is handed to a second worker');
        $this->assertGreaterThanOrEqual(
            (int) config('pdf_engine.slot_wait_seconds') + intdiv((int) config('pdf_engine.limits.doc_timeout_ms'), 1000),
            $job->timeout
        );
    }

    public function test_the_tab_lists_curriculum_documents_with_counts_taken_from_storage_results(): void
    {
        $this->stageExtraction($this->proposal);
        (new CurriculumStructureService())->approve($this->doc(), new DocumentStorageService(), [], 7013);
        session()->put(['user_id' => 7013, 'sub_institute_id' => 1]);

        $response = app(DocumentController::class)->curriculumIndex(Request::create('/api/v1/documents/curriculum', 'GET'));
        $rows = collect($response->getData(true)['data'])->keyBy('id');

        $this->assertSame(['detected' => 16, 'matched' => 9, 'stored' => 7, 'pending' => 0, 'failed' => 0], $rows[66]['chapters']);
        $this->assertSame('completed', $rows[66]['stage']);
        $this->assertSame(66, $rows[67]['duplicate_of']);
        $this->assertSame(66, $rows[68]['duplicate_of']);
        $this->assertNull($rows[66]['duplicate_of']);
        $this->assertSame('pending', $rows[67]['stage']);
    }
}
