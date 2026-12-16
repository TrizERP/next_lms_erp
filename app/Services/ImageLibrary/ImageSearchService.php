<?php

namespace App\Services\ImageLibrary;

use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\Search\QueryExpander;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds pictures: filters first, then words.
 *
 * ENGINE: MariaDB FULLTEXT + filters. This database has no ngram parser and no vector type (MariaDB 10.11), so search is
 * keyword FULLTEXT over `retrieval_text`, boosted by a match in the title / caption / alt text, with a LIKE fallback so
 * the short tokens InnoDB FULLTEXT drops (it ignores words under 3 letters: "pH", "AP") still find things. An embedding
 * re-rank of the top candidates is the planned second stage once enrichment fills `embedding`; the interface below is
 * what it will sit behind, and Meilisearch is the upgrade path if recall or size demands it.
 *
 * CURRICULUM FILTERS DO MOST OF THE WORK. A deck builder or agent working a slide already knows the concept or topic id,
 * so asking for it by id is exact; free text is for a person typing or an agent that only has words.
 *
 * WHAT A SCHOOL SEES is decided by ImageAsset::visibleTo(): the platform's listed pictures plus its own. Everything else
 * here only narrows that.
 */
final class ImageSearchService
{
    /** Columns a result card needs. Not the long description, OCR text or embedding: they are large and only the detail view reads them. */
    private const CARD_COLUMNS = [
        'id', 'sub_institute_id', 'visibility', 'status', 'source_system', 'title', 'caption', 'alt_text', 'teaches', 'image_type',
        'style', 'format', 'width', 'height', 'aspect_ratio', 'byte_size', 'resolution_tier', 'accuracy_status', 'license_tier',
        'allow_deck', 'allow_video', 'has_alpha', 'canonical_asset_id', 'usage_count', 'created_at',
    ];

    private const ALIGNMENT_FILTERS = ['standard_id', 'subject_id', 'chapter_id', 'topic_id', 'concept_id'];

    /**
     * @param array<string,mixed> $p filters: q, image_type, style, license_tier, source_system, accuracy, use (deck|video),
     *                               min_width, standard_id, subject_id, chapter_id, topic_id, concept_id,
     *                               status (active|candidate|quarantine|rejected|archived|all), scope (all|mine),
     *                               include_duplicates, sort (relevance|newest|popular), page, per_page
     */
    public function search(array $p, int $tenant): LengthAwarePaginator
    {
        $query = ImageAsset::query()->visibleTo($tenant);

        $status = (string) ($p['status'] ?? 'active');
        if ($status === 'all') {
            $query->where('sub_institute_id', $tenant);
        } else {
            // Anything other than the listed pictures is a working queue, and only its owner works it.
            $query->where('status', $status);
            if ($status !== ImageAsset::STATUS_ACTIVE) {
                $query->where('sub_institute_id', $tenant);
            }
        }
        if (($p['scope'] ?? 'all') === 'mine') {
            $query->where('sub_institute_id', $tenant);
        }
        if (empty($p['include_duplicates'])) {
            $query->whereNull('canonical_asset_id');
        }

        foreach (['image_type', 'style', 'license_tier', 'source_system'] as $column) {
            if ($values = $this->list($p[$column] ?? null)) {
                $query->whereIn($column, $values);
            }
        }
        if ($accuracy = $this->list($p['accuracy'] ?? null)) {
            $query->whereIn('accuracy_status', $accuracy);
        }
        if (($p['use'] ?? null) === 'deck') {
            $query->where('allow_deck', true);
        } elseif (($p['use'] ?? null) === 'video') {
            $query->where('allow_video', true);
        }
        if (!empty($p['min_width'])) {
            $query->where('width', '>=', (int) $p['min_width']);
        }

        $alignment = array_filter(Arr::only($p, self::ALIGNMENT_FILTERS), fn ($v) => $v !== null && $v !== '' && (int) $v > 0);
        if ($alignment) {
            // One EXISTS, so every curriculum filter must hold on the SAME alignment row (topic 5 of chapter 9, not topic 5 here and chapter 9 there).
            $query->whereExists(function ($sub) use ($alignment) {
                $sub->select(DB::raw(1))->from('image_library_alignments as al')->whereColumn('al.asset_id', 'image_library_assets.id');
                foreach ($alignment as $column => $value) {
                    $sub->where("al.{$column}", (int) $value);
                }
            });
        }

        $query->select(self::CARD_COLUMNS);
        $sort = (string) ($p['sort'] ?? '');
        $match = $this->match((string) ($p['q'] ?? ''));

        if ($match !== null) {
            [$score, $bindings] = $match;
            $query->selectRaw("{$score} as score", $bindings)->whereRaw("{$score} > 0", $bindings);
            if (in_array($sort, ['', 'relevance'], true)) {
                $query->orderByDesc('score');
            }
        }

        // Ties (and the whole order for sort=popular|newest, or no query) fall back to most used, then newest.
        $query->orderByDesc('usage_count')->orderByDesc('id');

        $perPage = max(1, min((int) ($p['per_page'] ?? config('image_library.search.default_limit', 24)), (int) config('image_library.search.max_limit', 100)));

        return $query->with(['files', 'alignments', 'provenance'])->paginate($perPage, ['*'], 'page', max(1, (int) ($p['page'] ?? 1)));
    }

