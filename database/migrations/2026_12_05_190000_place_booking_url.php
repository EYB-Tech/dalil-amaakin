<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gold feature "contact buttons": a booking link next to the direct WhatsApp button.
        Schema::table('places', fn (Blueprint $t) => $t->string('booking_url', 255)->nullable()->after('website'));
    }

    public function down(): void
    {
        Schema::table('places', fn (Blueprint $t) => $t->dropColumn('booking_url'));
    }
};
