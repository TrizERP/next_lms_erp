<?php

namespace App\Models\AutonomousDev;

use Illuminate\Database\Eloquent\Model;

class DevTaskDependency extends Model
{
    use BelongsToInstitute;

    protected $table = 'dev_task_dependencies';

    protected $fillable = ['sub_institute_id', 'task_id', 'depends_on_task_id', 'type'];

    protected $casts = ['task_id' => 'integer', 'depends_on_task_id' => 'integer'];
}
