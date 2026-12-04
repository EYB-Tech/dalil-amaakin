<?php

use App\Enums;
use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Admin-editable settings (JSON values). Defaults live in config('dalil.featured.defaults'), so an empty
        // table means "use the defaults" and a change needs no deploy.
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 80)->primary();
            $table->json('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('featured_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            // A paid grant points at the paid invoice that bought it. One invoice buys one grant.
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('canceled_at')->nullable();
            $table->foreignId('canceled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['place_id', 'ends_at']);
            $table->index(['ends_at', 'canceled_at']);
        });
        EnumCheck::in('featured_grants', 'kind', Enums\FeaturedKind::class);
        EnumCheck::check('featured_grants', 'ends_after_start', 'ends_at > starts_at');
        EnumCheck::check('featured_grants', 'paid_has_invoice', "kind <> 'paid' OR invoice_id IS NOT NULL");
        EnumCheck::check('featured_grants', 'trial_has_no_invoice', "kind <> 'trial' OR invoice_id IS NULL");
        EnumCheck::check('featured_grants', 'cancel_has_record', 'canceled_at IS NULL OR (canceled_by IS NOT NULL AND cancel_reason IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('featured_grants');
        Schema::dropIfExists('settings');
    }
};
