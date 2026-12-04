<?php

namespace App\Services;

use App\Enums\CallbackResult;
use App\Enums\ClaimStatus;
use App\Enums\PlaceStatus;
use App\Models\BusinessAccount;
use App\Models\Claim;
use App\Models\Place;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ClaimService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function decide(Claim $claim, User $reviewer, string $decision, CallbackResult $callback, ?string $reason): Claim
    {
        return DB::transaction(function () use ($claim, $reviewer, $decision, $callback, $reason) {
            $claim = Claim::lockForUpdate()->findOrFail($claim->id);
            $place = Place::lockForUpdate()->findOrFail($claim->place_id);
            $ownerUserId = $claim->business_account_id ? BusinessAccount::whereKey($claim->business_account_id)->value('user_id') : null;

            abort_if($ownerUserId === $reviewer->id, 403, 'You cannot review your own claim.');

            if ($decision === 'revoke') {
                abort_unless($claim->status === ClaimStatus::Approved, 409, 'Only an approved claim can be revoked.');
                $new = ClaimStatus::Revoked;
                $place->update(['claimed_business_account_id' => null]);
            } else {
                abort_unless($claim->status === ClaimStatus::Pending, 409, 'Already decided.');
                $approve = $decision === 'approve';
                // No OTP: approval is only possible after the reviewer reached the number published for the place.
                abort_if($approve && $callback !== CallbackResult::ReachedConfirmed, 422, 'A confirmation call (reached_confirmed) must be recorded before approving.');
                $new = $approve ? ClaimStatus::Approved : ClaimStatus::Rejected;
                abort_if($approve && $place->claimed_business_account_id !== null, 409, 'This place already has an approved owner. Revoke that claim first.');
                if ($approve) {
                    $place->update(['claimed_business_account_id' => $claim->business_account_id]
                        + ($place->status === PlaceStatus::Pending ? ['status' => PlaceStatus::Published] : []));
                }
            }

            $claim->update(['status' => $new, 'decided_by' => $reviewer->id, 'decided_at' => now(), 'reason' => $reason,
                'callback_result' => $callback, 'callback_at' => $callback === CallbackResult::NotDone ? null : now(),
                'callback_by' => $callback === CallbackResult::NotDone ? null : $reviewer->id]);

            $this->audit->record('claim.'.$new->value, $reviewer, $place, null, ['claim_id' => $claim->id, 'callback' => $callback->value, 'reason' => $reason]);

            return $claim;
        });
    }
}
