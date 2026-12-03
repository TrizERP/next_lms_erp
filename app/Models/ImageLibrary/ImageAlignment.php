<?php

namespace App\Models\ImageLibrary;

use Illuminate\Database\Eloquent\Model;

/** Which curriculum a picture teaches: the same standard/subject/chapter/topic/concept ids content_master uses. */
class ImageAlignment extends Model
{
    protected $table = 'image_library_alignments';

    protected $fillable = [
        'asset_id', 'board', 'standard_id', 'subject_id', 'chapter_id', 'topic_id', 'concept_id',
        'relevance', 'confidence', 'source', 'created_by',
    ];

    protected $casts = ['confidence' => 'float'];
}
