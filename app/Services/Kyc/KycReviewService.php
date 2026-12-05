<?php

namespace App\Services\Kyc;

use App\Enums\CallbackResult;
use App\Enums\FileAccessAction;
use App\Enums\KycReasonCode;
use App\Enums\KycStatus;
use App\Enums\KycTier;
use App\Enums\ReviewDecisionType;
use App\Models\FileAccessLog;
use App\Models\KycFile;
use App\Models\KycSubmission;
use App\Models\Place;
use App\Models\ReviewDecision;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IdentifierHasher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/** Reviewer side of KYC: queue data, duplicate alerts, signed image links with an access log, and the decision with its checklist. */
final class KycReviewService
{
    /** Checklist keys (PRD section 9). Stored in review_decisions.checklist exactly like this. */
    public const REVIEWER_ITEMS = ['face_matches', 'id_valid', 'no_tampering', 'names_match', 'place_matches'];

    public function __construct(
        private readonly KycFileStore $store,
        private readonly IdentifierHasher $hasher,
        private readonly BadgeService $badge,
        private readonly GoldCriteria $gold,
        private readonly AuditLogger $audit,
        private readonly SiteOwnershipChecker $sites,
    ) {}

    /** Review queue row. Oldest first is the caller's job. No hashes, no names, no files. */
    public function queueRow(KycSubmission $s): array
    {
        $dup = $this->duplicates($s);
        $minutes = (int) now()->diffInMinutes($s->sla_due_at, false);

        return [
            'type' => 'kyc', 'id' => $s->id, 'created_at' => $s->submitted_at, 'tier' => $s->tier_requested->value,
            'place_id' => $s->place_id, 'place_name' => $s->place->name, 'place_verified' => $s->place->hasBadge(), 'place_badge' => $s->place->badgeLevel(), 'display_name' => $s->account->display_name,
            'sla_due_at' => $s->sla_due_at, 'sla_minutes_left' => $minutes,
            'sla_state' => $minutes < 0 ? 'breached' : ($minutes <= config('dalil.kyc.sla_due_soon_hours') * 60 ? 'due_soon' : 'ok'),
            'duplicate_alert' => $dup !== [], 'duplicate_blocks_approval' => collect($dup)->contains(fn ($d) => $d['blocks']),
        ];
    }

    /**
     * Other live submissions that use the same ID or register number (compared by hash). The same person on two of their
     * own places is shown but does not block. A different business account on the same ID or register number does.
     *
     * @return list<array{match:string,place_id:int,place_name:string,status:string,same_account:bool,blocks:bool}>
     */
    public function duplicates(KycSubmission $s): array
    {
        if ($s->owner_id_hash === null) {
            return [];
        }
        $rows = KycSubmission::query()->where('kyc_submissions.id', '!=', $s->id)
            ->whereIn('kyc_submissions.status', ['under_review', 'needs_more', 'verified'])
            ->where(function ($q) use ($s) {
                $q->where('kyc_submissions.owner_id_hash', $s->owner_id_hash);
                if ($s->register_no_hash) {
                    $q->orWhere('kyc_submissions.register_no_hash', $s->register_no_hash);
                }
            })
            ->join('places', 'places.id', '=', 'kyc_submissions.place_id')
            ->get(['kyc_submissions.id', 'kyc_submissions.business_account_id', 'kyc_submissions.owner_id_hash', 'kyc_submissions.register_no_hash',
                'kyc_submissions.status', 'places.id as pid', 'places.name as pname']);

        $out = [];
        foreach ($rows as $r) {
            $same = (int) $r->business_account_id === (int) $s->business_account_id;
            $match = $r->owner_id_hash === $s->owner_id_hash ? 'owner_id' : 'register_no';
            $out[] = ['match' => $match, 'place_id' => (int) $r->pid, 'place_name' => $r->pname, 'status' => $r->status,
                'same_account' => $same, 'blocks' => ! $same];
        }

        return $out;
    }

    /** Reused photo: the same image bytes (by SHA-256) in another account's submission. An alert only, item 3 of the checklist decides. */
    public function reusedImages(KycSubmission $s): int
    {
        $shas = $s->files()->pluck('sha256');

        return $shas->isEmpty() ? 0 : KycFile::query()->join('kyc_submissions', 'kyc_submissions.id', '=', 'kyc_files.submission_id')
            ->whereIn('kyc_files.sha256', $shas)->where('kyc_submissions.business_account_id', '!=', $s->business_account_id)->count();
    }

