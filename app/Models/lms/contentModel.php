<?php

namespace App\Models\lms;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class contentModel extends Model
{
    protected $table = "content_master";
	public $timestamps = false;

    protected $hidden = ['video_data'];

    protected static function booted(): void
    {
        static::addGlobalScope('exclude_video_data', function (Builder $builder): void {
            if ($builder->getQuery()->columns === null) {
                $builder->select(static::columnsWithoutVideoData());
            }
        });
    }

    /** @return list<string> */
    public static function columnsWithoutVideoData(string $tableAlias = 'content_master'): array
    {
        static $columns = null;
        if ($columns === null) {
            $columns = array_values(array_filter(
                Schema::getColumnListing('content_master'),
                static fn (string $column): bool => $column !== 'video_data',
            ));
        }

        return array_map(static fn (string $column): string => $tableAlias . '.' . $column, $columns);
    }

    protected $fillable = [
        'id',
        'grade_id',
        'standard_id',
        'subject_id',
        'chapter_id',
        'concept_id',
        'topic_id',
        'sub_topic_id',
        'lo_master_ids',
        'lo_indicator_ids',
        'lo_category_id',
        'title',
        'description',
        'file_folder',
        'filename',
        'file_type',
        'file_size',
        'url',
        'video_data',
        'sort_order',
        'show_hide',
        'meta_tags',
        'content_category',
        'content_type',
        'presentation_type',
        'source',
        'syear',
        'sub_institute_id',
        'restrict_date',
        'pre_grade_topic',
        'post_grade_topic',
        'cross_curriculum_grade_topic',
        'basic_advance',
        'user_profile_name',
        'created_at',
        'created_by'
    ];
}
