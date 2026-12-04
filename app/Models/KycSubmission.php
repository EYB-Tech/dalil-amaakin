<?php

namespace App\Models;

use App\Enums\KycStatus;
use App\Enums\KycTier;
use Illuminate\Database\Eloquent\Model;

class KycSubmission extends Model
{
    protected $table = 'kyc_submissions';

    protected $guarded = ['id'];

    protected $hidden = ['owner_id_hash', 'register_no_hash', 'tax_no_hash'];

    protected function casts(): array
    {
        return [
            'tier_requested' => KycTier::class,
            'status' => KycStatus::class,
            'capture_meta' => 'array',
            'consent_at' => 'datetime',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
            'valid_until' => 'datetime',
            'files_delete_after' => 'datetime',
            'files_deleted_at' => 'datetime',
        ];
    }
}
