<?php

namespace App\Services\ImageLibrary;

use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageFile;
use Illuminate\Support\Facades\DB;

/**
 * Turns pictures into the JSON the UI and the agent tool receive.
 *
 * Two shapes. A CARD is what a result grid and an agent need to choose a picture: what it shows, how big it is, whether it
 * may go in a deck or a video, the credit line, and URLs. The DETAIL adds the long description, keywords, licence ledger
 * and history. Names of curriculum items are looked up once per page, not once per picture.
 *
 * URLs: `thumbnail_url` for grids, `preview_url` (<=1280px) for a drawer, `url` for the untouched original, `hd_url` when a
 * 1920px copy exists. Public objects get CDN URLs; private ones get short-lived signed URLs, so a URL in a response is
 * never a standing grant of access.
 */
final class ImagePresenter
{
    public function __construct(private readonly ImageStorage $storage)
    {
    }

    /**
     * @param iterable<ImageAsset> $assets  with files, alignments and provenance loaded
     * @return array<int,array<string,mixed>>
     */
    public function cards(iterable $assets, int $tenant): array
    {
        $assets = collect($assets)->values();
        $names = $this->names($assets->flatMap(fn (ImageAsset $a) => $a->relationLoaded('alignments') ? $a->alignments : collect())->all());

        return $assets->map(fn (ImageAsset $a) => $this->card($a, $tenant, $names))->all();
    }

    /** @return array<string,mixed> */
    public function detail(ImageAsset $asset, int $tenant): array
    {
        $asset->loadMissing(['files', 'alignments', 'provenance']);
        $card = $this->card($asset, $tenant, $this->names($asset->alignments->all()));
        $prov = $asset->provenance;

        return $card + [
            'long_description' => $asset->long_description,
            'keywords_en' => $asset->keywords_en ?? [],
            'synonyms' => $asset->synonyms ?? [],
            'keywords_i18n' => $asset->keywords_i18n ?? [],
            'depicts' => $asset->depicts ?? [],
            'background' => $asset->background,
            'has_text' => $asset->has_text,
            'sensitivity_tags' => $asset->sensitivity_tags ?? [],
            'source_url' => $asset->source_url,
            'provenance' => $prov ? [
                'license_code' => $prov->license_code,
                'license_url' => $prov->license_url,
                'license_decision' => $prov->license_decision,
                'license_reason' => $prov->license_reason,
                'creator' => $prov->creator,
                'creator_url' => $prov->creator_url,
                'unmodified_only' => $prov->unmodified_only,
                'verification_status' => $prov->verification_status,
                'verified_at' => $prov->verified_at?->toIso8601String(),
                'retrieved_at' => $prov->retrieved_at?->toIso8601String(),
                'ai_generated' => $prov->ai_generated,
                'third_party_flags' => $prov->third_party_flags ?? [],
            ] : null,
            'history' => $this->history($asset),
        ];
    }

    /** @return array<int,array<string,mixed>> the last 20 changes, newest first, with who made them */
    private function history(ImageAsset $asset): array
    {
        $entries = $asset->reviewLog()->limit(20)->get();
        $userIds = $entries->pluck('user_id')->filter()->unique()->values()->all();
        $users = $userIds === [] ? collect() : DB::table('tbluser')->whereIn('id', $userIds)->get(['id', 'first_name', 'last_name'])->keyBy('id');

        return $entries->map(fn ($e) => [
            'action' => $e->action,
            'from_status' => $e->from_status,
            'to_status' => $e->to_status,
            'note' => $e->note,
            'by' => $e->user_id ? trim(($users[$e->user_id]->first_name ?? '') . ' ' . ($users[$e->user_id]->last_name ?? '')) ?: ('User ' . $e->user_id) : 'System',
            'at' => $e->created_at?->toIso8601String(),
        ])->all();
    }

