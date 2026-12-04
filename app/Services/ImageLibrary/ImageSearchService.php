<?php

namespace App\Services\ImageLibrary;

use App\Models\ImageLibrary\ImageAsset;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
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
            [$boolean, $like] = $match;
            $score = '(MATCH(retrieval_text) AGAINST (? IN BOOLEAN MODE) + 3 * MATCH(title, caption, alt_text) AGAINST (? IN BOOLEAN MODE))';
            $query->selectRaw("{$score} as score", [$boolean, $boolean])
                ->whereRaw("({$score} > 0 OR title LIKE ? OR alt_text LIKE ? OR retrieval_text LIKE ?)", [$boolean, $boolean, $like, $like, $like]);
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
     * The BOOLEAN-mode expression and the LIKE pattern for a typed query, or null when there is nothing to search for.
     *
     * Every word becomes a prefix term (`heart*`), so "photosynth" finds "photosynthesis". No operators from the user
     * ever reach MATCH: a query is words, not syntax.
     *
     * @return array{0:string,1:string}|null
     */
    private function match(string $q): ?array
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q)) ?: [], fn ($w) => mb_strlen($w) >= 2));
        if ($words === []) {
            return null;
        }

        $boolean = implode(' ', array_map(fn ($w) => $w . '*', array_slice($words, 0, 8)));
        $like = '%' . addcslashes(trim($q), '%_\\') . '%';

        return [$boolean, $like];
    }

    /** @return array<int,string> */
    private function list(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map('trim', array_map('strval', $items)), 'strlen'));
    }
}
