<?php

namespace App\Services\Kyc;

use App\Enums\KycFileKind;
use App\Enums\KycReasonCode;
use App\Enums\KycStatus;
use App\Enums\KycTier;
use App\Enums\PlaceStatus;
use App\Models\KycFile;
use App\Models\KycSubmission;
use App\Models\Place;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IdentifierHasher;
use App\Services\SlaSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Owner side of KYC. Images arrive as captured frames (data URLs from a canvas) and are stored encrypted.
 * Raw ID, register and tax numbers are hashed in memory and dropped: nothing here writes them anywhere.
 */
final class KycSubmissionService
{
    private const MIMES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    public function __construct(
        private readonly KycFileStore $store,
        private readonly IdentifierHasher $hasher,
        private readonly AuditLogger $audit,
    ) {}

    /** The code the owner publishes on their website for gold criterion 6. Random, not a secret, unique per request. */
    public static function newSiteToken(): string
    {
        return 'dalil'.Str::lower(Str::random(20));
    }

    /** @return list<KycFileKind> */
    public static function requiredKinds(KycTier $tier): array
    {
        $basic = [KycFileKind::IdFront, KycFileKind::IdBack, KycFileKind::Selfie];

        if ($tier === KycTier::Gold) {
            return [...$basic, KycFileKind::TaxCard, KycFileKind::CommercialRegister, KycFileKind::PremisesProof];
        }

        return $tier === KycTier::Verified ? [...$basic, KycFileKind::TaxCard, KycFileKind::CommercialRegister] : $basic;
    }

    /** @return list<KycFileKind> */
    public static function allowedKinds(KycTier $tier): array
    {
        return in_array($tier, [KycTier::Verified, KycTier::Gold], true)
            ? [...self::requiredKinds($tier), KycFileKind::BusinessOwnerId]
            : self::requiredKinds($tier);
    }

    public function start(User $user, Place $place, KycTier $tier, string $consentVersion, ?string $ip): KycSubmission
    {
        $account = $user->businessAccount;
        abort_unless($user->role->canOwnPlaces() && $account, 403, 'Only business owners can request verification.');
        abort_unless($place->claimed_business_account_id === $account->id, 403, 'Verification starts after your claim on this place is approved.');
        abort_unless($place->status === PlaceStatus::Published, 409, 'The place is not published.');

        abort_if($tier === KycTier::Gold && ! config('dalil.gold.open'), 422, 'The gold tier is not open yet.');
        $approved = config('dalil.kyc.consent_version');
        // Fail closed: no consent text approved by a lawyer yet means nothing is collected.
        abort_if(blank($approved), 503, 'Verification is not open yet: no approved consent version is configured.');
        if (! hash_equals((string) $approved, $consentVersion)) {
            throw ValidationException::withMessages(['consent_version' => 'The consent text you saw is out of date. Reload and accept the current one.']);
        }

        try {
            return DB::transaction(function () use ($account, $place, $tier, $approved, $ip, $user) {
                $s = KycSubmission::create([
                    'business_account_id' => $account->id, 'place_id' => $place->id, 'tier_requested' => $tier,
                    'status' => KycStatus::NotSubmitted, 'consent_version' => $approved, 'consent_at' => now(), 'consent_ip' => $ip,
                    'files_delete_after' => now()->addDays(config('dalil.kyc.draft_ttl_days')),
                    'hash_key_version' => config('dalil.kyc.hmac_key_version'),
                    // Gold criterion 6 needs a code the owner can publish on their site. Not a secret.
                    'site_token' => $tier === KycTier::Gold && filled($place->website) ? self::newSiteToken() : null,
                ]);
                $this->audit->record('kyc.started', $user, $place, null, ['submission_id' => $s->id, 'tier' => $tier->value, 'consent_version' => $approved]);

                return $s;
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'kyc_submissions_open_account_place')) {
                $open = KycSubmission::where('business_account_id', $account->id)->where('place_id', $place->id)
                    ->whereIn('status', ['not_submitted', 'under_review', 'needs_more'])->value('id');
                abort(409, 'You already have an open verification request for this place (id '.$open.').');
            }
            throw $e;
        }
    }

