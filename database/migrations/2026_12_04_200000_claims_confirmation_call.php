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
        // No OTP in phase 1: a claim can only be approved after the reviewer recorded a confirmation call.
        Schema::table('claims', function (Blueprint $table) {
            $table->string('callback_result', 30)->default('not_done');
            $table->dateTime('callback_at')->nullable();
            $table->foreignId('callback_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        EnumCheck::in('claims', 'callback_result', Enums\CallbackResult::class);
        EnumCheck::check('claims', 'approval_needs_call', "status <> 'approved' OR (callback_result = 'reached_confirmed' AND callback_at IS NOT NULL AND callback_by IS NOT NULL)");
    }

    public function down(): void
    {
        EnumCheck::dropCheck('claims', 'approval_needs_call');
        EnumCheck::dropCheck('claims', 'callback_result_check');
        Schema::table('claims', function (Blueprint $table) {
            $table->dropConstrainedForeignId('callback_by');
            $table->dropColumn(['callback_result', 'callback_at']);
        });
    }
};
