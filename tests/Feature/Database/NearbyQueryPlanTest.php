<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

/**
 * The nearby query itself ships in Phase 1. This test fixes the shape Phase 1 will use (PRD section 6:
 * spatial filter first, exact distance only on the survivors) and proves the index serves it at 5000 places.
 */
class NearbyQueryPlanTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    // Tahrir Square, Cairo.
    private const LAT = 30.0444;

    private const LNG = 31.2357;

    private const NEARBY_SQL = "
        SELECT id, name, ST_Distance(location, ST_SetSRID(ST_MakePoint(CAST(:lng AS float8), CAST(:lat AS float8)), 4326)::geography) AS metres
        FROM places
        WHERE status = 'published' AND location_status = 'pinned'
          AND ST_DWithin(location, ST_SetSRID(ST_MakePoint(CAST(:lng2 AS float8), CAST(:lat2 AS float8)), 4326)::geography, CAST(:radius AS float8))
        ORDER BY metres
        LIMIT 20";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $cairo = DB::table('governorates')->where('slug', 'cairo')->value('id');
        $cat = DB::table('categories')->value('id');

        // 5000 places: 4500 published+pinned scattered over ~0.4 degrees around the centre,
        // 250 published without a pin, 250 closed. Deterministic via setseed.
        DB::statement('SELECT setseed(0.42)');
        DB::statement("
            INSERT INTO places (name, category_id, governorate_id, status, location_status, source, latitude, longitude, created_at, updated_at)
            SELECT 'p' || g, ?, ?,
                   CASE WHEN g % 20 = 0 THEN 'closed' ELSE 'published' END,
                   CASE WHEN g % 20 = 1 THEN 'no_pin' ELSE 'pinned' END,
                   'seed',
                   CASE WHEN g % 20 = 1 THEN NULL ELSE round((29.85 + random() * 0.4)::numeric, 7) END,
                   CASE WHEN g % 20 = 1 THEN NULL ELSE round((31.05 + random() * 0.4)::numeric, 7) END,
                   now(), now()
            FROM generate_series(1, 5000) g", [$cat, $cairo]);
        DB::statement('ANALYZE places');
    }

    private function bindings(int $radius = 1500): array
    {
        return ['lng' => self::LNG, 'lat' => self::LAT, 'lng2' => self::LNG, 'lat2' => self::LAT, 'radius' => $radius];
    }

    public function test_the_nearby_query_uses_the_partial_spatial_index(): void
    {
        $plan = collect(DB::select('EXPLAIN (FORMAT JSON) '.self::NEARBY_SQL, $this->bindings()))->first();
        $text = json_encode(json_decode($plan->{'QUERY PLAN'}, true));

        $this->assertStringContainsString('places_nearby_gist', $text, 'nearby query does not use the partial GiST index');
        $this->assertStringNotContainsString('"Seq Scan"', $text, 'nearby query fell back to a sequential scan');
    }

    public function test_the_nearby_query_returns_only_pinned_published_places_ordered_by_distance(): void
    {
        $rows = DB::select(self::NEARBY_SQL, $this->bindings(3000));

        $this->assertNotEmpty($rows);
        $metres = array_map(fn ($r) => (float) $r->metres, $rows);
        $sorted = $metres;
        sort($sorted);
        $this->assertSame($sorted, $metres);
        $this->assertLessThanOrEqual(3000, max($metres));

        $ids = array_map(fn ($r) => $r->id, $rows);
        $bad = DB::table('places')->whereIn('id', $ids)->where(fn ($q) => $q->where('status', '!=', 'published')->orWhere('location_status', '!=', 'pinned'))->count();
        $this->assertSame(0, $bad, 'closed or unpinned places leaked into the nearby result');
    }

    public function test_distance_matches_an_independent_haversine(): void
    {
        $row = DB::selectOne(self::NEARBY_SQL, $this->bindings(5000));
        $p = DB::selectOne('SELECT latitude, longitude FROM places WHERE id = ?', [$row->id]);

        $r = 6371008.8; // mean earth radius; geography uses the WGS84 spheroid, so allow 0.5%
        [$a1, $a2] = [deg2rad(self::LAT), deg2rad((float) $p->latitude)];
        $d = 2 * $r * asin(sqrt(sin(($a2 - $a1) / 2) ** 2 + cos($a1) * cos($a2) * sin(deg2rad((float) $p->longitude - self::LNG) / 2) ** 2));
        $this->assertEqualsWithDelta($d, (float) $row->metres, max(5.0, $d * 0.005));
    }

    public function test_the_nearby_query_meets_the_300ms_target_on_5000_places(): void
    {
        DB::select(self::NEARBY_SQL, $this->bindings()); // warm
        $t = hrtime(true);
        for ($i = 0; $i < 10; $i++) {
            DB::select(self::NEARBY_SQL, $this->bindings());
        }
        $avgMs = (hrtime(true) - $t) / 1e6 / 10;

        $this->assertLessThan(300, $avgMs, "nearby averaged {$avgMs} ms");
    }

    public function test_an_unfiltered_radius_query_uses_the_full_index(): void
    {
        $sql = 'EXPLAIN (FORMAT JSON) SELECT id FROM places WHERE ST_DWithin(location, ST_SetSRID(ST_MakePoint(CAST(? AS float8), CAST(? AS float8)), 4326)::geography, CAST(? AS float8))';
        $plan = DB::selectOne($sql, [self::LNG, self::LAT, 800]);
        $this->assertStringContainsString('places_location_gist', $plan->{'QUERY PLAN'});
    }
}
