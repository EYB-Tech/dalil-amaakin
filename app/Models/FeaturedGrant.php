<?php

namespace App\Models;

use App\Enums\FeaturedKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeaturedGrant extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['kind' => FeaturedKind::class, 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'canceled_at' => 'datetime', 'auto_renew' => 'boolean'];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /** Running right now: started, not ended, not canceled. Expiry is decided at read time, no scheduled job. */
    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('canceled_at')->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }

    public function state(): string
    {
        if ($this->canceled_at !== null) {
            return 'canceled';
        }

        return match (true) {
            $this->ends_at->isPast() => 'expired',
            $this->starts_at->isFuture() => 'scheduled',
            default => 'active',
        };
    }

    /** @return array<string, mixed> */
    public function toAdmin(): array
    {
        return [
            'id' => $this->id, 'place_id' => $this->place_id, 'kind' => $this->kind->value, 'state' => $this->state(),
            'starts_at' => $this->starts_at->toIso8601String(), 'ends_at' => $this->ends_at->toIso8601String(),
            'invoice_id' => $this->invoice_id, 'canceled_at' => $this->canceled_at?->toIso8601String(), 'cancel_reason' => $this->cancel_reason,
            'auto_renew' => (bool) $this->auto_renew, 'renewal_invoice_id' => $this->renewal_invoice_id,
        ];
    }
}
