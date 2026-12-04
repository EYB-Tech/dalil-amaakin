<?php

use App\Support\Geo;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Optional. On shared hosting without PostGIS (or without CREATE EXTENSION rights) the app falls back
        // to the plain-PostgreSQL "cells" layout and this migration still succeeds.
        Geo::tryEnablePostgis();
    }

    public function down(): void
    {
        // The extension is shared by the whole database; never dropped by a rollback.
    }
};
