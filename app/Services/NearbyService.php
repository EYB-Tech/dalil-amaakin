<?php

namespace App\Services;

use App\Support\Geo;
use Illuminate\Support\Facades\DB;

/**
 * "Nearest to me". Filter first (index), exact distance only on the survivors.
 * Two interchangeable drivers behind one method, chosen by the schema (see App\Support\Geo):
 *  - postgis: partial GiST index, ST_DWithin (box, then exact).
 *  - cells:   plain PostgreSQL. A btree range scan over grid cells around the point, then haversine in SQL.
 * The caller's coordinates are used for this query only: never stored, logged or audited.
 */
final class NearbyService
{
    public const DEFAULT_RADIUS = 1500;

    public const MAX_RADIUS = 10000;

    /** Beyond this distance from every live place we tell the visitor they are outside the covered area. */
    public const COVERAGE_KM = 40;

    private const COLS = 'p.id, p.name, p.category_id, p.area_id, p.address_text, p.latitude, p.longitude, p.phone, p.whatsapp, p.verified_until';

    /** @return array{places: list<array<string,mixed>>, outside_coverage: bool} */
    public function find(float $lat, float $lng, int $radius = self::DEFAULT_RADIUS, ?int $categoryId = null, int $limit = 30): array
    {
        $radius = max(100, min($radius, self::MAX_RADIUS));
        $limit = max(1, min($limit, 50));

        $rows = Geo::driver() === 'postgis'
            ? $this->postgis($lat, $lng, $radius, $categoryId, $limit)
            : $this->cells($lat, $lng, $radius, $categoryId, $limit);

        $places = array_map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'category_id' => $r->category_id, 'area_id' => $r->area_id,
            'address_text' => $r->address_text, 'latitude' => $r->latitude, 'longitude' => $r->longitude,
            'phone' => $r->phone, 'whatsapp' => $r->whatsapp,
            'verified' => $r->verified_until !== null && strtotime($r->verified_until) > time(),
            'distance_m' => (int) round($r->metres),
        ], $rows);

        return ['places' => $places, 'outside_coverage' => $places === [] && ! $this->anyWithin($lat, $lng, self::COVERAGE_KM * 1000)];
    }

    private function postgis(float $lat, float $lng, int $radius, ?int $cat, int $limit): array
    {
        $params = ['lng' => $lng, 'lat' => $lat, 'lng2' => $lng, 'lat2' => $lat, 'radius' => $radius, 'limit' => $limit];
        $catSql = '';
        if ($cat) {
            $catSql = 'AND p.category_id = :cat';
            $params['cat'] = $cat;
        }

        return DB::select('
            SELECT '.self::COLS.",
                   ST_Distance(p.location, ST_SetSRID(ST_MakePoint(CAST(:lng AS float8), CAST(:lat AS float8)), 4326)::geography) AS metres
            FROM places p
            JOIN governorates g ON g.id = p.governorate_id AND g.is_active
            WHERE p.status = 'published' AND p.location_status = 'pinned'
              AND ST_DWithin(p.location, ST_SetSRID(ST_MakePoint(CAST(:lng2 AS float8), CAST(:lat2 AS float8)), 4326)::geography, CAST(:radius AS float8))
              {$catSql}
            ORDER BY metres, p.id
            LIMIT :limit", $params);
    }

    /** Cell window around the point that covers a circle of $radius metres. */
    private function window(float $lat, float $lng, float $radius): array
    {
        $dLat = $radius / 111_320;
        $dLng = $radius / (111_320 * max(0.01, cos(deg2rad($lat))));
        [$x1, $y1] = Geo::cellOf(max(-90, $lat - $dLat), max(-180, $lng - $dLng));
        [$x2, $y2] = Geo::cellOf(min(90, $lat + $dLat), min(180, $lng + $dLng));

        return [$x1, $x2, $y1, $y2];
    }

    private const HAVERSINE = '2 * 6371008.8 * asin(least(1, sqrt(power(sin(radians(p.latitude - :lat) / 2), 2) + cos(radians(:lat2)) * cos(radians(p.latitude)) * power(sin(radians(p.longitude - :lng) / 2), 2))))';

    private function cells(float $lat, float $lng, int $radius, ?int $cat, int $limit): array
    {
        [$x1, $x2, $y1, $y2] = $this->window($lat, $lng, $radius);
        $params = ['lat' => $lat, 'lat2' => $lat, 'lng' => $lng, 'x1' => $x1, 'x2' => $x2, 'y1' => $y1, 'y2' => $y2, 'radius' => $radius, 'limit' => $limit];
        $catSql = '';
        if ($cat) {
            $catSql = 'AND p.category_id = :cat';
            $params['cat'] = $cat;
        }

        // The subquery does the index range scan on (cell_y, cell_x) with the same predicates as the partial index.
        return DB::select('
            SELECT * FROM (
                SELECT '.self::COLS.', '.self::HAVERSINE."::float8 AS metres
                FROM places p
                JOIN governorates g ON g.id = p.governorate_id AND g.is_active
                WHERE p.status = 'published' AND p.location_status = 'pinned'
                  AND p.cell_y BETWEEN :y1 AND :y2 AND p.cell_x BETWEEN :x1 AND :x2
                  {$catSql}
            ) near
            WHERE metres <= :radius
            ORDER BY metres, id
            LIMIT :limit", $params);
    }

    private function anyWithin(float $lat, float $lng, float $radius): bool
    {
        if (Geo::driver() === 'postgis') {
            return DB::selectOne("
                SELECT 1 AS ok FROM places p JOIN governorates g ON g.id = p.governorate_id AND g.is_active
                WHERE p.status = 'published' AND p.location_status = 'pinned'
                  AND ST_DWithin(p.location, ST_SetSRID(ST_MakePoint(CAST(? AS float8), CAST(? AS float8)), 4326)::geography, CAST(? AS float8))
                LIMIT 1", [$lng, $lat, $radius]) !== null;
        }

        [$x1, $x2, $y1, $y2] = $this->window($lat, $lng, $radius);

        return DB::selectOne("
            SELECT 1 AS ok FROM places p JOIN governorates g ON g.id = p.governorate_id AND g.is_active
            WHERE p.status = 'published' AND p.location_status = 'pinned'
              AND p.cell_y BETWEEN ? AND ? AND p.cell_x BETWEEN ? AND ?
            LIMIT 1", [$y1, $y2, $x1, $x2]) !== null; // cell window is slightly larger than the circle: fine for a coverage hint
    }
}
