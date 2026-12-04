<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gold ends on its own date without touching the blue badge: a separate column next to verified_until.
        Schema::table('places', fn (Blueprint $t) => $t->dateTime('gold_until')->nullable()->after('verified_until'));
        DB::table('places')->where('badge_tier', 'gold')->update(['gold_until' => DB::raw('verified_until')]);
    }

    public function down(): void
    {
        Schema::table('places', fn (Blueprint $t) => $t->dropColumn('gold_until'));
    }
};
