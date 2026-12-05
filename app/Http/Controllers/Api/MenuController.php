<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlaceStatus;
use App\Http\Controllers\Controller;
use App\Models\Place;
use App\Models\PlaceMenuItem;
use App\Services\AuditLogger;
use App\Services\GoldFeatures;
use App\Services\PlaceEditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Gold feature "menu". Writes need the owner, a gold place and the switch on. Data is kept, only hidden, when either goes off. */
class MenuController extends Controller
{
    public const MAX_ITEMS = 100;

    public function index(Place $place): JsonResponse
    {
        abort_unless($place->status === PlaceStatus::Published, 404);
        $on = app(GoldFeatures::class)->placeHas($place, 'menu');
        $items = $on ? PlaceMenuItem::where('place_id', $place->id)->where('is_available', true)->orderBy('sort')->orderBy('id')->get() : collect();

        return response()->json(['data' => $items->map->present()->values()]);
    }

    public function mine(Request $request, Place $place, PlaceEditService $edits): JsonResponse
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');

        return response()->json([
            'enabled' => app(GoldFeatures::class)->placeHas($place, 'menu'),
            'data' => PlaceMenuItem::where('place_id', $place->id)->orderBy('sort')->orderBy('id')->get()->map->present()->values(),
        ]);
    }

    public function store(Request $request, Place $place, PlaceEditService $edits, AuditLogger $audit): JsonResponse
    {
        $this->guard($request, $place, $edits);
        if (PlaceMenuItem::where('place_id', $place->id)->count() >= self::MAX_ITEMS) {
            throw ValidationException::withMessages(['name' => 'The menu is full.']);
        }
        $item = PlaceMenuItem::create($this->data($request) + ['place_id' => $place->id]);
        $audit->record('menu.item_added', $request->user(), $place, null, ['item_id' => $item->id]);

        return response()->json(['data' => $item->present()], 201);
    }

    public function update(Request $request, Place $place, PlaceMenuItem $item, PlaceEditService $edits, AuditLogger $audit): JsonResponse
    {
        $this->guard($request, $place, $edits);
        abort_unless($item->place_id === $place->id, 404);
        $item->update($this->data($request, true));
        $audit->record('menu.item_changed', $request->user(), $place, null, ['item_id' => $item->id]);

        return response()->json(['data' => $item->present()]);
    }

    public function destroy(Request $request, Place $place, PlaceMenuItem $item, PlaceEditService $edits, AuditLogger $audit): JsonResponse
    {
        $this->guard($request, $place, $edits);
        abort_if($edits->roleOnPlace($request->user(), $place) === 'editor', 403, 'Editors cannot delete.');
        abort_unless($item->place_id === $place->id, 404);
        $item->delete();
        $audit->record('menu.item_removed', $request->user(), $place, null, ['item_id' => $item->id]);

        return response()->json(null, 204);
    }

    private function guard(Request $request, Place $place, PlaceEditService $edits): void
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');
        if (! app(GoldFeatures::class)->placeHas($place, 'menu')) {
            throw ValidationException::withMessages(['menu' => 'The menu is a gold feature and is not available for this place.']);
        }
    }

    /** @return array<string, mixed> */
    private function data(Request $request, bool $partial = false): array
    {
        $s = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$s, 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:300'],
            'price_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65000'],
            'is_available' => ['sometimes', 'boolean'],
        ]);
    }
}
