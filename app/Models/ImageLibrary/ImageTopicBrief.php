<?php

namespace App\Models\ImageLibrary;

use Illuminate\Database\Eloquent\Model;

/** What a good picture of one topic looks like: the reviewed keyword list that drives filters and harvesting. */
class ImageTopicBrief extends Model
{
    public const REVIEW_DRAFT = 'draft';
    public const REVIEW_APPROVED = 'approved';
    public const REVIEW_NEEDS_CHANGE = 'needs_change';

    protected $table = 'image_library_topic_briefs';

    protected $fillable = [
        'sub_institute_id', 'standard_id', 'subject_id', 'chapter_id', 'topic_id', 'topic_name', 'concept_names',
        'visual_terms', 'image_types', 'styles', 'avoid', 'hi_terms', 'gu_terms', 'priority',
        'review_status', 'reviewed_by', 'reviewed_at', 'source_file',
    ];

    protected $casts = [
        'visual_terms' => 'array',
        'image_types' => 'array',
        'styles' => 'array',
        'avoid' => 'array',
        'hi_terms' => 'array',
        'gu_terms' => 'array',
        'reviewed_at' => 'datetime',
    ];
}
