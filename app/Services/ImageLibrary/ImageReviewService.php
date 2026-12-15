<?php

namespace App\Services\ImageLibrary;

use App\Models\ImageLibrary\ImageAlignment;
use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageReviewLogEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Everything that happens to a picture after it is in: editing its description, fixing its licence, approving, rejecting,
 * taking it down.
 *
 * APPROVAL IS A HUMAN CLAIM, SO IT HAS PRECONDITIONS
 * A reviewer approving a picture says "this is correct and may be listed". That is only meaningful if the picture can be
 * found (it has alt text and a kind), its licence still passes LicenseGate with everything now known about it, and - for a
 * map - the reviewer has confirmed India's external boundary. Approval refuses otherwise, with the reason, so a half-described
 * or unverified picture cannot reach every school.
 *
 * LICENCE IS RE-DECIDED, NOT TRUSTED
 * Whenever the licence label, a third-party flag or the picture's kind changes, LicenseGate runs again and the denormalised
 * columns on the picture (tier, allow_deck, allow_video) are rewritten from its answer. A reviewer can therefore rescue a
 * quarantined picture by correcting its licence, but cannot approve past a refusal.
 *
 * Every change writes a row to image_library_review_log.
 */
final class ImageReviewService
{
    /** Fields a reviewer or uploader may edit. Anything else in the payload is ignored, never mass-assigned. */
    private const DESCRIPTIVE = [
        'title', 'caption', 'alt_text', 'long_description', 'teaches', 'keywords_en', 'synonyms', 'keywords_i18n', 'depicts',
        'image_type', 'style', 'background', 'has_text', 'label_langs', 'ocr_text', 'sensitivity_tags', 'india_fit', 'age_ok',
    ];

    private const PROVENANCE = ['license_code', 'license_url', 'creator', 'creator_url'];

    private const FLAGS = ['minor_person', 'brand_logo', 'copyright_mark', 'identifiable_person', 'map_boundary_verified'];

    public function __construct(private readonly LicenseGate $gate)
    {
    }

    /**
     * @param array<string,mixed> $changes
     * @return array<string,mixed> what actually changed, old => new, for the log
     */
    public function update(ImageAsset $asset, array $changes, ?int $userId): array
    {
        $diff = [];

        DB::transaction(function () use ($asset, $changes, $userId, &$diff) {
            $types = (array) config('image_library.image_types', []);
            $styles = (array) config('image_library.styles', []);

            $descriptive = array_intersect_key($changes, array_flip(self::DESCRIPTIVE));
            if (isset($descriptive['image_type']) && !isset($types[$descriptive['image_type']])) {
                unset($descriptive['image_type']);
            }
            if (isset($descriptive['style']) && !isset($styles[$descriptive['style']])) {
                unset($descriptive['style']);
            }
            $asset->fill($descriptive);

            // What the editor changed, from the model's own dirty tracking, before the licence decision touches other columns.
            foreach ($asset->getDirty() as $key => $new) {
                if (in_array($key, self::DESCRIPTIVE, true)) {
                    $diff[$key] = ['from' => $asset->getOriginal($key), 'to' => $new];
                }
            }

            $prov = $asset->provenance;
            $provChanges = array_intersect_key($changes, array_flip(self::PROVENANCE));
            $flagChanges = array_intersect_key($changes, array_flip(self::FLAGS));
            if ($prov && ($provChanges || $flagChanges)) {
                $prov->fill($provChanges);
                $prov->third_party_flags = array_filter(array_merge((array) $prov->third_party_flags, array_map('boolval', $flagChanges)), fn ($v) => $v !== false);
                $prov->attribution_text = ImageMetadata::attribution([
                    'title' => $asset->title, 'creator' => $prov->creator, 'source_url' => $asset->source_url, 'license_code' => $prov->license_code,
                ]);
                $prov->save();
            }

            if (array_key_exists('alignments', $changes)) {
                $asset->alignments()->delete();
                foreach ($this->alignments((array) $changes['alignments']) as $row) {
                    ImageAlignment::create($row + ['asset_id' => $asset->id, 'source' => 'human', 'created_by' => $userId]);
                }
            }

            $this->decideLicence($asset);
            $asset->retrieval_text = $this->retrievalText($asset);
            $asset->updated_by = $userId;

            foreach (array_keys($provChanges + $flagChanges) as $key) {
                $diff[$key] = 'changed';
            }
            if (array_key_exists('alignments', $changes)) {
                $diff['alignments'] = 'replaced';
            }

            $asset->save();
            $this->log($asset, 'edited', $userId, $asset->status, $asset->status, null, $diff);
        });

        return $diff;
    }

