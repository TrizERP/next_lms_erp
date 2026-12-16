<?php

namespace App\Console\Commands;

use App\Services\Documents\Textbook\TextbookChapterInventory;
use App\Services\Documents\Textbook\TextbookNameIndex;
use App\Support\ChapterMasterCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Repairs topics a textbook stored as a second copy of a topic the curriculum already had (before topics were matched by
 * whole-word phrase: "Ocean Relief" next to the curriculum's "Introduction to ocean relief, movement of ocean water...").
 *
 * Nothing is deleted and nothing is merged blindly. For each textbook topic that now resolves to exactly one existing
 * topic, every row that points at the copy (concepts, content, tasks, subtopics: found from information_schema, not a
 * fixed list) is pointed at the existing topic instead, and the emptied copy is hidden (topic_show_hide = 0), which is
 * what Course Master already honours. Every change is written to a journal file first; --undo puts it all back.
 * Default is a dry run that only prints the plan.
 */
class ReconcileChapterTopics extends Command
{
    protected $signature = 'documents:reconcile-chapter-topics {chapter? : chapter_master id} {--apply : write the changes (default is a dry run)} {--undo= : path of a journal file to revert}';

    protected $description = 'Point concepts of duplicate textbook topics at the curriculum topic they belong to, hide the emptied copy, journal everything';

    public function handle(): int
    {
        if ($this->option('undo')) {
            return $this->undo((string) $this->option('undo'));
        }
        $chapterId = (int) $this->argument('chapter');
        $chapter = $chapterId > 0 ? DB::table('chapter_master')->where('id', $chapterId)->first(['id', 'chapter_name', 'standard_id', 'subject_id', 'sub_institute_id']) : null;
        if (!$chapter) {
            $this->error('Give an existing chapter id.');

            return self::FAILURE;
        }
        $plan = $this->plan((int) $chapter->id);
        $this->line(sprintf('Chapter %d "%s" (standard %d, subject %d, school %d)', $chapter->id, $chapter->chapter_name, $chapter->standard_id, $chapter->subject_id, $chapter->sub_institute_id));
        if ($plan['moves'] === []) {
            $this->info('No textbook topic duplicates an existing topic. Nothing to do.');
        }
        foreach ($plan['moves'] as $m) {
            $this->line(sprintf('  topic %d "%s"  ->  existing topic %d "%s"', $m['from'], $m['from_name'], $m['to'], $m['to_name']));
            foreach ($m['rows'] as $table => $ids) {
                $this->line(sprintf('      %-34s %d row(s) re-pointed', $table, count($ids)));
            }
            $this->line('      then topic ' . $m['from'] . ' is hidden (not deleted)');
        }
        foreach ($plan['skipped'] as $s) {
            $this->warn(sprintf('  topic %d "%s" kept: %s', $s['id'], $s['name'], $s['reason']));
        }
        if ($plan['moves'] === []) {
            return self::SUCCESS;
        }
        if (!$this->option('apply')) {
            $this->info('Dry run. Nothing was changed. Add --apply to write it.');

            return self::SUCCESS;
        }

        $journal = $this->apply($chapter, $plan);
        $this->info('Done. Journal: ' . $journal);
        $this->line('Undo with: php artisan documents:reconcile-chapter-topics --undo="' . $journal . '"');

        return self::SUCCESS;
    }

    /** @return array{moves:list<array<string,mixed>>,skipped:list<array<string,mixed>>} */
    private function plan(int $chapterId): array
    {
        $topics = DB::table('topic_master')->where('chapter_id', $chapterId)->where('main_topic_id', 0)
            ->where(fn ($q) => $q->whereNull('topic_show_hide')->orWhere('topic_show_hide', '<>', 0))
            ->orderBy('id')->get(['id', 'name', 'source_evidence']);
        $targets = [];
        $copies = [];
        foreach ($topics as $t) {
            $row = ['id' => (int) $t->id, 'name' => (string) $t->name];
            TextbookChapterInventory::topicSource($t->source_evidence) === TextbookChapterInventory::SOURCE_TEXTBOOK ? $copies[] = $row : $targets[] = $row;
        }
        $index = new TextbookNameIndex($targets);
        $moves = $skipped = [];
        foreach ($copies as $c) {
            $hit = $index->findTopic($c['name']);
            if ($hit === null) {
                continue; // a genuinely new topic from the textbook, correctly stored
            }
            $to = (int) $hit['row']['id'];
            $rows = $this->dependents($c['id']);
            $moves[] = ['from' => $c['id'], 'from_name' => $c['name'], 'to' => $to, 'to_name' => (string) $hit['row']['name'], 'rows' => $rows];
        }

        return ['moves' => $moves, 'skipped' => $skipped];
    }

    /** @return array<string,list<int>> table => ids of rows whose topic_id is the copy; includes subtopics via main_topic_id */
    private function dependents(int $topicId): array
    {
        $out = [];
        $cols = DB::select("select table_name t, column_name c from information_schema.columns c
            join information_schema.tables x using (table_schema, table_name)
            where c.table_schema = database() and x.table_type = 'BASE TABLE' and c.column_name in ('topic_id', 'main_topic_id')
              and c.table_name in (select table_name from information_schema.columns where table_schema = database() and column_name = 'id')");
        foreach ($cols as $c) {
            $table = (string) ($c->t ?? $c->table_name ?? '');
            $col = (string) ($c->c ?? $c->column_name ?? '');
            if ($table === '' || ($table === 'topic_master' && $col === 'topic_id')) {
                continue;
            }
            if ($table !== 'topic_master' && $col === 'main_topic_id') {
                continue;
            }
            $ids = DB::table($table)->where($col, $topicId)->pluck('id')->map(fn ($v) => (int) $v)->all();
            if ($ids !== []) {
                $out[$table . '.' . $col] = $ids;
            }
        }

        return $out;
    }

    /** @return string journal path */
    private function apply(object $chapter, array $plan): string
    {
        $dir = storage_path('app/topic-reconcile');
        File::ensureDirectoryExists($dir);
        $path = $dir . '/chapter-' . $chapter->id . '-' . date('Ymd-His') . '.json';
        $journal = ['chapter_id' => (int) $chapter->id, 'at' => date('c'), 'moves' => [], 'semantic' => null];
        // The journal is on disk before anything changes, then rewritten with the final state.
        File::put($path, json_encode($journal));

        DB::transaction(function () use ($plan, $chapter, &$journal) {
            foreach ($plan['moves'] as $m) {
                foreach ($m['rows'] as $key => $ids) {
                    [$table, $col] = explode('.', $key);
                    DB::table($table)->whereIn('id', $ids)->where($col, $m['from'])->update([$col => $m['to']]);
                }
                $prev = DB::table('topic_master')->where('id', $m['from'])->value('topic_show_hide');
                DB::table('topic_master')->where('id', $m['from'])->update(['topic_show_hide' => 0]);
                $journal['moves'][] = ['from' => $m['from'], 'to' => $m['to'], 'rows' => $m['rows'], 'prev_show_hide' => $prev];
            }
            // Course Master prefers this total over counting rows, so it must equal the chapter's real concept count.
            $sem = DB::table('semantic_intelligence')->where('chapter_id', $chapter->id)->orderBy('id')->first(['id', 'total_concepts']);
            if ($sem) {
                $real = (int) DB::table('lms_concept')->where('chapter_id', $chapter->id)
                    ->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))->count();
                if ($real > (int) $sem->total_concepts) {
                    DB::table('semantic_intelligence')->where('id', $sem->id)->update(['total_concepts' => $real]);
                    $journal['semantic'] = ['id' => (int) $sem->id, 'prev_total' => (int) $sem->total_concepts, 'new_total' => $real];
                }
            }
        });
        File::put($path, json_encode($journal, JSON_PRETTY_PRINT));
        ChapterMasterCache::bump((int) $chapter->sub_institute_id, (int) $chapter->standard_id, (int) $chapter->subject_id);

        return $path;
    }

    private function undo(string $path): int
    {
        if (!is_file($path)) {
            $this->error('No such journal file.');

            return self::FAILURE;
        }
        $j = json_decode((string) file_get_contents($path), true);
        if (!is_array($j) || !isset($j['moves'])) {
            $this->error('This is not a journal this command wrote.');

            return self::FAILURE;
        }
        $chapter = DB::table('chapter_master')->where('id', (int) $j['chapter_id'])->first(['standard_id', 'subject_id', 'sub_institute_id']);
        DB::transaction(function () use ($j) {
            foreach ($j['moves'] as $m) {
                foreach ($m['rows'] as $key => $ids) {
                    [$table, $col] = explode('.', $key);
                    // Only rows still pointing at where this command put them are put back.
                    DB::table($table)->whereIn('id', $ids)->where($col, $m['to'])->update([$col => $m['from']]);
                }
                DB::table('topic_master')->where('id', $m['from'])->where('topic_show_hide', 0)->update(['topic_show_hide' => $m['prev_show_hide']]);
            }
            if (!empty($j['semantic'])) {
                DB::table('semantic_intelligence')->where('id', $j['semantic']['id'])->where('total_concepts', $j['semantic']['new_total'])->update(['total_concepts' => $j['semantic']['prev_total']]);
            }
        });
        if ($chapter) {
            ChapterMasterCache::bump((int) $chapter->sub_institute_id, (int) $chapter->standard_id, (int) $chapter->subject_id);
        }
        $this->info('Journal reverted.');

        return self::SUCCESS;
    }
}
