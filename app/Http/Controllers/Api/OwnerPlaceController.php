<?php

namespace App\Http\Controllers\Api;

use App\Enums\ClaimStatus;
use App\Enums\PlaceStatus;
use App\Http\Controllers\Controller;
use App\Models\Claim;
use App\Models\FeaturedGrant;
use App\Models\Place;
use App\Models\PlaceEvent;
use App\Models\PlaceSearchTerm;
use App\Services\AuditLogger;
use App\Services\FeaturedService;
use App\Services\FeaturedSettings;
use App\Services\FeaturedStats;
use App\Services\GoldFeatures;
use App\Services\Kyc\BadgeService;
use App\Services\OpeningHours;
use App\Services\PeerComparison;
use App\Services\PlaceEditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OwnerPlaceController extends Controller
{
    public function claim(Request $request, Place $place, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->role->canOwnPlaces() && $user->businessAccount, 403, 'Only business owners can claim places.');
        abort_unless($place->status === PlaceStatus::Published, 404);
        $v = $request->validate(['evidence_note' => ['nullable', 'string', 'max:1000']]);

        if ($place->claimed_business_account_id !== null) {
            throw ValidationException::withMessages(['place' => 'This place already has an approved owner. Use the report button if this is a mistake.']);
        }
        $dup = Claim::where('place_id', $place->id)->where('business_account_id', $user->businessAccount->id)->whereIn('status', ['pending', 'approved'])->exists();
        if ($dup) {
            throw ValidationException::withMessages(['place' => 'You already have an open claim on this place.']);
        }

        $claim = Claim::create(['place_id' => $place->id, 'business_account_id' => $user->businessAccount->id,
            'status' => ClaimStatus::Pending, 'evidence_note' => $v['evidence_note'] ?? null]);
        $audit->record('claim.requested', $user, $place, null, ['claim_id' => $claim->id]);

        return response()->json(['id' => $claim->id, 'status' => 'pending'], 201);
    }

    /** Name, phone and location changes never apply directly: they become pending edits. */
    public function update(Request $request, Place $place, PlaceEditService $edits, AuditLogger $audit, BadgeService $badge): JsonResponse
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');
        $v = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:200'], 'phone' => ['sometimes', 'string', 'max:30'],
            'address_text' => ['sometimes', 'nullable', 'string', 'max:500'], 'whatsapp' => ['sometimes', 'nullable', 'string', 'max:30'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'booking_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
        ]);

        if (array_key_exists('booking_url', $v) && $v['booking_url'] !== $place->booking_url && ! app(GoldFeatures::class)->placeHas($place, 'contact_buttons')) {
            throw ValidationException::withMessages(['booking_url' => 'The booking link is a gold feature and is not available for this place.']);
        }

        $pending = [];
        foreach ($v as $field => $value) {
            if ($value === $place->getAttribute($field)) {
                continue;
            }
            if (in_array($field, PlaceEditService::REVIEWED_FIELDS, true)) {
                $pending[] = $edits->propose($place, $request->user(), $field, $value)->id;
            } else {
                $audit->record('place.updated', $request->user(), $place, [$field => $place->getAttribute($field)], [$field => $value]);
                $place->update([$field => $value]);
                if ($field === 'address_text') {
                    $badge->suspendForChange($place->refresh(), 'address', $request->user());
                }
            }
        }

        return response()->json(['pending_edit_ids' => $pending], $pending ? 202 : 200);
    }

    public function pin(Request $request, Place $place, PlaceEditService $edits): JsonResponse
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');
        $v = $request->validate(['latitude' => ['required', 'numeric', 'between:-90,90'], 'longitude' => ['required', 'numeric', 'between:-180,180']]);

        $r = $edits->proposePin($place, $request->user(), (float) $v['latitude'], (float) $v['longitude']);

        return response()->json(['edit_id' => $r['edit']->id, 'status' => 'pending', 'drift_m' => $r['drift_m'],
            'needs_review' => $place->fresh()->location_status->value === 'needs_review'], 202);
    }

    /** Working hours are the owner's own data: saved at once and audited, no review. Name, phone and pin still go through review. */
    public function hours(Request $request, Place $place, PlaceEditService $edits, OpeningHours $hours): JsonResponse
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');
        $t = ['required', 'date_format:H:i'];
        $v = $request->validate([
            'weekly' => ['present', 'array'], 'weekly.*' => ['array', 'max:2'],
            'weekly.*.*.open' => $t, 'weekly.*.*.close' => $t,
            'exceptions' => ['sometimes', 'array', 'max:60'],
            'exceptions.*.date' => ['required', 'date_format:Y-m-d'], 'exceptions.*.closed' => ['required', 'boolean'],
            'exceptions.*.open' => ['nullable', 'required_if:exceptions.*.closed,false', 'date_format:H:i'],
            'exceptions.*.close' => ['nullable', 'required_if:exceptions.*.closed,false', 'date_format:H:i'],
            'exceptions.*.note' => ['nullable', 'string', 'max:100'],
        ]);
        $weekly = [];
        foreach ($v['weekly'] as $day => $slots) {
            abort_unless(is_numeric($day) && (int) $day >= 1 && (int) $day <= 7, 422, 'Weekday must be 1 (Monday) to 7 (Sunday).');
            $weekly[(int) $day] = array_values($slots);
        }
        $exceptions = array_values($v['exceptions'] ?? []);
        // Gold feature "special_hours": free places keep a small set of exceptional days; gold raises the cap (switchable). Existing entries are kept when gold or the switch goes off.
        $cap = app(GoldFeatures::class)->placeHas($place, 'special_hours') ? 60 : (int) config('dalil.gold.limits.special_hours_free_max');
        if (count($exceptions) > $cap) {
            throw ValidationException::withMessages(['exceptions' => 'This place reached its exceptional-hours limit of '.$cap.'.']);
        }
        $hours->replace($place, $request->user(), $weekly, $exceptions);

        return response()->json($hours->describe($place->id) + ['status' => $hours->status($place->id)]);
    }

    /** The signed-in owner's places and open claims. */
    public function mine(Request $request): JsonResponse
    {
        $acct = $request->user()->businessAccount;
        abort_unless($acct, 403, 'Only business owners have places.');

        return response()->json([
            'places' => Place::where('claimed_business_account_id', $acct->id)->orderBy('name')->get()->map(fn ($p) => PlaceController::present($p) + [
                'stats' => PlaceEvent::statsFor($p),
                'featured' => $this->featuredInfo($p),
                'gold_features' => app(GoldFeatures::class)->forPlace($p),
                'booking_url' => $p->booking_url,
                'featured_stats' => app(FeaturedStats::class)->last30($p),
                // Gold renewal notice, its own rule: shown this many days before gold_until.
                'gold_renewal_due' => $p->badge_tier === 'gold' && $p->gold_until !== null
                    && $p->gold_until->isFuture() && $p->gold_until->lte(now()->addDays((int) config('dalil.gold.rules.renewal_notice_days', 30))),
            ])->all(),
            'claims' => Claim::where('business_account_id', $acct->id)->join('places', 'places.id', '=', 'claims.place_id')
                ->orderByDesc('claims.id')->get(['claims.id', 'claims.status', 'places.name as place_name'])->all(),
        ]);
    }

    /** Aggregate comparison with the other places in the same category and area. Own place only. */
    public function comparison(Request $request, Place $place, PeerComparison $comparison): JsonResponse
    {
        $acct = $request->user()->businessAccount;
        abort_unless($acct && (int) $place->claimed_business_account_id === (int) $acct->id, 403, 'Only the owner of this place can see its comparison.');

        return response()->json($comparison->for($place));
    }

    /**
     * Gold feature "stats": the owner's counters plus the search words that led to this place. The counters alone are
     * open to every owner (they shipped before gold); the search words are the gold part and follow the switch.
     */
    public function stats(Request $request, Place $place): JsonResponse
    {
        $acct = $request->user()->businessAccount;
        abort_unless($acct && (int) $place->claimed_business_account_id === (int) $acct->id, 403, 'Only the owner of this place can see its statistics.');
        if (! app(GoldFeatures::class)->placeHas($place, 'stats')) {
            throw ValidationException::withMessages(['stats' => 'Statistics are a gold feature and are not available for this place.']);
        }

        return response()->json([
            'counters' => PlaceEvent::statsFor($place),
            'search_terms' => PlaceSearchTerm::reportFor($place),
        ]);
    }

    /** The owner sees whether the place is featured and when it ends, with a renewal notice flag. @return array<string, mixed> */
    private function featuredInfo(Place $p): array
    {
        $grant = FeaturedGrant::where('place_id', $p->id)->active()->orderByDesc('ends_at')->first();
        $live = $grant !== null && app(FeaturedService::class)->isFeatured($p);

        return [
            'active' => $live, 'kind' => $live ? $grant->kind->value : null,
            'ends_at' => $live ? $grant->ends_at->toIso8601String() : null,
            'renewal_due' => $live && $grant->ends_at->lte(now()->addDays((int) app(FeaturedSettings::class)->get('renewal_notice_days'))),
        ];
    }
}