    /**
     * The relevance expression and its bindings for a typed query, or null when there is nothing to search for.
     *
     * The query is first widened by QueryExpander: a query that names a curriculum topic in English, Hindi or Gujarati also
     * looks for that topic's other names and boosts pictures linked to the topic. The score then adds up:
     *   - full-text match on the Latin-script words (every word a prefix term, `heart*`, so "photosynth" finds "photosynthesis");
     *   - a substring match for each phrase and each Hindi / Gujarati word, because full-text tokenising of those scripts is
     *     unreliable and a substring always works;
     *   - a boost for a picture linked to a topic the query matched.
     * No operator from the user ever reaches MATCH: a query is words, not syntax.
     *
     * @return array{0:string,1:array<int,mixed>}|null
     */
    private function match(string $q): ?array
    {
        $expanded = QueryExpander::expand($q, $this->briefs());
        if ($expanded['boolean'] === [] && $expanded['like'] === []) {
            return null;
        }

        $parts = [];
        $bindings = [];

        if ($expanded['boolean'] !== []) {
            $boolean = implode(' ', array_map(fn ($w) => $w . '*', $expanded['boolean']));
            $parts[] = '(MATCH(retrieval_text) AGAINST (? IN BOOLEAN MODE) + 3 * MATCH(title, caption, alt_text) AGAINST (? IN BOOLEAN MODE))';
            array_push($bindings, $boolean, $boolean);
        }
        foreach ($expanded['like'] as $pattern) {
            $parts[] = '(CASE WHEN retrieval_text LIKE ? THEN 0.5 ELSE 0 END)';
            $bindings[] = '%' . addcslashes($pattern, '%_\\') . '%';
        }
        if ($expanded['topic_ids'] !== []) {
            $marks = implode(',', array_fill(0, count($expanded['topic_ids']), '?'));
            $parts[] = "(CASE WHEN EXISTS (SELECT 1 FROM image_library_alignments al WHERE al.asset_id = image_library_assets.id AND al.topic_id IN ({$marks})) THEN 2 ELSE 0 END)";
            array_push($bindings, ...array_map('intval', $expanded['topic_ids']));
        }

        return ['(' . implode(' + ', $parts) . ')', $bindings];
    }

    /**
     * The curriculum briefs the expander reads: what each topic is called in English, Hindi and Gujarati. Small (one row per topic) and
     * changes rarely, so it is cached for a few minutes; a cache that is down must never break search.
     *
     * @return array<int,array<string,mixed>>
     */
    private function briefs(): array
    {
        $load = fn () => ImageTopicBrief::query()
            ->where('sub_institute_id', (int) config('image_library.platform_tenant', 1))
            ->get(['topic_id', 'topic_name', 'concept_names', 'visual_terms', 'hi_terms', 'gu_terms'])
            ->map(fn ($b) => $b->toArray())->all();

        try {
            return Cache::remember('image_library.briefs.v1', 600, $load);
        } catch (\Throwable) {
            return $load();
        }
    }

    /** @return array<int,string> */
    private function list(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map('trim', array_map('strval', $items)), 'strlen'));
    }
}
