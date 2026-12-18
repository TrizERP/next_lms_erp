<?php

namespace Tests\Feature\Documents;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use App\Services\Documents\Textbook\TextbookStoreException;
use App\Services\Documents\Textbook\TextbookStructureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Runs ONLY against a throwaway database named iso_* on 127.0.0.1 (same rules as CurriculumPersistenceIsolatedTest).
 * The pipeline migration is applied to that throwaway database here; every test then runs in a rolled-back
 * transaction. Anything else is skipped rather than risked.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=iso_curr DB_USERNAME=root DB_PASSWORD= \
 *   php vendor/phpunit/phpunit/phpunit tests/Feature/Documents/TextbookPersistenceIsolatedTest.php
 */
class TextbookPersistenceIsolatedTest extends TestCase
{
    private const SUBJECT = 3978;
    private const STD = 42;

    private static bool $migrated = false;

    /** @var array<string,int> */
    private array $chapter = [];

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) DB::connection()->getDatabaseName();
        $host = (string) config('database.connections.' . config('database.default') . '.host');
        if (!in_array($host, ['127.0.0.1', 'localhost'], true) || !str_starts_with($db, 'iso_')) {
            $this->markTestSkipped("Not an isolated database ($host / $db); these tests never run against the shared one.");
        }
        if (!self::$migrated) {
            (require base_path('database/migrations/2026_12_15_100000_add_textbook_pipeline_to_document_pdf_extractions.php'))->up();
            if (!\Illuminate\Support\Facades\Schema::hasColumn('chapter_master', 'source_type')) {
                (require base_path('database/migrations/2026_12_16_110000_add_textbook_origin_to_chapter_master.php'))->up();
            }
            if (!\Illuminate\Support\Facades\Schema::hasColumn('topic_master', 'textbook_document_id')) {
                (require base_path('database/migrations/2026_12_16_120000_add_textbook_item_provenance.php'))->up();
            }
            self::$migrated = true;
        }
        \App\Services\Documents\Textbook\TextbookChapterOrigin::forgetCache();
        DB::unprepared('DROP TRIGGER IF EXISTS tr_fail_topic');
        DB::unprepared("CREATE TRIGGER tr_fail_topic BEFORE INSERT ON topic_master FOR EACH ROW BEGIN IF NEW.name = '__FAIL__' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'; END IF; END");
        DB::beginTransaction();
        Storage::fake('local');
        config(['idms.disk' => 'local']);
        CurriculumPdfPipelineService::resetTableCache();
        $this->makeChapters();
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

    private function makeChapters(): void
    {
        $base = (array) DB::table('chapter_master')->where('standard_id', self::STD)->first();
        unset($base['id']);
        foreach (['Matter in Our Surroundings' => 1, 'Is Matter Around Us Pure' => 2, 'Atoms and Molecules' => 3] as $name => $order) {
            $this->chapter[$name] = DB::table('chapter_master')->insertGetId(array_merge($base, [
                'chapter_name' => $name, 'subject_id' => self::SUBJECT, 'standard_id' => self::STD, 'sub_institute_id' => 1,
                'syear' => 2022, 'unit_id' => null, 'extraction_id' => null, 'sort_order' => $order,
            ]));
        }
    }

    /** The curriculum (document 66, stored) and one textbook filed under it. @return array{0:DocumentMaster,1:DocumentPdfExtraction} */
    /** The stored curriculum (document 66) the textbooks are filed under. */
    private function stageParent(): void
    {
        DocumentPdfExtraction::where('document_id', 66)->delete();
        DocumentPdfExtraction::create([
            'document_id' => 66, 'sub_institute_id' => 1, 'version_number' => 1, 'job_uuid' => (string) Str::uuid(), 'status' => 'completed', 'stage' => 'completed',
            'active_lock' => null, 'pipeline' => 'curriculum', 'curriculum_status' => 'stored',
            'curriculum_summary' => ['target' => ['standard_id' => self::STD, 'standard_name' => '9', 'subject_id' => self::SUBJECT, 'subject_name' => 'Science', 'syear' => 2022, 'curriculum_id' => null],
                'chapter_ids' => array_map(fn ($id) => ['chapter_id' => $id], array_values($this->chapter))],
        ]);
    }

    /** The curriculum (document 66, stored) and one textbook filed under it. @return array{0:DocumentMaster,1:DocumentPdfExtraction} */
    private function stage(array $proposal, string $title = 'Science Textbook', string $sha = null): array
    {
        $this->stageParent();
        $row = (array) DB::table('document_master')->where('id', 66)->first();
        unset($row['id']);
        $id = DB::table('document_master')->insertGetId(array_merge($row, [
            'title' => $title, 'original_file_name' => $title . '.pdf', 'declared_type' => 'textbook', 'document_type' => 'Textbook',
            'checksum_sha256' => $sha ?? hash('sha256', $title . microtime()),
        ]));
        $book = DocumentMaster::findOrFail($id);

        $json = json_encode($proposal, JSON_UNESCAPED_UNICODE);
        $base = "documents/extractions/1/{$id}/v1/job";
        Storage::disk('local')->put("$base/textbook-structure.json", $json);
        $md = '';
        foreach (range(1, 12) as $p) {
            $md .= "<!-- page $p -->\n\nPage $p text\n\n";
        }
        Storage::disk('local')->put("$base/extraction.md", $md);
        $rec = DocumentPdfExtraction::create([
            'document_id' => $id, 'sub_institute_id' => 1, 'version_number' => 1, 'job_uuid' => (string) Str::uuid(), 'status' => 'completed', 'stage' => 'completed',
            'active_lock' => null, 'pipeline' => 'textbook', 'parent_document_id' => 66, 'textbook_status' => 'awaiting_review',
            'structure_storage_path' => "$base/textbook-structure.json", 'structure_sha256' => hash('sha256', $json),
            'markdown_storage_path' => "$base/extraction.md", 'total_pages' => 12,
            'textbook_summary' => (new TextbookStructureService())->summaryOfProposal($proposal),
        ]);

        return [$book, $rec];
    }

    private function concept(string $key, string $name, array $extra = []): array
    {
        return $extra + ['key' => $key, 'name' => $name, 'description' => "$name is explained.", 'definition' => "$name is defined here.", 'kind' => 'definition',
            'page' => 4, 'pages' => [4], 'evidence' => "$name is defined here.", 'confidence' => 0.9, 'needs_review' => false, 'flags' => []];
    }

    private function proposal(array $topics = null): array
    {
        $topics ??= [
            ['key' => 'c1-t1', 'name' => 'Physical nature of matter', 'page' => 3, 'evidence' => 'Physical nature of matter', 'flags' => [], 'needs_review' => false,
                'concepts' => [$this->concept('c1-t1-k1', 'Particles of matter'), $this->concept('c1-t1-k2', 'Diffusion', ['needs_review' => true])],
                'subtopics' => [['key' => 'c1-t1-s1', 'name' => 'Brownian motion', 'page' => 5, 'evidence' => 'Brownian motion', 'flags' => [], 'needs_review' => false,
                    'concepts' => [$this->concept('c1-t1-s1-k1', 'Random movement')]]]],
        ];

        return ['document' => ['title' => 'Science Textbook', 'page_count' => 12], 'chapters' => [
            ['key' => 'c1', 'printed_number' => '1', 'name' => 'Matter in Our Surroundings', 'page_from' => 3, 'page_to' => 8, 'source' => 'toc', 'warnings' => [], 'flagged' => [], 'pages_without_text' => [], 'topics' => $topics],
        ], 'validation' => ['ok' => true, 'gaps' => [], 'warnings' => []], 'method' => 'textbook-rules-v1'];
    }

    private function counts(): array
    {
        return [
            'topics' => DB::table('topic_master')->count(), 'concepts' => DB::table('lms_concept')->count(),
            'extractions' => DB::table('document_extractions')->where('document_type', 'Chapter')->count(), 'chapters' => DB::table('chapter_master')->count(),
        ];
    }

    private function approveAll(DocumentMaster $book): array
    {
        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();
        $preview = $service->previewApproval($book, $storage, true);

        return $service->approve($book, $storage, true, 7013, null, $preview['fingerprint']);
    }

    // ------------------------------------------------------------ tests

    public function test_approval_stores_only_validated_items_and_reads_them_back(): void
    {
        [$book, $rec] = $this->stage($this->proposal());
        $before = $this->counts();

        $r = $this->approveAll($book);

        $after = $this->counts();
        // Diffusion needs review, so it is not approved by "approve all validated" and is not stored.
        $this->assertSame($before['topics'] + 2, $after['topics'], 'one topic and one subtopic');
        $this->assertSame($before['concepts'] + 2, $after['concepts']);
        $this->assertSame($before['extractions'] + 1, $after['extractions']);
        $this->assertSame($before['chapters'], $after['chapters'], 'no chapter is ever created');

        $topic = DB::table('topic_master')->where('name', 'Physical nature of matter')->first();
        $this->assertSame(0, (int) $topic->main_topic_id);
        $this->assertSame($this->chapter['Matter in Our Surroundings'], (int) $topic->chapter_id);
        $sub = DB::table('topic_master')->where('name', 'Brownian motion')->first();
        $this->assertSame((int) $topic->id, (int) $sub->main_topic_id, 'subtopic points at its topic');
        $concept = DB::table('lms_concept')->where('name', 'Random movement')->first();
        $this->assertSame((int) $sub->id, (int) $concept->topic_id);
        $this->assertSame('Textbook p.4: Random movement is defined here.', $concept->source_evidence);
        $this->assertSame(0, DB::table('lms_concept')->where('name', 'Diffusion')->count());

        $this->assertSame('partially_stored', $rec->fresh()->textbook_status);
        $this->assertSame('ready_for_review', DB::table('document_master')->where('id', $book->id)->value('processing_status'));
        $this->assertSame(2, $r['summary']['stored_topics']);
        $this->assertSame(2, $r['summary']['stored_concepts']);
        $this->assertSame('partially_stored', TextbookStructureService::uiStage($rec->fresh(), 'ready_for_review'));
    }

    public function test_stale_approval_preview_is_rejected_without_writing_records(): void
    {
        [$book, $rec] = $this->stage($this->proposal());
        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();
        $preview = $service->previewApproval($book, $storage, true);
        $before = $this->counts();
        $service->saveEdits($book, $storage, ['chapters' => [
            ['key' => 'c1', 'topics' => [['key' => 'c1-t1', 'name' => 'Teacher reviewed title']]],
        ]], 7013);

        try {
            $service->approve($book, $storage, true, 7013, null, $preview['fingerprint']);
            $this->fail('an approval based on an outdated preview must be refused');
        } catch (TextbookStoreException $e) {
            $this->assertSame(409, $e->status);
            $this->assertStringContainsString('out of date', $e->getMessage());
        }
        $this->assertSame($before, $this->counts());
        $this->assertSame('awaiting_review', $rec->fresh()->textbook_status);
    }

    public function test_preview_proposes_proven_legacy_rows_for_reuse_without_duplicating_them(): void
    {
        [$book, $rec] = $this->stage($this->proposal());
        $this->approveAll($book);

        $stored = $rec->fresh()->textbook_summary['stored'];
        $topicIds = array_column($stored['items']['c1']['topics'], 'id');
        $conceptIds = array_column($stored['items']['c1']['concepts'], 'id');
        $provenance = [
            'textbook_document_id' => null, 'textbook_chapter_key' => null, 'textbook_item_key' => null,
            'textbook_parent_key' => null, 'textbook_order' => null,
        ];
        DB::table('topic_master')->whereIn('id', $topicIds)->update($provenance);
        DB::table('lms_concept')->whereIn('id', $conceptIds)->update($provenance);

        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();
        $preview = $service->previewApproval($book, $storage, true);
        $this->assertSame(2, $preview['summary']['adopt_topics']);
        $this->assertSame(2, $preview['summary']['adopt_concepts']);
        $this->assertSame(0, $preview['summary']['add_topics']);
        $this->assertSame(0, $preview['summary']['add_concepts']);

        $service->approve($book, $storage, true, 7013, null, $preview['fingerprint']);

        $this->assertSame($topicIds, DB::table('topic_master')->whereIn('id', $topicIds)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($conceptIds, DB::table('lms_concept')->whereIn('id', $conceptIds)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(2, DB::table('topic_master')->where('textbook_document_id', $book->id)->count());
        $this->assertSame(2, DB::table('lms_concept')->where('textbook_document_id', $book->id)->count());
    }

    public function test_validated_concepts_are_linked_to_outcomes_and_competencies_and_weak_matches_are_only_suggested(): void
    {
        [$book, $rec] = $this->stage($this->proposal([
            ['key' => 'c1-t1', 'name' => 'Floating and sinking', 'page' => 3, 'evidence' => 'Floating and sinking', 'flags' => [], 'needs_review' => false,
                'concepts' => [
                    $this->concept('c1-t1-k1', 'Law of buoyancy', ['description' => 'An object floats or sinks in a liquid depending on the upward force of the liquid.']),
                    $this->concept('c1-t1-k2', 'Temperature', ['description' => 'Temperature is measured in degrees.']),
                    $this->concept('c1-t1-k3', 'Trade routes', ['description' => 'Merchants carried goods along trade routes.']),
                ], 'subtopics' => []],
        ]));
        $cid = 990001;
        $parent = DocumentPdfExtraction::where('document_id', 66)->first();
        $sum = $parent->curriculum_summary;
        $sum['target']['curriculum_id'] = $cid;
        $parent->update(['curriculum_summary' => $sum]);
        $chapterId = $this->chapter['Matter in Our Surroundings'];
        $base = ['curriculum_id' => $cid, 'standard_id' => self::STD, 'subject_id' => self::SUBJECT, 'chapter_id' => $chapterId, 'created_at' => now(), 'updated_at' => now()];
        $goal = DB::table('lms_learning_outcomes')->insertGetId($base + ['code' => 'G1', 'type' => 'goal', 'description' => 'Goal about the physical world']);
        $comp = DB::table('lms_learning_outcomes')->insertGetId($base + ['code' => 'C1', 'type' => 'competency', 'parent_id' => $goal, 'description' => 'Understands how matter behaves and why objects float or sink in liquids and gases']);
        DB::table('lms_learning_outcomes')->insert($base + ['code' => 'C1-LO-1', 'type' => 'learning_outcome', 'parent_id' => $comp, 'description' => 'Explain the law of buoyancy and why an object floats or sinks in a liquid.']);

        $this->approveAll($book);
        $links = DB::table('lms_concept_outcome')->where('curriculum_id', $cid)->get();
        $this->assertCount(1, $links, 'only the strong match is stored');
        $this->assertSame('C1-LO-1', $links[0]->outcome_code);
        $this->assertSame('learning_outcome', $links[0]->outcome_type);
        $this->assertSame('C1', $links[0]->competency_code);
        $this->assertSame('G1', $links[0]->goal_code);
        // Approving again does not duplicate the link.
        $this->approveAll($book);
        $this->assertSame(1, DB::table('lms_concept_outcome')->where('curriculum_id', $cid)->count());
    }

    public function test_a_repeated_approval_creates_nothing_new(): void
    {
        [$book] = $this->stage($this->proposal());
        $this->approveAll($book);
        $once = $this->counts();

        $again = $this->approveAll($book);

        $this->assertSame($once, $this->counts());
        $this->assertSame(0, $again['chapters'][0]['created']['concepts']);
        $this->assertSame(2, $again['chapters'][0]['matched']['concepts']);
        $this->assertSame('stored', $again['chapters'][0]['intelligence']['status']);
        $this->assertGreaterThan(0, $again['chapters'][0]['intelligence']['sections']);
    }

    public function test_an_existing_curriculum_topic_is_merged_not_duplicated_and_left_untouched(): void
    {
        $chapterId = $this->chapter['Matter in Our Surroundings'];
        $existingId = DB::table('topic_master')->insertGetId([
            'sub_institute_id' => 1, 'chapter_id' => $chapterId, 'extraction_id' => 1, 'main_topic_id' => 0, 'name' => 'Physical Nature of Matter',
            'topic_show_hide' => 1, 'topic_sort_order' => 1, 'syear' => 2022, 'source_evidence' => 'Curriculum PDF, page 2', 'created_at' => now(), 'updated_at' => now(),
        ]);
        [$book] = $this->stage($this->proposal());
        $before = $this->counts();

        $this->approveAll($book);

        $this->assertSame($before['topics'] + 1, $this->counts()['topics'], 'only the subtopic is new');
        $row = DB::table('topic_master')->where('id', $existingId)->first();
        $this->assertSame('Physical Nature of Matter', $row->name);
        $this->assertSame('Curriculum PDF, page 2', $row->source_evidence);
        $this->assertSame($existingId, (int) DB::table('lms_concept')->where('name', 'Particles of matter')->value('topic_id'));
        $this->assertSame($existingId, (int) DB::table('topic_master')->where('name', 'Brownian motion')->value('main_topic_id'));
    }

    public function test_a_second_textbook_reuses_concepts_and_keeps_its_own_source(): void
    {
        [$first] = $this->stage($this->proposal());
        $this->approveAll($first);
        $afterFirst = $this->counts();
        [$second, $rec2] = $this->stage($this->proposal(), 'Another Science Book');

        $this->approveAll($second);

        $now = $this->counts();
        $this->assertSame($afterFirst['topics'], $now['topics']);
        $this->assertSame($afterFirst['concepts'], $now['concepts'], 'no duplicate concepts');
        $this->assertSame($afterFirst['extractions'], $now['extractions'], 'identical chapter text is one row');
        $this->assertSame(2, (int) $rec2->fresh()->textbook_summary['stored']['matched']['concepts']);
    }

    public function test_the_stored_tree_is_read_back_from_the_database(): void
    {
        [$book] = $this->stage($this->proposal());
        $this->approveAll($book);

        $tree = (new TextbookStructureService())->tree($book);

        $this->assertCount(1, $tree['chapters']);
        $c = $tree['chapters'][0];
        $this->assertSame('Matter in Our Surroundings', $c['name']);
        $this->assertSame(1, $c['topics']);
        $this->assertSame(1, $c['subtopics']);
        $this->assertSame(2, $c['concepts']);
        $this->assertSame(2, $c['topic_list'][0]['concept_count']);
        $this->assertSame([$book->id], $c['topic_list'][0]['concepts'][0]['textbook_ids']);
        $this->assertSame(4, $c['topic_list'][0]['concepts'][0]['page']);
    }

    public function test_a_failure_in_the_middle_stores_nothing_and_a_retry_works(): void
    {
        $topics = $this->proposal()['chapters'][0]['topics'];
        $topics[] = ['key' => 'c1-t2', 'name' => '__FAIL__', 'page' => 6, 'evidence' => 'x', 'flags' => [], 'needs_review' => false, 'concepts' => [], 'subtopics' => []];
        [$book, $rec] = $this->stage($this->proposal($topics));
        $before = $this->counts();

        try {
            $this->approveAll($book);
            $this->fail('the forced failure must surface');
        } catch (TextbookStoreException) {
            // safe message only
        }

        $this->assertSame($before, $this->counts(), 'nothing was saved');
        $this->assertSame('store_failed', $rec->fresh()->textbook_status);
        $this->assertNotNull($rec->fresh()->structure_storage_path, 'the extraction is kept for the retry');
        $this->assertSame('failed', TextbookStructureService::uiStage($rec->fresh(), 'ready_for_review'));
    }

    public function test_unapproved_parents_block_storing_with_clear_messages(): void
    {
        $p = $this->proposal();
        $p['chapters'][] = ['key' => 'c2', 'printed_number' => '9', 'name' => 'Something Not In The Curriculum', 'page_from' => 9, 'page_to' => 11, 'source' => 'toc', 'warnings' => [], 'flagged' => [], 'pages_without_text' => [],
            'topics' => [['key' => 'c2-t1', 'name' => 'Lonely topic', 'page' => 9, 'evidence' => 'Lonely topic', 'flags' => [], 'needs_review' => false, 'concepts' => [], 'subtopics' => []]]];
        [$book, $rec] = $this->stage($p);
        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();
        $before = $this->counts();

        // Skip the unmapped chapter, but approve a concept without its topic.
        $service->saveEdits($book, $storage, ['chapters' => [
            ['key' => 'c2', 'skip' => true],
            ['key' => 'c1', 'topics' => [['key' => 'c1-t1', 'concepts' => [['key' => 'c1-t1-k2', 'approved' => true]]]]],
        ]], 7013);
        try {
            $service->approve($book, $storage, false, 7013);
            $this->fail('a concept under an unapproved topic must block storing');
        } catch (TextbookStoreException $e) {
            $this->assertStringContainsString('is not approved', $e->errors['c1'][0]);
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_an_unmapped_chapter_is_stored_under_its_own_chapter_then_mapped_later_without_duplicates(): void
    {
        $p = $this->proposal();
        $p['chapters'][] = ['key' => 'c2', 'printed_number' => '9', 'name' => 'Governance and Public Policy', 'page_from' => 9, 'page_to' => 11, 'source' => 'toc', 'warnings' => [], 'flagged' => [], 'pages_without_text' => [],
            'topics' => [['key' => 'c2-t1', 'name' => 'Public policy', 'page' => 9, 'evidence' => 'Public policy', 'flags' => [], 'needs_review' => false,
                'concepts' => [$this->concept('c2-t1-k1', 'Policy cycle')], 'subtopics' => []]]];
        [$book] = $this->stage($p);
        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();
        $curriculumChapters = DB::table('chapter_master')->where('source_type', 'textbook')->count();

        $this->approveAll($book);
        $own = DB::table('chapter_master')->where('source_type', 'textbook')->where('source_document_id', $book->id)->get();
        $this->assertSame($curriculumChapters + 1, DB::table('chapter_master')->where('source_type', 'textbook')->count());
        $this->assertSame('c2', $own->first()->source_chapter_key);
        $this->assertNull($own->first()->unit_id, 'it is not a curriculum chapter');
        $ownId = (int) $own->first()->id;
        $this->assertSame(1, DB::table('topic_master')->where('chapter_id', $ownId)->count());
        $this->assertSame(1, DB::table('lms_concept')->where('chapter_id', $ownId)->count());
        $this->assertSame(0, DB::table('lms_concept_outcome')->whereIn('concept_id', DB::table('lms_concept')->where('chapter_id', $ownId)->pluck('id'))->count(), 'no curriculum relationships are invented');

        // The same approval again adds nothing, and the chapter is not offered as a curriculum chapter.
        $before = $this->counts();
        $this->approveAll($book);
        $this->assertSame($before, $this->counts());
        $review = $service->review($book, $storage);
        $c2 = collect($review['chapters'])->firstWhere('key', 'c2');
        $this->assertNull($c2['mapping']['chapter_id']);
        $this->assertSame($ownId, $c2['own_chapter_id']);
        $this->assertNotContains($ownId, array_column($review['chapter_options'], 'id'));

        // Mapping later moves everything to the curriculum chapter and removes the own row.
        $target = $this->chapter['Atoms and Molecules'];
        $service->mapStoredChapter($book, $storage, 'c2', $target, 7013);
        $this->assertSame(0, DB::table('chapter_master')->where('id', $ownId)->count());
        $this->assertSame(1, DB::table('topic_master')->where('chapter_id', $target)->count());
        $this->assertSame(1, DB::table('lms_concept')->where('chapter_id', $target)->count());
        $mapped = collect($service->review($book, $storage)['chapters'])->firstWhere('key', 'c2');
        $this->assertSame($target, $mapped['mapping']['chapter_id']);
        $this->assertNull($mapped['own_chapter_id']);
        // And a further approval stays on the curriculum chapter without duplicating.
        $before = $this->counts();
        $this->approveAll($book);
        $this->assertSame($before, $this->counts());
    }

    public function test_mapping_a_stored_chapter_is_refused_when_the_curriculum_chapter_already_has_the_same_name(): void
    {
        $p = $this->proposal();
        $p['chapters'][] = ['key' => 'c2', 'printed_number' => '9', 'name' => 'Unlisted chapter', 'page_from' => 9, 'page_to' => 11, 'source' => 'toc', 'warnings' => [], 'flagged' => [], 'pages_without_text' => [],
            'topics' => [['key' => 'c2-t1', 'name' => 'Public policy', 'page' => 9, 'evidence' => 'Public policy', 'flags' => [], 'needs_review' => false, 'concepts' => [$this->concept('c2-t1-k1', 'Policy cycle')], 'subtopics' => []]]];
        [$book] = $this->stage($p);
        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();
        $this->approveAll($book);
        $target = $this->chapter['Atoms and Molecules'];
        DB::table('topic_master')->insert(['sub_institute_id' => 1, 'chapter_id' => $target, 'name' => 'Public policy', 'main_topic_id' => 0, 'syear' => 2022, 'topic_sort_order' => 1]);
        $before = $this->counts();
        try {
            $service->mapStoredChapter($book, $storage, 'c2', $target, 7013);
            $this->fail('a same-named topic must stop the move');
        } catch (TextbookStoreException $e) {
            $this->assertStringContainsString('already exists', $e->errors['c2'][0]);
        }
        $this->assertSame($before, $this->counts());
        $this->assertSame(1, DB::table('chapter_master')->where('source_type', 'textbook')->where('source_document_id', $book->id)->count(), 'the own chapter stays');
    }

    public function test_review_edits_are_sanitised_and_cannot_change_evidence(): void
    {
        [$book] = $this->stage($this->proposal());
        $service = new TextbookStructureService();
        $review = $service->saveEdits($book, new DocumentStorageService(), ['chapters' => [['key' => 'c1', 'evil' => 1, 'topics' => [
            ['key' => 'c1-t1', 'name' => str_repeat('x', 400), 'evidence' => 'FORGED', 'page' => 99, 'concepts' => [['key' => 'c1-t1-k1', 'evidence' => 'FORGED', 'page' => 99, 'name' => 'Renamed']]],
        ]]]], 7013);

        $t = $review['chapters'][0]['topics'][0];
        $this->assertSame(245, mb_strlen($t['name']));
        $this->assertSame('Physical nature of matter', $t['evidence']);
        $this->assertSame(3, $t['page']);
        $this->assertSame('Renamed', $t['concepts'][0]['name']);
        $this->assertSame('Particles of matter is defined here.', $t['concepts'][0]['evidence']);
        $this->assertSame(4, $t['concepts'][0]['page']);
    }

    public function test_a_mapped_chapter_from_another_school_is_refused(): void
    {
        $other = DB::table('chapter_master')->insertGetId(array_merge((array) DB::table('chapter_master')->where('id', $this->chapter['Atoms and Molecules'])->first(), ['id' => null, 'sub_institute_id' => 2, 'chapter_name' => 'Atoms and Molecules']));
        [$book] = $this->stage($this->proposal());
        $service = new TextbookStructureService();
        $service->saveEdits($book, new DocumentStorageService(), ['chapters' => [['key' => 'c1', 'chapter_id' => $other]]], 7013);

        // The foreign chapter is not an option, so the manual choice is ignored and the chapter keeps its own match.
        $review = $service->review($book, new DocumentStorageService());
        $this->assertSame($this->chapter['Matter in Our Surroundings'], $review['chapters'][0]['mapping']['chapter_id']);
        $this->assertNotContains($other, array_column($review['chapter_options'], 'id'));
    }

    public function test_the_library_hides_textbooks_and_the_curriculum_tab_never_lists_them(): void
    {
        [$book] = $this->stage($this->proposal());

        $this->assertFalse(DocumentMaster::withoutCurriculum()->where('document_master.id', $book->id)->exists());
        $this->assertFalse(DocumentMaster::curriculumOnly()->where('document_master.id', $book->id)->exists(), 'a textbook is not a curriculum');
        $this->assertTrue(DocumentMaster::curriculumOnly()->where('document_master.id', 66)->exists());

        $list = (new TextbookStructureService())->listFor(DocumentMaster::findOrFail(66));
        $this->assertCount(1, $list);
        $this->assertSame($book->id, $list[0]['id']);
        $this->assertSame('ready_for_review', $list[0]['stage']);
        $this->assertTrue($list[0]['can_review']);
        $this->assertSame(1, $list[0]['summary']['chapters_detected']);
        $this->assertSame(3, $list[0]['summary']['concepts'], 'two under the topic and one under the subtopic');
    }

    /**
     * The whole path with the real offline engine: upload through the controller, run the queued job, read the
     * topics and concepts, review, approve, store, read back. Needs node and the pdf-engine dependencies.
     */
    public function test_real_engine_end_to_end_from_upload_to_stored_concepts(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->stageParent();
        session()->put(['user_id' => 7013, 'sub_institute_id' => 1]);
        $pdf = new \Illuminate\Http\UploadedFile(base_path('tests/Fixtures/textbook/science_textbook.pdf'), 'Science Textbook.pdf', 'application/pdf', null, true);

        // A curriculum PDF, or the same file twice, is refused; the real textbook is accepted.
        $request = fn (array $extra = []) => \Illuminate\Http\Request::create('/api/v1/documents', 'POST', ['declared_type' => 'textbook', 'parent_document_id' => 66, 'visibility' => 'organization'] + $extra, [], ['file' => $pdf]);
        $controller = app(\App\Http\Controllers\api\v1\DocumentController::class);
        $res = $controller->store($request());
        $this->assertSame(201, $res->getStatusCode(), (string) $res->getContent());
        $id = (int) $res->getData(true)['data']['id'];
        $this->assertSame('textbook', $res->getData(true)['data']['pdf_extraction']['pipeline']);
        $this->assertSame(409, $controller->store($request())->getStatusCode(), 'the same textbook is not attached twice');

        $curriculumPdf = new \Illuminate\Http\UploadedFile(base_path('tests/Fixtures/textbook/science_textbook.pdf'), 'x.pdf', 'application/pdf', null, true);
        DB::table('document_master')->where('id', 66)->update(['checksum_sha256' => hash_file('sha256', $curriculumPdf->getRealPath())]);
        DB::table('document_master')->where('id', $id)->update(['deleted_at' => now()]);
        $refused = $controller->store($request());
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertStringContainsString('curriculum PDF', $refused->getData(true)['message']);
        DB::table('document_master')->where('id', $id)->update(['deleted_at' => null]);

        // Run the job as the worker would.
        $job = new \App\Jobs\ProcessDocumentPipelineJob($id, 7013);
        app()->call([$job, 'handle']);

        $rec = DocumentPdfExtraction::where('document_id', $id)->firstOrFail();
        // The engine never calls content "verified" on its own, so a clean run ends as needs_review.
        $this->assertContains($rec->status, ['completed', 'needs_review'], (string) $rec->failure_reason);
        $this->assertSame('awaiting_review', $rec->textbook_status, json_encode($rec->textbook_summary));
        $this->assertSame('ready_for_review', TextbookStructureService::uiStage($rec, 'ready_for_review'));
        $this->assertSame('Textbook', DB::table('document_master')->where('id', $id)->value('document_type'));
        $this->assertSame(3, $rec->textbook_summary['chapters_detected']);

        $book = DocumentMaster::findOrFail($id);
        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();
        $review = $service->review($book, $storage);
        foreach ($review['chapters'] as $c) {
            $this->assertNotNull($c['mapping']['chapter_id'], 'chapter "' . $c['name'] . '" maps to the stored curriculum chapter');
            $this->assertGreaterThan(0, $c['coverage']['topics'], $c['name']);
        }

        $before = $this->counts();
        $r = $this->approveAll($book);
        $after = $this->counts();
        // The fixture book has topic headings but no sub headings: each topic with its own text is stored as one concept.
        $this->assertGreaterThan($before['topics'], $after['topics']);
        $this->assertSame($before['chapters'], $after['chapters']);
        $this->assertSame('stored', $rec->fresh()->textbook_status);
        $this->assertSame($r['summary']['stored_concepts'], $after['concepts'] - $before['concepts']);

        $tree = $service->tree($book);
        $this->assertCount(3, $tree['chapters']);
        $this->assertSame($r['summary']['stored_concepts'], array_sum(array_column($tree['chapters'], 'concepts')));
        $this->assertGreaterThan(0, $r['summary']['stored_concepts']);

        $again = $this->approveAll($book);
        $this->assertSame($after, $this->counts(), 'a repeat creates nothing');
        $this->assertSame(0, array_sum(array_column(array_column($again['chapters'], 'created'), 'concepts')));

        // The extraction viewer gets exact per-page Markdown for the textbook too.
        $preview = app(CurriculumPdfPipelineService::class)->buildRawPreview($book, $storage);
        $this->assertCount(10, $preview['pages']);
        foreach ($preview['pages'] as $p) {
            $this->assertIsString($p['markdown'], 'page ' . $p['page_number']);
            $this->assertStringNotContainsString('<!-- page', $p['markdown']);
        }
        $this->assertStringContainsString('Mixtures', $preview['pages'][4]['markdown']);
        $this->assertStringNotContainsString('Mixtures', $preview['pages'][1]['markdown']);
        $this->assertFalse(DocumentMaster::withoutCurriculum()->where('document_master.id', $id)->exists());
    }

    public function test_only_a_textbook_filed_under_a_curriculum_uses_the_engine(): void
    {
        $svc = app(CurriculumPdfPipelineService::class);
        [$book] = $this->stage($this->proposal());
        $this->assertTrue($svc->shouldUsePdfEngine($book));

        $plain = DocumentMaster::findOrFail(67);
        DB::table('document_master')->where('id', 67)->update(['declared_type' => 'textbook']);
        $this->assertFalse($svc->shouldUsePdfEngine($plain->fresh()), 'a document only labelled textbook stays on the legacy path');
    }

    // ------------------------------------------------------------ chapter-level consistency ("Oceans and Life")

    /** The curriculum topics of the real chapter, one AI-content concept each (what was in the database before the textbook). */
    private function seedOceansCurriculum(int $chapterId): array
    {
        $ids = [];
        $order = 0;
        foreach ([
            'Introduction to ocean relief, movement of ocean water- waves, tides and currents',
            'Marine resources and their significance; open seas, navigation fishing, and livelihood concerns and challenges',
            'Cyclones and Tsunamis — early warning systems',
            'International maritime rules and regulations',
        ] as $name) {
            $tid = DB::table('topic_master')->insertGetId([
                'sub_institute_id' => 1, 'chapter_id' => $chapterId, 'extraction_id' => 1, 'main_topic_id' => 0, 'name' => $name, 'topic_show_hide' => 1,
                'topic_sort_order' => ++$order, 'syear' => 2022, 'source_evidence' => 'Curriculum PDF, page 11', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $cid = DB::table('lms_concept')->insertGetId([
                'name' => $name, 'subject_id' => self::SUBJECT, 'standard_id' => self::STD, 'chapter_id' => $chapterId, 'topic_id' => $tid, 'sub_institute_id' => 1,
                'syear' => 2021, 'source_evidence' => 'ai_content_agent_generation', 'review_status' => 'verified', 'concept_show_hide' => 1, 'created_at' => now(),
            ]);
            $ids[$name] = ['topic' => $tid, 'concept' => $cid];
        }

        return $ids;
    }

    private function oceansProposal(): array
    {
        $t = fn (string $key, string $name, array $concepts) => ['key' => $key, 'name' => $name, 'page' => 3, 'evidence' => $name, 'flags' => [], 'needs_review' => false, 'concepts' => $concepts, 'subtopics' => []];

        return $this->proposal([
            $t('c1-t1', 'Ocean Relief', [$this->concept('c1-t1-k1', 'Continental shelf')]),
            $t('c1-t2', 'Movement of Ocean Water—Waves, Tides, and Currents', [$this->concept('c1-t2-k1', 'Waves'), $this->concept('c1-t2-k2', 'Ocean Currents')]),
            $t('c1-t3', 'Marine Resources and Their Significance', [$this->concept('c1-t3-k1', 'Significance of Marine Resources')]),
            $t('c1-t4', 'Cyclones and Tsunamis — Early Warning Systems', [$this->concept('c1-t4-k1', 'Tsunami warning')]),
            $t('c1-t5', 'International Maritime Rules and Regulations', [$this->concept('c1-t5-k1', 'Important Maritime Rules and Regulations')]),
            $t('c1-t6', 'Maritime Zones', [$this->concept('c1-t6-k1', 'Exclusive economic zone')]),
        ]);
    }

    private function courseMasterChapter(int $chapterId): array
    {
        config(['cache.default' => 'array']);
        $req = \Illuminate\Http\Request::create('/lms/new_chapter_master', 'GET', ['sub_institute_id' => 1, 'standard_id' => self::STD, 'subject_id' => self::SUBJECT]);
        $data = app(\App\Http\Controllers\lms\nextAPI\chapterMasterController::class)->index($req)->getData(true);
        foreach ($data['data'] as $c) {
            if ($c['chapter_id'] === $chapterId) {
                return $c;
            }
        }
        $this->fail('chapter missing from the Course Master response');
    }

    public function test_textbook_hierarchy_is_separate_from_curriculum_and_both_pages_agree(): void
    {
        $chapterId = $this->chapter['Matter in Our Surroundings'];
        DB::table('chapter_master')->where('id', $chapterId)->update(['show_hide' => 1]);
        $existing = $this->seedOceansCurriculum($chapterId);
        [$book] = $this->stage($this->oceansProposal());
        $service = new TextbookStructureService();
        $storage = new DocumentStorageService();

        // BEFORE: Course Master shows the 4 curriculum topics and 4 AI-content concepts.
        $before = $this->courseMasterChapter($chapterId);
        $this->assertCount(4, $before['topics']);
        $this->assertCount(4, $before['concepts']);

        // The preview already says which topics will be reused, using the same rule as storing.
        $preview = $service->review($book, $storage);
        $byName = [];
        foreach ($preview['chapters'][0]['topics'] as $t) {
            $byName[$t['name']] = $t['match'];
        }
        $this->assertSame($existing['Introduction to ocean relief, movement of ocean water- waves, tides and currents']['topic'], $byName['Ocean Relief']['existing_topic_id']);
        $this->assertSame($existing['Introduction to ocean relief, movement of ocean water- waves, tides and currents']['topic'], $byName['Movement of Ocean Water—Waves, Tides, and Currents']['existing_topic_id']);
        $this->assertSame('new', $byName['Maritime Zones']['status']);

        $r = $this->approveAll($book);

        // The extracted hierarchy is stored as six textbook-owned topics without changing curriculum rows.
        $this->assertSame(10, DB::table('topic_master')->where('chapter_id', $chapterId)->count());
        $textbookTopics = DB::table('topic_master')->where('chapter_id', $chapterId)
            ->where('textbook_document_id', $book->id)->orderBy('textbook_order')->pluck('name')->all();
        $this->assertSame([
            'Ocean Relief',
            'Movement of Ocean Water—Waves, Tides, and Currents',
            'Marine Resources and Their Significance',
            'Cyclones and Tsunamis — Early Warning Systems',
            'International Maritime Rules and Regulations',
            'Maritime Zones',
        ], $textbookTopics);
        $relief = (int) DB::table('topic_master')->where('chapter_id', $chapterId)
            ->where('textbook_document_id', $book->id)->where('name', 'Ocean Relief')->value('id');
        $movement = (int) DB::table('topic_master')->where('chapter_id', $chapterId)
            ->where('textbook_document_id', $book->id)->where('name', 'Movement of Ocean Water—Waves, Tides, and Currents')->value('id');
        $this->assertSame($movement, (int) DB::table('lms_concept')->where('name', 'Waves')->value('topic_id'));
        $this->assertSame($relief, (int) DB::table('lms_concept')->where('name', 'Continental shelf')->value('topic_id'));
        $this->assertSame(4 + 7, DB::table('lms_concept')->where('chapter_id', $chapterId)->count());
        // The existing rows were not touched.
        foreach ($existing as $name => $ids) {
            $this->assertSame($name, DB::table('topic_master')->where('id', $ids['topic'])->value('name'));
            $this->assertSame('ai_content_agent_generation', DB::table('lms_concept')->where('id', $ids['concept'])->value('source_evidence'));
        }

        // AFTER, Course Master reads the new rows at once (its cached list was rebuilt) ...
        $after = $this->courseMasterChapter($chapterId);
        $this->assertCount(10, $after['topics']);
        $this->assertCount(11, $after['concepts']);
        // ... and the extraction page's chapter numbers are those same rows.
        $this->assertSame(5, $r['summary']['db_topics']);
        $this->assertSame(11, $r['summary']['db_concepts']);
        $db = $service->review($book, $storage)['chapters'][0]['database'];
        $this->assertSame(5, $db['topics']);
        $this->assertSame(11, $db['concepts']);
        $this->assertSame(['curriculum' => 4, 'textbook' => 6], $db['by_source']['topics']);
        $this->assertSame(['ai_content' => 4, 'textbook' => 7], $db['by_source']['concepts']);
        $tree = $service->tree($book)['chapters'][0];
        $this->assertSame($after['topics'] ? count($after['topics']) : -1, $tree['topics'] + $tree['subtopics']);
        $this->assertSame(count($after['concepts']), $tree['concepts']);
        $this->assertSame(7, $tree['textbook_concepts']);
        $perTopic = [];
        foreach ($tree['topic_list'] as $t) {
            $perTopic[$t['name']] = $t['concept_count'];
        }
        $this->assertSame(2, $perTopic['Cyclones and Tsunamis — early warning systems']);
        $this->assertSame(1 + 1 + 2, $perTopic['Introduction to ocean relief, movement of ocean water- waves, tides and currents'], 'AI concept + Continental shelf + Waves + Ocean Currents');

        // A repeated extraction and approval adds nothing.
        $counts = $this->counts();
        $this->approveAll($book);
        $this->assertSame($counts, $this->counts());
    }

    public function test_extracting_the_same_textbook_again_creates_no_chapters_topics_concepts_or_intelligence_rows(): void
    {
        $chapterId = $this->chapter['Matter in Our Surroundings'];
        DB::table('chapter_master')->where('id', $chapterId)->update(['show_hide' => 1]);
        $this->seedOceansCurriculum($chapterId);
        // A hidden leftover of an earlier run: it must never win a match, and must stay hidden and untouched.
        $hidden = (int) DB::table('topic_master')->insertGetId(['sub_institute_id' => 1, 'chapter_id' => $chapterId, 'name' => 'Ocean Relief', 'topic_show_hide' => 0]);

        [$first] = $this->stage($this->oceansProposal(), 'Oceans first upload');
        $this->approveAll($first);
        $intel = fn () => DB::table('semantic_intelligence')->where('chapter_id', $chapterId)->count();
        $counts = $this->counts();
        $intelBefore = $intel();
        $conceptsBefore = DB::table('lms_concept')->where('chapter_id', $chapterId)->orderBy('id')->pluck('name', 'id')->all();
        $this->assertSame(0, (int) DB::table('lms_concept')->where('topic_id', $hidden)->count());

        // The same book uploaded and extracted a second time (a new document row, same content).
        [$second] = $this->stage($this->oceansProposal(), 'Oceans second upload');
        $preview = (new TextbookStructureService())->review($second, new DocumentStorageService());
        foreach ($preview['chapters'][0]['topics'] as $t) {
            $this->assertNotSame($hidden, $t['match']['existing_topic_id'] ?? null, 'a hidden duplicate must not be matched');
        }
        $this->approveAll($second);

        $this->assertSame($counts, $this->counts());
        $this->assertSame($intelBefore, $intel());
        $this->assertSame($conceptsBefore, DB::table('lms_concept')->where('chapter_id', $chapterId)->orderBy('id')->pluck('name', 'id')->all());
        $this->assertSame(0, DB::table('topic_master')->where('id', $hidden)->value('topic_show_hide'));
        $this->assertSame(1, DB::table('chapter_master')->where('id', $chapterId)->count());
    }

    public function test_reconcile_command_repoints_an_old_duplicate_and_can_be_undone(): void
    {
        $chapterId = $this->chapter['Matter in Our Surroundings'];
        $existing = $this->seedOceansCurriculum($chapterId);
        $relief = $existing['Introduction to ocean relief, movement of ocean water- waves, tides and currents']['topic'];
        // The state the live database is in: a textbook copy of the compound topic, with a concept under it.
        $dup = DB::table('topic_master')->insertGetId([
            'sub_institute_id' => 1, 'chapter_id' => $chapterId, 'extraction_id' => 1, 'main_topic_id' => 0, 'name' => 'Ocean Relief', 'topic_show_hide' => 1,
            'topic_sort_order' => 9, 'syear' => 2022, 'source_evidence' => 'Textbook p.26: Ocean Relief', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $concept = DB::table('lms_concept')->insertGetId([
            'name' => 'Continental shelf', 'subject_id' => self::SUBJECT, 'standard_id' => self::STD, 'chapter_id' => $chapterId, 'topic_id' => $dup, 'sub_institute_id' => 1,
            'syear' => 2022, 'source_evidence' => 'Textbook p.26: x', 'review_status' => 'verified', 'concept_show_hide' => 1, 'created_at' => now(),
        ]);

        $this->artisan('documents:reconcile-chapter-topics', ['chapter' => $chapterId])->assertSuccessful();
        $this->assertSame($dup, (int) DB::table('lms_concept')->where('id', $concept)->value('topic_id'), 'a dry run changes nothing');

        $this->artisan('documents:reconcile-chapter-topics', ['chapter' => $chapterId, '--apply' => true])->assertSuccessful();
        $this->assertSame($relief, (int) DB::table('lms_concept')->where('id', $concept)->value('topic_id'));
        $this->assertSame(0, (int) DB::table('topic_master')->where('id', $dup)->value('topic_show_hide'), 'hidden, never deleted');
        $this->assertSame(1, DB::table('topic_master')->where('id', $dup)->count());

        $journal = collect(glob(storage_path('app/topic-reconcile/chapter-' . $chapterId . '-*.json')))->last();
        $this->assertNotEmpty($journal);
        $this->artisan('documents:reconcile-chapter-topics', ['--undo' => $journal])->assertSuccessful();
        $this->assertSame($dup, (int) DB::table('lms_concept')->where('id', $concept)->value('topic_id'));
        $this->assertSame(1, (int) DB::table('topic_master')->where('id', $dup)->value('topic_show_hide'));
        @unlink($journal);
    }
}
