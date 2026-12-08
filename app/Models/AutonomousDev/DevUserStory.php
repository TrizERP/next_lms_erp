<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DevUserStory extends Model
{
    use BelongsToInstitute, SoftDeletes;

    protected $table = 'dev_user_stories';

    protected $fillable = [
        'sub_institute_id', 'requirement_id', 'reference', 'as_a', 'i_want', 'so_that', 'acceptance_criteria', 'priority',
    ];

    protected $casts = ['acceptance_criteria' => 'array', 'priority' => 'integer', 'requirement_id' => 'integer'];

    public function requirement(): BelongsTo
    {
        return $this->belongsTo(DevRequirement::class, 'requirement_id');
    }
}
