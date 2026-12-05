<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Featured auto-renewal: the flag only makes the daily job issue a renewal invoice before the grant ends.
        // It never charges and never extends anything by itself; a renewal needs that invoice paid.
        Schema::table('featured_grants', function (Blueprint $table) {
            $table->boolean('auto_renew')->default(false)->after('canceled_at');
            $table->foreignId('renewal_invoice_id')->nullable()->after('invoice_id')->constrained('invoices');
        });
    }

    public function down(): void
    {
        Schema::table('featured_grants', function (Blueprint $table) {
            $table->dropForeign(['renewal_invoice_id']);
            $table->dropColumn(['auto_renew', 'renewal_invoice_id']);
        });
    }
};