    /** Detail for the reviewer. Image links are short-lived, signed, and bound to this reviewer and this login session. */
    public function detail(KycSubmission $s, User $reviewer): array
    {
        $tokenId = $reviewer->currentAccessToken()?->id ?? 0;
        $files = $s->files->map(fn (KycFile $f) => [
            'id' => $f->id, 'kind' => $f->kind->value, 'deleted' => $f->deleted_at !== null,
            'url' => $f->deleted_at ? null : URL::temporarySignedRoute('kyc.file', now()->addMinutes(config('dalil.kyc.url_ttl_minutes')),
                ['file' => $f->id, 'u' => $reviewer->id, 't' => $tokenId]),
        ])->values()->all();

        return [
            'id' => $s->id, 'status' => $s->status->value, 'tier' => $s->tier_requested->value,
            'place' => ['id' => $s->place->id, 'name' => $s->place->name, 'phone' => $s->place->phone, 'address_text' => $s->place->address_text],
            'owner_name_on_id' => $s->owner_name_on_id, 'business_name_on_register' => $s->business_name_on_register,
            'consent_version' => $s->consent_version, 'consent_at' => $s->consent_at,
            'submitted_at' => $s->submitted_at, 'sla_due_at' => $s->sla_due_at,
            'capture_meta' => $s->capture_meta,
            'duplicates' => $this->duplicates($s), 'reused_images' => $this->reusedImages($s),
            'required_checklist' => ['face_matches', 'id_valid', 'no_tampering']
                + (in_array($s->tier_requested, [KycTier::Verified, KycTier::Gold], true) ? [3 => 'names_match', 4 => 'place_matches'] : []),
            'gold' => $s->tier_requested === KycTier::Gold ? [
                'criteria' => $this->gold->automatic($s->place, $s),
                'reviewer_items' => GoldCriteria::reviewerItems(),
                'site' => [
                    'website' => $s->place->website,
                    'token' => $s->site_token,
                    'dns_value' => $s->site_token ? SiteOwnershipChecker::dnsValue($s->site_token) : null,
                    'checked_at' => $s->site_checked_at, 'ok' => $s->site_check_ok,
                    'method' => $s->site_check_method, 'error' => $s->site_check_error,
                ],
            ] : null,
            'files' => $files,
        ];
    }

    /**
     * Gold criterion 6, run on demand by the reviewer: does the listed website carry this request's code, in a DNS TXT
     * record or on the page itself? The result is stored on the submission and audited. Nothing else changes: a pass
     * does not approve anything, the reviewer still decides.
     *
     * @return array{ok: bool, method: ?string, error: ?string, token: string, checked_at: string}
     */
    public function checkSite(KycSubmission $s, User $reviewer): array
    {
        abort_unless($s->tier_requested === KycTier::Gold, 422, 'Site ownership applies to gold requests only.');
        abort_if(blank($s->place->website), 422, 'The place lists no website or social page, so there is nothing to prove.');
        abort_unless(in_array($s->status, [KycStatus::UnderReview, KycStatus::NeedsMore], true), 409, 'This request is closed, so it cannot be checked.');

        $token = $s->site_token ?: KycSubmissionService::newSiteToken();
        $result = $this->sites->check($s->place->website, $token);

        $s->update([
            'site_token' => $token, 'site_checked_at' => now(), 'site_check_ok' => $result['ok'],
            'site_check_method' => $result['method'], 'site_check_error' => $result['error'],
        ]);
        $this->audit->record('kyc.site_check', $reviewer, $s->place, null, [
            'submission_id' => $s->id, 'ok' => $result['ok'], 'method' => $result['method'],
        ]);

        return $result + ['token' => $token, 'checked_at' => now()->format('c')];
    }

    /** Logs the opening first. If the log row cannot be written, no bytes leave. */
    public function openFile(KycFile $file, User $reviewer, ?string $ip, FileAccessAction $action = FileAccessAction::View): array
    {
        abort_if($file->deleted_at !== null, 410, 'This image was deleted after the retention period.');
        FileAccessLog::create(['file_id' => $file->id, 'reviewer_id' => $reviewer->id, 'action' => $action, 'ip' => $ip, 'at' => now()]);

        $mime = $file->submission->capture_meta[$file->kind->value]['mime'] ?? 'application/octet-stream';

        return [$this->store->get($file->storage_key), $mime];
    }

