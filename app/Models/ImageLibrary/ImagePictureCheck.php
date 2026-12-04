<?php

namespace App\Models\ImageLibrary;

use Illuminate\Database\Eloquent\Model;

/**
 * One AI picture-check verdict for one source file and one topic. Kept for pictures that were stored and for ones that were not.
 * See the migration for why.
 */
class ImagePictureCheck extends Model
{
    public const OUTCOME_CHECKED = 'checked';
    public const OUTCOME_STORED = 'stored';
    public const OUTCOME_DROPPED = 'dropped';

    protected $table = 'image_library_picture_checks';

    protected $fillable = [
        'source_system', 'source_asset_id', 'topic_id', 'asset_id', 'grade', 'passed', 'kind', 'reasons', 'labels_read', 'note',
        'model', 'prompt_version', 'outcome',
    ];

    protected $casts = [
        'passed' => 'boolean',
        'reasons' => 'array',
        'labels_read' => 'array',
    ];
}