    /**
     * @param  array{width:int,height:int,bytes:int,sharpness:float|int,glare?:bool}  $client  measured on the device
     */
    public function addFile(KycSubmission $s, User $user, KycFileKind $kind, string $dataUrl, array $client, ?string $ip, ?string $userAgent): KycFile
    {
        $this->assertEditable($s);
        abort_unless(in_array($kind, self::allowedKinds($s->tier_requested), true), 422, 'This file kind is not part of the requested tier.');

        $bytes = $this->decodeDataUrl($dataUrl);
        $info = @getimagesizefromstring($bytes);
        $cfg = config('dalil.kyc');
        if ($info === false || ! isset(self::MIMES[$info[2]])) {
            $this->refuse('image', 'The capture is not a JPEG, PNG or WebP image.');
        }
        [$w, $h] = [$info[0], $info[1]];
        if (min($w, $h) < min($cfg['min_width'], $cfg['min_height']) || max($w, $h) < max($cfg['min_width'], $cfg['min_height'])) {
            $this->refuse('image', 'The image is too small. Move closer and capture again.');
        }
        // The device reports what it measured. The server re-checks what it can: dimensions and size must match.
        if ((int) $client['width'] !== $w || (int) $client['height'] !== $h || (int) $client['bytes'] !== strlen($bytes)) {
            $this->refuse('capture_meta', 'Reported image size does not match the image received.');
        }
        if (($client['glare'] ?? false) === true) {
            $this->refuse('image', 'The image has glare. Capture again away from direct light.');
        }
        if ((float) $client['sharpness'] < $cfg['min_sharpness']) {
            $this->refuse('image', 'The image is blurry. Hold still and capture again.');
        }

        $sha = hash('sha256', $bytes);
        $sameImageOtherKind = $s->files()->whereNull('deleted_at')->where('sha256', $sha)->where('kind', '!=', $kind->value)->exists();
        if ($sameImageOtherKind) {
            $this->refuse('image', 'The same image was used for two different documents.');
        }

        return DB::transaction(function () use ($s, $user, $kind, $bytes, $sha, $w, $h, $info, $client, $ip, $userAgent) {
            $s = KycSubmission::lockForUpdate()->findOrFail($s->id);
            $this->assertEditable($s);

            $old = $s->files()->where('kind', $kind->value)->first();
            $key = $this->store->put($bytes);
            if ($old) {
                $this->store->delete($old->storage_key);
                $old->update(['storage_key' => $key, 'sha256' => $sha, 'created_at' => now(), 'deleted_at' => null]);
                $file = $old;
            } else {
                $file = KycFile::create(['submission_id' => $s->id, 'kind' => $kind, 'storage_key' => $key, 'sha256' => $sha, 'encrypted' => true]);
            }

            // Capture metadata (PRD section 8): server time, device type, IP, size, sharpness. The mime is the server's own reading.
            $meta = $s->capture_meta ?? [];
            $meta[$kind->value] = [
                'server_time' => now()->toIso8601String(), 'ip' => $ip, 'user_agent' => mb_substr((string) $userAgent, 0, 255),
                'mobile' => (bool) preg_match('/Android|iPhone|iPad|Mobile/i', (string) $userAgent),
                'width' => $w, 'height' => $h, 'bytes' => strlen($bytes), 'mime' => self::MIMES[$info[2]],
                'sharpness' => round((float) $client['sharpness'], 2), 'glare' => (bool) ($client['glare'] ?? false),
            ];
            $s->update(['capture_meta' => $meta]);
            $this->audit->record('kyc.file_added', $user, $s, null, ['submission_id' => $s->id, 'kind' => $kind->value, 'replaced' => $old !== null]);

            return $file;
        });
    }

