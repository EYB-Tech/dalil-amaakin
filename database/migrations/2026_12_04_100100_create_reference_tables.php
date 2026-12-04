<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governorates', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name_ar', 80);
            $table->string('name_en', 80);
            // Only active governorates appear in "nearest to me" (PRD section 3).
            $table->boolean('is_active')->default(false);
            $table->timestampsTz();
        });

        Schema::create('areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $table->string('slug', 80);
            $table->string('name_ar', 120);
            $table->string('name_en', 120)->nullable();
            $table->timestampsTz();
            $table->unique(['governorate_id', 'slug']);
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->string('slug', 60)->unique();
            $table->string('name_ar', 80);
            $table->string('name_en', 80);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
        Schema::dropIfExists('areas');
        Schema::dropIfExists('governorates');
    }
};
