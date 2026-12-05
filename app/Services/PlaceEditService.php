<?php

namespace App\Services;

use App\Enums\EditStatus;
use App\Enums\LocationStatus;
use App\Models\BusinessAccountMember;
use App\Models\Place;
use App\Models\PlaceEdit;
use App\Models\User;
use App\Services\Kyc\BadgeService;
use App\Support\Geo;
use Illuminate\Support\Facades\DB;

/** Every name, phone or location change by an owner becomes a pending place_edit and an audit entry. Nothing is applied until a reviewer decides. */
final class PlaceEditService
{
    public const REVIEWED_FIELDS = ['name', 'phone', 'location'];

    /** Pin moves further than this from the registered point pull the place out of "nearby" until reviewed. */
    public const DRIFT_REVIEW_METRES = 200;

    public function __construct(private readonly AuditLogger $audit, private readonly BadgeService $badge) {}

    public function ownsPlace(User $user, Place $place): bool
    {
        return $this->roleOnPlace($user, $place) !== null;
    }

    /**
     * owner: the account holder, always. manager/editor: a team member, only while the team switch is on
     * and the place is gold. null: no access. Membership rows are kept when the feature goes off.
     */
    public function roleOnPlace(User $user, Place $place): ?string
    {
        $acct = $user->businessAccount;
        if ($acct !== null && $place->claimed_business_account_id === $acct->id) {
            return 'owner';
        }
        if ($place->claimed_business_account_id === null || ! app(GoldFeatures::class)->placeHas($place, 'team')) {
            return null;
        }
        $role = BusinessAccountMember::where('business_account_id', $place->claimed_business_account_id)->where('user_id', $user->id)->value('role');

        return $role ?: null;
    }

    public function propose(Place $place, User $actor, string $field, ?string $new): PlaceEdit
    {
        $old = match ($field) {
            'location' => $place->latitude !== null ? $place->latitude.','.$place->longitude : null,
            default => $place->getAttribute($field),
        };

        return DB::transaction(function () use ($place, $actor, $field, $old, $new) {
            $edit = PlaceEdit::create(['place_id' => $place->id, 'actor_id' => $actor->id, 'field' => $field,
                'old_value' => $old, 'new_value' => $new, 'status' => EditStatus::Pending]);
            $this->audit->record('place.edit_proposed', $actor, $place, [$field => $old], [$field => $new, 'edit_id' => $edit->id]);

            return $edit;
        });
    }

    /** Returns metres between the registered pin and the proposed one, or null when the place has no pin yet. */
    public function proposePin(Place $place, User $actor, float $lat, float $lng): array
    {
        $drift = null;
        if ($place->latitude !== null) {
            $drift = Geo::haversine((float) $place->latitude, (float) $place->longitude, $lat, $lng);
        }

        $edit = $this->propose($place, $actor, 'location', number_format($lat, 7, '.', '').','.number_format($lng, 7, '.', ''));

        if ($drift !== null && $drift > self::DRIFT_REVIEW_METRES) {
            $place->update(['location_status' => LocationStatus::NeedsReview]);
            $this->audit->record('place.pin_drift_flagged', $actor, $place, null, ['drift_m' => (int) round($drift), 'edit_id' => $edit->id]);
        }

        return ['edit' => $edit, 'drift_m' => $drift === null ? null : (int) round($drift)];
    }

    public function decide(PlaceEdit $edit, User $reviewer, bool $approve, ?string $reason): PlaceEdit
    {
        return DB::transaction(function () use ($edit, $reviewer, $approve, $reason) {
            $edit->refresh();
            abort_unless($edit->status === EditStatus::Pending, 409, 'Already decided.');
            $place = Place::lockForUpdate()->findOrFail($edit->place_id);

            if ($approve) {
                match ($edit->field) {
                    'location' => $this->applyPin($place, $edit->new_value),
                    default => $place->update([$edit->field => $edit->new_value]),
                };
                // A new name, phone or pin no longer matches the documents: hide the badge until they are reviewed again.
                $this->badge->suspendForChange($place->refresh(), $edit->field, $reviewer);
            } elseif ($edit->field === 'location' && $place->location_status === LocationStatus::NeedsReview) {
                $place->update(['location_status' => $place->latitude !== null ? LocationStatus::Pinned : LocationStatus::NoPin]);
            }

            $edit->update(['status' => $approve ? EditStatus::Approved : EditStatus::Rejected,
                'decided_by' => $reviewer->id, 'decided_at' => now(), 'reason' => $reason]);
            $this->audit->record($approve ? 'place.edit_approved' : 'place.edit_rejected', $reviewer, $place,
                [$edit->field => $edit->old_value], [$edit->field => $edit->new_value, 'edit_id' => $edit->id, 'reason' => $reason]);

            return $edit;
        });
    }

    private function applyPin(Place $place, string $value): void
    {
        [$lat, $lng] = explode(',', $value);
        $place->update(['latitude' => $lat, 'longitude' => $lng, 'location_status' => LocationStatus::Pinned]);
    }
}
