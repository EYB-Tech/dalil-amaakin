<?php

namespace App\Services;

use App\Enums\CouponType;
use App\Enums\FeaturedKind;
use App\Enums\InvoiceStatus;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\FeaturedGrant;
use App\Models\Invoice;
use App\Models\Place;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Coupons (admin-run, on top of manual billing). A coupon either gives a free Featured period or takes a percent or
 * a fixed amount off a subscription invoice. Limits are enforced where parallel requests cannot get around them:
 *  - the total count moves with ONE conditional UPDATE (it only succeeds while uses_count < max_total_uses, enabled,
 *    and not expired), so ten requests racing for the last use give exactly one winner;
 *  - UNIQUE (coupon_id, place_id) means a coupon is never applied twice to the same place;
 *  - any failure rolls the whole use back, including the count.
 */
final class CouponService
{
    public function __construct(private readonly AuditLogger $audit, private readonly FeaturedService $featured, private readonly FeaturedSettings $settings) {}

    /** @return array{coupon: Coupon, redemption: CouponRedemption, invoice: ?Invoice, grant: ?FeaturedGrant} */
    public function redeem(User $admin, string $rawCode, Place $place, ?int $listAmountMinor = null): array
    {
        $code = Coupon::normalize($rawCode);
        $coupon = Coupon::where('code', $code)->first() ?? $this->refuse('code', 'Unknown coupon code.');

        return DB::transaction(function () use ($admin, $coupon, $place, $listAmountMinor) {
            // The one place the count moves. Zero rows means the coupon is off, expired or used up right now.
            $took = DB::update(
                'UPDATE coupons SET uses_count = uses_count + 1, updated_at = ? WHERE id = ? AND enabled = 1 AND uses_count < max_total_uses AND (expires_at IS NULL OR expires_at > ?)',
                [now(), $coupon->id, now()],
            );
            if ($took !== 1) {
                $this->refuse('code', $this->whyClosed($coupon->id));
            }
            $coupon = Coupon::findOrFail($coupon->id);

            $accountId = $place->claimed_business_account_id;
            try {
                $redemption = CouponRedemption::create([
                    'coupon_id' => $coupon->id, 'place_id' => $place->id, 'business_account_id' => $accountId,
                    'redeemed_by' => $admin->id, 'redeemed_at' => now(),
                ]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'Duplicate entry') || ($e->errorInfo[1] ?? null) === 1062) {
                    $this->refuse('place', 'This coupon was already used on this place.');
                }
                throw $e;
            }

            $invoice = $grant = null;
            if ($coupon->type === CouponType::FreePeriod) {
                $grant = $this->featured->grant($admin, $place, FeaturedKind::Coupon, (int) $coupon->value, null, $redemption->id);
            } else {
                $invoice = $this->discountedInvoice($admin, $coupon, $place, $listAmountMinor);
                DB::table('coupon_redemptions')->where('id', $redemption->id)->update(['invoice_id' => $invoice->id, 'discount_minor' => $invoice->discount_minor]);
                $redemption = CouponRedemption::findOrFail($redemption->id);
            }

            $this->audit->record('coupon.redeemed', $admin, $coupon, null, [
                'coupon_id' => $coupon->id, 'code' => $coupon->code, 'place_id' => $place->id, 'business_account_id' => $accountId,
                'redeemed_by' => $admin->id, 'invoice_id' => $invoice?->id, 'featured_grant_id' => $grant?->id,
                'discount_minor' => $invoice?->discount_minor, 'uses_count' => (int) $coupon->uses_count,
            ]);

            return ['coupon' => $coupon, 'redemption' => $redemption, 'invoice' => $invoice, 'grant' => $grant];
        });
    }

    /** Read-only check for an owner's request: nothing is consumed or changed. */
    public function usableFor(string $code, Place $place): bool
    {
        $coupon = Coupon::where('code', Coupon::normalize($code))->first();

        return $coupon !== null && $coupon->state() === 'active'
            && ! CouponRedemption::where('coupon_id', $coupon->id)->where('place_id', $place->id)->exists();
    }

    private function discountedInvoice(User $admin, Coupon $coupon, Place $place, ?int $listAmount): Invoice
    {
        if ($place->claimed_business_account_id === null) {
            $this->refuse('place', 'An invoice needs a place with an owner account.');
        }
        $list = $listAmount ?? (int) $this->settings->get('price_minor');
        $discount = $coupon->type === CouponType::Percent ? intdiv($list * (int) $coupon->value, 100) : (int) $coupon->value;
        if ($discount < 1 || $discount >= $list) {
            $this->refuse('code', 'The discount must be above zero and below the invoice amount. Use a free-period coupon to waive it fully.');
        }

        $invoice = Invoice::create([
            'business_account_id' => $place->claimed_business_account_id, 'place_id' => $place->id, 'coupon_id' => $coupon->id,
            'amount_minor' => $list - $discount, 'list_amount_minor' => $list, 'discount_minor' => $discount,
            'description' => 'اشتراك مميز مع كوبون '.$coupon->code, 'status' => InvoiceStatus::Issued,
            'issued_by' => $admin->id, 'issued_at' => now(),
        ])->refresh();
        $this->audit->record('invoice.issued', $admin, $invoice, null, $invoice->toPublic());

        return $invoice;
    }

    private function whyClosed(int $couponId): string
    {
        return match (Coupon::findOrFail($couponId)->state()) {
            'disabled' => 'This coupon is switched off.',
            'expired' => 'This coupon has expired.',
            'exhausted' => 'This coupon has no uses left.',
            default => 'This coupon cannot be used right now.',
        };
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
