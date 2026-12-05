<?php

namespace App\Services;

use App\Enums\FeaturedKind;
use App\Enums\InvoiceStatus;
use App\Enums\PlaceStatus;
use App\Models\FeaturedGrant;
use App\Models\Invoice;
use App\Models\Place;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Featured placement: a labelled ad slot. It never changes the order of organic results and never the order of
 * "nearest to me". A place shows as featured only while ALL of these hold, checked at read time (no scheduled job):
 * the feature is switched on, a grant is running (not ended, not canceled), the place is published and pinned in an
 * active governorate, and its verified badge is valid. Cancel is immediate, and it leaves no public trace.
 */
final class FeaturedService
{
    public function __construct(private readonly FeaturedSettings $settings, private readonly AuditLogger $audit) {}

    /** Place ids that are featured right now, with the eligibility rules applied in SQL. @return list<int> */
    public function liveIds(): array
    {
        if (! $this->settings->enabled()) {
            return [];
        }

        return DB::table('featured_grants as f')
            ->join('places as p', 'p.id', '=', 'f.place_id')
            ->join('governorates as g', 'g.id', '=', 'p.governorate_id')
            ->whereNull('f.canceled_at')->where('f.starts_at', '<=', now())->where('f.ends_at', '>', now())
            ->where('p.status', PlaceStatus::Published->value)->where('p.location_status', 'pinned')->where('g.is_active', true)
            ->whereNotNull('p.verified_until')->where('p.verified_until', '>', now())->whereNull('p.badge_suspended_at')
            ->distinct()->pluck('p.id')->map(fn ($i) => (int) $i)->all();
    }

    public function isFeatured(Place $place): bool
    {
        return in_array($place->id, $this->liveIds(), true);
    }

    /**
     * Featured places for a listing page, matching the same filters the visitor chose, in fair random rotation.
     *
     * @return Collection<int, Place>
     */
    public function forListing(?int $categoryId, ?int $governorateId, ?int $areaId, int $limit)
    {
        $ids = $this->liveIds();
        if ($ids === [] || $limit < 1) {
            return collect();
        }

        return Place::with(['category', 'area'])->whereIn('id', $ids)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($governorateId, fn ($q) => $q->where('governorate_id', $governorateId))
            ->when($areaId, fn ($q) => $q->where('area_id', $areaId))
            ->inRandomOrder()->limit($limit)->get()
            ->tap(fn ($rows) => app(FeaturedStats::class)->impressions($rows->pluck('id')->all(), request()->ip()));
    }

    public function maxForCategory(): int
    {
        return (int) $this->settings->get('max_category');
    }

    public function maxNearby(): int
    {
        return (int) $this->settings->get('max_nearby');
    }

