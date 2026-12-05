<?php

namespace App\Services;

use App\Support\Geo;
use Illuminate\Support\Facades\DB;

/**
 * "Nearest to me". Filter first (index), exact distance only on the survivors:
 * a range scan over the grid cells (cell_y, cell_x) around the point, then haversine in SQL.
 * The caller's coordinates are used for this query only: never stored, logged or audited.
 */
final class NearbyService
{
    public const DEFAULT_RADIUS = 1500;

    public const MAX_RADIUS = 10000;

    /** Beyond this distance from every live place we tell the visitor they are outside the covered area. */
    public const COVERAGE_KM = 40;

    private const COLS = 'p.id, p.name, p.category_id, p.area_id, p.address_text, p.latitude, p.longitude, p.phone, p.whatsapp, p.verified_until, p.badge_suspended_at, p.badge_tier';

    /** @return array{places: list<array<string,mixed>>, outside_coverage: bool} */
    public function find(float $lat, float $lng, int $radius = self::DEFAULT_RADIUS, ?int $categoryId = null, int $limit = 30, bool $openNow = false): array
    {
        $radius = max(100, min($radius, self::MAX_RADIUS));
        $limit = max(1, min($limit, 50));

        // "Open now" is decided in PHP (Cairo time, overnight slots, holidays), so fetch a wider set and cut it afterwards.
        $rows = $this->cells($lat, $lng, $radius, $categoryId, $openNow ? 300 : $limit);
        $status = app(OpeningHours::class)->statusMany(array_map(fn ($r) => (int) $r->id, $rows));
        if ($openNow) {
            $rows = array_slice(array_values(array_filter($rows, fn ($r) => ($status[(int) $r->id]['open'] ?? false) === true)), 0, $limit);
        }

        $places = array_map(fn ($r) => $this->present($r, $status), $rows);

        return ['places' => $places, 'featured' => $this->featured($lat, $lng, $radius, $categoryId, $openNow),
            'outside_coverage' => $places === [] && ! $this->anyWithin($lat, $lng, self::COVERAGE_KM * 1000)];
    }

    /**
     * Featured slot ("مميز"): a separate, labelled list. It never reorders the nearest results above. It obeys the
     * same radius, category and "open now" filters as the visitor chose, and rotates fairly between eligible places.
     *
     * @return list<array<string, mixed>>
     */
    private function featured(float $lat, float $lng, int $radius, ?int $categoryId, bool $openNow): array
    {
        $featured = app(FeaturedService::class);
        $max = $featured->maxNearby();
        $ids = $max > 0 ? $featured->liveIds() : [];
        if ($ids === []) {
            return [];
        }

        $rows = $this->cells($lat, $lng, $radius, $categoryId, 50, $ids);
        $status = app(OpeningHours::class)->statusMany(array_map(fn ($r) => (int) $r->id, $rows));
        if ($openNow) {
            $rows = array_values(array_filter($rows, fn ($r) => ($status[(int) $r->id]['open'] ?? false) === true));
        }
        shuffle($rows);

        $shown = array_slice($rows, 0, $max);
        app(FeaturedStats::class)->impressions(array_map(fn ($r) => (int) $r->id, $shown), request()->ip());

        return array_map(fn ($r) => $this->present($r, $status) + ['featured' => true], $shown);
    }

    /** @param array<int, array<string, mixed>> $status */
    private function present(object $r, array $status): array
    {
        return [
            'id' => $r->id, 'name' => $r->name, 'category_id' => $r->category_id, 'area_id' => $r->area_id,
            'address_text' => $r->address_text, 'latitude' => $r->latitude, 'longitude' => $r->longitude,
            'phone' => $r->phone, 'whatsapp' => $r->whatsapp,
            'verified' => $r->verified_until !== null && $r->badge_suspended_at === null && strtotime($r->verified_until) > time(),
            'badge' => ($r->verified_until !== null && $r->badge_suspended_at === null && strtotime($r->verified_until) > time()) ? ($r->badge_tier ?? 'verified') : null,
            'open_now' => $status[(int) $r->id]['open'] ?? null, 'open_until' => $status[(int) $r->id]['until'] ?? null,
            'distance_m' => (int) round($r->metres),
        ];
    }

    /** Cell window around the point that covers a circle of $radius metres. */
    private function window(float $lat, float $lng, float $radius): array
    {
        $dLat = $radius / 111_320;
        $dLng = $radius / (111_320 * max(0.01, cos(deg2rad($lat))));
        [$x1, $y1] = Geo::cellOf(max(-90, $lat - $dLat), max(-180, $lng - $dLng));
        [$x2, $y2] = Geo::cellOf(min(90, $lat + $dLat), min(180, $lng + $dLng));

        // One cell of margin: the cells in the database come from exact DECIMAL maths, the window from PHP floats.
        return [$x1 - 1, $x2 + 1, $y1 - 1, $y2 + 1];
    }

    private const HAVERSINE = '2 * 6371008.8 * asin(least(1, sqrt(power(sin(radians(p.latitude - :lat) / 2), 2) + cos(radians(:lat2)) * cos(radians(p.latitude)) * power(sin(radians(p.longitude - :lng) / 2), 2))))';

    /** @param list<int>|null $onlyIds restrict to these place ids (used for the featured slot) */
    private function cells(float $lat, float $lng, int $radius, ?int $cat, int $limit, ?array $onlyIds = null): array
    {
        [$x1, $x2, $y1, $y2] = $this->window($lat, $lng, $radius);
        $params = ['lat' => $lat, 'lat2' => $lat, 'lng' => $lng, 'x1' => $x1, 'x2' => $x2, 'y1' => $y1, 'y2' => $y2, 'radius' => $radius, 'limit' => $limit];
        $catSql = '';
        if ($cat) {
            $catSql = 'AND p.category_id = :cat';
            $params['cat'] = $cat;
        }

        if ($onlyIds !== null) {
            $catSql .= ' AND p.id IN ('.implode(',', array_map('intval', $onlyIds)).')';
        }

        // The subquery does the index range scan on (cell_y, cell_x) with the same predicates as the partial index.
        return DB::select('
            SELECT * FROM (
                SELECT '.self::COLS.', '.self::HAVERSINE." AS metres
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
        [$x1, $x2, $y1, $y2] = $this->window($lat, $lng, $radius);

        return DB::selectOne("
            SELECT 1 AS ok FROM places p JOIN governorates g ON g.id = p.governorate_id AND g.is_active
            WHERE p.status = 'published' AND p.location_status = 'pinned'
              AND p.cell_y BETWEEN ? AND ? AND p.cell_x BETWEEN ? AND ?
            LIMIT 1", [$y1, $y2, $x1, $x2]) !== null; // cell window is slightly larger than the circle: fine for a coverage hint
    }
}
