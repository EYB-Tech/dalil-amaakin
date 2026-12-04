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
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('place_id')->nullable()->constrained()->restrictOnDelete();
            // Money as integer piasters: no floats. The amount is typed by an admin, the product sets no price.
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3)->default('EGP');
            $table->string('description', 255);
            $table->string('status', 10)->default('issued');
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('issued_at');
            $table->date('due_date')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('payment_reference', 120)->nullable(); // a transfer number or receipt number, never card data
            $table->foreignId('paid_recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['business_account_id', 'status']);
            $table->index('status');
        });
        EnumCheck::in('invoices', 'status', Enums\InvoiceStatus::class);
        EnumCheck::in('invoices', 'payment_method', Enums\PaymentMethod::class, nullable: true);
        EnumCheck::check('invoices', 'amount_positive', 'amount_minor > 0');
        EnumCheck::check('invoices', 'currency_egp', "currency = 'EGP'");
        EnumCheck::check('invoices', 'paid_has_record', "status <> 'paid' OR (paid_at IS NOT NULL AND paid_recorded_by IS NOT NULL AND payment_method IS NOT NULL)");
        EnumCheck::check('invoices', 'void_has_reason', "status <> 'void' OR (voided_at IS NOT NULL AND voided_by IS NOT NULL AND void_reason IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
