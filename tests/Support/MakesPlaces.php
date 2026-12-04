<?php

namespace Tests\Support;

use App\Models\BusinessAccount;
use App\Models\Category;
use App\Models\Governorate;
use App\Models\User;
use App\Support\Geo;
use Database\Seeders\CategorySeeder;
use Database\Seeders\GovernorateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

trait MakesPlaces
{
    protected function seedReference(): void
    {
        $this->seed([GovernorateSeeder::class, CategorySeeder::class]);
    }

    /** @param array<string, mixed> $attrs */
    protected function insertPlace(array $attrs = []): int
    {
        $row = array_merge([
            'name' => 'Test place',
            'category_id' => Category::query()->value('id'),
            'governorate_id' => Governorate::query()->where('slug', 'cairo')->value('id'),
            'status' => 'published',
            'location_status' => 'no_pin',
            'source' => 'owner',
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs);

        return DB::table('places')->insertGetId($row);
    }

    protected function makeBusinessAccount(): BusinessAccount
    {
        return BusinessAccount::create(['user_id' => User::factory()->create()->id, 'display_name' => 'Biz', 'tier' => 'free']);
    }

    /** Runs $fn in a savepoint and asserts the database refused it. Keeps the surrounding test transaction usable. */
    protected function assertRejected(callable $fn, ?string $contains = null): void
    {
        try {
            DB::transaction($fn);
        } catch (QueryException $e) {
            if ($contains !== null) {
                $this->assertStringContainsString($contains, $e->getMessage());
            }
            $this->assertTrue(true);

            return;
        }
        $this->fail('The database accepted a statement that should have been rejected.');
    }

    protected function requirePostgis(): void
    {
        if (Geo::driver() !== 'postgis') {
            $this->markTestSkipped('PostGIS-only test (running in plain-PostgreSQL "cells" mode).');
        }
    }

    protected function requireCells(): void
    {
        if (Geo::driver() !== 'cells') {
            $this->markTestSkipped('Cells-mode test (running with PostGIS).');
        }
    }
}
