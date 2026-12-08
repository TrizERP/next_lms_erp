<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DevAgentAssignment extends Model
{
    use BelongsToInstitute;

    protected $table = 'dev_agent_assignments';

    protected $fillable = [
        'sub_institute_id', 'task_id', 'agent_key', 'agent_id', 'role', 'assigned_by', 'assigned_by_user_id', 'reason', 'status',
        'released_at',
    ];

    protected $casts = ['task_id' => 'integer', 'agent_id' => 'integer', 'released_at' => 'datetime'];

    public function task(): BelongsTo
    {
        return $this->belongsTo(DevTask::class, 'task_id');
    }
}
