<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gold criterion 6: the owner proves they control the website or social page the place lists. The token is not a
 * secret (the owner publishes it), and only the result of the last check is kept, not the page it was found on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kyc_submissions', function (Blueprint $table) {
            $table->string('site_token', 40)->nullable()->after('capture_meta');
            $table->dateTime('site_checked_at')->nullable()->after('site_token');
            $table->boolean('site_check_ok')->nullable()->after('site_checked_at');
            $table->string('site_check_method', 12)->nullable()->after('site_check_ok');
            $table->string('site_check_error', 200)->nullable()->after('site_check_method');
        });
    }

    public function down(): void
    {
        Schema::table('kyc_submissions', function (Blueprint $table) {
            $table->dropColumn(['site_token', 'site_checked_at', 'site_check_ok', 'site_check_method', 'site_check_error']);
        });
    }
};
