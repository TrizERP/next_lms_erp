<?php

namespace App\Services\ImageLibrary;

use App\Models\ImageLibrary\ImageAlignment;
use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageFile;
use App\Models\ImageLibrary\ImageProvenance;
use App\Models\ImageLibrary\ImageReviewLogEntry;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only way a picture enters the Image Library: an upload from the UI, the harvest commands, a backfill.
 *
 * ONE DOOR, SO ONE POLICY
 * Every picture, whatever its source, goes through the same steps in the same order: decode it safely, refuse a duplicate,
 * ask LicenseGate whether its licence lets it in, store it, and write the descriptive row, the licence ledger and the
 * history together. A picture that LicenseGate denies is never stored at all (there is nothing to review: it can never be
 * listed). One that needs a human (unknown licence, an unverified map) is stored and held in `quarantine`.
 *
 * WHAT STATUS A NEW PICTURE GETS
 *   deny        not stored. The caller is told why.
 *   quarantine  stored, not listed, waiting for a reviewer.
 *   allow       a school's own upload is `active` at once (only that school sees it, and it carries its own licence);
 *               a platform picture is `candidate` until a reviewer approves it, because everyone will see it.
 *
 * The files are written inside the database transaction and removed again if anything fails, so a failed ingest leaves
 * neither a half-written row nor an orphaned object.
 */
final class ImageIngestService
{
    public const CREATED = 'created';
    public const DUPLICATE = 'duplicate';
    public const REJECTED = 'rejected';

    private const FLAGS = ['minor_person', 'brand_logo', 'copyright_mark', 'identifiable_person'];

    public function __construct(
        private readonly LicenseGate $gate,
        private readonly ImageStorage $storage,
    ) {
    }

    /**
     * @param array<string,mixed> $meta  descriptive fields: title (required), license_code (required), source_system, source_url,
     *                                   creator, image_type, style, alignments[], third_party_flags{}, ...
     * @param array{user_id:?int,sub_institute_id:int} $actor
     *
     * @return array{outcome:string,asset:?ImageAsset,reason:?string,near_duplicates:array<int,int>}
     */
    public function ingest(string $bytes, array $meta, array $actor): array
    {
        $info = ImageProcessor::inspect($bytes, (int) config('image_library.upload.max_megapixels', 50));
        if ($info === null) {
            return $this->result(self::REJECTED, null, 'Not a supported picture: it must be a JPEG, PNG or WebP that can be decoded.');
        }
        if (strlen($bytes) > (int) config('image_library.upload.max_kb', 20480) * 1024) {
            return $this->result(self::REJECTED, null, 'The picture is larger than the upload limit.');
        }

        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            return $this->result(self::REJECTED, null, 'A picture needs a title.');
        }

        $tenant = (int) $actor['sub_institute_id'];
        $isPlatformActor = $tenant === (int) config('image_library.platform_tenant', 1);
        $wantsPlatform = ($meta['visibility'] ?? null) === ImageAsset::VISIBILITY_PLATFORM;
        if ($wantsPlatform && !$isPlatformActor) {
            return $this->result(self::REJECTED, null, 'Only the platform can add to the shared library. Upload it as private to your school.');
        }
        $visibility = $wantsPlatform ? ImageAsset::VISIBILITY_PLATFORM : ImageAsset::VISIBILITY_PRIVATE;

        $existing = ImageAsset::withTrashed()->where('sub_institute_id', $tenant)->where('sha256', $info['sha256'])->first();
        if ($existing) {
            return $this->result(self::DUPLICATE, $existing, 'This exact picture is already in the library.');
        }

        $flags = array_intersect_key((array) ($meta['third_party_flags'] ?? []), array_flip(self::FLAGS));
        $verdict = $this->gate->evaluate((string) ($meta['license_code'] ?? ''), $flags + [
            'image_type' => $meta['image_type'] ?? null,
            'map_boundary_verified' => (bool) ($meta['map_boundary_verified'] ?? false),
            'ai_generated' => (bool) ($meta['ai_generated'] ?? false),
        ]);
        if ($verdict['decision'] === LicenseGate::DENY) {
            return $this->result(self::REJECTED, null, 'Licence not accepted: ' . $verdict['reason'] . '.');
        }

        $status = match (true) {
            $verdict['decision'] === LicenseGate::QUARANTINE => ImageAsset::STATUS_QUARANTINE,
            $visibility === ImageAsset::VISIBILITY_PRIVATE => ImageAsset::STATUS_ACTIVE,
            default => ImageAsset::STATUS_CANDIDATE,
        };

        $nearDuplicates = $this->nearDuplicates($info['phash64'], $tenant);
        $alignments = $this->completeAlignments((array) ($meta['alignments'] ?? []));
        $types = (array) config('image_library.image_types', []);
        $styles = (array) config('image_library.styles', []);
        $imageType = isset($types[$meta['image_type'] ?? '']) ? $meta['image_type'] : null;
        $style = isset($styles[$meta['style'] ?? '']) ? $meta['style'] : null;

