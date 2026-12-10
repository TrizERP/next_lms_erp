<?php

namespace App\Models\h5p;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class H5pScenario extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'h5p_scenarios';

    protected $guarded = [];

    public function points()
    {
        $relation = $this->hasMany(H5pScenarioPoint::class, 'scenario_id');

        // sort_order is 0 for every legacy row, so legacy scenarios keep their id order. Not referenced until the
        // migration has been applied: this model is read by screens that must work before then.
        return \App\Services\lms\H5P\ScenarioSchema::ready() ? $relation->orderBy('sort_order')->orderBy('id') : $relation->orderBy('id');
    }
}
