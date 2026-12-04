<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Support\Geo;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    public function test_every_prd_table_exists(): void
    {
        foreach ([
            'users', 'governorates', 'areas', 'categories', 'places', 'place_hours', 'place_hour_exceptions',
            'business_accounts', 'claims', 'place_edits', 'kyc_submissions', 'kyc_files', 'review_decisions',
            'file_access_log', 'reviews', 'photos', 'reports', 'audit_log', 'personal_access_tokens',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table {$table}");
        }
    }

    public function test_postgis_is_installed(): void
    {
        $this->requirePostgis();
        $this->assertNotNull(DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'postgis'"));
    }

    public function test_places_has_decimal_coordinates_and_a_generated_geography_column(): void
    {
        $this->requirePostgis();
        $cols = collect(DB::select("
            SELECT column_name, data_type, numeric_precision, numeric_scale, is_generated, udt_name
            FROM information_schema.columns WHERE table_name = 'places'"))->keyBy('column_name');

        foreach (['latitude', 'longitude'] as $c) {
            $this->assertSame('numeric', $cols[$c]->data_type);
            $this->assertEquals(10, $cols[$c]->numeric_precision);
            $this->assertEquals(7, $cols[$c]->numeric_scale);
        }
        $this->assertSame('geography', $cols['location']->udt_name);
        $this->assertSame('ALWAYS', $cols['location']->is_generated);

        $typmod = DB::selectOne("SELECT type, srid FROM geography_columns WHERE f_table_name = 'places' AND f_geography_column = 'location'");
        $this->assertSame('Point', $typmod->type);
        $this->assertEquals(4326, $typmod->srid);
    }

    public function test_location_follows_the_decimal_columns(): void
    {
        $this->requirePostgis();
        $id = $this->insertPlace(['latitude' => '30.0444196', 'longitude' => '31.2357116', 'location_status' => 'pinned']);
        $p = DB::selectOne('SELECT ST_Y(location::geometry) AS lat, ST_X(location::geometry) AS lng FROM places WHERE id = ?', [$id]);
        $this->assertEqualsWithDelta(30.0444196, $p->lat, 1e-9);
        $this->assertEqualsWithDelta(31.2357116, $p->lng, 1e-9);

        DB::table('places')->where('id', $id)->update(['latitude' => '29.9792', 'longitude' => '31.1342']);
        $p = DB::selectOne('SELECT ST_Y(location::geometry) AS lat FROM places WHERE id = ?', [$id]);
        $this->assertEqualsWithDelta(29.9792, $p->lat, 1e-9);

        $nopin = $this->insertPlace();
        $this->assertNull(DB::selectOne('SELECT location FROM places WHERE id = ?', [$nopin])->location);
    }

    public function test_location_cannot_be_written_directly(): void
    {
        $this->requirePostgis();
        $this->expectException(QueryException::class);
        DB::statement("UPDATE places SET location = ST_GeogFromText('POINT(31 30)') WHERE id = ?", [$this->insertPlace()]);
    }

    public function test_the_spatial_indexes_exist_and_are_gist(): void
    {
        $this->requirePostgis();
        $idx = collect(DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'places'"))->keyBy('indexname');
        $this->assertStringContainsString('USING gist (location)', $idx['places_location_gist']->indexdef);
        $this->assertStringContainsString('USING gist (location)', $idx['places_nearby_gist']->indexdef);
        $this->assertStringContainsString("status)::text = 'published'", $idx['places_nearby_gist']->indexdef);
    }

    #[DataProvider('badPlaces')]
    public function test_bad_places_are_rejected_by_the_database(array $attrs): void
    {
        $this->expectException(QueryException::class);
        $this->insertPlace($attrs);
    }

    public static function badPlaces(): array
    {
        return [
            'latitude out of range' => [['latitude' => '91.0', 'longitude' => '31.0']],
            'longitude out of range' => [['latitude' => '30.0', 'longitude' => '181.0']],
            'latitude without longitude' => [['latitude' => '30.0']],
            'pinned without coordinates' => [['location_status' => 'pinned']],
            'unknown status' => [['status' => 'live']],
            'unknown source' => [['source' => 'scraped']],
            'unknown location_status' => [['location_status' => 'maybe']],
        ];
    }

    public function test_only_one_approved_claim_per_place(): void
    {
        $place = $this->insertPlace();
        $a = $this->makeBusinessAccount();
        $b = $this->makeBusinessAccount();
        $reviewer = User::factory()->create()->id;
        $row = fn ($acct, $status) => ['place_id' => $place, 'business_account_id' => $acct->id, 'status' => $status,
            'decided_by' => $status === 'pending' ? null : $reviewer, 'decided_at' => $status === 'pending' ? null : now(),
            'callback_result' => $status === 'approved' ? 'reached_confirmed' : 'not_done', 'callback_at' => $status === 'approved' ? now() : null, 'callback_by' => $status === 'approved' ? $reviewer : null,
            'created_at' => now(), 'updated_at' => now()];

        DB::table('claims')->insert($row($a, 'approved'));
        DB::table('claims')->insert($row($b, 'pending')); // pending alongside approved is allowed
        $this->expectException(QueryException::class);
        DB::table('claims')->insert($row($b, 'approved'));
    }

    public function test_a_decided_claim_needs_a_decider(): void
    {
        $this->expectException(QueryException::class);
        DB::table('claims')->insert(['place_id' => $this->insertPlace(), 'business_account_id' => $this->makeBusinessAccount()->id,
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_an_account_cannot_stack_open_claims_on_one_place(): void
    {
        $place = $this->insertPlace();
        $a = $this->makeBusinessAccount();
        $row = ['place_id' => $place, 'business_account_id' => $a->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
        DB::table('claims')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('claims')->insert($row);
    }

    public function test_reviews_are_one_per_user_and_rated_one_to_five(): void
    {
        $place = $this->insertPlace();
        $user = User::factory()->create();
        $row = ['place_id' => $place, 'user_id' => $user->id, 'rating' => 5, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
        DB::table('reviews')->insert($row);

        $this->assertRejected(fn () => DB::table('reviews')->insert($row));
    }

    public function test_review_rating_range(): void
    {
        $this->expectException(QueryException::class);
        DB::table('reviews')->insert(['place_id' => $this->insertPlace(), 'user_id' => User::factory()->create()->id, 'rating' => 6,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_visitor_photos_need_consent(): void
    {
        $row = ['place_id' => $this->insertPlace(), 'uploader_id' => User::factory()->create()->id, 'source' => 'visitor',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
        $this->expectException(QueryException::class);
        DB::table('photos')->insert($row);
    }

    public function test_opening_hours_rules(): void
    {
        $place = $this->insertPlace();
        $now = ['created_at' => now(), 'updated_at' => now()];
        DB::table('place_hours')->insert(['place_id' => $place, 'weekday' => 5, 'opens_at' => '18:00', 'closes_at' => '02:00'] + $now); // past midnight is legal
        DB::table('place_hours')->insert(['place_id' => $place, 'weekday' => 5, 'slot' => 2, 'is_closed' => true] + $now);

        foreach ([
            ['weekday' => 8, 'opens_at' => '09:00', 'closes_at' => '17:00'],
            ['weekday' => 1, 'slot' => 3, 'opens_at' => '09:00', 'closes_at' => '17:00'],
            ['weekday' => 2, 'opens_at' => '09:00'],
            ['weekday' => 3, 'opens_at' => '09:00', 'closes_at' => '09:00'],
            ['weekday' => 5, 'opens_at' => '10:00', 'closes_at' => '11:00'], // duplicate weekday + slot 1
        ] as $bad) {
            $this->assertRejected(fn () => DB::table('place_hours')->insert(['place_id' => $place] + $bad + $now));
        }
    }

    public function test_kyc_tables_keep_no_raw_identity_numbers(): void
    {
        $cols = DB::table('information_schema.columns')->whereIn('table_name', ['kyc_submissions', 'kyc_files', 'review_decisions'])
            ->pluck('column_name')->all();

        foreach ($cols as $c) {
            $this->assertDoesNotMatchRegularExpression('/^(national_id|id_number|nid|ssn|register_no|tax_no|owner_id|commercial_register_no)$/', $c, "raw number column: {$c}");
        }
        foreach (['owner_id_hash', 'register_no_hash', 'tax_no_hash'] as $c) {
            $this->assertContains($c, $cols);
        }
    }

    public function test_kyc_hashes_must_be_hex_digests(): void
    {
        $this->expectException(QueryException::class);
        DB::table('kyc_submissions')->insert([
            'business_account_id' => $this->makeBusinessAccount()->id, 'place_id' => $this->insertPlace(),
            'tier_requested' => 'basic', 'owner_id_hash' => str_repeat('z', 64), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_same_id_cannot_be_in_flight_twice_on_one_place_but_may_own_two_places(): void
    {
        $acct = $this->makeBusinessAccount()->id;
        $hash = str_repeat('a', 64);
        $row = fn ($place) => ['business_account_id' => $acct, 'place_id' => $place, 'tier_requested' => 'basic', 'status' => 'under_review',
            'owner_id_hash' => $hash, 'consent_version' => 'v1', 'consent_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        $p1 = $this->insertPlace();
        $p2 = $this->insertPlace();

        DB::table('kyc_submissions')->insert($row($p1));
        DB::table('kyc_submissions')->insert($row($p2)); // legal: flagged to the reviewer, not blocked
        $this->assertSame(2, DB::table('kyc_submissions')->where('owner_id_hash', $hash)->count());

        $this->expectException(QueryException::class);
        DB::table('kyc_submissions')->insert($row($p1));
    }

    public function test_submitted_kyc_requires_consent(): void
    {
        $this->expectException(QueryException::class);
        DB::table('kyc_submissions')->insert(['business_account_id' => $this->makeBusinessAccount()->id, 'place_id' => $this->insertPlace(),
            'tier_requested' => 'basic', 'status' => 'under_review', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_kyc_files_must_be_encrypted_and_hashed(): void
    {
        $sub = DB::table('kyc_submissions')->insertGetId(['business_account_id' => $this->makeBusinessAccount()->id, 'place_id' => $this->insertPlace(),
            'tier_requested' => 'basic', 'created_at' => now(), 'updated_at' => now()]);

        DB::table('kyc_files')->insert(['submission_id' => $sub, 'kind' => 'id_front', 'storage_key' => 'kyc/1/a.enc', 'sha256' => str_repeat('b', 64)]);

        foreach ([
            ['kind' => 'id_back', 'storage_key' => 'k/2', 'sha256' => str_repeat('b', 64), 'encrypted' => false],
            ['kind' => 'selfie', 'storage_key' => 'k/3', 'sha256' => 'short'],
            ['kind' => 'passport', 'storage_key' => 'k/4', 'sha256' => str_repeat('b', 64)],
            ['kind' => 'id_front', 'storage_key' => 'k/5', 'sha256' => str_repeat('b', 64)], // one file per kind
        ] as $bad) {
            $this->assertRejected(fn () => DB::table('kyc_files')->insert(['submission_id' => $sub] + $bad));
        }
    }

    public function test_a_rejection_needs_a_reason_code(): void
    {
        $sub = DB::table('kyc_submissions')->insertGetId(['business_account_id' => $this->makeBusinessAccount()->id, 'place_id' => $this->insertPlace(),
            'tier_requested' => 'basic', 'created_at' => now(), 'updated_at' => now()]);
        $reviewer = User::factory()->create()->id;

        DB::table('review_decisions')->insert(['submission_id' => $sub, 'reviewer_id' => $reviewer, 'decision' => 'approved', 'checklist' => '{}']);
        $this->expectException(QueryException::class);
        DB::table('review_decisions')->insert(['submission_id' => $sub, 'reviewer_id' => $reviewer, 'decision' => 'rejected', 'checklist' => '{}']);
    }

    public function test_append_only_tables_refuse_update_and_delete(): void
    {
        $actor = User::factory()->create()->id;
        $sub = DB::table('kyc_submissions')->insertGetId(['business_account_id' => $this->makeBusinessAccount()->id, 'place_id' => $this->insertPlace(),
            'tier_requested' => 'basic', 'created_at' => now(), 'updated_at' => now()]);
        $file = DB::table('kyc_files')->insertGetId(['submission_id' => $sub, 'kind' => 'selfie', 'storage_key' => 'k/x', 'sha256' => str_repeat('c', 64)]);

        DB::table('audit_log')->insert(['actor_id' => $actor, 'action' => 'test']);
        DB::table('review_decisions')->insert(['submission_id' => $sub, 'reviewer_id' => $actor, 'decision' => 'approved', 'checklist' => '{}']);
        DB::table('file_access_log')->insert(['file_id' => $file, 'reviewer_id' => $actor, 'action' => 'view']);

        foreach (['audit_log', 'review_decisions', 'file_access_log'] as $table) {
            foreach (["UPDATE {$table} SET id = id", "DELETE FROM {$table}"] as $sql) {
                $this->assertRejected(fn () => DB::unprepared($sql), 'append-only');
            }
        }
    }

    public function test_cells_layout_has_decimal_coordinates_and_generated_cells(): void
    {
        $this->requireCells();
        $cols = collect(DB::select("SELECT column_name, numeric_precision, numeric_scale, is_generated FROM information_schema.columns WHERE table_name = 'places'"))->keyBy('column_name');
        $this->assertEquals([10, 7], [$cols['latitude']->numeric_precision, $cols['latitude']->numeric_scale]);
        $this->assertFalse($cols->has('location'));
        $this->assertSame('ALWAYS', $cols['cell_x']->is_generated);

        $id = $this->insertPlace(['latitude' => '30.0444196', 'longitude' => '31.2357116', 'location_status' => 'pinned']);
        $c = DB::selectOne('SELECT cell_x, cell_y FROM places WHERE id = ?', [$id]);
        $this->assertEquals(Geo::cellOf(30.0444196, 31.2357116), [$c->cell_x, $c->cell_y]);
        DB::table('places')->where('id', $id)->update(['latitude' => '29.9792', 'longitude' => '31.1342']);
        $c = DB::selectOne('SELECT cell_x, cell_y FROM places WHERE id = ?', [$id]);
        $this->assertEquals(Geo::cellOf(29.9792, 31.1342), [$c->cell_x, $c->cell_y]);
        $this->assertNull(DB::selectOne('SELECT cell_x FROM places WHERE id = ?', [$this->insertPlace()])->cell_x);
        $this->assertNotNull(DB::selectOne("SELECT 1 AS ok FROM pg_indexes WHERE indexname = 'places_cells_idx'"));
        $this->assertNull(DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'postgis'") ?: null, 'cells mode must not need PostGIS');
    }
}
