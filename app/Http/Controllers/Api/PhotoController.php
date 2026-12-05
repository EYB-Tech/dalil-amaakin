<?php

namespace App\Http\Controllers\Api;

use App\Enums\ModerationStatus;
use App\Enums\PhotoSource;
use App\Enums\PlaceStatus;
use App\Http\Controllers\Controller;
use App\Models\BusinessAccount;
use App\Models\Photo;
use App\Models\Place;
use App\Services\AuditLogger;
use App\Services\GoldFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PhotoController extends Controller
{
    /**
     * A signed-in user uploads a photo. Owner photos need no consent; visitor photos need an explicit
     * consent (PRD section 16). Every photo waits in the manual review queue.
     */
    public function store(Request $request, Place $place, AuditLogger $audit): JsonResponse
    {
        abort_unless($place->status === PlaceStatus::Published, 404);
        $user = $request->user();
        $owner = $place->claimed_business_account_id ? BusinessAccount::whereKey($place->claimed_business_account_id)->value('user_id') : null;
        $isOwner = $owner !== null && $owner === $user->id;

        $v = $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'consent' => [$isOwner ? 'nullable' : 'accepted'],
        ]);

        if ($isOwner) {
            // Owner photos that are waiting or published count. Free places keep a small set; gold raises the cap (switchable).
            $cap = app(GoldFeatures::class)->placeHas($place, 'photos_extra') ? (int) config('dalil.gold.limits.photos_gold_max') : (int) config('dalil.gold.limits.photos_free_max');
            $used = Photo::where('place_id', $place->id)->where('source', PhotoSource::Owner->value)->whereIn('status', [ModerationStatus::Pending->value, ModerationStatus::Published->value])->count();
            if ($used >= $cap) {
                throw ValidationException::withMessages(['photo' => 'This place reached its photo limit of '.$cap.'.']);
            }
        }

        $key = $request->file('photo')->store("photos/{$place->id}", 'public');
        $photo = Photo::create([
            'place_id' => $place->id, 'uploader_id' => $user->id, 'source' => $isOwner ? PhotoSource::Owner : PhotoSource::Visitor,
            'status' => ModerationStatus::Pending, 'storage_key' => $key, 'consent_at' => $isOwner ? null : now(),
        ]);
        $audit->record('photo.uploaded', $user, $photo, null, ['place_id' => $place->id, 'source' => $isOwner ? 'owner' : 'visitor']);

        return response()->json(['id' => $photo->id, 'status' => $photo->status->value], 201);
    }
}
