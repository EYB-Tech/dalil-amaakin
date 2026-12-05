<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Anonymous search words (gold feature "stats"): one row per place, cleaned term and day, with a hit count.
        // Nothing here identifies the visitor: no user, no IP, no coordinates. See App\Models\PlaceSearchTerm.
        Schema::create('place_search_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->cascadeOnDelete();
            $table->string('term', 60);
            $table->date('day');
            $table->unsignedInteger('hits')->default(0);
            $table->timestamps();
            $table->unique(['place_id', 'term', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_search_terms');
    }
};