    /** Make a picture listable. Throws with the reason when it may not be. */
    public function approve(ImageAsset $asset, ?int $userId, bool $mapBoundaryVerified = false, ?string $note = null): ImageAsset
    {
        $asset->loadMissing('provenance');

        if (trim((string) $asset->alt_text) === '' || !$asset->image_type) {
            throw new InvalidArgumentException('Add alt text and a picture kind before approving: without them nobody can find it or know what it shows.');
        }
        if ($asset->image_type === 'map' && !$mapBoundaryVerified && empty($asset->provenance?->third_party_flags['map_boundary_verified'])) {
            throw new InvalidArgumentException('Confirm that India\'s external boundary on this map follows Survey of India before approving it.');
        }

        DB::transaction(function () use ($asset, $userId, $mapBoundaryVerified, $note) {
            if ($mapBoundaryVerified && $asset->provenance) {
                $asset->provenance->third_party_flags = array_merge((array) $asset->provenance->third_party_flags, ['map_boundary_verified' => true]);
                $asset->provenance->save();
            }

            $verdict = $this->decideLicence($asset);
            if ($verdict['decision'] !== LicenseGate::ALLOW) {
                throw new InvalidArgumentException('The licence does not allow listing: ' . $verdict['reason'] . '.');
            }

            $from = $asset->status;
            $asset->status = ImageAsset::STATUS_ACTIVE;
            $asset->accuracy_status = 'teacher_verified';
            $asset->updated_by = $userId;
            $asset->save();

            $asset->provenance?->update(['verification_status' => 'verified', 'verified_at' => now(), 'verified_by' => $userId]);
            $this->log($asset, 'approved', $userId, $from, $asset->status, $note);
        });

        return $asset->refresh();
    }

    /**
     * Make a picture listable on an AI review's say-so, because the owner has no teachers and no paid key and chose this.
     *
     * IT IS NOT A HUMAN APPROVAL AND DOES NOT PRETEND TO BE. The picture is marked `ai_checked`, never `teacher_verified`, so the
     * screens say "AI-checked"; the history entry has no user; and the licence stays `unverified` (nobody has confirmed it
     * against the source page). A map is refused outright: whether India's external boundary follows Survey of India is not
     * something a look at a picture can certify, so a map waits for a person.
     *
     * Everything the human path checks is checked here too: alt text and a kind, and a licence that allows listing.
     *
     * @throws InvalidArgumentException with the reason when it may not be listed
     */
    public function approveByAi(ImageAsset $asset, string $model, string $promptVersion, float $confidence, ?string $note = null): ImageAsset
    {
        $asset->loadMissing('provenance');

        if (trim((string) $asset->alt_text) === '' || !$asset->image_type) {
            throw new InvalidArgumentException('Alt text and a picture kind are needed before a picture can be listed.');
        }
        if ($asset->image_type === 'map') {
            throw new InvalidArgumentException('A map is held for a person: a picture review cannot certify that India\'s boundary follows Survey of India.');
        }

        DB::transaction(function () use ($asset, $model, $promptVersion, $confidence, $note) {
            $verdict = $this->decideLicence($asset);
            if ($verdict['decision'] !== LicenseGate::ALLOW) {
                throw new InvalidArgumentException('The licence does not allow listing: ' . $verdict['reason'] . '.');
            }

            $from = $asset->status;
            $asset->forceFill([
                'status' => ImageAsset::STATUS_ACTIVE,
                'accuracy_status' => 'ai_checked',
                'ai_model' => mb_substr($model, 0, 64),
                'prompt_version' => mb_substr($promptVersion, 0, 32),
                'ai_confidence' => round(max(0.0, min(1.0, $confidence)), 3),
                'updated_by' => null,
            ])->save();

            $this->log($asset, 'approved', null, $from, $asset->status, $note ?? 'Approved on an AI review. Not a teacher\'s review; the licence has not been confirmed by a person.');
        });

        return $asset->refresh();
    }

