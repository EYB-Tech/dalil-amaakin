<?php

use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gold feature "team": extra people who may work on the account's places.
        // manager: everything on a place, including deletes. editor: everything except deletes.
        Schema::create('business_account_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_account_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 20)->default('editor');
            $t->timestamps();
            $t->unique(['business_account_id', 'user_id']);
        });
        EnumCheck::check('business_account_members', 'role_known', "role IN ('manager','editor')");
    }

    public function down(): void
    {
        Schema::dropIfExists('business_account_members');
    }
};
