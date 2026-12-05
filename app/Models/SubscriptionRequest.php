<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'coupon_dropped' => 'boolean'];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /** What the owner sees. The code is shown back only to its owner, never the coupon's rules. */
    public function toOwner(): array
    {
        return ['id' => $this->id, 'place_id' => $this->place_id, 'place_name' => $this->place?->name, 'status' => $this->status,
            'coupon_code' => $this->coupon_code, 'reject_reason' => $this->reject_reason, 'created_at' => $this->created_at->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String()];
    }

    public function toAdmin(): array
    {
        return $this->toOwner() + ['business_account_id' => $this->business_account_id, 'display_name' => $this->businessAccount?->display_name,
            'invoice_id' => $this->invoice_id, 'featured_grant_id' => $this->featured_grant_id, 'coupon_dropped' => $this->coupon_dropped];
    }
}
