<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gold feature "menu": a product list with prices. Price is in piastres (minor units), EGP.
        Schema::create('place_menu_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('place_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('description', 300)->nullable();
            $t->unsignedInteger('price_minor')->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->boolean('is_available')->default(true);
            $t->timestamps();
            $t->index(['place_id', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_menu_items');
    }
};
