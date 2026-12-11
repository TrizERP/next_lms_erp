<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Builder;

/**
 * Every Autonomous Development row belongs to one institute. Queries go through `forInstitute()` with the id taken from
 * the authenticated scope, never from request input, so one tenant can never read or change another's work.
 */
trait BelongsToInstitute
{
    public function scopeForInstitute(Builder $query, int $subInstituteId): Builder
    {
        return $query->where($this->getTable() . '.sub_institute_id', $subInstituteId);
    }
}
