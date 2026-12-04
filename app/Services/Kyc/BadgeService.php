<?php

namespace App\Services\Kyc;

use App\Models\Place;
use App\Models\User;
use App\Services\AuditLogger;

/**
 * The "verified" badge (PRD section 13). It shows only while verified_until is in the future and nothing has suspended it.
 * Removal cases: expiry (time passes), reviewer decision, material change of data, confirmed report.
 */
final class BadgeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function grant(Place $place, \DateTimeInterface $until, string $tier = 'verified'): void
    {
        $place->update(['verified_until' => $until, 'badge_tier' => $tier, 'verified_at' => now(), 'badge_suspended_at' => null, 'badge_suspended_reason' => null]);
    }

    /** Name, address, phone or pin changed: hide the badge until updated documents are approved. The place stays published. */
    public function suspendForChange(Place $place, string $field, ?User $actor = null): void
    {
        if ($place->verified_until === null || ! $place->verified_until->isFuture() || $place->badge_suspended_at !== null) {
            return;
        }
        $place->update(['badge_suspended_at' => now(), 'badge_suspended_reason' => 'changed_'.$field]);
        $this->audit->record('badge.suspended', $actor, $place, null, ['reason' => 'changed_'.$field]);
    }

    public function revoke(Place $place, string $reasonCode, User $actor): void
    {
        $place->update(['verified_until' => null, 'badge_tier' => null, 'verified_at' => null, 'badge_suspended_at' => null, 'badge_suspended_reason' => null]);
        $this->audit->record('badge.revoked', $actor, $place, null, ['reason' => $reasonCode]);
    }
}
