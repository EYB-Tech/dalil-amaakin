<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Daily totals per place. No visitor identity, no IP, no coordinates: only how many times the labelled
        // Featured card was shown and tapped.
        Schema::create('featured_stats', function (Blueprint $table) {
            $table->foreignId('place_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('impressions')->default(0);
            $table->unsignedInteger('clicks')->default(0);
            $table->primary(['place_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('featured_stats');
    }
};
