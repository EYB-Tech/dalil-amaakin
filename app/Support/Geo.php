<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two storage modes for place coordinates, picked per database:
 *  - postgis: places.location is a generated geography(Point,4326) with GiST indexes.
 *  - cells:   plain PostgreSQL, no extension. Generated integer grid-cell columns plus a btree index.
 * DALIL_GEO_DRIVER=auto|postgis|cells. "auto" uses PostGIS when the extension is installed in the database.
 */
final class Geo
{
    /** Grid cell size in degrees (about 1.1 km north-south). Tuned and measured, see docs/geo-drivers.md. */
    public const CELL_DEG = 0.01;

    private static ?string $runtime = null;

    public static function forced(): string
    {
        return strtolower((string) config('dalil.geo.driver', 'auto'));
    }

    /** Used by migrations, after the (optional) extension step. */
    public static function migrationMode(): string
    {
        if (self::forced() === 'cells') {
            return 'cells';
        }

        return self::postgisInstalled() ? 'postgis' : 'cells';
    }

    public static function postgisInstalled(): bool
    {
        return DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'postgis'") !== null;
    }

    /** Try to enable PostGIS without ever failing the migration. Returns true when it is available afterwards. */
    public static function tryEnablePostgis(): bool
    {
        if (self::forced() === 'cells') {
            return false;
        }
        if (self::postgisInstalled()) {
            return true;
        }
        if (DB::selectOne("SELECT 1 AS ok FROM pg_available_extensions WHERE name = 'postgis'") === null) {
            self::failIfForced('The postgis extension is not installed on this server.');

            return false;
        }
        try {
            DB::transaction(fn () => DB::statement('CREATE EXTENSION IF NOT EXISTS postgis')); // savepoint inside the migration transaction
        } catch (\Throwable $e) {
            self::failIfForced('CREATE EXTENSION postgis was refused: '.$e->getMessage());

            return false;
        }

        return true;
    }

    private static function failIfForced(string $why): void
    {
        if (self::forced() === 'postgis') {
            throw new \RuntimeException($why.' DALIL_GEO_DRIVER=postgis requires it.');
        }
    }

    /** Used at runtime: whichever layout the schema actually has. */
    public static function driver(): string
    {
        return self::$runtime ??= (Schema::hasColumn('places', 'location') ? 'postgis' : 'cells');
    }

    public static function forget(): void
    {
        self::$runtime = null;
    }

    public static function cellOf(float $lat, float $lng): array
    {
        return [(int) floor(($lng + 180) / self::CELL_DEG), (int) floor(($lat + 90) / self::CELL_DEG)];
    }

    /** Great-circle distance in metres (haversine, mean earth radius). */
    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a1 = deg2rad($lat1);
        $a2 = deg2rad($lat2);
        $h = sin(($a2 - $a1) / 2) ** 2 + cos($a1) * cos($a2) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * 6371008.8 * asin(min(1, sqrt($h)));
    }
}
