<?php

namespace Tests\Feature\Database;

use App\Services\NearbyService;
use App\Support\Geo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

/**
 * Runs in both geo modes. The service builds the query; we capture it, EXPLAIN it and require the index.
 * 5000 places: 4500 published+pinned around Cairo, 250 published without a pin, 250 closed.
 */
class NearbyQueryPlanTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    private const LAT = 30.0444;

    private const LNG = 31.2357;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
        $cairo = DB::table('governorates')->where('slug', 'cairo')->value('id');
        $cat = DB::table('categories')->value('id');

        DB::statement('SET SESSION cte_max_recursion_depth = 6000');
        DB::statement("
            INSERT INTO places (name, category_id, governorate_id, status, location_status, source, latitude, longitude, created_at, updated_at)
            WITH RECURSIVE seq (g) AS (SELECT 1 UNION ALL SELECT g + 1 FROM seq WHERE g < 5000)
            SELECT CONCAT('p', g), ?, ?,
                   CASE WHEN g % 20 = 0 THEN 'closed' ELSE 'published' END,
                   CASE WHEN g % 20 = 1 THEN 'no_pin' ELSE 'pinned' END,
                   'seed',
                   CASE WHEN g % 20 = 1 THEN NULL ELSE ROUND(29.85 + RAND() * 0.4, 7) END,
                   CASE WHEN g % 20 = 1 THEN NULL ELSE ROUND(31.05 + RAND() * 0.4, 7) END,
                   NOW(), NOW()
            FROM seq", [$cat, $cairo]);
        DB::statement('ANALYZE TABLE places');
    }

    public function test_the_nearby_query_uses_the_cells_index(): void
    {
        DB::enableQueryLog();
        app(NearbyService::class)->find(self::LAT, self::LNG, 1500);
        $main = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'FROM places p'));
        DB::disableQueryLog();

        $plan = DB::selectOne('EXPLAIN FORMAT=JSON '.$main['query'], $main['bindings']);
        $text = current((array) $plan);

        $this->assertStringContainsString('places_cells_idx', $text, 'nearby query does not use places_cells_idx');
        $this->assertDoesNotMatchRegularExpression('/"access_type":\s*"ALL"[^}]*"table_name":\s*"p"|"table_name":\s*"p"[^}]*"access_type":\s*"ALL"/', $text, 'full scan on places');
    }

    public function test_results_are_correct_sorted_and_only_pinned_published(): void
    {
        $res = app(NearbyService::class)->find(self::LAT, self::LNG, 3000, null, 50);
        $places = $res['places'];

        $this->assertNotEmpty($places);
        $m = array_column($places, 'distance_m');
        $sorted = $m;
        sort($sorted);
        $this->assertSame($sorted, $m);
        $this->assertLessThanOrEqual(3000, max($m));

        $bad = DB::table('places')->whereIn('id', array_column($places, 'id'))
            ->where(fn ($q) => $q->where('status', '!=', 'published')->orWhere('location_status', '!=', 'pinned'))->count();
        $this->assertSame(0, $bad);
    }

    public function test_no_place_inside_the_radius_is_missed(): void
    {
        // Brute force over every pinned place with PHP haversine. The index path must return exactly the same set.
        foreach ([[self::LAT, self::LNG, 1500], [30.15, 31.35, 1800], [29.86, 31.06, 2000], [30.0, 31.2, 1000]] as [$lat, $lng, $r]) {
            $expected = DB::table('places')->where('status', 'published')->where('location_status', 'pinned')->get(['id', 'latitude', 'longitude'])
                ->filter(fn ($p) => Geo::haversine($lat, $lng, (float) $p->latitude, (float) $p->longitude) <= $r)->pluck('id')->sort()->values()->all();
            $got = collect(app(NearbyService::class)->find($lat, $lng, $r, null, 50)['places'])->pluck('id')->sort()->values()->all();

            $this->assertNotEmpty($expected);
            // Allow places within 0.5% of the edge: the cell window is a box, and the sphere differs slightly from the exact edge.
            $edge = DB::table('places')->whereIn('id', array_merge(array_diff($expected, $got), array_diff($got, $expected)))->get(['latitude', 'longitude'])
                ->every(fn ($p) => abs(Geo::haversine($lat, $lng, (float) $p->latitude, (float) $p->longitude) - $r) < $r * 0.005);
            $this->assertTrue($edge, 'set mismatch beyond the edge tolerance');
        }
    }

    public function test_distance_matches_an_independent_haversine(): void
    {
        $row = app(NearbyService::class)->find(self::LAT, self::LNG, 5000, null, 1)['places'][0];
        $d = Geo::haversine(self::LAT, self::LNG, (float) $row['latitude'], (float) $row['longitude']);
        $this->assertEqualsWithDelta($d, $row['distance_m'], max(5.0, $d * 0.005));
    }

    public function test_the_nearby_query_meets_the_300ms_target_on_5000_places(): void
    {
        $svc = app(NearbyService::class);
        $svc->find(self::LAT, self::LNG, 1500); // warm
        $t = hrtime(true);
        for ($i = 0; $i < 20; $i++) {
            $svc->find(self::LAT, self::LNG, 1500);
        }
        $avgMs = (hrtime(true) - $t) / 1e6 / 20;
        fwrite(STDERR, sprintf("\n[mysql cells] nearby avg %.2f ms over 20 runs, 5000 places\n", $avgMs));

        $this->assertLessThan(300, $avgMs, "nearby averaged {$avgMs} ms");
    }
}
