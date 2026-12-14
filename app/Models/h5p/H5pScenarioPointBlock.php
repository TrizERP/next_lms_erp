<?php

namespace App\Models\h5p;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One piece of a scenario hotspot's popup: content (info, image, audio, video) or a question. */
class H5pScenarioPointBlock extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'h5p_scenario_point_blocks';

    protected $guarded = [];

    protected $casts = ['is_required' => 'boolean'];
}
