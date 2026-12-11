<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DevRepository extends Model
{
    use BelongsToInstitute, SoftDeletes;

    protected $table = 'dev_repositories';

    protected $fillable = [
        'sub_institute_id', 'project_id', 'name', 'provider', 'seed_path', 'remote_url', 'default_branch', 'stack', 'test_command',
        'status', 'created_by',
    ];

    protected $casts = ['stack' => 'array', 'test_command' => 'array', 'project_id' => 'integer', 'sub_institute_id' => 'integer'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(DevProject::class, 'project_id');
    }
}
