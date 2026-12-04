<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\CouponType;
use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Place;
use App\Services\AuditLogger;
use App\Services\CouponService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Admin coupons. A coupon is never edited after creation: switch it off and issue a new one. */
class CouponController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Coupon::orderByDesc('id')->limit(200)->get()->map->toAdmin()]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40'],
            'type' => ['required', Rule::in(CouponType::values())],
            'value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'max_total_uses' => ['required', 'integer', 'min:1', 'max:100000'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:today'],
        ]);
        $type = CouponType::from($data['type']);
        if ($type === CouponType::Percent && $data['value'] > 99) {
            throw ValidationException::withMessages(['value' => 'A percent coupon is 1 to 99.']);
        }
        if ($type === CouponType::FreePeriod && $data['value'] > 365) {
            throw ValidationException::withMessages(['value' => 'A free period is 365 days at most.']);
        }

        $manual = ! empty($data['code']);
        $code = $manual ? Coupon::normalize($data['code']) : null;
        if ($manual && ! Coupon::isValidCode($code)) {
            throw ValidationException::withMessages(['code' => 'A code is 4 to 20 characters: capital letters and digits, without I, O, 0 and 1.']);
        }

        // Expires at the end of the chosen day, Cairo time.
        $expires = ! empty($data['expires_on']) ? Carbon::parse($data['expires_on'], config('dalil.timezone'))->endOfDay() : null;

        for ($try = 0; $try < 5; $try++) {
            try {
                $coupon = Coupon::create([
                    'code' => $code ?? Coupon::generate(), 'type' => $type, 'value' => $data['value'], 'max_total_uses' => $data['max_total_uses'],
                    'expires_at' => $expires, 'created_by' => $request->user()->id,
                ])->refresh();
                $audit->record('coupon.created', $request->user(), $coupon, null, $coupon->toAdmin());

                return response()->json($coupon->toAdmin(), 201);
            } catch (QueryException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                if ($manual) {
                    throw ValidationException::withMessages(['code' => 'This code already exists.']);
                }
            }
        }
        abort(500, 'Could not generate a unique code.');
    }

    public function toggle(Request $request, Coupon $coupon, AuditLogger $audit, bool $enable): JsonResponse
    {
        $before = $coupon->toAdmin();
        $coupon->forceFill(['enabled' => $enable])->save();
        $audit->record($enable ? 'coupon.enabled' : 'coupon.disabled', $request->user(), $coupon, $before, $coupon->fresh()->toAdmin());

        return response()->json($coupon->fresh()->toAdmin());
    }

    public function enable(Request $request, Coupon $coupon, AuditLogger $audit): JsonResponse
    {
        return $this->toggle($request, $coupon, $audit, true);
    }

    public function disable(Request $request, Coupon $coupon, AuditLogger $audit): JsonResponse
    {
        return $this->toggle($request, $coupon, $audit, false);
    }

    public function redeem(Request $request, CouponService $service): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'place_id' => ['required', 'integer', 'exists:places,id'],
            'list_amount_minor' => ['nullable', 'integer', 'min:2', 'max:100000000'],
        ]);
        $r = $service->redeem($request->user(), $data['code'], Place::findOrFail($data['place_id']), $data['list_amount_minor'] ?? null);

        return response()->json([
            'coupon' => $r['coupon']->toAdmin(),
            'invoice' => $r['invoice']?->toPublic(),
            'featured_grant' => $r['grant']?->toAdmin(),
        ], 201);
    }

    public function redemptions(Coupon $coupon): JsonResponse
    {
        return response()->json(['data' => CouponRedemption::where('coupon_id', $coupon->id)->orderByDesc('id')->get()->map(fn ($r) => [
            'id' => $r->id, 'place_id' => $r->place_id, 'business_account_id' => $r->business_account_id, 'redeemed_by' => $r->redeemed_by,
            'invoice_id' => $r->invoice_id, 'discount_minor' => $r->discount_minor, 'redeemed_at' => $r->redeemed_at->toIso8601String(),
        ])]);
    }
}
