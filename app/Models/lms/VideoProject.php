<?php

namespace App\Models\lms;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One chapter video project (see the lms_video_projects migration for the status flow). */
class VideoProject extends Model
{
    use SoftDeletes;

    protected $table = 'lms_video_projects';

    protected $fillable = [
        'sub_institute_id', 'chapter_id', 'created_by', 'version_number', 'title', 'status', 'config', 'plan',
        'progress_percent', 'progress_stage', 'error_message', 'failed_stage', 'duration_seconds', 'scene_count',
        'video_path', 'vtt_path', 'srt_path', 'poster_path', 'content_master_id', 'published_at',
    ];

    protected $casts = [
        'config' => 'array',
        'plan' => 'array',
        'published_at' => 'datetime',
    ];

    public const ACTIVE = ['plan_queued', 'render_queued', 'rendering'];

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** The shape the Next.js screen reads (VideoProjectSummary). The plan is sent separately by `show`. */
    public function toSummary(): array
    {
        return [
            'id' => (int) $this->id,
            'chapterId' => (int) $this->chapter_id,
            'versionNumber' => (int) $this->version_number,
            'title' => (string) $this->title,
            'status' => (string) $this->status,
            'config' => (array) $this->config,
            'durationSeconds' => $this->duration_seconds !== null ? (int) $this->duration_seconds : null,
            'sceneCount' => $this->scene_count !== null ? (int) $this->scene_count : null,
            'progressPercent' => $this->progress_percent !== null ? (int) $this->progress_percent : null,
            'progressStage' => $this->progress_stage,
            'errorMessage' => $this->error_message,
            'failedStage' => $this->failed_stage,
            'contentMasterId' => $this->content_master_id !== null ? (int) $this->content_master_id : null,
            'hasVideo' => $this->content_master_id !== null,
            'hasSubtitles' => (bool) $this->vtt_path,
            'createdAt' => optional($this->created_at)->toIso8601String(),
            'updatedAt' => optional($this->updated_at)->toIso8601String(),
            'publishedAt' => optional($this->published_at)->toIso8601String(),
        ];
    }
}
