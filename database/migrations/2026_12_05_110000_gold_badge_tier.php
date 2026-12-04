<?php

use App\Enums\KycTier;
use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which badge a place shows while hasBadge() is true: 'verified' (blue) or 'gold'.
        Schema::table('places', fn (Blueprint $t) => $t->string('badge_tier', 12)->nullable()->after('verified_at'));
        DB::table('places')->whereNotNull('verified_until')->update(['badge_tier' => 'verified']);
        DB::statement("ALTER TABLE places ADD CONSTRAINT places_badge_tier_check CHECK (badge_tier IN ('verified', 'gold') OR badge_tier IS NULL)");

        EnumCheck::dropCheck('kyc_submissions', 'tier_requested_check');
        EnumCheck::in('kyc_submissions', 'tier_requested', KycTier::class);
    }

    public function down(): void
    {
        EnumCheck::dropCheck('kyc_submissions', 'tier_requested_check');
        DB::statement("ALTER TABLE kyc_submissions ADD CONSTRAINT kyc_submissions_tier_requested_check CHECK (tier_requested IN ('basic', 'verified', 'gold'))");
        DB::statement('ALTER TABLE places DROP CHECK places_badge_tier_check');
        Schema::table('places', fn (Blueprint $t) => $t->dropColumn('badge_tier'));
    }
};
