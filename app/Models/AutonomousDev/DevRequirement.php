<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DevRequirement extends Model
{
    use BelongsToInstitute, SoftDeletes;

    protected $table = 'dev_requirements';

    protected $fillable = [
        'sub_institute_id', 'project_id', 'repository_id', 'reference', 'title', 'body', 'type', 'priority', 'status', 'analysis',
        'clarification_questions', 'clarification_answers', 'workflow_run_reference', 'workspace_key', 'created_by',
    ];

    protected $casts = [
        'analysis' => 'array', 'clarification_questions' => 'array', 'clarification_answers' => 'array',
        'priority' => 'integer', 'project_id' => 'integer', 'repository_id' => 'integer', 'sub_institute_id' => 'integer',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(DevProject::class, 'project_id');
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(DevRepository::class, 'repository_id');
    }

    public function stories(): HasMany
    {
        return $this->hasMany(DevUserStory::class, 'requirement_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(DevTask::class, 'requirement_id');
    }
}
