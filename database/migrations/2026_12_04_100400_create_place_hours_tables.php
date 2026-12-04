<?php

use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // weekday: ISO-8601, 1 = Monday ... 7 = Sunday. slot: up to two periods per day. Times are Africa/Cairo wall-clock.
        // closes_at earlier than opens_at means the period ends after midnight.
        Schema::create('place_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('weekday');
            $table->unsignedSmallInteger('slot')->default(1);
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->boolean('is_closed')->default(false);
            $table->timestampsTz();
            $table->unique(['place_id', 'weekday', 'slot']);
        });
        EnumCheck::check('place_hours', 'weekday_range', 'weekday BETWEEN 1 AND 7');
        EnumCheck::check('place_hours', 'slot_range', 'slot BETWEEN 1 AND 2');
        EnumCheck::check('place_hours', 'times_present', 'is_closed OR (opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at <> closes_at)');

        Schema::create('place_hour_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('slot')->default(1);
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->boolean('is_closed')->default(false);
            $table->string('note', 255)->nullable();
            $table->timestampsTz();
            $table->unique(['place_id', 'date', 'slot']);
        });
        EnumCheck::check('place_hour_exceptions', 'slot_range', 'slot BETWEEN 1 AND 2');
        EnumCheck::check('place_hour_exceptions', 'times_present', 'is_closed OR (opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at <> closes_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('place_hour_exceptions');
        Schema::dropIfExists('place_hours');
    }
};