    /**
     * @param array{topics:array<int,string>,chapters:array<int,string>,subjects:array<int,string>,standards:array<int,string>} $names
     * @return array<string,mixed>
     */
    private function card(ImageAsset $a, int $tenant, array $names): array
    {
        $files = $a->relationLoaded('files') ? $a->files->keyBy('kind') : collect();
        $url = fn (?ImageFile $f): ?string => $f ? $this->storage->url($f) : null;
        $original = $files->get(ImageFile::KIND_ORIGINAL);
        $prov = $a->relationLoaded('provenance') ? $a->provenance : null;

        return [
            'id' => (int) $a->id,
            'title' => $a->title,
            'caption' => $a->caption,
            'alt_text' => $a->alt_text,
            'teaches' => $a->teaches,
            'image_type' => $a->image_type,
            'style' => $a->style,
            'format' => $a->format,
            'width' => $a->width,
            'height' => $a->height,
            'aspect_ratio' => $a->aspect_ratio,
            'byte_size' => (int) $a->byte_size,
            'resolution_tier' => $a->resolution_tier,
            'has_alpha' => (bool) $a->has_alpha,
            'status' => $a->status,
            'visibility' => $a->visibility,
            'accuracy_status' => $a->accuracy_status,
            'source_system' => $a->source_system,
            'license_tier' => $a->license_tier,
            'license_label' => $prov?->license_code,
            'allow_deck' => (bool) $a->allow_deck,
            'allow_video' => (bool) $a->allow_video,
            'credit_required' => (bool) ($prov?->credit_required ?? false),
            'attribution' => $prov?->attribution_text,
            // The one-glance rights note a reviewer or agent sees beside the picture.
            'rights_note' => $this->rightsNote($a),
            'usage_count' => (int) $a->usage_count,
            'is_own' => (int) $a->sub_institute_id === $tenant,
            'is_duplicate' => $a->canonical_asset_id !== null,
            'score' => isset($a->score) ? round((float) $a->score, 3) : null,
            'thumbnail_url' => $url($files->get(ImageFile::KIND_THUMB) ?? $original),
            'preview_url' => $url($files->get(ImageFile::KIND_PREVIEW) ?? $original),
            'hd_url' => $url($files->get(ImageFile::KIND_HD) ?? $original),
            'url' => $url($original),
            'curriculum' => $a->relationLoaded('alignments')
                ? $a->alignments->map(fn ($al) => [
                    'standard_id' => $al->standard_id, 'standard' => $names['standards'][$al->standard_id] ?? null,
                    'subject_id' => $al->subject_id, 'subject' => $names['subjects'][$al->subject_id] ?? null,
                    'chapter_id' => $al->chapter_id, 'chapter' => $names['chapters'][$al->chapter_id] ?? null,
                    'topic_id' => $al->topic_id, 'topic' => $names['topics'][$al->topic_id] ?? null,
                    'concept_id' => $al->concept_id, 'relevance' => $al->relevance,
                ])->values()->all()
                : [],
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    private function rightsNote(ImageAsset $a): ?string
    {
        return match ($a->license_tier) {
            LicenseGate::TIER_PUBLISHER => 'Publisher textbook picture (e.g. NCERT): deck use only. The publisher\'s terms restrict reuse; credit required.',
            LicenseGate::TIER_B_SA => 'CC BY-SA: decks only, unmodified, with credit. Not for video.',
            LicenseGate::TIER_B => 'CC BY: credit required.',
            default => null,
        };
    }

    /**
     * One query per kind of name for the whole page.
     *
     * @param array<int,object> $alignments
     * @return array{topics:array<int,string>,chapters:array<int,string>,subjects:array<int,string>,standards:array<int,string>}
     */
    private function names(array $alignments): array
    {
        $ids = fn (string $col) => array_values(array_unique(array_filter(array_map(fn ($a) => $a->{$col}, $alignments))));
        $lookup = fn (string $table, string $col, array $keys): array => $keys === []
            ? []
            : DB::table($table)->whereIn('id', $keys)->pluck($col, 'id')->map(fn ($n) => trim((string) $n))->all();

        return [
            'topics' => $lookup('topic_master', 'name', $ids('topic_id')),
            'chapters' => $lookup('chapter_master', 'chapter_name', $ids('chapter_id')),
            'subjects' => $lookup('subject', 'subject_name', $ids('subject_id')),
            'standards' => $lookup('standard', 'name', $ids('standard_id')),
        ];
    }
}
