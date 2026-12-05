<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gold feature "offers": time-boxed discounts on the place page. Dates are optional; an offer with none is always current.
        Schema::create('place_offers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('place_id')->constrained()->cascadeOnDelete();
            $t->string('title', 120);
            $t->string('description', 500)->nullable();
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['place_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_offers');
    }
};
