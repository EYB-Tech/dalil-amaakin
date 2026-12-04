<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\CallbackResult;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\BusinessAccount;
use App\Models\Claim;
use App\Models\KycSubmission;
use App\Models\PlaceEdit;
use App\Services\ClaimService;
use App\Services\Kyc\KycReviewService;
use App\Services\PlaceEditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReviewQueueController extends Controller
{
    /** Oldest first. Claims and edits in one list. */
    public function index(Request $request, KycReviewService $kyc): JsonResponse
    {
        $claims = Claim::with([])->where('claims.status', 'pending')
            ->join('places', 'places.id', '=', 'claims.place_id')->join('business_accounts', 'business_accounts.id', '=', 'claims.business_account_id')
            ->select('claims.id', 'claims.created_at', 'claims.evidence_note', 'places.id as place_id', 'places.name as place_name', 'places.phone as place_phone', 'places.verified_until', 'places.badge_suspended_at', 'places.badge_tier', 'business_accounts.display_name')
            ->get()->map(fn ($c) => ['type' => 'claim'] + self::withBadge($c->toArray()));
        $edits = PlaceEdit::where('place_edits.status', 'pending')->join('places', 'places.id', '=', 'place_edits.place_id')
            ->select('place_edits.id', 'place_edits.created_at', 'place_edits.field', 'place_edits.old_value', 'place_edits.new_value', 'places.id as place_id', 'places.name as place_name', 'places.verified_until', 'places.badge_suspended_at', 'places.badge_tier')
            ->get()->map(fn ($e) => ['type' => 'edit'] + self::withBadge($e->toArray()));

        // Identity submissions are shown to reviewers only (the admin role does not handle identity documents).
        $kycRows = $request->user()->role === UserRole::Reviewer
            ? KycSubmission::with(['place', 'account'])->where('status', 'under_review')->orderBy('submitted_at')->get()->map(fn ($s) => $kyc->queueRow($s))
            : collect();

        return response()->json(['data' => $claims->concat($edits)->concat($kycRows)->sortBy('created_at')->values()->all()]);
    }

    /** Does the place show the verified badge right now? Replaces the raw columns so they never leave the server. */
    private static function withBadge(array $row): array
    {
        $badge = ! empty($row['verified_until']) && strtotime($row['verified_until'].' UTC') > time() && empty($row['badge_suspended_at']);
        $tier = $badge ? ($row['badge_tier'] ?? 'verified') : null;
        unset($row['verified_until'], $row['badge_suspended_at'], $row['badge_tier']);

        return $row + ['place_verified' => $badge, 'place_badge' => $tier];
    }

    public function claim(Request $request, Claim $claim, ClaimService $svc): JsonResponse
    {
        $v = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject', 'revoke'])],
            'callback_result' => ['required', Rule::in(CallbackResult::values())], 'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        abort_if(in_array($v['decision'], ['reject', 'revoke'], true) && blank($v['reason'] ?? null), 422, 'A reason is required.');

        $c = $svc->decide($claim, $request->user(), $v['decision'], CallbackResult::from($v['callback_result']), $v['reason'] ?? null);

        return response()->json(['id' => $c->id, 'status' => $c->status->value]);
    }

    public function edit(Request $request, PlaceEdit $edit, PlaceEditService $svc): JsonResponse
    {
        $v = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'reason' => ['nullable', 'string', 'max:1000']]);
        abort_if($v['decision'] === 'reject' && blank($v['reason'] ?? null), 422, 'A reason is required.');

        $ownerUser = BusinessAccount::whereKey($edit->place->claimed_business_account_id)->value('user_id');
        abort_if($ownerUser === $request->user()->id, 403, 'You cannot review edits to a place you own.');

        $e = $svc->decide($edit, $request->user(), $v['decision'] === 'approve', $v['reason'] ?? null);

        return response()->json(['id' => $e->id, 'status' => $e->status->value]);
    }
}