    /**
     * @param  array<string, bool|null>  $checklist  reviewer answers for REVIEWER_ITEMS
     */
    public function decide(KycSubmission $s, User $reviewer, ReviewDecisionType $decision, ?KycReasonCode $reason, array $checklist,
        CallbackResult $callback, ?string $observedIdNumber, ?string $premisesValidUntil = null): KycSubmission
    {
        return DB::transaction(function () use ($s, $reviewer, $decision, $reason, $checklist, $callback, $observedIdNumber, $premisesValidUntil) {
            $s = KycSubmission::lockForUpdate()->findOrFail($s->id);
            $place = Place::lockForUpdate()->findOrFail($s->place_id);
            $ownerUserId = $s->account->user_id;

            abort_if($ownerUserId === $reviewer->id, 403, 'You cannot review your own request.');
            abort_unless($s->status === KycStatus::UnderReview, 409, 'This request is not waiting for review.');
            abort_if($decision !== ReviewDecisionType::Approved && $reason === null, 422, 'A reason code is required.');

            $verifiedTier = $s->tier_requested === KycTier::Verified;
            $files = $s->files()->whereNull('deleted_at')->get();
            $have = $files->pluck('kind')->map(fn ($k) => $k->value)->all();
            $complete = array_diff(array_map(fn ($k) => $k->value, KycSubmissionService::requiredKinds($s->tier_requested)), $have) === [];
            $dups = $this->duplicates($s);

            // Items filled in by the system, not the reviewer.
            $auto = [
                'files_complete' => $complete,
                'no_duplicate' => ! collect($dups)->contains(fn ($d) => $d['blocks']),
                'callback_confirmed' => match ($callback) {
                    CallbackResult::ReachedConfirmed => true, CallbackResult::NotDone => null, default => false
                },
                'id_number_matches_photo' => $observedIdNumber === null ? null
                    : hash_equals((string) $s->owner_id_hash, $this->hasher->hash($observedIdNumber, 'owner_id')),
            ];
            $observedIdNumber = null; // raw number: compared, then dropped

            if ($decision === ReviewDecisionType::Approved) {
                $this->assertApprovable($s, $reviewer, $checklist, $auto, $verifiedTier, $files);
            }

            $goldItems = $s->tier_requested === KycTier::Gold ? GoldCriteria::REVIEWER_ITEMS : [];
            $record = array_merge(array_fill_keys(self::REVIEWER_ITEMS, null), array_intersect_key($checklist, array_flip(self::REVIEWER_ITEMS)),
                array_fill_keys($goldItems, null), array_intersect_key($checklist, array_flip($goldItems)), $auto);
            ReviewDecision::create([
                'submission_id' => $s->id, 'reviewer_id' => $reviewer->id, 'decision' => $decision, 'reason_code' => $reason?->value,
                'checklist' => $record, 'callback_result' => $callback, 'callback_at' => $callback === CallbackResult::NotDone ? null : now(),
                'decided_at' => now(),
            ]);

            $now = now();
            $changes = ['decided_at' => $now, 'reason_code' => $reason?->value];
            if ($decision === ReviewDecisionType::Approved) {
                $until = $now->copy()->addDays(config('dalil.kyc.validity_days'));
                $changes += ['status' => KycStatus::Verified, 'valid_until' => $until, 'files_delete_after' => $now->copy()->addDays(config('dalil.kyc.retention_days'))];
                // A renewal replaces the earlier approval for this place.
                KycSubmission::where('place_id', $s->place_id)->where('id', '!=', $s->id)->where('status', 'verified')
                    ->update(['status' => KycStatus::Expired->value, 'valid_until' => $now]);
                if ($verifiedTier || $s->tier_requested === KycTier::Gold) {
                    $this->badge->grant($place, $until);
                    DB::table('business_accounts')->where('id', $s->business_account_id)->update(['tier' => 'verified']);
                }
                if ($s->tier_requested === KycTier::Gold) {
                    // Gold ends at 12 months, at the end of the blue badge, or when the premises proof ends, whichever
                    // comes first. Premises expiry therefore needs no job: gold simply falls back to blue on that date.
                    $end = $now->copy()->addMonthsNoOverflow((int) config('dalil.gold.validity_months', 12));
                    if ($premisesValidUntil !== null) {
                        $premisesEnd = Carbon::parse($premisesValidUntil)->endOfDay();
                        $end = $premisesEnd->lt($end) ? $premisesEnd : $end;
                    }
                    $this->badge->grantGold($place->fresh(), $end);
                }
            } elseif ($decision === ReviewDecisionType::Rejected) {
                $changes += ['status' => KycStatus::Rejected, 'files_delete_after' => $now->copy()->addDays(config('dalil.kyc.retention_days'))];
            } else {
                // Owner may add or replace captures. If they never come back the images still go.
                $changes += ['status' => KycStatus::NeedsMore, 'files_delete_after' => $now->copy()->addDays(config('dalil.kyc.retention_days'))];
            }
            $s->update($changes);

            $this->audit->record('kyc.'.$decision->value, $reviewer, $s, null, ['submission_id' => $s->id, 'place_id' => $s->place_id,
                'reason' => $reason?->value, 'callback' => $callback->value]);

            return $s;
        });
    }

