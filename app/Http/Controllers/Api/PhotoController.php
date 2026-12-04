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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        $key = $request->file('photo')->store("photos/{$place->id}", 'public');
        $photo = Photo::create([
            'place_id' => $place->id, 'uploader_id' => $user->id, 'source' => $isOwner ? PhotoSource::Owner : PhotoSource::Visitor,
            'status' => ModerationStatus::Pending, 'storage_key' => $key, 'consent_at' => $isOwner ? null : now(),
        ]);
        $audit->record('photo.uploaded', $user, $photo, null, ['place_id' => $place->id, 'source' => $isOwner ? 'owner' : 'visitor']);

        return response()->json(['id' => $photo->id, 'status' => $photo->status->value], 201);
    }
}
