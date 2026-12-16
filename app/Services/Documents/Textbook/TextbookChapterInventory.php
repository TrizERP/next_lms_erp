<?php

namespace App\Services\Documents\Textbook;

use Illuminate\Support\Facades\DB;

/**
 * What a chapter actually holds in the database right now: its visible topics and the visible concepts under each.
 *
 * This is the single source of truth for chapter-level counts. It applies the same visibility rule as the Course Master
 * API (App\Http\Controllers\lms\nextAPI\chapterMasterController): a row whose show/hide flag is 0 is not counted, a NULL
 * flag is. A review that reports "stored" numbers from this class and Course Master therefore read the same rows.
 *
 * Every row also carries where it came from, so the screen can say "4 from the curriculum, 5 from textbooks, 4 added by
 * the AI content agent" instead of one unexplained total. Nothing here writes.
 */
final class TextbookChapterInventory
{
    public const SOURCE_CURRICULUM = 'curriculum';
    public const SOURCE_TEXTBOOK = 'textbook';
    public const SOURCE_AI_CONTENT = 'ai_content';
    public const SOURCE_OTHER = 'other';

    /**
     * @param list<int> $chapterIds
     * @return array<int,array<string,mixed>> by chapter id
     */
    public function forChapters(array $chapterIds): array
    {
        $out = [];
        foreach (array_unique(array_map('intval', $chapterIds)) as $id) {
            if ($id > 0) {
                $out[$id] = ['chapter_id' => $id, 'topics' => 0, 'main_topics' => 0, 'concepts' => 0, 'unassigned_concepts' => 0, 'by_source' => ['topics' => [], 'concepts' => []], 'topic_list' => []];
            }
        }
        if ($out === []) {
            return [];
        }
        $ids = array_keys($out);

        $topicRows = DB::table('topic_master')->whereIn('chapter_id', $ids)
            ->where(fn ($q) => $q->whereNull('topic_show_hide')->orWhere('topic_show_hide', '<>', 0))
            ->orderBy('topic_sort_order')->orderBy('id')
            ->get(['id', 'chapter_id', 'name', 'main_topic_id', 'source_evidence']);
        $conceptRows = DB::table('lms_concept')->whereIn('chapter_id', $ids)
            ->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))
            ->get(['id', 'chapter_id', 'topic_id', 'source_evidence']);

        $perTopic = [];
        foreach ($conceptRows as $c) {
            $cid = (int) $c->chapter_id;
            $src = self::conceptSource($c->source_evidence);
            $out[$cid]['concepts']++;
            $out[$cid]['by_source']['concepts'][$src] = ($out[$cid]['by_source']['concepts'][$src] ?? 0) + 1;
            $perTopic[(int) $c->topic_id][$src] = ($perTopic[(int) $c->topic_id][$src] ?? 0) + 1;
            $perTopic[(int) $c->topic_id]['_all'] = ($perTopic[(int) $c->topic_id]['_all'] ?? 0) + 1;
        }
        $topicIds = [];
        foreach ($topicRows as $t) {
            $cid = (int) $t->chapter_id;
            $src = self::topicSource($t->source_evidence);
            $topicIds[$cid][(int) $t->id] = true;
            $out[$cid]['topics']++;
            if ((int) $t->main_topic_id === 0) {
                $out[$cid]['main_topics']++;
            }
            $out[$cid]['by_source']['topics'][$src] = ($out[$cid]['by_source']['topics'][$src] ?? 0) + 1;
            $out[$cid]['topic_list'][] = [
                'id' => (int) $t->id, 'name' => (string) $t->name, 'main_topic_id' => (int) $t->main_topic_id, 'source' => $src,
                'concepts' => (int) ($perTopic[(int) $t->id]['_all'] ?? 0),
                // An empty PHP array would encode as [] where clients expect an object.
                'concepts_by_source' => (object) array_diff_key($perTopic[(int) $t->id] ?? [], ['_all' => 1]),
            ];
        }
        // A concept whose topic is missing or hidden still shows in Course Master (under "no topic"); count it, never drop it.
        foreach ($conceptRows as $c) {
            $cid = (int) $c->chapter_id;
            if ($c->topic_id === null || !isset($topicIds[$cid][(int) $c->topic_id])) {
                $out[$cid]['unassigned_concepts']++;
            }
        }

        return $out;
    }

    public static function topicSource(?string $evidence): string
    {
        $e = strtolower(trim((string) $evidence));
        if (preg_match('/^textbook p\./', $e) === 1) { // the exact prefix storing writes; legacy rows can merely start with the word
            return self::SOURCE_TEXTBOOK;
        }
        if (str_starts_with($e, 'curriculum pdf')) {
            return self::SOURCE_CURRICULUM;
        }

        return str_contains($e, 'ai_content') ? self::SOURCE_AI_CONTENT : self::SOURCE_OTHER;
    }

    public static function conceptSource(?string $evidence): string
    {
        return self::topicSource($evidence);
    }
}
