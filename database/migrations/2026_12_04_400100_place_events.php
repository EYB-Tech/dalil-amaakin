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
        // Anonymous counters only: no user id, no IP, no coordinates. One row per counted event so the
        // dashboard numbers always match the records (PRD phase 3 acceptance).
        Schema::create('place_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->timestamp('created_at');
            $table->index(['place_id', 'kind', 'created_at']);
        });
        EnumCheck::in('place_events', 'kind', Enums\PlaceEventKind::class);
    }

    public function down(): void
    {
        Schema::dropIfExists('place_events');
    }
};
