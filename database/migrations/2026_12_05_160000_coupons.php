<?php

use App\Enums;
use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('type', 12);
            $table->unsignedBigInteger('value'); // days, percent or piasters, by type
            $table->unsignedInteger('max_total_uses');
            // Moved only by one conditional UPDATE (see CouponService), so parallel redemptions cannot overshoot.
            $table->unsignedInteger('uses_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        EnumCheck::in('coupons', 'type', Enums\CouponType::class);
        EnumCheck::check('coupons', 'code_charset', "REGEXP_LIKE(code, '^[A-HJ-NP-Z2-9]{4,20}$', 'c')");
        EnumCheck::check('coupons', 'value_positive', 'value > 0');
        EnumCheck::check('coupons', 'percent_range', "type <> 'percent' OR value BETWEEN 1 AND 99");
        EnumCheck::check('coupons', 'days_range', "type <> 'free_period' OR value BETWEEN 1 AND 365");
        EnumCheck::check('coupons', 'max_positive', 'max_total_uses >= 1');
        EnumCheck::check('coupons', 'uses_within_max', 'uses_count <= max_total_uses');

        // One row per use. UNIQUE (coupon_id, place_id) is the "never twice on the same place" rule, enforced by
        // the database, not only by code.
        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('redeemed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('discount_minor')->nullable();
            $table->timestamp('redeemed_at');
            $table->unique(['coupon_id', 'place_id']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('place_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('list_amount_minor')->nullable()->after('amount_minor');
            $table->unsignedBigInteger('discount_minor')->nullable()->after('list_amount_minor');
        });
        EnumCheck::check('invoices', 'coupon_math', 'coupon_id IS NULL OR (list_amount_minor IS NOT NULL AND discount_minor IS NOT NULL AND discount_minor > 0 AND list_amount_minor = amount_minor + discount_minor)');

        // Featured: a third kind, bought by a coupon, with no invoice.
        EnumCheck::dropCheck('featured_grants', 'kind_check');
        Schema::table('featured_grants', function (Blueprint $table) {
            $table->foreignId('coupon_redemption_id')->nullable()->unique()->after('invoice_id')->constrained('coupon_redemptions')->restrictOnDelete();
        });
        EnumCheck::in('featured_grants', 'kind', Enums\FeaturedKind::class);
        EnumCheck::check('featured_grants', 'coupon_has_redemption', "kind <> 'coupon' OR (coupon_redemption_id IS NOT NULL AND invoice_id IS NULL)");
    }

    public function down(): void
    {
        // Constraints first: MySQL will not drop a column that a CHECK still uses.
        DB::statement("DELETE FROM featured_grants WHERE kind = 'coupon'");
        EnumCheck::dropCheck('featured_grants', 'coupon_has_redemption');
        EnumCheck::dropCheck('featured_grants', 'kind_check');
        Schema::table('featured_grants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_redemption_id');
        });
        EnumCheck::check('featured_grants', 'kind_check', "kind IN ('trial', 'paid')");

        EnumCheck::dropCheck('invoices', 'coupon_math');
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn(['list_amount_minor', 'discount_minor']);
        });
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupons');
    }
};