    /**
     * Put a rejected picture back in the queue, for a decision that is being reconsidered. Logged as `restored`.
     *
     * The caller decides WHICH rejections may be reopened; the AI-review command only reopens ones the AI made, never a person's.
     */
    public function reopen(ImageAsset $asset, ?int $userId, ?string $note): ImageAsset
    {
        return $this->move($asset, ImageAsset::STATUS_CANDIDATE, 'restored', $userId, $note, ['accuracy_status' => 'unreviewed']);
    }

    public function reject(ImageAsset $asset, ?int $userId, ?string $note): ImageAsset
    {
        return $this->move($asset, ImageAsset::STATUS_REJECTED, 'rejected', $userId, $note, ['accuracy_status' => 'rejected']);
    }

    /** Send it back for correction: still in the queue, marked so nobody lists it meanwhile. */
    public function needsFix(ImageAsset $asset, ?int $userId, ?string $note): ImageAsset
    {
        return $this->move($asset, ImageAsset::STATUS_CANDIDATE, 'needs_fix', $userId, $note, ['accuracy_status' => 'needs_fix']);
    }

    public function archive(ImageAsset $asset, ?int $userId, ?string $note = null): ImageAsset
    {
        return $this->move($asset, ImageAsset::STATUS_ARCHIVED, 'archived', $userId, $note);
    }

    /** Pull a picture from every search at once. Which decks and videos used it is in image_library_usage. */
    public function takedown(ImageAsset $asset, ?int $userId, ?string $note): ImageAsset
    {
        return $this->move($asset, ImageAsset::STATUS_TAKEDOWN, 'takedown', $userId, $note);
    }

    /** @param array<string,mixed> $extra */
    private function move(ImageAsset $asset, string $to, string $action, ?int $userId, ?string $note, array $extra = []): ImageAsset
    {
        DB::transaction(function () use ($asset, $to, $action, $userId, $note, $extra) {
            $from = $asset->status;
            $asset->forceFill($extra + ['status' => $to, 'updated_by' => $userId])->save();
            $this->log($asset, $action, $userId, $from, $to, $note);
        });

        return $asset->refresh();
    }

    /**
     * Run LicenseGate on what is now known and rewrite the denormalised columns from its answer.
     *
     * A refusal removes the picture from circulation (status `rejected`); a hold puts it in `quarantine`; a pass out of
     * quarantine returns it to the queue it would have entered.
     *
     * @return array{decision:string,tier:string,allowed_uses:array{deck:bool,video:bool},credit_required:bool,unmodified_only:bool,reason:string}
     */
    private function decideLicence(ImageAsset $asset): array
    {
        $prov = $asset->provenance;
        $flags = (array) ($prov?->third_party_flags ?? []);

        $verdict = $this->gate->evaluate((string) ($prov?->license_code ?? ''), array_intersect_key($flags, array_flip(['minor_person', 'brand_logo', 'copyright_mark', 'identifiable_person'])) + [
            'image_type' => $asset->image_type,
            'map_boundary_verified' => !empty($flags['map_boundary_verified']),
            'ai_generated' => (bool) ($prov?->ai_generated ?? false),
        ]);

        $allowed = $verdict['decision'] === LicenseGate::ALLOW;
        $asset->license_tier = $verdict['tier'];
        $asset->allow_deck = $allowed && $verdict['allowed_uses']['deck'];
        $asset->allow_video = $allowed && $verdict['allowed_uses']['video'];

        if ($verdict['decision'] === LicenseGate::DENY && $asset->status !== ImageAsset::STATUS_TAKEDOWN) {
            $asset->status = ImageAsset::STATUS_REJECTED;
        } elseif ($verdict['decision'] === LicenseGate::QUARANTINE && in_array($asset->status, [ImageAsset::STATUS_CANDIDATE, ImageAsset::STATUS_ACTIVE], true)) {
            $asset->status = ImageAsset::STATUS_QUARANTINE;
        } elseif ($allowed && $asset->status === ImageAsset::STATUS_QUARANTINE) {
            $asset->status = $asset->visibility === ImageAsset::VISIBILITY_PRIVATE ? ImageAsset::STATUS_ACTIVE : ImageAsset::STATUS_CANDIDATE;
        }

        $prov?->update([
            'license_tier' => $verdict['tier'], 'license_decision' => $verdict['decision'], 'license_reason' => mb_substr($verdict['reason'], 0, 255),
            'credit_required' => $verdict['credit_required'], 'unmodified_only' => $verdict['unmodified_only'],
            'verification_status' => $verdict['decision'] === LicenseGate::QUARANTINE ? 'quarantined' : ($prov->verification_status === 'quarantined' ? 'unverified' : $prov->verification_status),
        ]);

        return $verdict;
    }

