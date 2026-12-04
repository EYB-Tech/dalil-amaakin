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
        Schema::create('business_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete(); // one account per user
            $table->string('display_name', 160);
            $table->string('tier', 20)->default('free');
            $table->timestampsTz();
        });
        EnumCheck::in('business_accounts', 'tier', Enums\BusinessTier::class);
    }

    public function down(): void
    {
        Schema::dropIfExists('business_accounts');
    }
};