    /** Grants a place can be given. An admin acts, the grant is audited. */
    public function grant(User $admin, Place $place, FeaturedKind $kind, ?int $days, ?Invoice $invoice, ?int $redemptionId = null): FeaturedGrant
    {
        return DB::transaction(function () use ($admin, $place, $kind, $days, $invoice, $redemptionId) {
            // Lock the place row so two admins cannot create overlapping grants.
            $locked = Place::whereKey($place->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($locked);

            if (FeaturedGrant::where('place_id', $locked->id)->active()->exists()
                || FeaturedGrant::where('place_id', $locked->id)->whereNull('canceled_at')->where('starts_at', '>', now())->exists()) {
                $this->refuse('place', 'This place is already featured.');
            }

            if ($kind === FeaturedKind::Trial) {
                if (FeaturedGrant::where('place_id', $locked->id)->where('kind', FeaturedKind::Trial->value)->exists()) {
                    $this->refuse('kind', 'This place already had its trial.');
                }
                $days ??= (int) $this->settings->get('trial_days');
            } elseif ($kind === FeaturedKind::Coupon) {
                if ($redemptionId === null || $days === null) {
                    $this->refuse('coupon', 'A coupon grant needs its redemption and its length.');
                }
            } else {
                $this->assertInvoice($locked, $invoice);
                $days ??= (int) $this->settings->get('duration_days');
            }

            $grant = FeaturedGrant::create([
                'place_id' => $locked->id, 'kind' => $kind, 'starts_at' => now(), 'ends_at' => now()->addDays($days),
                'invoice_id' => $kind === FeaturedKind::Paid ? $invoice->id : null, 'coupon_redemption_id' => $kind === FeaturedKind::Coupon ? $redemptionId : null,
                'created_by' => $admin->id,
            ]);
            $this->audit->record('featured.granted', $admin, $grant, null, $grant->toAdmin());

            return $grant;
        });
    }

    public function cancel(User $admin, FeaturedGrant $grant, string $reason): FeaturedGrant
    {
        return DB::transaction(function () use ($admin, $grant, $reason) {
            $locked = FeaturedGrant::whereKey($grant->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null || $locked->ends_at->isPast()) {
                $this->refuse('grant', 'Only a running or scheduled grant can be canceled.');
            }
            $before = $locked->toAdmin();
            $locked->forceFill(['canceled_at' => now(), 'canceled_by' => $admin->id, 'cancel_reason' => $reason])->save();
            $this->audit->record('featured.canceled', $admin, $locked, $before, $locked->toAdmin());

            return $locked;
        });
    }

    /** Turns automatic renewal on or off for one grant. It only decides whether an invoice is issued later. */
    public function setAutoRenew(User $admin, FeaturedGrant $grant, bool $on): FeaturedGrant
    {
        return DB::transaction(function () use ($admin, $grant, $on) {
            $locked = FeaturedGrant::whereKey($grant->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null || $locked->ends_at->isPast()) {
                $this->refuse('grant', 'Only a running or scheduled grant can renew automatically.');
            }
            $before = $locked->toAdmin();
            $locked->forceFill(['auto_renew' => $on])->save();
            $this->audit->record('featured.auto_renew_changed', $admin, $locked, $before, $locked->toAdmin());

            return $locked;
        });
    }

    /** The daily job: one renewal invoice per grant that ends soon. It never charges and never extends a grant. */
    public function issueRenewalInvoices(?User $actor = null): int
    {
        if (! $this->settings->enabled()) {
            return 0;
        }
        $days = (int) $this->settings->get('renewal_notice_days');
        $due = FeaturedGrant::where('auto_renew', true)->whereNull('canceled_at')->whereNull('renewal_invoice_id')
            ->where('ends_at', '>', now())->where('ends_at', '<=', now()->addDays($days))->pluck('id');

        $n = 0;
        foreach ($due as $id) {
            $made = DB::transaction(function () use ($id, $actor) {
                $grant = FeaturedGrant::whereKey($id)->lockForUpdate()->first();
                if ($grant === null || $grant->canceled_at !== null || $grant->renewal_invoice_id !== null || $grant->ends_at->isPast()) {
                    return false;
                }
                $accountId = $grant->place?->claimed_business_account_id;
                $issuer = $actor?->id ?? $grant->created_by;
                if ($accountId === null || $issuer === null) {
                    return false;
                }
                $invoice = Invoice::create([
                    'business_account_id' => $accountId, 'place_id' => $grant->place_id,
                    'amount_minor' => (int) $this->settings->get('price_minor'), 'description' => 'تجديد اشتراك مميز',
                    'status' => InvoiceStatus::Issued, 'issued_by' => $issuer, 'issued_at' => now(),
                ])->refresh();
                $grant->forceFill(['renewal_invoice_id' => $invoice->id])->save();
                $this->audit->record('featured.renewal_invoice_issued', $actor, $grant, null, ['grant_id' => $grant->id, 'invoice_id' => $invoice->id]);

                return true;
            });
            $n += $made ? 1 : 0;
        }

        return $n;
    }

    /** A paid renewal invoice starts the next grant exactly where the old one ends. */
    public function renew(User $admin, FeaturedGrant $grant, Invoice $invoice): FeaturedGrant
    {
        return DB::transaction(function () use ($admin, $grant, $invoice) {
            $locked = FeaturedGrant::whereKey($grant->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                $this->refuse('grant', 'A canceled grant cannot be renewed.');
            }
            $place = $locked->place;
            if ($invoice->status !== InvoiceStatus::Paid) {
                $this->refuse('invoice_id', 'The invoice is not paid.');
            }
            if ((int) $invoice->business_account_id !== (int) $place->claimed_business_account_id
                || ($invoice->place_id !== null && (int) $invoice->place_id !== (int) $place->id)) {
                $this->refuse('invoice_id', 'The invoice belongs to another account or place.');
            }
            if (FeaturedGrant::where('invoice_id', $invoice->id)->orWhere('renewal_invoice_id', $invoice->id)->exists()) {
                $this->refuse('invoice_id', 'This invoice already paid for a featured grant.');
            }
            $days = max(1, (int) round($locked->starts_at->diffInDays($locked->ends_at)));
            // A trial is never renewed as a trial: a paid invoice buys a paid grant.
            $kind = $locked->kind === FeaturedKind::Trial ? FeaturedKind::Paid : $locked->kind;
            $new = FeaturedGrant::create([
                'place_id' => $locked->place_id, 'kind' => $kind, 'starts_at' => $locked->ends_at,
                'ends_at' => $locked->ends_at->copy()->addDays($days), 'invoice_id' => $invoice->id,
                'auto_renew' => $locked->auto_renew, 'created_by' => $admin->id,
            ]);
            $this->audit->record('featured.renewed', $admin, $new, null, $new->toAdmin() + ['renewed_from' => $locked->id]);

            return $new;
        });
    }

    private function assertEligible(Place $place): void
    {
        $place->loadMissing('governorate');
        if ($place->status !== PlaceStatus::Published || $place->location_status->value !== 'pinned' || ! $place->governorate->is_active) {
            $this->refuse('place', 'The place must be published, pinned and in an active governorate.');
        }
        if (! $place->hasBadge()) {
            $this->refuse('place', 'The place needs a valid verified badge.');
        }
    }

    private function assertInvoice(Place $place, ?Invoice $invoice): void
    {
        if ($invoice === null) {
            $this->refuse('invoice_id', 'A paid grant needs a paid invoice.');
        }
        if ($invoice->status !== InvoiceStatus::Paid) {
            $this->refuse('invoice_id', 'The invoice is not paid.');
        }
        if ((int) $invoice->business_account_id !== (int) $place->claimed_business_account_id || ($invoice->place_id !== null && (int) $invoice->place_id !== (int) $place->id)) {
            $this->refuse('invoice_id', 'The invoice belongs to another account or place.');
        }
        if (FeaturedGrant::where('invoice_id', $invoice->id)->exists()) {
            $this->refuse('invoice_id', 'The invoice already bought a grant.');
        }
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
