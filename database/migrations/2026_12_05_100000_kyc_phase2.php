<?php

use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('places', function (Blueprint $table) {
            $table->dateTime('verified_at')->nullable()->after('verified_until');
            // Set when name, phone, address or location changes. The badge stays hidden until new documents are approved.
            $table->dateTime('badge_suspended_at')->nullable()->after('verified_at');
            $table->string('badge_suspended_reason', 60)->nullable()->after('badge_suspended_at');
        });

        Schema::table('kyc_submissions', function (Blueprint $table) {
            $table->string('reason_code', 60)->nullable()->after('status');
            $table->dateTime('sla_due_at')->nullable()->after('submitted_at');
        });

        // Phase 0 blocked the same ID on the same place in every live state, which would block renewals.
        // Only in-flight submissions collide now; a verified one is replaced when the renewal is approved.
        EnumCheck::dropUniqueWhere('kyc_submissions', 'kyc_submissions_active_owner_place');
        EnumCheck::uniqueWhere('kyc_submissions', 'kyc_submissions_inflight_owner_place', "CONCAT(owner_id_hash, ':', place_id)", "owner_id_hash IS NOT NULL AND status IN ('under_review', 'needs_more')", 'varchar(100)');
        EnumCheck::uniqueWhere('kyc_submissions', 'kyc_submissions_inflight_register_place', "CONCAT(register_no_hash, ':', place_id)", "register_no_hash IS NOT NULL AND status IN ('under_review', 'needs_more')", 'varchar(100)');
        // One unfinished submission per account and place.
        EnumCheck::uniqueWhere('kyc_submissions', 'kyc_submissions_open_account_place', "CONCAT(business_account_id, ':', place_id)", "status IN ('not_submitted', 'under_review', 'needs_more')", 'varchar(60)');
    }

    public function down(): void
    {
        EnumCheck::dropUniqueWhere('kyc_submissions', 'kyc_submissions_open_account_place');
        EnumCheck::dropUniqueWhere('kyc_submissions', 'kyc_submissions_inflight_register_place');
        EnumCheck::dropUniqueWhere('kyc_submissions', 'kyc_submissions_inflight_owner_place');
        EnumCheck::uniqueWhere('kyc_submissions', 'kyc_submissions_active_owner_place', "CONCAT(owner_id_hash, ':', place_id)", "owner_id_hash IS NOT NULL AND status IN ('under_review', 'needs_more', 'verified')", 'varchar(100)');
        Schema::table('kyc_submissions', fn (Blueprint $t) => $t->dropColumn(['reason_code', 'sla_due_at']));
        Schema::table('places', fn (Blueprint $t) => $t->dropColumn(['verified_at', 'badge_suspended_at', 'badge_suspended_reason']));
    }
};
