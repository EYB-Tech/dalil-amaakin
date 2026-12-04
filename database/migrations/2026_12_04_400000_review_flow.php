<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->timestamp('owner_reply_at')->nullable()->after('owner_reply');
        });
        Schema::table('reports', function (Blueprint $table) {
            // A report may point at a review (report-a-review) or only at the place.
            $table->foreignId('review_id')->nullable()->after('place_id')->constrained('reviews')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('review_id');
        });
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('owner_reply_at');
        });
    }
};
