<?php

namespace App\Models\ImageLibrary;

use Illuminate\Database\Eloquent\Model;

/** The licence ledger for one picture: what the source said, what LicenseGate decided, and who verified it. */
class ImageProvenance extends Model
{
    protected $table = 'image_library_provenance';

    protected $fillable = [
        'asset_id', 'license_code', 'license_url', 'license_tier', 'license_decision', 'license_reason',
        'credit_required', 'unmodified_only', 'creator', 'creator_url', 'attribution_text',
        'third_party_flags', 'ai_generated', 'retrieved_at', 'verification_status', 'verified_at', 'verified_by',
    ];

    protected $casts = [
        'credit_required' => 'boolean',
        'unmodified_only' => 'boolean',
        'ai_generated' => 'boolean',
        'third_party_flags' => 'array',
        'retrieved_at' => 'datetime',
        'verified_at' => 'datetime',
    ];
}