        $fields = [
            'title' => $title,
            'caption' => $this->nullable($meta['caption'] ?? null),
            'alt_text' => $this->nullable($meta['alt_text'] ?? null),
            'teaches' => $this->nullable($meta['teaches'] ?? null),
            'long_description' => $this->nullable($meta['long_description'] ?? null),
            'keywords_en' => $this->list($meta['keywords_en'] ?? []),
            'synonyms' => $this->list($meta['synonyms'] ?? []),
            'keywords_i18n' => (array) ($meta['keywords_i18n'] ?? []),
            'depicts' => (array) ($meta['depicts'] ?? []),
        ];
        $retrievalText = ImageMetadata::retrievalText($fields + [
            'image_type_label' => $imageType ? $types[$imageType]['label'] : null,
            'style_label' => $style ? $styles[$style]['label'] : null,
            'topic_names' => $this->topicNames($alignments),
        ]);

        $public = $visibility === ImageAsset::VISIBILITY_PLATFORM
            && in_array($verdict['tier'], [LicenseGate::TIER_A, LicenseGate::TIER_B], true);
        $written = [];

        try {
            $asset = DB::transaction(function () use ($bytes, $meta, $actor, $info, $verdict, $status, $visibility, $tenant, $fields, $retrievalText, $imageType, $style, $alignments, $nearDuplicates, $public, &$written) {
                $asset = ImageAsset::create($fields + [
                    'sub_institute_id' => $tenant,
                    'visibility' => $visibility,
                    'status' => $status,
                    'source_system' => (string) ($meta['source_system'] ?? 'upload'),
                    'source_asset_id' => $this->nullable($meta['source_asset_id'] ?? null),
                    'source_url' => $this->nullable($meta['source_url'] ?? null),
                    'retrieval_text' => $retrievalText,
                    'image_type' => $imageType,
                    'style' => $style,
                    'background' => $this->nullable($meta['background'] ?? null),
                    // The language its labels are in (from a Commons file name like "-gu"), so a Gujarati-medium school can ask for it.
                    'has_text' => (bool) ($meta['has_text'] ?? false),
                    'label_langs' => $this->list($meta['label_langs'] ?? []),
                    'has_alpha' => $info['has_alpha'],
                    'format' => $info['format'],
                    'width' => $info['width'],
                    'height' => $info['height'],
                    'aspect_ratio' => round($info['width'] / $info['height'], 4),
                    'byte_size' => strlen($bytes),
                    'resolution_tier' => ImageMetadata::resolutionTier($info['width'], $info['height'], false, (array) config('image_library.resolution')),
                    'sensitivity_tags' => $this->list($meta['sensitivity_tags'] ?? []),
                    'license_tier' => $verdict['tier'],
                    'allow_deck' => $verdict['decision'] === LicenseGate::ALLOW && $verdict['allowed_uses']['deck'],
                    'allow_video' => $verdict['decision'] === LicenseGate::ALLOW && $verdict['allowed_uses']['video'],
                    'sha256' => $info['sha256'],
                    'phash64' => $info['phash64'],
                    'canonical_asset_id' => $nearDuplicates[0] ?? null,
                    'created_by' => $actor['user_id'],
                    'updated_by' => $actor['user_id'],
                ]);

                foreach ($this->filesFor($bytes, $info) as $kind => $file) {
                    $path = $this->storage->path($asset->id, $tenant, $kind, $file['format'], $public);
                    $this->storage->put($path, $file['bytes'], $public);
                    $written[] = $path;
                    ImageFile::create([
                        'asset_id' => $asset->id, 'kind' => $kind, 'disk' => $this->storage->disk(), 'path' => $path,
                        'is_public' => $public, 'mime_type' => $file['mime'], 'width' => $file['width'],
                        'height' => $file['height'], 'byte_size' => strlen($file['bytes']),
                    ]);
                }

                ImageProvenance::create([
                    'asset_id' => $asset->id,
                    'license_code' => (string) ($meta['license_code'] ?? ''),
                    'license_url' => $this->nullable($meta['license_url'] ?? null),
                    'license_tier' => $verdict['tier'],
                    'license_decision' => $verdict['decision'],
                    'license_reason' => mb_substr($verdict['reason'], 0, 255),
                    'credit_required' => $verdict['credit_required'],
                    'unmodified_only' => $verdict['unmodified_only'],
                    'creator' => $this->nullable($meta['creator'] ?? null),
                    'creator_url' => $this->nullable($meta['creator_url'] ?? null),
                    'attribution_text' => ImageMetadata::attribution([
                        'title' => $fields['title'], 'creator' => $meta['creator'] ?? '', 'source_url' => $meta['source_url'] ?? '',
                        'license_code' => $meta['license_code'] ?? '',
                    ]),
                    'third_party_flags' => array_filter(array_intersect_key((array) ($meta['third_party_flags'] ?? []), array_flip(self::FLAGS))),
                    'ai_generated' => (bool) ($meta['ai_generated'] ?? false),
                    'retrieved_at' => $meta['retrieved_at'] ?? now(),
                    'verification_status' => $verdict['decision'] === LicenseGate::QUARANTINE ? 'quarantined' : 'unverified',
                ]);

                foreach ($alignments as $alignment) {
                    ImageAlignment::create($alignment + ['asset_id' => $asset->id, 'source' => $meta['alignment_source'] ?? 'human', 'created_by' => $actor['user_id']]);
                }

                ImageReviewLogEntry::create([
                    'asset_id' => $asset->id, 'user_id' => $actor['user_id'], 'action' => 'ingested',
                    'from_status' => null, 'to_status' => $status, 'note' => mb_substr($verdict['reason'], 0, 1000),
                ]);

                return $asset;
            });
        } catch (Throwable $e) {
            // The transaction rolled the rows back; take the objects written inside it with them.
            $this->storage->delete($written);
            throw $e;
        }

