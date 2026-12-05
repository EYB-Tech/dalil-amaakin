<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\CallbackResult;
use App\Enums\ModerationStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\BusinessAccount;
use App\Models\Claim;
use App\Models\KycSubmission;
use App\Models\Photo;
use App\Models\PlaceEdit;
use App\Models\Report;
use App\Models\Review;
use App\Services\AuditLogger;
use App\Services\ClaimService;
use App\Services\GoldFeatures;
use App\Services\Kyc\BadgeService;
use App\Services\Kyc\KycReviewService;
use App\Services\PlaceEditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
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

        // Reviews and reports sit in the same queue (PRD section 16). Gold feature "review_priority": a gold place's
        // review or report is handled first. The switch is read once and never touches anything but the order.
        $priorityOn = app(GoldFeatures::class)->switchedOn('review_priority');
        $reviews = Review::where('reviews.status', ModerationStatus::Pending->value)
            ->join('places', 'places.id', '=', 'reviews.place_id')->join('users', 'users.id', '=', 'reviews.user_id')
            ->select('reviews.id', 'reviews.created_at', 'reviews.rating', 'reviews.body', 'users.name as author', 'places.id as place_id', 'places.name as place_name', 'places.verified_until', 'places.badge_suspended_at', 'places.badge_tier', 'places.gold_until')
            ->get()->map(fn ($r) => self::withPriority(['type' => 'review'] + self::withBadge($r->toArray()), $priorityOn));
        $photos = Photo::where('photos.status', ModerationStatus::Pending->value)
            ->join('places', 'places.id', '=', 'photos.place_id')
            ->select('photos.id', 'photos.created_at', 'photos.source', 'photos.storage_key', 'places.id as place_id', 'places.name as place_name', 'places.verified_until', 'places.badge_suspended_at', 'places.badge_tier')
            ->get()->map(fn ($r) => ['type' => 'photo'] + self::withBadge($r->toArray()));
        $reports = Report::where('reports.status', 'open')
            ->join('places', 'places.id', '=', 'reports.place_id')->leftJoin('reviews', 'reviews.id', '=', 'reports.review_id')
            ->select('reports.id', 'reports.created_at', 'reports.reason', 'reports.review_id', 'reviews.rating as review_rating', 'reviews.body as review_body', 'places.id as place_id', 'places.name as place_name', 'places.verified_until', 'places.badge_suspended_at', 'places.badge_tier', 'places.gold_until', 'reports.sla_due_at')
            ->get()->map(fn ($r) => self::withPriority(['type' => 'report'] + self::withBadge($r->toArray())
                + ['sla_overdue' => ! empty($r->sla_due_at) && strtotime($r->sla_due_at.' UTC') < time()], $priorityOn));

        // Gold rows first, then everything else, each group oldest first.
        $rows = $claims->concat($edits)->concat($kycRows)->concat($reviews)->concat($photos)->concat($reports)
            ->map(fn ($r) => $r + ['priority' => false])
            ->sortBy([['priority', 'desc'], ['created_at', 'asc']])->values()->all();

        return response()->json(['data' => $rows]);
    }

    /** Gold feature "review_priority": is this row from a place that shows the gold badge now? */
    private static function withPriority(array $row, bool $switchOn): array
    {
        $gold = $switchOn && ($row['place_badge'] ?? null) === 'gold'
            && ! empty($row['gold_until']) && strtotime($row['gold_until'].' UTC') > time();
        unset($row['gold_until']);

        return $row + ['priority' => $gold];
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

    /** Approve (publish) or reject a review. Rejecting needs a reason. */
    public function review(Request $request, Review $review, AuditLogger $audit): JsonResponse
    {
        $v = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'reason' => ['nullable', 'string', 'max:1000']]);
        abort_if($v['decision'] === 'reject' && blank($v['reason'] ?? null), 422, 'A reason is required.');

        $ownerUser = BusinessAccount::whereKey($review->place->claimed_business_account_id)->value('user_id');
        abort_if($ownerUser !== null && $ownerUser === $request->user()->id, 403, 'You cannot review content on a place you own.');

        $before = ['status' => $review->status->value];
        $status = $v['decision'] === 'approve' ? ModerationStatus::Published : ModerationStatus::Rejected;
        $review->update(['status' => $status]);
        $audit->record('review.moderated', $request->user(), $review, $before, ['status' => $status->value, 'reason' => $v['reason'] ?? null]);

        return response()->json(['id' => $review->id, 'status' => $review->status->value]);
    }

    /** An actioned report on a review removes the review; a dismissed one keeps it. */
    public function reportDecision(Request $request, Report $report, AuditLogger $audit, BadgeService $badge): JsonResponse
    {
        $v = $request->validate(['decision' => ['required', Rule::in(['actioned', 'dismissed'])], 'reason' => ['nullable', 'string', 'max:1000']]);

        $ownerUser = BusinessAccount::whereKey($report->place->claimed_business_account_id)->value('user_id');
        abort_if($ownerUser !== null && $ownerUser === $request->user()->id, 403, 'You cannot review content on a place you own.');

        $before = ['status' => $report->status->value];
        $report->update(['status' => $v['decision']]);
        if ($v['decision'] === 'actioned' && $report->review_id !== null) {
            Review::whereKey($report->review_id)->update(['status' => ModerationStatus::Removed]);
        }
        $audit->record('report.decided', $request->user(), $report, $before, ['status' => $v['decision'], 'reason' => $v['reason'] ?? null]);
        // Gold drop rule, its own switch: an upheld report ends gold. Blue keeps its own dates.
        if ($v['decision'] === 'actioned' && config('dalil.gold.rules.report_ends_gold')) {
            $badge->endGold($report->place, 'upheld_report', $request->user());
        }

        return response()->json(['id' => $report->id, 'status' => $report->status->value]);
    }

    /** Approve (publish) or reject a photo. Rejecting deletes the file and needs a reason. */
    public function photo(Request $request, Photo $photo, AuditLogger $audit): JsonResponse
    {
        $v = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'reason' => ['nullable', 'string', 'max:1000']]);
        abort_if($v['decision'] === 'reject' && blank($v['reason'] ?? null), 422, 'A reason is required.');

        $ownerUser = BusinessAccount::whereKey($photo->place->claimed_business_account_id)->value('user_id');
        abort_if($ownerUser !== null && $ownerUser === $request->user()->id, 403, 'You cannot review content on a place you own.');

        $before = ['status' => $photo->status->value];
        $status = $v['decision'] === 'approve' ? ModerationStatus::Published : ModerationStatus::Rejected;
        $photo->update(['status' => $status]);
        if ($status === ModerationStatus::Rejected && $photo->storage_key) {
            Storage::disk('public')->delete($photo->storage_key);
        }
        $audit->record('photo.moderated', $request->user(), $photo, $before, ['status' => $status->value, 'reason' => $v['reason'] ?? null]);

        return response()->json(['id' => $photo->id, 'status' => $photo->status->value]);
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
