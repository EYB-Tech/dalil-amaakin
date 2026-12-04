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
            $table->timestampTz('verified_until')->nullable();
            $table->timestampsTz();
        });

        if (Geo::migrationMode() === 'postgis') {
            // Derived from the decimal columns so the two can never drift apart.
            // geography(Point, 4326): distances come back in metres.
            DB::statement('
                ALTER TABLE places ADD COLUMN location geography(Point, 4326)
                GENERATED ALWAYS AS (
                    CASE WHEN latitude IS NOT NULL AND longitude IS NOT NULL
                         THEN ST_SetSRID(ST_MakePoint(longitude::double precision, latitude::double precision), 4326)::geography
                    END
                ) STORED
            ');
        } else {
            // No extension: integer grid cells derived from the decimals (see App\Support\Geo::CELL_DEG).
            $d = Geo::CELL_DEG;
            DB::statement("ALTER TABLE places ADD COLUMN cell_x integer GENERATED ALWAYS AS (CASE WHEN longitude IS NOT NULL THEN floor((longitude + 180) / {$d})::integer END) STORED");
            DB::statement("ALTER TABLE places ADD COLUMN cell_y integer GENERATED ALWAYS AS (CASE WHEN latitude IS NOT NULL THEN floor((latitude + 90) / {$d})::integer END) STORED");
        }

        EnumCheck::in('places', 'location_status', Enums\LocationStatus::class);
        EnumCheck::in('places', 'status', Enums\PlaceStatus::class);
        EnumCheck::in('places', 'source', Enums\PlaceSource::class);
        EnumCheck::check('places', 'latitude_range', 'latitude IS NULL OR latitude BETWEEN -90 AND 90');
        EnumCheck::check('places', 'longitude_range', 'longitude IS NULL OR longitude BETWEEN -180 AND 180');
        EnumCheck::check('places', 'coords_together', '(latitude IS NULL) = (longitude IS NULL)');
        EnumCheck::check('places', 'pinned_needs_coords', "location_status = 'no_pin' OR latitude IS NOT NULL");

        if (Geo::migrationMode() === 'postgis') {
            // Full index: admin and review queries. Partial index: the public nearby query, which always
            // filters on the same two predicates, so the planner can use the smaller index.
            DB::statement('CREATE INDEX places_location_gist ON places USING GIST (location)');
            DB::statement("CREATE INDEX places_nearby_gist ON places USING GIST (location) WHERE status = 'published' AND location_status = 'pinned'");
        } else {
            DB::statement("CREATE INDEX places_cells_idx ON places (cell_y, cell_x) WHERE status = 'published' AND location_status = 'pinned'");
        }
        DB::statement("CREATE INDEX places_browse_idx ON places (governorate_id, category_id, area_id) WHERE status = 'published'");
        DB::statement('CREATE INDEX places_status_idx ON places (status)');
        DB::statement('CREATE INDEX places_source_ref_idx ON places (source, source_ref) WHERE source_ref IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('places');
    }
};
