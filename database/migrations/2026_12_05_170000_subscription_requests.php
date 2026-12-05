<?php

use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An owner asks for a Featured subscription for one place, optionally with a coupon code. Nothing is consumed
        // until an admin approves. The generated column is NULL unless the request is pending, so UNIQUE on it means
        // "one pending request per place" without a job or a lock.
        Schema::create('subscription_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('coupon_code', 20)->nullable();
            $table->string('status', 10)->default('pending');
            $table->unsignedBigInteger('open_place_id')->nullable()->virtualAs("IF(status = 'pending', place_id, NULL)")->unique();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->boolean('coupon_dropped')->default(false); // approved at list price because the code no longer worked
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('coupon_redemption_id')->nullable()->constrained('coupon_redemptions')->restrictOnDelete();
            $table->foreignId('featured_grant_id')->nullable()->constrained('featured_grants')->restrictOnDelete();
            $table->timestamps();
        });
        EnumCheck::check('subscription_requests', 'status_check', "status IN ('pending', 'approved', 'rejected', 'canceled')");
        EnumCheck::check('subscription_requests', 'code_charset', "coupon_code IS NULL OR REGEXP_LIKE(coupon_code, '^[A-HJ-NP-Z2-9]{4,20}$', 'c')");
    }

    public function down(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        Schema::dropIfExists('subscription_requests');
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }
};
