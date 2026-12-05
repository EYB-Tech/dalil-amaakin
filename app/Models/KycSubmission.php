<?php

namespace App\Models;

use App\Enums\KycStatus;
use App\Enums\KycTier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
            'sla_due_at' => 'datetime',
            'files_delete_after' => 'datetime',
            'files_deleted_at' => 'datetime',
            'site_checked_at' => 'datetime',
            'site_check_ok' => 'boolean',
        ];
    }

    public function files(): HasMany
    {
        return $this->hasMany(KycFile::class, 'submission_id');
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class, 'business_account_id');
    }
}
