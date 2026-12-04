<?php

use App\Enums;
use App\Support\EnumCheck;
use App\Support\Geo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('places', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('governorate_id')->constrained()->restrictOnDelete();
            $table->foreignId('area_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('address_text')->nullable(); // display only, never used for distance
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('location_status', 20)->default('no_pin');
            $table->string('phone', 30)->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->string('website', 255)->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('source', 20)->default('owner');
            $table->string('source_ref', 255)->nullable();
            $table->foreignId('claimed_business_account_id')->nullable()->constrained('business_accounts')->nullOnDelete();
            $table->dateTime('verified_until')->nullable();
            $table->timestamps();
        });

        // Derived from the decimals by the database itself, so they can never drift (see App\Support\Geo).
        // DECIMAL arithmetic is exact, so a point on a cell edge lands in a deterministic cell.
        $d = Geo::CELL_DEG;
        DB::statement("ALTER TABLE places ADD COLUMN cell_x int GENERATED ALWAYS AS (CASE WHEN longitude IS NOT NULL THEN FLOOR((longitude + 180) / {$d}) END) STORED");
        DB::statement("ALTER TABLE places ADD COLUMN cell_y int GENERATED ALWAYS AS (CASE WHEN latitude IS NOT NULL THEN FLOOR((latitude + 90) / {$d}) END) STORED");

        EnumCheck::in('places', 'location_status', Enums\LocationStatus::class);
        EnumCheck::in('places', 'status', Enums\PlaceStatus::class);
        EnumCheck::in('places', 'source', Enums\PlaceSource::class);
        EnumCheck::check('places', 'latitude_range', 'latitude IS NULL OR latitude BETWEEN -90 AND 90');
        EnumCheck::check('places', 'longitude_range', 'longitude IS NULL OR longitude BETWEEN -180 AND 180');
        EnumCheck::check('places', 'coords_together', '(latitude IS NULL) = (longitude IS NULL)');
        EnumCheck::check('places', 'pinned_needs_coords', "location_status = 'no_pin' OR latitude IS NOT NULL");

        // MySQL has no partial indexes: status columns trail the cell columns so the public query is still an index range scan.
        DB::statement('CREATE INDEX places_cells_idx ON places (cell_y, cell_x, status, location_status)');
        DB::statement('CREATE INDEX places_browse_idx ON places (governorate_id, category_id, area_id, status)');
        DB::statement('CREATE INDEX places_status_idx ON places (status)');
        DB::statement('CREATE INDEX places_source_ref_idx ON places (source, source_ref)');
    }

    public function down(): void
    {
        Schema::dropIfExists('places');
    }
};
