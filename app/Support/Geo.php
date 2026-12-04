<?php

namespace App\Support;

/**
 * Place coordinates on MySQL 8: the decimal latitude/longitude columns are the single source of truth.
 * Two generated integer grid-cell columns (cell_x, cell_y) are derived from them by the database itself,
 * so they cannot drift. "Nearest" is an index range scan over the cells around the point, then an exact
 * haversine distance on the few survivors. No trigger, no spatial extension, and no second copy of the coordinates.
 * A SPATIAL index is not used: MySQL cannot generate a POINT column, so it would need a second, app-written copy.
 */
final class Geo
{
    /** Grid cell size in degrees (about 1.1 km north-south). Tuned and measured, see docs/geo-drivers.md. */
    public const CELL_DEG = 0.01;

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
