<?php

namespace App\Models\ImageLibrary;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A stored object of one picture: the untouched original or a derived rendition. */
class ImageFile extends Model
{
    public const KIND_ORIGINAL = 'original';
    public const KIND_THUMB = 'thumb';
    public const KIND_PREVIEW = 'preview';
    public const KIND_HD = 'hd';

    public $timestamps = false;

    protected $table = 'image_library_files';

    protected $fillable = ['asset_id', 'kind', 'disk', 'path', 'is_public', 'mime_type', 'width', 'height', 'byte_size'];

    protected $casts = ['is_public' => 'boolean'];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(ImageAsset::class, 'asset_id');
    }
}