    /**
     * Hashes the identifiers, drops the raw values and moves the submission into the review queue.
     *
     * @param  array{owner_id_number:string,owner_name_on_id:string,register_no?:?string,tax_no?:?string,business_name_on_register?:?string}  $in
     */
    public function submit(KycSubmission $s, User $user, array $in): KycSubmission
    {
        $this->assertEditable($s);
        $tier = $s->tier_requested;

        $have = $s->files()->whereNull('deleted_at')->pluck('kind')->map(fn ($k) => $k->value)->all();
        $missing = array_values(array_diff(array_map(fn ($k) => $k->value, self::requiredKinds($tier)), $have));
        if ($missing !== []) {
            throw ValidationException::withMessages(['files' => 'Missing captures: '.implode(', ', $missing)]);
        }
        if ($tier === KycTier::Verified && (blank($in['register_no'] ?? null) || blank($in['tax_no'] ?? null) || blank($in['business_name_on_register'] ?? null))) {
            throw ValidationException::withMessages(['register_no' => 'Register number, tax number and the business name on the register are required for the verified tier.']);
        }

        $idHash = $this->hasher->hash($in['owner_id_number'], 'owner_id');
        $regHash = filled($in['register_no'] ?? null) ? $this->hasher->hash($in['register_no'], 'register') : null;
        $taxHash = filled($in['tax_no'] ?? null) ? $this->hasher->hash($in['tax_no'], 'tax') : null;
        unset($in['owner_id_number'], $in['register_no'], $in['tax_no']); // raw numbers end here

        try {
            return DB::transaction(function () use ($s, $user, $in, $idHash, $regHash, $taxHash) {
                $s = KycSubmission::lockForUpdate()->findOrFail($s->id);
                $this->assertEditable($s);
                $resubmission = $s->status === KycStatus::NeedsMore;
                $now = now();
                $s->update([
                    'status' => KycStatus::UnderReview, 'reason_code' => null,
                    'owner_id_hash' => $idHash, 'register_no_hash' => $regHash, 'tax_no_hash' => $taxHash,
                    'hash_key_version' => config('dalil.kyc.hmac_key_version'),
                    'owner_name_on_id' => $in['owner_name_on_id'], 'business_name_on_register' => $in['business_name_on_register'] ?? null,
                    'submitted_at' => $now, 'sla_due_at' => SlaCalculator::fromConfig()->dueAt($now, app(SlaSettings::class)->get('review_hours')),
                    'files_delete_after' => null,
                ]);
                $this->audit->record($resubmission ? 'kyc.resubmitted' : 'kyc.submitted', $user, $s, null, ['submission_id' => $s->id, 'tier' => $s->tier_requested->value]);

                return $s;
            });
        } catch (QueryException $e) {
            // Same ID or register number already in review for this very place: a double submit, not a new request.
            if (str_contains($e->getMessage(), 'kyc_submissions_inflight_')) {
                abort(409, 'A verification request with these details is already in review for this place.');
            }
            throw $e;
        }
    }

    /** What the owner may see. Never hashes, never the capture metadata. */
    public function ownerView(KycSubmission $s): array
    {
        $reason = $s->reason_code ? KycReasonCode::tryFrom($s->reason_code) : null;
        $left = $s->valid_until && $s->status === KycStatus::Verified ? (int) floor(now()->diffInDays($s->valid_until, false)) : null;

        return [
            'id' => $s->id, 'place_id' => $s->place_id, 'tier' => $s->tier_requested->value, 'status' => $s->status->value,
            'reason_code' => $s->reason_code, 'reason_label' => $reason?->label(),
            'files' => $s->files->whereNull('deleted_at')->map(fn ($f) => $f->kind->value)->values()->all(),
            'missing' => array_values(array_diff(array_map(fn ($k) => $k->value, self::requiredKinds($s->tier_requested)), $s->files->whereNull('deleted_at')->map(fn ($f) => $f->kind->value)->all())),
            'submitted_at' => $s->submitted_at?->toIso8601String(), 'decided_at' => $s->decided_at?->toIso8601String(),
            'valid_until' => $s->valid_until?->toIso8601String(),
            'renewal_due' => $left !== null && $left <= config('dalil.kyc.expiry_notice_days'),
            'images_deleted' => $s->files_deleted_at !== null,
            // Gold criterion 6: the code to publish on the listed website, and where the last check landed.
            'site' => $s->tier_requested === KycTier::Gold ? [
                'website' => $s->place?->website,
                'token' => $s->site_token,
                'dns_value' => $s->site_token ? SiteOwnershipChecker::dnsValue($s->site_token) : null,
                'checked_at' => $s->site_checked_at?->toIso8601String(),
                'ok' => $s->site_check_ok,
                'error' => $s->site_check_error,
            ] : null,
        ];
    }

    private function assertEditable(KycSubmission $s): void
    {
        abort_unless(in_array($s->status, [KycStatus::NotSubmitted, KycStatus::NeedsMore], true), 409, 'This request can no longer be changed.');
    }

    private function decodeDataUrl(string $url): string
    {
        if (! preg_match('#^data:image/(?:jpeg|png|webp);base64,([A-Za-z0-9+/=\r\n]+)$#', $url, $m)) {
            $this->refuse('image', 'Expected a captured frame as a base64 data URL.');
        }
        // Reject by length before decoding so a huge body never turns into a huge string.
        if (strlen($m[1]) > (int) ceil(config('dalil.kyc.max_image_bytes') * 4 / 3) + 8) {
            $this->refuse('image', 'The image is too large.');
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || $bytes === '') {
            $this->refuse('image', 'The image data is corrupt.');
        }

        return $bytes;
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
