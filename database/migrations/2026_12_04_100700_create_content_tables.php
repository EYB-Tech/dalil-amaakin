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
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('rating');
            $table->text('body')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('owner_reply')->nullable();
            $table->timestampsTz();
            $table->unique(['place_id', 'user_id']); // one review per user per place
            $table->index(['place_id', 'status']);
        });
        EnumCheck::check('reviews', 'rating_range', 'rating BETWEEN 1 AND 5');
        EnumCheck::in('reviews', 'status', Enums\ModerationStatus::class);

        Schema::create('photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploader_id')->constrained('users')->restrictOnDelete();
            $table->string('source', 20);
            $table->string('status', 20)->default('pending');
            $table->string('storage_key', 255)->nullable()->unique();
            $table->timestampTz('consent_at')->nullable();
            $table->timestampsTz();
            $table->index(['place_id', 'status']);
        });
        EnumCheck::in('photos', 'source', Enums\PhotoSource::class);
        EnumCheck::in('photos', 'status', Enums\ModerationStatus::class);
        EnumCheck::check('photos', 'visitor_consent', "source = 'owner' OR consent_at IS NOT NULL");

        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete(); // visitors may report
            $table->string('reason', 500);
            $table->string('status', 20)->default('open');
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });
        EnumCheck::in('reports', 'status', Enums\ReportStatus::class);
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
        Schema::dropIfExists('photos');
        Schema::dropIfExists('reviews');
    }
};