    /** Reviewer removes a verification that was granted (PRD section 13: removal by reviewer decision). */
    public function revoke(KycSubmission $s, User $reviewer, KycReasonCode $reason): KycSubmission
    {
        return DB::transaction(function () use ($s, $reviewer, $reason) {
            $s = KycSubmission::lockForUpdate()->findOrFail($s->id);
            abort_unless($s->status === KycStatus::Verified, 409, 'Only a verified request can be revoked.');
            abort_if($s->account->user_id === $reviewer->id, 403, 'You cannot review your own request.');
            $place = Place::lockForUpdate()->findOrFail($s->place_id);

            ReviewDecision::create(['submission_id' => $s->id, 'reviewer_id' => $reviewer->id, 'decision' => ReviewDecisionType::Rejected,
                'reason_code' => $reason->value, 'checklist' => ['revoked' => true], 'callback_result' => CallbackResult::NotDone, 'decided_at' => now()]);
            $s->update(['status' => KycStatus::Rejected, 'reason_code' => $reason->value, 'valid_until' => now()]);
            if ($place->badge_tier === 'gold') {
                $this->badge->endGold($place, 'reviewer_'.$reason->value, $reviewer);
            }
            $this->badge->revoke($place, $reason->value, $reviewer);
            $this->audit->record('kyc.revoked', $reviewer, $s, null, ['submission_id' => $s->id, 'reason' => $reason->value]);

            return $s;
        });
    }

    /**
     * Items 1 to 3 and 7 always block approval (PRD section 9). The verified tier also needs names and place data to match
     * and a confirmed callback. Nothing is approved on a reviewer's say-so alone: they must have opened every image.
     */
    private function assertApprovable(KycSubmission $s, User $reviewer, array $checklist, array $auto, bool $verifiedTier, $files): void
    {
        $fail = fn (string $m) => abort(422, $m);

        foreach (['face_matches', 'id_valid', 'no_tampering'] as $item) {
            if (($checklist[$item] ?? null) !== true) {
                $fail("Checklist item '{$item}' must be answered yes to approve.");
            }
        }
        if ($auto['no_duplicate'] !== true) {
            $fail('The same ID or register number is used by another business account. Approval is blocked until that is resolved.');
        }
        if ($auto['files_complete'] !== true) {
            $fail('The captures are incomplete.');
        }
        if ($auto['id_number_matches_photo'] !== true) {
            $fail('Enter the ID number you read from the photo. It must match what the owner submitted.');
        }
        if ($s->tier_requested === KycTier::Gold) {
            $missed = $this->gold->unmet($s->place, $checklist, $s);
            if ($missed !== []) {
                $fail('Gold criteria not met: '.implode(', ', $missed).'.');
            }
        }
        if ($verifiedTier || $s->tier_requested === KycTier::Gold) {
            foreach (['names_match', 'place_matches'] as $item) {
                if (($checklist[$item] ?? null) !== true) {
                    $fail("Checklist item '{$item}' must be answered yes to approve the verified tier.");
                }
            }
            if ($auto['callback_confirmed'] !== true) {
                $fail('A confirmation call to the published number must be recorded as reached_confirmed.');
            }
        }

        // Every image, as it is now: an image replaced after the reviewer looked at it has to be opened again.
        foreach ($files as $f) {
            $seen = FileAccessLog::where('reviewer_id', $reviewer->id)->where('file_id', $f->id)->where('at', '>=', $f->created_at)->exists();
            if (! $seen) {
                $fail('You must open every image before approving.');
            }
        }
    }
}