        return $this->result(self::CREATED, $asset, $verdict['reason'], $nearDuplicates);
    }

    /**
     * The original, plus the renditions that are smaller than it. The thumbnail is always present: when the original is
     * already thumbnail-sized it is stored again under that kind so every picture has one of each kind a UI asks for.
     *
     * @return array<string,array{bytes:string,mime:string,format:string,width:int,height:int}>
     */
    private function filesFor(string $bytes, array $info): array
    {
        $files = [ImageFile::KIND_ORIGINAL => ['bytes' => $bytes, 'mime' => $info['mime'], 'format' => $info['format'], 'width' => $info['width'], 'height' => $info['height']]];

        foreach ((array) config('image_library.renditions') as $kind => $edge) {
            $rendition = ImageProcessor::rendition($bytes, (int) $edge);
            if ($rendition !== null) {
                $files[$kind] = $rendition;
            }
        }
        $files[ImageFile::KIND_THUMB] ??= $files[ImageFile::KIND_ORIGINAL];

        return $files;
    }

    /** @return array<int,int> ids of pictures already in the library that look the same, nearest first */
    private function nearDuplicates(string $phash, int $tenant): array
    {
        $threshold = (int) config('image_library.near_duplicate_hamming', 8);
        $rows = ImageAsset::query()->visibleTo($tenant)->whereNotNull('phash64')->whereNull('canonical_asset_id')->get(['id', 'phash64']);

        $found = [];
        foreach ($rows as $row) {
            $distance = ImageProcessor::hamming($phash, (string) $row->phash64);
            if ($distance <= $threshold) {
                $found[(int) $row->id] = $distance;
            }
        }
        asort($found);

        return array_keys($found);
    }

    /**
     * Fill in what a topic implies so a caller only needs to say which topic: topic -> chapter -> standard, subject, and the
     * board of the school that owns that curriculum. Anything the caller did give is kept.
     *
     * @param array<int,array<string,mixed>> $alignments
     * @return array<int,array<string,mixed>>
     */
    private function completeAlignments(array $alignments): array
    {
        $boards = (array) config('lms_content_boards.tenant_boards', []);
        $out = [];

        foreach ($alignments as $a) {
            $row = [
                'board' => $this->nullable($a['board'] ?? null),
                'standard_id' => $a['standard_id'] ?? null,
                'subject_id' => $a['subject_id'] ?? null,
                'chapter_id' => $a['chapter_id'] ?? null,
                'topic_id' => $a['topic_id'] ?? null,
                'concept_id' => $a['concept_id'] ?? null,
                'relevance' => in_array($a['relevance'] ?? 'primary', ['primary', 'supporting'], true) ? ($a['relevance'] ?? 'primary') : 'primary',
                'confidence' => $a['confidence'] ?? null,
            ];

            if ($row['topic_id'] && !$row['chapter_id']) {
                $row['chapter_id'] = DB::table('topic_master')->where('id', $row['topic_id'])->value('chapter_id');
            }
            if ($row['chapter_id'] && (!$row['standard_id'] || !$row['subject_id'])) {
                $chapter = DB::table('chapter_master')->where('id', $row['chapter_id'])->first(['standard_id', 'subject_id', 'sub_institute_id']);
                $row['standard_id'] ??= $chapter->standard_id ?? null;
                $row['subject_id'] ??= $chapter->subject_id ?? null;
                $row['board'] ??= $boards[(int) ($chapter->sub_institute_id ?? 0)] ?? null;
            }

            if (array_filter($row, fn ($v, $k) => $v !== null && !in_array($k, ['relevance', 'confidence'], true), ARRAY_FILTER_USE_BOTH)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @return array<int,string> */
    private function topicNames(array $alignments): array
    {
        $ids = array_values(array_unique(array_filter(array_column($alignments, 'topic_id'))));

        return $ids === [] ? [] : DB::table('topic_master')->whereIn('id', $ids)->pluck('name')->map(fn ($n) => trim((string) $n))->all();
    }

    private function nullable(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    /** @return array<int,string> */
    private function list(mixed $value): array
    {
        return array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) $value), 'strlen'));
    }

    private function result(string $outcome, ?ImageAsset $asset, ?string $reason, array $near = []): array
    {
        return ['outcome' => $outcome, 'asset' => $asset, 'reason' => $reason, 'near_duplicates' => $near];
    }
}
