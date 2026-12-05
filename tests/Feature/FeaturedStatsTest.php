<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class FeaturedStatsTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: int, 1: User} */
    private function featuredPlace(array $over = []): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي '.$u->id, 'tier' => 'verified']);
        $pid = $this->insertPlace($over + ['name' => 'تجريبي إحصاء '.$u->id, 'location_status' => 'pinned', 'latitude' => '30.0450000', 'longitude' => '31.2360000',
            'claimed_business_account_id' => $acct->id, 'verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(5), 'badge_tier' => 'verified']);
        $admin = User::factory()->role(UserRole::Admin)->create();
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'trial'])->assertCreated();

        return [$pid, $u];
    }

    private function totals(int $pid): object
    {
        return DB::table('featured_stats')->where('place_id', $pid)->selectRaw('COALESCE(SUM(impressions),0) i, COALESCE(SUM(clicks),0) c')->first();
    }

    private function nearby(string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/api/places/nearby?lat=30.045&lng=31.236&radius=2000');
    }

    public function test_the_table_has_no_visitor_columns(): void
    {
        $this->assertEqualsCanonicalizing(['place_id', 'day', 'impressions', 'clicks'], Schema::getColumnListing('featured_stats'));
    }

    public function test_a_nearby_impression_is_counted_once_per_visitor_hour(): void
    {
        [$pid] = $this->featuredPlace();
        $this->nearby()->assertOk()->assertJsonCount(1, 'featured');
        $this->nearby()->assertOk();
        $this->assertSame(1, (int) $this->totals($pid)->i);
        $this->nearby('10.0.0.2')->assertOk();
        $this->assertSame(2, (int) $this->totals($pid)->i);
        Carbon::setTestNow(now()->addHours(2));
        $this->nearby()->assertOk();
        $this->assertSame(3, (int) $this->totals($pid)->i);
    }

    public function test_the_category_page_counts_the_labelled_strip_only(): void
    {
        $cat = Category::orderBy('id')->first();
        [$pid] = $this->featuredPlace(['category_id' => $cat->id]);
        $this->get('/c/'.$cat->slug)->assertOk()->assertSee('data-fc="'.$pid.'"', false);
        $this->assertSame(1, (int) $this->totals($pid)->i);
    }

    public function test_a_click_counts_only_while_featured_and_once_per_visitor_hour(): void
    {
        [$pid] = $this->featuredPlace();
        $this->postJson("/api/places/{$pid}/featured-click")->assertCreated();
        $this->postJson("/api/places/{$pid}/featured-click")->assertCreated();
        $this->assertSame(1, (int) $this->totals($pid)->c);

        // A place that is not featured gets nothing, and the answer looks the same.
        $other = $this->insertPlace(['name' => 'تجريبي غير مميز', 'location_status' => 'pinned', 'latitude' => '30.0460000', 'longitude' => '31.2360000']);
        $this->postJson("/api/places/{$other}/featured-click")->assertCreated();
        $this->assertSame(0, DB::table('featured_stats')->where('place_id', $other)->count());

        // After the grant ends, clicks stop counting.
        Carbon::setTestNow(now()->addDays(60));
        Cache::flush();
        $this->postJson("/api/places/{$pid}/featured-click")->assertCreated();
        $this->assertSame(1, (int) $this->totals($pid)->c);
    }

    public function test_no_ip_reaches_the_database(): void
    {
        [$pid] = $this->featuredPlace();
        $this->nearby('203.0.113.77');
        $this->postJson("/api/places/{$pid}/featured-click", [], ['REMOTE_ADDR' => '203.0.113.77']);
        $dump = json_encode(DB::table('featured_stats')->get()).json_encode(DB::table('audit_log')->get());
        $this->assertStringNotContainsString('203.0.113.77', $dump);
    }

    public function test_the_owner_sees_totals_and_click_rate_and_nobody_else_does(): void
    {
        [$pid, $owner] = $this->featuredPlace();
        DB::table('featured_stats')->insert([
            ['place_id' => $pid, 'day' => now('Africa/Cairo')->toDateString(), 'impressions' => 200, 'clicks' => 5],
        ]);
        DB::table('featured_stats')->insert(['place_id' => $pid, 'day' => now('Africa/Cairo')->subDays(45)->toDateString(), 'impressions' => 999, 'clicks' => 99]);

        $row = $this->actingAs($owner, 'sanctum')->getJson('/api/me/places')->assertOk()->json('places.0.featured_stats');
        $this->assertSame(['impressions' => 200, 'clicks' => 5, 'ctr_percent' => 2.5], $row);

        $other = User::factory()->role(UserRole::Owner)->create();
        BusinessAccount::create(['user_id' => $other->id, 'display_name' => 'تجريبي آخر', 'tier' => 'free']);
        $this->actingAs($other, 'sanctum')->getJson('/api/me/places')->assertOk()->assertJsonCount(0, 'places');
    }

    public function test_the_click_route_hides_unpublished_places(): void
    {
        $draft = $this->insertPlace(['name' => 'تجريبي مسودة', 'status' => 'draft']);
        $this->postJson("/api/places/{$draft}/featured-click")->assertNotFound();
    }
}
