<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlaceStatus;
use App\Http\Controllers\Controller;
use App\Models\Place;
use App\Models\PlaceOffer;
use App\Services\AuditLogger;
use App\Services\GoldFeatures;
use App\Services\PlaceEditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Gold feature "offers". Writes need the owner, a gold place and the switch on. Data is kept, only hidden, when either goes off. */
class OfferController extends Controller
{
    public const MAX_OFFERS = 20;

    public function index(Place $place): JsonResponse
    {
        abort_unless($place->status === PlaceStatus::Published, 404);
        $on = app(GoldFeatures::class)->placeHas($place, 'offers');
        $offers = $on ? PlaceOffer::currentFor($place->id)->get() : collect();

        return response()->json(['data' => $offers->map->present()->values()]);
    }

    public function mine(Request $request, Place $place, PlaceEditService $edits): JsonResponse
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');

        return response()->json([
            'enabled' => app(GoldFeatures::class)->placeHas($place, 'offers'),
            'data' => PlaceOffer::where('place_id', $place->id)->latest('id')->get()->map->present()->values(),
        ]);
    }

    public function store(Request $request, Place $place, PlaceEditService $edits, AuditLogger $audit): JsonResponse
    {
        $this->guard($request, $place, $edits);
        if (PlaceOffer::where('place_id', $place->id)->count() >= self::MAX_OFFERS) {
            throw ValidationException::withMessages(['title' => 'The offers list is full.']);
        }
        $offer = PlaceOffer::create($this->data($request) + ['place_id' => $place->id]);
        $audit->record('offer.added', $request->user(), $place, null, ['offer_id' => $offer->id]);

        return response()->json(['data' => $offer->present()], 201);
    }

    public function update(Request $request, Place $place, PlaceOffer $offer, PlaceEditService $edits, AuditLogger $audit): JsonResponse
    {
        $this->guard($request, $place, $edits);
        abort_unless($offer->place_id === $place->id, 404);
        $offer->update($this->data($request, true));
        $audit->record('offer.changed', $request->user(), $place, null, ['offer_id' => $offer->id]);

        return response()->json(['data' => $offer->present()]);
    }

    public function destroy(Request $request, Place $place, PlaceOffer $offer, PlaceEditService $edits, AuditLogger $audit): JsonResponse
    {
        $this->guard($request, $place, $edits);
        abort_if($edits->roleOnPlace($request->user(), $place) === 'editor', 403, 'Editors cannot delete.');
        abort_unless($offer->place_id === $place->id, 404);
        $offer->delete();
        $audit->record('offer.removed', $request->user(), $place, null, ['offer_id' => $offer->id]);

        return response()->json(null, 204);
    }

    private function guard(Request $request, Place $place, PlaceEditService $edits): void
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');
        if (! app(GoldFeatures::class)->placeHas($place, 'offers')) {
            throw ValidationException::withMessages(['offers' => 'Offers are a gold feature and are not available for this place.']);
        }
    }

    /** @return array<string, mixed> */
    private function data(Request $request, bool $partial = false): array
    {
        $s = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title' => [$s, 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'starts_on' => ['sometimes', 'nullable', 'date'],
            'ends_on' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_on'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
