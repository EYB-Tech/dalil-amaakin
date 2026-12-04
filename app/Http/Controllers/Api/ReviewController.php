<?php

namespace App\Http\Controllers\Api;

use App\Enums\ModerationStatus;
use App\Enums\PlaceStatus;
use App\Http\Controllers\Controller;
use App\Models\BusinessAccount;
use App\Models\Place;
use App\Models\Report;
use App\Models\Review;
use App\Services\AuditLogger;
use App\Services\PlaceEditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /** A registered user posts one review per place. New reviews wait in the manual queue (PRD section 16). */
    public function store(Request $request, Place $place, AuditLogger $audit): JsonResponse
    {
        abort_unless($place->status === PlaceStatus::Published, 404);
        $user = $request->user();
        $owner = $place->claimed_business_account_id ? BusinessAccount::whereKey($place->claimed_business_account_id)->value('user_id') : null;
        abort_if($owner !== null && $owner === $user->id, 403, 'You cannot review your own place.');

        $v = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'body' => ['nullable', 'string', 'max:1000']]);
        $body = trim((string) ($v['body'] ?? ''));

        // Spam filter: links and a configurable word list reject before the queue (PRD section 16).
        abort_if($body !== '' && preg_match('/https?:\/\/|www\./i', $body) === 1, 422, 'Links are not allowed in reviews.');
        $words = array_filter((array) config('dalil.review.spam_words', []));
        abort_if($body !== '' && $words !== [] && preg_match('/'.implode('|', array_map(fn ($w) => preg_quote($w, '/'), $words)).'/iu', $body) === 1, 422, 'The review contains blocked words.');

        abort_if(Review::where('place_id', $place->id)->where('user_id', $user->id)->exists(), 422, 'You already reviewed this place.');

        $review = Review::create(['place_id' => $place->id, 'user_id' => $user->id, 'rating' => (int) $v['rating'], 'body' => $body !== '' ? $body : null, 'status' => ModerationStatus::Pending]);
        $audit->record('review.created', $user, $review, null, ['place_id' => $place->id, 'rating' => (int) $v['rating']]);

        return response()->json(['id' => $review->id, 'status' => $review->status->value], 201);
    }

    /** The signed-in user's own review of the place, whatever its status. */
    public function mine(Request $request, Place $place): JsonResponse
    {
        $r = Review::with('user')->where('place_id', $place->id)->where('user_id', $request->user()->id)->latest('id')->first();

        return response()->json(['review' => $r ? self::present($r) : null]);
    }

    /** The owner sees every review of the place (any status) so they can reply or report. */
    public function index(Request $request, Place $place, PlaceEditService $edits): JsonResponse
    {
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');

        return response()->json(['data' => Review::with('user')->where('place_id', $place->id)->latest()->get()->map(fn ($r) => self::present($r))->all()]);
    }

    /** The owner may reply (and edit the reply) but never delete a review. */
    public function reply(Request $request, Place $place, Review $review, PlaceEditService $edits, AuditLogger $audit): JsonResponse
    {
        abort_unless($review->place_id === $place->id, 404);
        abort_unless($edits->ownsPlace($request->user(), $place), 403, 'You do not own this place.');

        $v = $request->validate(['reply' => ['required', 'string', 'max:1000']]);
        $before = ['owner_reply' => $review->owner_reply];
        $review->update(['owner_reply' => $v['reply'], 'owner_reply_at' => now()]);
        $audit->record('review.replied', $request->user(), $review, $before, ['owner_reply' => $v['reply']]);

        return response()->json(['id' => $review->id, 'owner_reply' => $review->owner_reply]);
    }

    /** Anyone (even a visitor) may report a review. Reports land in the same queue as reviews. */
    public function report(Request $request, Review $review, AuditLogger $audit): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $report = Report::create(['place_id' => $review->place_id, 'review_id' => $review->id, 'reporter_id' => $request->user('sanctum')?->id, 'reason' => $v['reason']]);
        $audit->record('review.reported', $request->user('sanctum'), $review, null, ['reason' => $v['reason']]);

        return response()->json(['id' => $report->id, 'status' => $report->refresh()->status->value], 201);
    }

    /** @return array<string, mixed> */
    private static function present(Review $r): array
    {
        return ['id' => $r->id, 'rating' => $r->rating, 'body' => $r->body, 'status' => $r->status->value,
            'author' => $r->user?->name, 'owner_reply' => $r->owner_reply, 'owner_reply_at' => $r->owner_reply_at?->toDateTimeString(),
            'created_at' => $r->created_at->toDateString()];
    }
}
