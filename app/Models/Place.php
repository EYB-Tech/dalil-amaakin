<?php

namespace App\Models;

use App\Enums\LocationStatus;
use App\Enums\PlaceSource;
use App\Enums\PlaceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Place extends Model
{
    protected $guarded = ['id'];

    /** "location" is a generated column: never written, never selected as a raw geography blob by default. */
    protected $hidden = ['location'];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'status' => PlaceStatus::class,
            'location_status' => LocationStatus::class,
            'source' => PlaceSource::class,
            'verified_until' => 'datetime',
            'gold_until' => 'datetime',
            'verified_at' => 'datetime',
            'badge_suspended_at' => 'datetime',
        ];
    }

    /** The badge shows only for a valid, unsuspended verification. Computed from timestamps, so expiry never depends on a job. */
    public function hasBadge(): bool
    {
        return $this->verified_until !== null && $this->verified_until->isFuture() && $this->badge_suspended_at === null;
    }

    /** 'verified' (blue), 'gold', or null when no badge shows. Rows from before the tier column count as blue. */
    public function badgeLevel(): ?string
    {
        if (! $this->hasBadge()) {
            return null;
        }
        // Gold has its own end date: when it passes, the place is blue again (if blue is still valid).
        if (($this->badge_tier ?? 'verified') === 'gold' && ($this->gold_until === null || $this->gold_until->isPast())) {
            return 'verified';
        }

        return $this->badge_tier ?? 'verified';
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function governorate(): BelongsTo
    {
        return $this->belongsTo(Governorate::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function hours(): HasMany
    {
        return $this->hasMany(PlaceHour::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(Claim::class);
    }
}
