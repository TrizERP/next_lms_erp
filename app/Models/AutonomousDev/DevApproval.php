<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;

class DevApproval extends Model
{
    use BelongsToInstitute;

    protected $table = 'dev_approvals';

    protected $fillable = [
        'sub_institute_id', 'subject_type', 'subject_id', 'kind', 'status', 'summary', 'details', 'requested_by_agent',
        'artifact_hash', 'external_reference', 'workspace_key', 'decided_by', 'decided_at', 'note',
    ];

    protected $casts = ['details' => 'array', 'subject_id' => 'integer', 'decided_by' => 'integer', 'decided_at' => 'datetime'];
}
