<?php

namespace Tests\Feature\Documents;

use App\Models\lms\LmsConceptModel;
use App\Support\ChapterMasterCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Throwaway-database only (iso_* on 127.0.0.1). Proves the Course Master cache version moves after a COMMITTED
 * create, update or delete of chapters, topics and concepts made through the query builder, raw SQL and Eloquent,
 * and does not move for a rolled-back write or a read. Rows are created and removed by the test itself.
 */
class ChapterMasterCacheInvalidationIsolatedTest extends TestCase
{
    private array $topicIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) DB::connection()->getDatabaseName();
        $host = (string) config('database.connections.' . config('database.default') . '.host');
        if (!in_array($host, ['127.0.0.1', 'localhost'], true) || !str_starts_with($db, 'iso_')) {
            $this->markTestSkipped("Not an isolated database ($host / $db).");
        }
        config(['cache.default' => 'array']);
        Cache::store('array')->flush();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($this->topicIds) {
            DB::table('topic_master')->whereIn('id', $this->topicIds)->delete();
        }
        parent::tearDown();
    }

    private function version(): string
    {
        return ChapterMasterCache::version(1, 42, 3978);
    }

    private function topicRow(string $name): array
    {
        return ['sub_institute_id' => 1, 'chapter_id' => 1, 'name' => $name];
    }

    private function newTopic(string $name = '__cache_probe__'): int
    {
        $id = (int) DB::table('topic_master')->insertGetId($this->topicRow($name));
        $this->topicIds[] = $id;

        return $id;
    }

    private function assertMoves(callable $write, string $why): void
    {
        $before = $this->version();
        usleep(2000);
        $write();
        $this->assertNotSame($before, $this->version(), "version did not change after: $why");
    }

    public function test_query_builder_create_update_delete_each_invalidate(): void
    {
        $id = 0;
        $this->assertMoves(function () use (&$id) { $id = $this->newTopic(); }, 'topic insert');
        $this->assertMoves(fn () => DB::table('topic_master')->where('id', $id)->update(['name' => '__cache_probe2__']), 'topic update');
        $this->assertMoves(fn () => DB::table('topic_master')->where('id', $id)->delete(), 'topic delete');
        $this->topicIds = [];
    }

    public function test_raw_sql_and_transaction_writes_invalidate_after_commit(): void
    {
        $id = $this->newTopic();
        $this->assertMoves(fn () => DB::statement('update topic_master set name = ? where id = ?', ['__cache_probe3__', $id]), 'raw update');
        $this->assertMoves(function () use ($id) {
            DB::transaction(fn () => DB::table('topic_master')->where('id', $id)->update(['name' => '__cache_probe4__']));
        }, 'update inside a transaction');
    }

    public function test_rolled_back_write_and_reads_do_not_invalidate(): void
    {
        $id = $this->newTopic();
        $before = $this->version();
        usleep(2000);
        DB::table('topic_master')->where('id', $id)->first();
        DB::beginTransaction();
        DB::table('topic_master')->where('id', $id)->update(['name' => '__rolled_back__']);
        DB::rollBack();
        $this->assertSame($before, $this->version());
    }

    public function test_eloquent_concept_save_and_delete_invalidate(): void
    {
        $this->assertMoves(function () {
            $m = new LmsConceptModel();
            $m->forceFill(['sub_institute_id' => 1, 'chapter_id' => 1, 'topic_id' => 0, 'name' => '__cache_probe_concept__'])->save();
            $this->conceptId = $m->getKey();
        }, 'eloquent concept insert');
        $this->assertMoves(fn () => LmsConceptModel::query()->whereKey($this->conceptId)->delete(), 'eloquent concept delete');
    }

    private $conceptId;
}
