<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Needs a role allowed to CREATE EXTENSION (superuser, or a trusted-extension grant on managed hosts).
        DB::statement('CREATE EXTENSION IF NOT EXISTS postgis');
    }

    public function down(): void
    {
        // The extension is shared by the whole database; never dropped by a rollback.
    }
};
