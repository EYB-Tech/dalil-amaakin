<?php

namespace Tests\Feature\Database;

use App\Models\Governorate;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\GovernorateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_27_governorates_are_seeded_and_only_aswan_starts_active(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(27, Governorate::count());
        $this->assertSame(['aswan'], Governorate::where('is_active', true)->pluck('slug')->all());
        $this->assertSame(27, Governorate::distinct('name_ar')->count('name_ar'));
        $this->assertSame('القاهرة', Governorate::where('slug', 'cairo')->value('name_ar'));
    }

    public function test_seeding_twice_changes_nothing_and_keeps_activation(): void
    {
        $this->seed(DatabaseSeeder::class);
        Governorate::where('slug', 'giza')->update(['is_active' => true]);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(27, Governorate::count());
        $this->assertSame(count(CategorySeeder::ALL), DB::table('categories')->count());
        $this->assertTrue((bool) Governorate::where('slug', 'giza')->value('is_active'));
    }

    public function test_categories_have_both_languages(): void
    {
        $this->seed(CategorySeeder::class);
        $this->assertSame(0, DB::table('categories')->whereRaw("name_ar = '' OR name_en = ''")->count());
        $this->assertCount(count(GovernorateSeeder::ALL), array_unique(array_column(GovernorateSeeder::ALL, 0)));
    }

    public function test_the_governorate_command_toggles_and_audits(): void
    {
        $this->seed(GovernorateSeeder::class);

        $this->artisan('dalil:governorate giza')->assertSuccessful();
        $this->assertTrue((bool) Governorate::where('slug', 'giza')->value('is_active'));
        $this->assertSame(1, DB::table('audit_log')->where('action', 'governorate.activation_changed')->count());

        $this->artisan('dalil:governorate giza off')->assertSuccessful();
        $this->assertFalse((bool) Governorate::where('slug', 'giza')->value('is_active'));
        $this->artisan('dalil:governorate nowhere')->assertFailed();
    }

    public function test_demo_users_seeder_creates_one_user_per_role_and_is_idempotent(): void
    {
        $this->seed(DemoUsersSeeder::class);
        $this->seed(DemoUsersSeeder::class);

        $this->assertEquals(['admin', 'owner', 'reviewer', 'user'], DB::table('users')->orderBy('role')->pluck('role')->all());
        $this->assertSame(1, DB::table('business_accounts')->count());
    }

    public function test_demo_users_seeder_refuses_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        (new DemoUsersSeeder)->run();
    }
}
