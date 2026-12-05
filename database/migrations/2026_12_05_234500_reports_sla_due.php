<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The review time promised on the service-levels page and in the SLA text: a report gets its due time from the
        // admin's `review_hours` setting (working hours, Egypt's weekend excluded). Set once, when the report arrives.
        Schema::table('reports', function (Blueprint $table) {
            $table->timestamp('sla_due_at')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('sla_due_at');
        });
    }
};
