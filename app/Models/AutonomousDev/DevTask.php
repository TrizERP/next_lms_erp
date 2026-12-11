<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DevTask extends Model
{
    use BelongsToInstitute, SoftDeletes;

    protected $table = 'dev_tasks';

    protected $fillable = [
        'sub_institute_id', 'project_id', 'requirement_id', 'parent_task_id', 'story_id', 'reference', 'title', 'description',
        'task_type', 'priority', 'priority_score', 'status', 'requires_approval', 'approval_status', 'blocked_reason', 'implementation_steps',
        'affected_files', 'estimate', 'workflow_run_reference', 'workflow_step_id', 'attempts', 'sort_order',
    ];

    protected $casts = [
        'implementation_steps' => 'array', 'affected_files' => 'array', 'requires_approval' => 'boolean',
        'priority' => 'integer', 'priority_score' => 'float', 'attempts' => 'integer', 'sort_order' => 'integer',
        'project_id' => 'integer', 'requirement_id' => 'integer', 'parent_task_id' => 'integer', 'story_id' => 'integer',
        'sub_institute_id' => 'integer',
    ];

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(DevRequirement::class, 'requirement_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_task_id');
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(self::class, 'parent_task_id');
    }

    /** The tasks this one waits for. */
    public function dependencies(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'dev_task_dependencies', 'task_id', 'depends_on_task_id')->withPivot('type');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(DevAgentAssignment::class, 'task_id');
    }

    public function executions(): HasMany
    {
        return $this->hasMany(DevExecutionRecord::class, 'task_id');
    }
}
