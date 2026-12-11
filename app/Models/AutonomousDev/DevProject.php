<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DevProject extends Model
{
    use BelongsToInstitute, SoftDeletes;

    protected $table = 'dev_projects';

    protected $fillable = [
        'sub_institute_id', 'project_key', 'name', 'description', 'status', 'default_repository_id', 'settings', 'created_by',
    ];

    protected $casts = ['settings' => 'array', 'default_repository_id' => 'integer', 'sub_institute_id' => 'integer'];

    public function repositories(): HasMany
    {
        return $this->hasMany(DevRepository::class, 'project_id');
    }

    public function defaultRepository(): BelongsTo
    {
        return $this->belongsTo(DevRepository::class, 'default_repository_id');
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(DevRequirement::class, 'project_id');
    }
}
