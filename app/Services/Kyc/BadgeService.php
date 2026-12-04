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
        $place->update(['verified_until' => $until, 'badge_tier' => $tier, 'verified_at' => now(), 'badge_suspended_at' => null, 'badge_suspended_reason' => null]
            + ($tier === 'gold' ? ['gold_until' => $until] : []));
    }

    /**
     * Gold on top of a valid blue badge. gold_until ends gold on its own date and leaves blue exactly as it was, so the
     * place falls back to blue without a job and without a reviewer.
     */
    public function grantGold(Place $place, \DateTimeInterface $until): void
    {
        abort_unless($place->hasBadge() && $place->badgeLevel() !== null, 409, 'Gold needs a valid blue badge first.');
        $cap = $place->verified_until instanceof \DateTimeInterface ? $place->verified_until : $until;
        $end = $until < $cap ? $until : $cap;
        $place->update(['badge_tier' => 'gold', 'gold_until' => $end]);
        $this->audit->record('badge.gold_granted', null, $place, null, ['until' => $end->format('c')]);
    }

    /** Gold ends; blue stays if it is still valid. Used by the reviewer and by the expiry sweep. */
    public function endGold(Place $place, string $reason, ?User $actor = null): void
    {
        if ($place->badge_tier !== 'gold') {
            return;
        }
        $stillBlue = $place->verified_until !== null && $place->verified_until->isFuture();
        $place->update(['badge_tier' => $stillBlue ? 'verified' : null, 'gold_until' => null]);
        $this->audit->record('badge.gold_ended', $actor, $place, null, ['reason' => $reason, 'fell_back_to_blue' => $stillBlue]);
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