    /**
     * Rebuild a picture's search text from what it now says, including the names of every topic it is linked to. Called when a link
     * is added outside an edit (the harvester finds the same file for a second topic), so searching for that topic finds it.
     */
    public function refreshSearchText(ImageAsset $asset): void
    {
        $asset->forceFill(['retrieval_text' => $this->retrievalText($asset)])->save();
    }

    private function retrievalText(ImageAsset $asset): string
    {
        $types = (array) config('image_library.image_types', []);
        $styles = (array) config('image_library.styles', []);
        $topicIds = $asset->alignments()->whereNotNull('topic_id')->pluck('topic_id')->all();

        return ImageMetadata::retrievalText([
            'title' => $asset->title, 'caption' => $asset->caption, 'alt_text' => $asset->alt_text, 'teaches' => $asset->teaches,
            'long_description' => $asset->long_description, 'keywords_en' => (array) $asset->keywords_en, 'synonyms' => (array) $asset->synonyms,
            'keywords_i18n' => (array) $asset->keywords_i18n, 'depicts' => (array) $asset->depicts,
            'image_type_label' => $types[$asset->image_type]['label'] ?? null,
            'style_label' => $styles[$asset->style]['label'] ?? null,
            'topic_names' => $topicIds ? DB::table('topic_master')->whereIn('id', $topicIds)->pluck('name')->map(fn ($n) => trim((string) $n))->all() : [],
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    private function alignments(array $rows): array
    {
        $out = [];
        foreach ($rows as $a) {
            $row = [
                'board' => $a['board'] ?? null,
                'standard_id' => $a['standard_id'] ?? null,
                'subject_id' => $a['subject_id'] ?? null,
                'chapter_id' => $a['chapter_id'] ?? null,
                'topic_id' => $a['topic_id'] ?? null,
                'concept_id' => $a['concept_id'] ?? null,
                'relevance' => in_array($a['relevance'] ?? 'primary', ['primary', 'supporting'], true) ? ($a['relevance'] ?? 'primary') : 'primary',
            ];
            if ($row['topic_id'] && !$row['chapter_id']) {
                $row['chapter_id'] = DB::table('topic_master')->where('id', $row['topic_id'])->value('chapter_id');
            }
            if ($row['chapter_id'] && (!$row['standard_id'] || !$row['subject_id'])) {
                $chapter = DB::table('chapter_master')->where('id', $row['chapter_id'])->first(['standard_id', 'subject_id']);
                $row['standard_id'] ??= $chapter->standard_id ?? null;
                $row['subject_id'] ??= $chapter->subject_id ?? null;
            }
            if ($row['standard_id'] || $row['subject_id'] || $row['chapter_id'] || $row['topic_id'] || $row['concept_id']) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @param array<string,mixed>|null $changes */
    private function log(ImageAsset $asset, string $action, ?int $userId, ?string $from, ?string $to, ?string $note, ?array $changes = null): void
    {
        ImageReviewLogEntry::create([
            'asset_id' => $asset->id, 'user_id' => $userId, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'note' => $note !== null ? mb_substr($note, 0, 1000) : null, 'changes' => $changes ?: null,
        ]);
    }
}
