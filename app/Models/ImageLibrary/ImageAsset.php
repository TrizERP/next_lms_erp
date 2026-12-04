<?php

namespace App\Models\ImageLibrary;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One picture in the Image Library. See database/migrations/2026_12_01_100000_create_image_library_assets_table.php
 * for what every column means and why this is its own table rather than a row in document_master or content_master.
 */
class ImageAsset extends Model
{
    use SoftDeletes;

    public const VISIBILITY_PLATFORM = 'platform';
    public const VISIBILITY_PRIVATE = 'tenant_private';

    public const STATUS_CANDIDATE = 'candidate';
    public const STATUS_QUARANTINE = 'quarantine';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_ARCHIVED = 'archived';
    public const STATUS_TAKEDOWN = 'takedown';

    protected $table = 'image_library_assets';

    protected $fillable = [
        'sub_institute_id', 'visibility', 'status',
        'source_system', 'source_asset_id', 'source_url',
        'title', 'caption', 'alt_text', 'long_description', 'teaches',
        'keywords_en', 'synonyms', 'keywords_i18n', 'depicts', 'retrieval_text',
        'image_type', 'style', 'background', 'has_text', 'label_langs', 'ocr_text', 'has_alpha',
        'format', 'is_vector', 'width', 'height', 'aspect_ratio', 'byte_size', 'resolution_tier', 'quality_score',
        'age_ok', 'sensitivity_tags', 'india_fit', 'accuracy_status', 'ai_model', 'prompt_version', 'ai_confidence',
        'license_tier', 'allow_deck', 'allow_video',
        'sha256', 'phash64', 'canonical_asset_id',
        'embedding', 'embedding_model', 'embedding_version',
        'usage_count', 'last_used_at', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'keywords_en' => 'array',
        'synonyms' => 'array',
        'keywords_i18n' => 'array',
        'depicts' => 'array',
        'label_langs' => 'array',
        'sensitivity_tags' => 'array',
        'embedding' => 'array',
        'has_text' => 'boolean',
        'has_alpha' => 'boolean',
        'is_vector' => 'boolean',
        'allow_deck' => 'boolean',
        'allow_video' => 'boolean',
        'aspect_ratio' => 'float',
        'ai_confidence' => 'float',
        'last_used_at' => 'datetime',
    ];

    /** The embedding is large and only the search re-rank reads it: never ship it by accident. */
    protected $hidden = ['embedding'];

    public function files(): HasMany
    {
        return $this->hasMany(ImageFile::class, 'asset_id');
    }

    public function alignments(): HasMany
    {
        return $this->hasMany(ImageAlignment::class, 'asset_id');
    }

    public function provenance(): HasOne
    {
        return $this->hasOne(ImageProvenance::class, 'asset_id');
    }

    public function reviewLog(): HasMany
    {
        return $this->hasMany(ImageReviewLogEntry::class, 'asset_id')->orderByDesc('id');
    }

    /**
     * What a school may see: the platform's listed pictures plus everything it owns itself.
     *
     * Not gated on school_setup.is_Lms: that flag is off for almost every school and would hide the library from them.
     * A picture whose source has been switched off (publisher textbook) is hidden from everyone, owners included.
     */
    public function scopeVisibleTo(Builder $query, int $tenantId): Builder
    {
        $query->where(function (Builder $w) use ($tenantId) {
            $w->where('sub_institute_id', $tenantId)
                ->orWhere(function (Builder $p) {
                    $p->where('visibility', self::VISIBILITY_PLATFORM)->where('status', self::STATUS_ACTIVE);
                });
        });

        if (!config('image_library.include_publisher_textbook', true)) {
            $query->where('license_tier', '!=', 'PUBLISHER');
        }

        return $query;
    }
}
