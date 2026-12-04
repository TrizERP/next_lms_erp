<?php

namespace App\Models\ImageLibrary;

use Illuminate\Database\Eloquent\Model;

/** One append-only entry in a picture's history: who changed its status, and why. */
class ImageReviewLogEntry extends Model
{
    public $timestamps = false;

    protected $table = 'image_library_review_log';

    protected $fillable = ['asset_id', 'user_id', 'action', 'from_status', 'to_status', 'note', 'changes'];

    protected $casts = ['changes' => 'array', 'created_at' => 'datetime'];
}
