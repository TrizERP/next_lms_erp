<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DevExecutionRecord extends Model
{
    use BelongsToInstitute;

    protected $table = 'dev_execution_records';

    protected $fillable = [
        'sub_institute_id', 'task_id', 'assignment_id', 'agent_key', 'run_reference', 'attempt', 'status', 'started_at',
        'finished_at', 'duration_ms', 'input_hash', 'output', 'error_code', 'safe_error', 'usage', 'workspace_key',
    ];

    protected $casts = [
        'output' => 'array', 'usage' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime',
        'attempt' => 'integer', 'duration_ms' => 'integer', 'task_id' => 'integer', 'assignment_id' => 'integer',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(DevTask::class, 'task_id');
    }
}
