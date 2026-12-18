<?php

namespace Tests\Feature\Documents;

use App\Services\Documents\Textbook\TextbookConceptIntelligence;
use App\Services\Documents\Textbook\TextbookIntelligenceService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Runs ONLY against a throwaway database named iso_* on 127.0.0.1; every test is rolled back.
 *   DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=iso_curr DB_USERNAME=root DB_PASSWORD= \
 *   php vendor/phpunit/phpunit/phpunit tests/Feature/Documents/TextbookIntelligenceStoreIsolatedTest.php
 */
class TextbookIntelligenceStoreIsolatedTest extends TestCase
{
    private const TENANT = 1;
    private const CHAPTER = 990001;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) DB::connection()->getDatabaseName();
        $host = (string) config('database.connections.' . config('database.default') . '.host');
        if (!in_array($host, ['127.0.0.1', 'localhost'], true) || !str_starts_with($db, 'iso_')) {
            $this->markTestSkipped("Not an isolated database ($host / $db).");
        }
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function row(int $id, string $name, string $text): array
    {
        $intel = (new TextbookConceptIntelligence())->build(['name' => $name, 'content' => $text, 'pages' => [5], 'printed_pages' => [1], 'page' => 5, 'evidence' => $name], ['topic' => 'T', 'siblings' => [], 'curriculum_reason' => 'x']);

        return ['id' => $id, 'name' => $name, 'topic' => 700, 'topic_name' => 'Marine Motion', 'pages' => [5], 'printed_pages' => [1], 'intel' => $intel];
    }

    private function target(): array
    {
        return ['standard_id' => 42, 'standard_name' => 'Std 9', 'subject_id' => 3978, 'subject_name' => 'Social', 'syear' => 2022];
    }

    /** @return array<string,mixed> */
    private function blob(): array
    {
        return json_decode((string) DB::table('semantic_intelligence')->where('chapter_id', self::CHAPTER)->where('sub_institute_id', self::TENANT)->value('full_intelegance_json'), true);
    }

    public function test_entries_are_stored_under_each_concept_id_and_a_repeat_creates_nothing_new(): void
    {
        $svc = new TextbookIntelligenceService();
        $rows = [
            101 => $this->row(101, 'Waves', 'Waves are defined as moving water. For example, wind makes waves.'),
            102 => $this->row(102, 'Tides', 'Tides are the rise and fall of the sea. Tides occur twice a day in 1900 places.'),
        ];
        $first = $svc->store(self::TENANT, $this->target(), ['printed_number' => '1'], self::CHAPTER, 5001, $rows, 168);
        $this->assertSame('stored', $first['status']);
        $this->assertTrue($first['created_row']);
        $this->assertSame(2, $first['concepts']);
        $this->assertGreaterThan(0, $first['sections']);

        $storedEntries = $this->blob()['concepts'];
        $storedById = [];
        foreach ($storedEntries as $entry) {
            $id = (int) ($entry['concept']['concept_id'] ?? 0);
            $storedById[$id] = ($storedById[$id] ?? 0) + 1;
        }
        $this->assertSame([101 => 1, 102 => 1], $storedById);
        $this->assertNotEmpty($this->blob()['concepts'][0]['textbook_source']['keys']);

        $again = $svc->store(self::TENANT, $this->target(), ['printed_number' => '1'], self::CHAPTER, 5001, $rows, 168);
        $this->assertFalse($again['created_row']);
        $this->assertSame(1, DB::table('semantic_intelligence')->where('chapter_id', self::CHAPTER)->count());
        $concepts = $this->blob()['concepts'];
        $this->assertCount(2, $concepts);
        $byId = [];
        foreach ($concepts as $e) {
            $byId[$e['concept']['concept_id']] = $e;
        }
        // Each concept's own text is under its own id; nothing crosses over.
        $this->assertStringContainsString('wind', json_encode($byId[101]['real_world_applications']));
        $this->assertArrayNotHasKey('real_world_applications', $byId[102]);
        $this->assertNotEmpty($byId[101]['concept']['definition']);
        $this->assertStringContainsString('Tides', $byId[102]['knowledge_items'][0]['knowledge']);
        // Populated rule-derived sections (including rubrics) are stored cleanly once approved, without transient "review" flags.
        $this->assertArrayHasKey('assessment_rubrics', $byId[101]);
        $this->assertArrayNotHasKey('review', (array) ($byId[101]['learning_objectives'][0] ?? []));
        $this->assertStringNotContainsString('"review"', json_encode($byId[101]));
        // Dedicated columns on semantic_intelligence must be populated alongside full_intelegance_json
        // with topic_id, topic_name, concept_id, and concept_name attached per item.
        $storedRow = DB::table('semantic_intelligence')->where('chapter_id', self::CHAPTER)->where('sub_institute_id', self::TENANT)->first();
        $knowledgeCol = json_decode((string) $storedRow->knowledge, true);
        $realWorldCol = json_decode((string) $storedRow->real_world_applications, true);
        $bloomsCol = json_decode((string) $storedRow->blooms_level, true);
        $rubricsCol = json_decode((string) $storedRow->assessment_rubrics, true);
        $this->assertNotEmpty($knowledgeCol);
        $this->assertNotEmpty($realWorldCol);
        $this->assertSame(700, $knowledgeCol[0]['topic_id']);
        $this->assertSame('Marine Motion', $knowledgeCol[0]['topic_name']);
        $this->assertSame(101, $knowledgeCol[0]['concept_id']);
        $this->assertSame('Waves', $knowledgeCol[0]['concept_name']);
        $this->assertNotEmpty($rubricsCol);
        $this->assertNotEmpty($rubricsCol[0]['items']);
        if (!empty($storedRow->learning_objectives)) {
            $this->assertNotSame('', trim((string) $storedRow->learning_objective));
        }

        // The reasoning is stored as the object the screen reads, not as a list.
        if (isset($byId[101]['agent_reasoning'])) {
            $this->assertArrayNotHasKey(0, $byId[101]['agent_reasoning']);
        }
        $this->assertNotEmpty($bloomsCol);
    }

    public function test_an_existing_generated_section_and_other_concepts_are_left_alone(): void
    {
        $existing = ['concepts' => [
            ['concept' => ['concept_id' => 101, 'concept_name' => 'Waves'], 'knowledge_items' => [['knowledge' => 'From the generator']], 'skills' => [['skill' => 'Observing']]],
            ['concept' => ['concept_id' => 555, 'concept_name' => 'Other'], 'knowledge_items' => [['knowledge' => 'Other concept data']]],
        ], 'chapter_summary' => 'kept'];
        DB::table('semantic_intelligence')->insert([
            'chapter_id' => self::CHAPTER, 'sub_institute_id' => self::TENANT, 'standard_id' => 42, 'subject_id' => 3978, 'total_concepts' => 2,
            'full_intelegance_json' => json_encode($existing),
            'knowledge' => json_encode([
                ['knowledge' => 'From the generator', 'concept_id' => 101, 'concept_name' => 'Waves'],
                ['knowledge' => 'Other concept data', 'concept_id' => 555, 'concept_name' => 'Other'],
            ]),
        ]);
        $svc = new TextbookIntelligenceService();
        $r = $svc->store(self::TENANT, $this->target(), ['printed_number' => '1'], self::CHAPTER, 5001, [101 => $this->row(101, 'Waves', 'Waves are defined as moving water. For example, wind makes waves.')], 168);
        $this->assertFalse($r['created_row']);
        $this->assertGreaterThan(0, $r['skipped_sections']);
        $blob = $this->blob();
        $this->assertSame('kept', $blob['chapter_summary']);
        $by = [];
        foreach ($blob['concepts'] as $e) {
            $by[$e['concept']['concept_id']] = $e;
        }
        $this->assertSame('From the generator', $by[101]['knowledge_items'][0]['knowledge'], 'a section the generator filled is not overwritten');
        $this->assertSame('Observing', $by[101]['skills'][0]['skill']);
        $this->assertArrayHasKey('real_world_applications', $by[101], 'an empty section is filled');
        $this->assertSame('Other concept data', $by[555]['knowledge_items'][0]['knowledge']);
        $this->assertCount(2, $blob['concepts']);
        $storedRow = DB::table('semantic_intelligence')->where('chapter_id', self::CHAPTER)->where('sub_institute_id', self::TENANT)->first();
        $knowledgeCol = json_decode((string) $storedRow->knowledge, true);
        $this->assertCount(2, $knowledgeCol);
        $this->assertStringContainsString('wind', (string) $storedRow->real_world_applications);
    }
}
