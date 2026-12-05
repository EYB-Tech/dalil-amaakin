<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Place;
use App\Models\SubscriptionRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An owner asks for a Featured subscription and may type a coupon code. The request consumes nothing. Only an admin's
 * approval redeems the coupon (all the coupon rules stay in CouponService) and issues the invoice. The owner can never
 * learn from this path which codes exist: every refusal of a code reads the same.
 */
final class SubscriptionRequestService
{
    public function __construct(private readonly AuditLogger $audit, private readonly CouponService $coupons, private readonly FeaturedSettings $settings) {}

    public function submit(User $owner, Place $place, ?string $rawCode): SubscriptionRequest
    {
        $account = $owner->businessAccount;
        abort_unless($account !== null && (int) $place->claimed_business_account_id === (int) $account->id, 403, 'You do not own this place.');

        $code = $rawCode !== null && trim($rawCode) !== '' ? Coupon::normalize($rawCode) : null;
        if ($code !== null && ! $this->coupons->usableFor($code, $place)) {
            // One answer for unknown, off, expired, used up and already used here.
            throw ValidationException::withMessages(['coupon_code' => 'This code cannot be used.']);
        }

        try {
            $req = SubscriptionRequest::create(['place_id' => $place->id, 'business_account_id' => $account->id, 'requested_by' => $owner->id, 'coupon_code' => $code]);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw ValidationException::withMessages(['place' => 'This place already has a pending request.']);
            }
            throw $e;
        }
        $this->audit->record('subscription_request.created', $owner, $place, null, ['request_id' => $req->id, 'place_id' => $place->id, 'has_coupon' => $code !== null]);

        return $req->refresh()->load('place');
    }

    public function cancel(User $owner, SubscriptionRequest $req): SubscriptionRequest
    {
        abort_unless((int) $req->requested_by === (int) $owner->id, 403);

        return DB::transaction(function () use ($owner, $req) {
            $locked = SubscriptionRequest::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['request' => 'Only a pending request can be canceled.']);
            }
            $locked->forceFill(['status' => 'canceled', 'decided_at' => now()])->save();
            $this->audit->record('subscription_request.canceled', $owner, $locked->place, ['status' => 'pending'], ['status' => 'canceled', 'request_id' => $locked->id]);

            return $locked;
        });
    }

    /** All or nothing: a coupon that fails leaves the request pending and consumes nothing. */
    public function approve(User $admin, SubscriptionRequest $req, bool $dropCoupon = false): SubscriptionRequest
    {
        return DB::transaction(function () use ($admin, $req, $dropCoupon) {
            $locked = SubscriptionRequest::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['request' => 'This request was already decided.']);
            }
            $place = Place::findOrFail($locked->place_id);
            if ((int) $place->claimed_business_account_id !== (int) $locked->business_account_id) {
                throw ValidationException::withMessages(['place' => 'The place no longer belongs to this account.']);
            }

            $invoice = $grant = $redemption = null;
            $useCoupon = $locked->coupon_code !== null && ! $dropCoupon;
            if ($useCoupon) {
                $r = $this->coupons->redeem($admin, $locked->coupon_code, $place);
                $invoice = $r['invoice'];
                $grant = $r['grant'];
                $redemption = $r['redemption'];
            } else {
                $list = (int) $this->settings->get('price_minor');
                $invoice = Invoice::create([
                    'business_account_id' => $place->claimed_business_account_id, 'place_id' => $place->id, 'amount_minor' => $list,
                    'description' => 'اشتراك مميز', 'status' => InvoiceStatus::Issued, 'issued_by' => $admin->id, 'issued_at' => now(),
                ])->refresh();
                $this->audit->record('invoice.issued', $admin, $invoice, null, $invoice->toPublic());
            }

            $locked->forceFill([
                'status' => 'approved', 'decided_by' => $admin->id, 'decided_at' => now(), 'coupon_dropped' => $locked->coupon_code !== null && $dropCoupon,
                'invoice_id' => $invoice?->id, 'featured_grant_id' => $grant?->id, 'coupon_redemption_id' => $redemption?->id,
            ])->save();
            $this->audit->record('subscription_request.approved', $admin, $place, ['status' => 'pending'], [
                'request_id' => $locked->id, 'place_id' => $place->id, 'coupon_code' => $locked->coupon_code, 'coupon_dropped' => $locked->coupon_dropped,
                'invoice_id' => $invoice?->id, 'featured_grant_id' => $grant?->id,
            ]);

            return $locked;
        });
    }

    public function reject(User $admin, SubscriptionRequest $req, string $reason): SubscriptionRequest
    {
        return DB::transaction(function () use ($admin, $req, $reason) {
            $locked = SubscriptionRequest::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['request' => 'This request was already decided.']);
            }
            $locked->forceFill(['status' => 'rejected', 'decided_by' => $admin->id, 'decided_at' => now(), 'reject_reason' => $reason])->save();
            $this->audit->record('subscription_request.rejected', $admin, $locked->place, ['status' => 'pending'], ['request_id' => $locked->id, 'reason' => $reason]);

            return $locked;
        });
    }
}
