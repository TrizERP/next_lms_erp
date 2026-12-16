<?php

namespace Tests\Unit\Documents;

use App\Support\ChapterMasterCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The statement matcher behind the global Course Master cache invalidation. The wiring (DB::listen + afterCommit) is
 * exercised against a real database in the isolated feature suite.
 */
final class ChapterMasterCacheTest extends TestCase
{
    #[DataProvider('writes')]
    public function test_writes_to_watched_tables_are_detected(string $sql): void
    {
        $this->assertTrue(ChapterMasterCache::writesCourseData($sql), $sql);
    }

    #[DataProvider('nonWrites')]
    public function test_reads_and_other_tables_are_ignored(string $sql): void
    {
        $this->assertFalse(ChapterMasterCache::writesCourseData($sql), $sql);
    }

    public static function writes(): array
    {
        return [
            ['insert into `topic_master` (`name`) values (?)'],
            ['insert ignore into lms_concept (a) values (?)'],
            ['update `chapter_master` set `chapter_name` = ? where `id` = ?'],
            ['  UPDATE topic_master SET topic_show_hide = 0 WHERE id = 1'],
            ['delete from `lms_concept` where `id` = ?'],
            ['replace into semantic_intelligence (a) values (?)'],
            ['insert into `vivek_erp`.`topic_master` (a) values (?)'],
            ['update semantic_intelligence set total_concepts = 9'],
        ];
    }

    public static function nonWrites(): array
    {
        return [
            ['select * from `topic_master` where `id` = ?'],
            ['insert into `topic_master_backup` (a) values (?)'],
            ['update `lms_concept_outcome` set a = 1'],
            ['delete from `tblstudent` where id = 1'],
            ['select * from chapter_master for update'],
        ];
    }
}
