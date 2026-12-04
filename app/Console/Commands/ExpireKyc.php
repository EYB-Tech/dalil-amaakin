<?php

namespace App\Console\Commands;

use App\Enums\KycStatus;
use App\Models\KycSubmission;
use App\Models\Place;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

/** Marks verifications past valid_until as expired. The badge itself already hides by timestamp; this keeps statuses honest. */
class ExpireKyc extends Command
{
    protected $signature = 'kyc:expire';

    protected $description = 'Expire verified KYC submissions past their validity';

    public function handle(AuditLogger $audit): int
    {
        $n = 0;
        KycSubmission::where('status', KycStatus::Verified->value)->where('valid_until', '<=', now())->each(function (KycSubmission $s) use ($audit, &$n) {
            $s->update(['status' => KycStatus::Expired]);
            Place::whereKey($s->place_id)->where('verified_until', '<=', now())->update(['verified_until' => null, 'badge_tier' => null, 'verified_at' => null, 'badge_suspended_at' => null, 'badge_suspended_reason' => null]);
            $audit->record('kyc.expired', null, $s, null, ['submission_id' => $s->id]);
            $n++;
        });
        $this->info("expired: {$n}");

        return self::SUCCESS;
    }
}
