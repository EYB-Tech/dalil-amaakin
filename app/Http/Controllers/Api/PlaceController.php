<?php

namespace App\Http\Controllers\Api;

use App\Enums\ClaimStatus;
use App\Enums\ModerationStatus;
use App\Enums\PlaceEventKind;
use App\Enums\PlaceSource;
use App\Enums\PlaceStatus;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Category;
use App\Models\Claim;
use App\Models\Governorate;
use App\Models\Photo;
use App\Models\Place;
use App\Models\PlaceEvent;
use App\Models\PlaceSearchTerm;
use App\Models\Report;
use App\Models\Review;
use App\Services\AuditLogger;
use App\Services\FeaturedService;
use App\Services\FeaturedStats;
use App\Services\GoldFeatures;
use App\Services\NearbyService;
use App\Services\OpeningHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class PlaceController extends Controller
{
    public static function present(Place $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'category_id' => $p->category_id, 'governorate_id' => $p->governorate_id,
            'area_id' => $p->area_id, 'address_text' => $p->address_text,
            'latitude' => $p->latitude, 'longitude' => $p->longitude, 'location_status' => $p->location_status->value,
            'phone' => $p->phone, 'whatsapp' => $p->whatsapp, 'website' => $p->website,
            'booking_url' => app(GoldFeatures::class)->placeHas($p, 'contact_buttons') ? $p->booking_url : null,
            'verified' => $p->hasBadge(), 'badge' => $p->badgeLevel(),
            'claimed' => $p->claimed_business_account_id !== null,
        ];
    }

    public function nearby(Request $request, NearbyService $nearby): JsonResponse
    {
        $v = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180'],
            'radius' => ['nullable', 'integer', 'min:100', 'max:'.NearbyService::MAX_RADIUS],
            'category' => ['nullable', 'integer', 'exists:categories,id'], 'accuracy' => ['nullable', 'numeric', 'min:0'], 'open_now' => ['nullable', 'boolean'],
        ]);

        $res = $nearby->find((float) $v['lat'], (float) $v['lng'], (int) ($v['radius'] ?? NearbyService::DEFAULT_RADIUS), $v['category'] ?? null, 30, $request->boolean('open_now'));

        return response()->json($res + [
            // Poor GPS (inside a mall or building): tell the client to show the area picker and show the accuracy.
            'accuracy_m' => isset($v['accuracy']) ? (int) round($v['accuracy']) : null,
            'accuracy_warning' => isset($v['accuracy']) && $v['accuracy'] > 100,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['area' => ['nullable', 'integer'], 'category' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:100'],
            'governorate' => ['nullable', 'integer']]);

        $q = Place::query()->where('status', PlaceStatus::Published)
            ->whereIn('governorate_id', Governorate::where('is_active', true)->select('id'));
        foreach (['area' => 'area_id', 'category' => 'category_id', 'governorate' => 'governorate_id'] as $in => $col) {
            if (! empty($v[$in])) {
                $q->where($col, $v[$in]);
            }
        }
        if (! empty($v['q'])) {
            $like = '%'.addcslashes($v['q'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('address_text', 'like', $like));
        }

        $places = $q->orderBy('name')->limit(60)->get();
        // Gold feature "stats": credit the search word to the places it returned. Anonymous, cleaned, and dropped
        // when it looks like a phone number, an email address or a link. Recording is not gated: the words are kept
        // (hidden) and only shown while the place is gold with the stats switch on.
        PlaceSearchTerm::record($places, $v['q'] ?? null);

        return response()->json(['data' => $places->map(fn ($p) => self::present($p))->all()]);
    }

    public function show(Place $place): JsonResponse
    {
        abort_unless($place->status === PlaceStatus::Published, 404);

        $hours = app(OpeningHours::class);
        $status = $hours->status($place->id);

        $reviews = Review::with('user')->where('place_id', $place->id)->where('status', ModerationStatus::Published)->latest()->limit(50)->get();
        // Gold feature "review_priority": the owner's reply is labelled official while the place is gold and the switch is on.
        $officialReply = app(GoldFeatures::class)->placeHas($place, 'review_priority');

        return response()->json(['data' => self::present($place) + [
            'is_featured' => app(FeaturedService::class)->isFeatured($place),
            'hours' => $hours->describe($place->id), 'open_now' => $status['open'] ?? null, 'open_until' => $status['until'] ?? null,
            'rating_avg' => $reviews->count() ? round($reviews->avg('rating'), 1) : null, 'rating_count' => $reviews->count(),
            'reviews' => $reviews->map(fn ($r) => ['id' => $r->id, 'rating' => $r->rating, 'body' => $r->body, 'author' => $r->user?->name, 'owner_reply' => $r->owner_reply, 'official_reply' => $r->owner_reply !== null && $officialReply, 'created_at' => $r->created_at->toDateString()])->all(),
            'photos' => Photo::where('place_id', $place->id)->where('status', ModerationStatus::Published)->latest()->limit(20)->get()
                ->map(fn ($ph) => ['id' => $ph->id, 'url' => Storage::disk('public')->url($ph->storage_key), 'source' => $ph->source->value])->all(),
        ]]);
    }

    public function areas(): JsonResponse
    {
        $active = Governorate::where('is_active', true)->get(['id', 'slug', 'name_ar', 'name_en']);

        return response()->json(['governorates' => $active,
            'areas' => Area::whereIn('governorate_id', $active->pluck('id'))->orderBy('name_ar')->get(['id', 'governorate_id', 'slug', 'name_ar', 'name_en'])]);
    }

    public function categories(): JsonResponse
    {
        return response()->json(['data' => Category::orderBy('sort_order')->get(['id', 'slug', 'name_ar', 'name_en'])]);
    }

    /** Owner adds a place that is not listed yet. It stays pending, with a pending claim, until a reviewer approves. */
    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->role->canOwnPlaces() && $user->businessAccount, 403, 'Only business owners can add places.');
        $v = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:200'], 'category_id' => ['required', 'exists:categories,id'],
            'governorate_id' => ['required', 'exists:governorates,id'], 'area_id' => ['nullable', 'exists:areas,id'],
            'address_text' => ['nullable', 'string', 'max:500'],
            'phone' => ['required', 'string', 'max:30'], 'whatsapp' => ['nullable', 'string', 'max:30'], 'website' => ['nullable', 'url', 'max:255'],
        ]);

        $place = DB::transaction(function () use ($v, $user, $audit) {
            $place = Place::create($v + ['status' => PlaceStatus::Pending, 'source' => PlaceSource::Owner]);
            Claim::create(['place_id' => $place->id, 'business_account_id' => $user->businessAccount->id, 'status' => ClaimStatus::Pending,
                'evidence_note' => 'Added by owner']);
            $audit->record('place.created', $user, $place, null, ['name' => $place->name]);

            return $place;
        });

        return response()->json(['data' => self::present($place->refresh())], 201);
    }

    /** Anonymous tap counters: call / whatsapp / directions. At most one count per kind per hour per IP. */
    public function event(Request $request, Place $place): JsonResponse
    {
        abort_unless($place->status === PlaceStatus::Published, 404);
        $v = $request->validate(['kind' => ['required', Rule::in(['call', 'whatsapp', 'directions'])]]);
        PlaceEvent::record($place, PlaceEventKind::from($v['kind']), (string) $request->ip());

        return response()->json(['ok' => true], 201);
    }

    /** A tap on a Featured card. Counted only while the place is featured, once per visitor-hour, nothing stored about the visitor. */
    public function featuredClick(Request $request, Place $place, FeaturedStats $stats): JsonResponse
    {
        abort_unless($place->status === PlaceStatus::Published, 404);
        $stats->click($place, (string) $request->ip());

        return response()->json(['ok' => true], 201);
    }

    public function report(Request $request, Place $place): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        Report::create(['place_id' => $place->id, 'reporter_id' => $request->user('sanctum')?->id, 'reason' => $v['reason']]);

        return response()->json(['message' => 'Report received.'], 201);
    }
}
