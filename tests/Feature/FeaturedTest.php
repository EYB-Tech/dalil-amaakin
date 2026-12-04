<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Category;
use App\Models\FeaturedGrant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class FeaturedTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->role(UserRole::Admin)->create();
    }

    /** A place that may be featured: published, pinned, valid badge, claimed. */
    private function place(array $over = [], bool $badge = true): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي '.$u->id, 'tier' => 'verified']);
        $lat = 30.0450000 + (mt_rand(0, 40) / 100000);
        $pid = $this->insertPlace($over + [
            'name' => 'تجريبي مميز '.$u->id, 'location_status' => 'pinned', 'latitude' => $lat, 'longitude' => '31.2360000',
            'claimed_business_account_id' => $acct->id, 'phone' => '+201000000000',
        ] + ($badge ? ['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(5), 'badge_tier' => 'verified'] : []));

        return [$pid, $acct, $u];
    }

    private function grantTrial(User $admin, int $pid, ?int $days = null)
    {
        return $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'trial'] + ($days ? ['days' => $days] : []));
    }

    private function paidInvoice(User $admin, BusinessAccount $acct, ?int $pid = null): int
    {
        $inv = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/invoices', ['business_account_id' => $acct->id, 'place_id' => $pid, 'amount_minor' => 50000, 'description' => 'تجريبي مميز'])->assertCreated()->json();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'cash'])->assertOk();

        return $inv['id'];
    }

    private function nearby(array $q = []): array
    {
        return $this->getJson('/api/places/nearby?'.http_build_query($q + ['lat' => 30.045, 'lng' => 31.236, 'radius' => 5000]))->assertOk()->json();
    }

    public function test_defaults_come_from_config_and_only_admin_changes_settings(): void
    {
        $admin = $this->admin();
        $r = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/featured/settings')->assertOk();
        $r->assertJsonPath('data.duration_days', 30)->assertJsonPath('data.max_category', 2)->assertJsonPath('data.max_nearby', 1)->assertJsonPath('data.enabled', true);
        $this->assertIsInt($r->json('data.price_minor'));

        foreach ([UserRole::Reviewer, UserRole::Owner, UserRole::User] as $role) {
            $this->actingAs(User::factory()->role($role)->create(), 'sanctum')->putJson('/api/admin/featured/settings', ['price_minor' => 1])->assertForbidden();
        }
    }

    public function test_changing_settings_needs_no_deploy_and_is_audited(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', ['price_minor' => 75000, 'trial_days' => 7])->assertOk()
            ->assertJsonPath('data.price_minor', 75000)->assertJsonPath('data.trial_days', 7);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/featured/settings')->assertJsonPath('data.price_minor', 75000)->assertJsonPath('data.duration_days', 30);

        $log = AuditLog::where('action', 'featured.settings_changed')->firstOrFail();
        $this->assertNotSame($log->before['price_minor'], $log->after['price_minor']);
        $this->assertSame(75000, $log->after['price_minor']);
    }

    public function test_settings_are_bounded(): void
    {
        $admin = $this->admin();
        foreach ([['price_minor' => 0], ['price_minor' => -1], ['duration_days' => 0], ['trial_days' => 91], ['max_category' => 4], ['max_nearby' => 3], ['enabled' => 'maybe'], []] as $bad) {
            $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', $bad)->assertStatus(422);
        }
    }

    public function test_trial_uses_the_default_length_or_a_per_place_length(): void
    {
        $admin = $this->admin();
        [$a] = $this->place();
        [$b] = $this->place();
        $ga = $this->grantTrial($admin, $a)->assertCreated()->json();
        $gb = $this->grantTrial($admin, $b, 3)->assertCreated()->json();
        $this->assertEqualsWithDelta(14, Carbon::parse($ga['starts_at'])->diffInDays(Carbon::parse($ga['ends_at'])), 0.01);
        $this->assertEqualsWithDelta(3, Carbon::parse($gb['starts_at'])->diffInDays(Carbon::parse($gb['ends_at'])), 0.01);
        $this->assertSame(2, AuditLog::where('action', 'featured.granted')->count());
    }

    public function test_a_trial_cannot_exceed_90_days_and_only_once_per_place(): void
    {
        $admin = $this->admin();
        [$a] = $this->place();
        $this->grantTrial($admin, $a, 91)->assertStatus(422);
        $this->grantTrial($admin, $a, 5)->assertCreated();
        $g = FeaturedGrant::firstOrFail();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/{$g->id}/cancel", ['reason' => 'اختبار'])->assertOk();
        $this->grantTrial($admin, $a, 5)->assertStatus(422);
    }

    public function test_a_paid_grant_needs_a_paid_matching_unused_invoice_and_runs_30_days(): void
    {
        $admin = $this->admin();
        [$pid, $acct] = $this->place();
        [, $otherAcct] = $this->place();

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'paid'])->assertStatus(422);

        $unpaid = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/invoices', ['business_account_id' => $acct->id, 'amount_minor' => 100, 'description' => 'x'])->json('id');
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'paid', 'invoice_id' => $unpaid])->assertStatus(422);

        $foreign = $this->paidInvoice($admin, $otherAcct);
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'paid', 'invoice_id' => $foreign])->assertStatus(422);

        $inv = $this->paidInvoice($admin, $acct, $pid);
        $g = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'paid', 'invoice_id' => $inv])->assertCreated()->json();
        $this->assertEqualsWithDelta(30, Carbon::parse($g['starts_at'])->diffInDays(Carbon::parse($g['ends_at'])), 0.01);

        // The same invoice cannot buy a second grant, even after the first one is canceled.
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/{$g['id']}/cancel", ['reason' => 'اختبار'])->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'paid', 'invoice_id' => $inv])->assertStatus(422);
    }

    public function test_an_ineligible_place_cannot_be_granted(): void
    {
        $admin = $this->admin();
        [$noBadge] = $this->place([], false);
        [$draft] = $this->place(['status' => 'draft']);
        [$noPin] = $this->place(['location_status' => 'no_pin']);
        foreach ([$noBadge, $draft, $noPin] as $pid) {
            $this->grantTrial($admin, $pid)->assertStatus(422);
        }
        $this->assertSame(0, FeaturedGrant::count());
    }

    public function test_a_place_cannot_hold_two_grants_at_once(): void
    {
        $admin = $this->admin();
        [$pid] = $this->place();
        $this->grantTrial($admin, $pid)->assertCreated();
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'trial'])->assertStatus(422);
        $this->assertSame(1, FeaturedGrant::count());
    }

    public function test_paying_alone_features_nothing(): void
    {
        $admin = $this->admin();
        [$pid, $acct] = $this->place();
        $this->paidInvoice($admin, $acct, $pid);
        $this->assertSame([], $this->nearby()['featured']);
        $this->assertSame(0, FeaturedGrant::count());
    }

    public function test_nearby_shows_one_featured_place_and_never_reorders_the_nearest_results(): void
    {
        $admin = $this->admin();
        $places = [];
        foreach ([0, 1, 2] as $i) {
            [$pid] = $this->place(['latitude' => 30.045 + $i * 0.002]);
            $places[] = $pid;
        }
        $before = array_column($this->nearby()['places'], 'id');

        // The farthest one is featured, and a second featured place exists: only one may show.
        $this->grantTrial($admin, $places[2])->assertCreated();
        $this->grantTrial($admin, $places[1])->assertCreated();
        $after = $this->nearby();

        $this->assertSame($before, array_column($after['places'], 'id'), 'organic order must not change');
        $this->assertCount(1, $after['featured']);
        $this->assertTrue($after['featured'][0]['featured']);
        $this->assertContains($after['featured'][0]['id'], [$places[1], $places[2]]);
        $this->assertArrayNotHasKey('featured', $after['places'][0]);
    }

    public function test_nearby_featured_obeys_the_visitors_filters(): void
    {
        $admin = $this->admin();
        $cats = Category::orderBy('id')->pluck('id');
        [$pid] = $this->place(['category_id' => $cats[0]]);
        $this->grantTrial($admin, $pid)->assertCreated();

        $this->assertCount(1, $this->nearby(['category' => $cats[0]])['featured']);
        $this->assertSame([], $this->nearby(['category' => $cats[1]])['featured'], 'other category');
        $this->assertSame([], $this->nearby(['radius' => 100, 'lat' => 30.2, 'lng' => 31.5])['featured'], 'outside the radius');
        // "Open now": a place without hours is never "open", so the featured slot is hidden too.
        $this->assertSame([], $this->nearby(['open_now' => 1])['featured']);
    }

    public function test_category_page_shows_at_most_two_labelled_and_filtered(): void
    {
        $admin = $this->admin();
        $cats = Category::orderBy('id')->pluck('id');
        $slug = Category::find($cats[0])->slug;
        $in = [];
        foreach (range(1, 3) as $i) {
            [$pid] = $this->place(['category_id' => $cats[0], 'name' => "تجريبي ضمن التصنيف $i"]);
            $this->grantTrial($admin, $pid)->assertCreated();
            $in[] = $pid;
        }
        [$other] = $this->place(['category_id' => $cats[1], 'name' => 'تجريبي تصنيف آخر مميز']);
        $this->grantTrial($admin, $other)->assertCreated();

        $html = $this->get('/c/'.$slug)->assertOk()->getContent();
        $strip = substr($html, strpos($html, 'featured-strip'), 4000);
        $strip = substr($strip, 0, strpos($strip, '</section>'));
        $this->assertSame(2, substr_count($strip, 'class="tag ad"'));
        $this->assertStringNotContainsString('تجريبي تصنيف آخر مميز', $strip);
    }

    public function test_the_two_slots_rotate_fairly_between_eligible_places(): void
    {
        $admin = $this->admin();
        $cat = Category::orderBy('id')->value('id');
        $seen = [];
        foreach (range(1, 3) as $i) {
            [$pid] = $this->place(['category_id' => $cat, 'name' => "تجريبي دوران $i"]);
            $this->grantTrial($admin, $pid)->assertCreated();
            $seen["تجريبي دوران $i"] = 0;
        }
        $slug = Category::find($cat)->slug;
        for ($n = 0; $n < 40; $n++) {
            $html = $this->get('/c/'.$slug)->getContent();
            $strip = substr($html, strpos($html, 'featured-strip'));
            $strip = substr($strip, 0, strpos($strip, '</section>'));
            foreach (array_keys($seen) as $name) {
                $seen[$name] += str_contains($strip, $name) ? 1 : 0;
            }
        }
        foreach ($seen as $name => $count) {
            $this->assertGreaterThan(0, $count, "$name never showed in 40 requests");
        }
    }

    public function test_the_place_page_and_api_carry_the_label(): void
    {
        $admin = $this->admin();
        [$pid] = $this->place();
        $this->get("/places/$pid")->assertDontSee('class="tag ad"', false);
        $this->getJson("/api/places/$pid")->assertJsonPath('data.is_featured', false);

        $this->grantTrial($admin, $pid)->assertCreated();
        $this->get("/places/$pid")->assertSee('class="tag ad"', false);
        $this->getJson("/api/places/$pid")->assertJsonPath('data.is_featured', true);
    }

    public function test_cancel_is_immediate_and_leaves_no_public_trace(): void
    {
        $admin = $this->admin();
        [$pid] = $this->place();
        $g = $this->grantTrial($admin, $pid)->assertCreated()->json();
        $this->assertCount(1, $this->nearby()['featured']);

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/{$g['id']}/cancel", [])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/{$g['id']}/cancel", ['reason' => 'طلب المالك'])->assertOk()->assertJsonPath('state', 'canceled');

        $this->assertSame([], $this->nearby()['featured']);
        $this->getJson("/api/places/$pid")->assertJsonPath('data.is_featured', false);
        $page = $this->get("/places/$pid")->assertOk()->getContent();
        $this->assertStringNotContainsString('tag ad', $page);
        $this->assertStringNotContainsString('canceled', strtolower($page));
        $log = AuditLog::where('action', 'featured.canceled')->firstOrFail();
        $this->assertSame('active', $log->before['state']);
        $this->assertSame('canceled', $log->after['state']);
        // A canceled grant cannot be canceled again.
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/{$g['id']}/cancel", ['reason' => 'مرة ثانية'])->assertStatus(422);
    }

    public function test_the_grant_stops_by_itself_when_the_time_ends(): void
    {
        $admin = $this->admin();
        [$pid] = $this->place();
        $this->grantTrial($admin, $pid, 3)->assertCreated();
        $this->assertCount(1, $this->nearby()['featured']);

        Carbon::setTestNow(now()->addDays(3)->addMinute());
        $this->assertSame([], $this->nearby()['featured']);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/featured')->assertJsonPath('data.0.state', 'expired');
        Carbon::setTestNow();
    }

    public function test_it_stops_when_the_badge_lapses_or_the_place_is_no_longer_public(): void
    {
        $admin = $this->admin();
        [$a] = $this->place();
        [$b] = $this->place();
        [$c] = $this->place();
        foreach ([$a, $b, $c] as $pid) {
            $this->grantTrial($admin, $pid)->assertCreated();
        }
        $this->assertSame(3, count($this->nearbyAll()));

        DB::table('places')->where('id', $a)->update(['verified_until' => now()->subDay()]);
        DB::table('places')->where('id', $b)->update(['badge_suspended_at' => now()]);
        DB::table('places')->where('id', $c)->update(['status' => 'closed']);
        $this->assertSame([], $this->nearbyAll());
    }

    /** Every featured id the nearby endpoint can return, by asking until the rotation has shown them all. @return list<int> */
    private function nearbyAll(): array
    {
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            foreach ($this->nearby()['featured'] as $p) {
                $ids[$p['id']] = true;
            }
        }

        return array_keys($ids);
    }

    public function test_the_kill_switch_hides_everything_and_the_caps_are_settings(): void
    {
        $admin = $this->admin();
        [$pid] = $this->place();
        $this->grantTrial($admin, $pid)->assertCreated();
        $this->assertCount(1, $this->nearby()['featured']);

        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', ['max_nearby' => 0])->assertOk();
        $this->assertSame([], $this->nearby()['featured']);
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', ['max_nearby' => 1, 'enabled' => false])->assertOk();
        $this->assertSame([], $this->nearby()['featured']);
        $this->get("/places/$pid")->assertDontSee('class="tag ad"', false);
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', ['enabled' => true])->assertOk();
        $this->assertCount(1, $this->nearby()['featured']);
    }

    public function test_the_owner_sees_the_status_and_a_renewal_notice(): void
    {
        $admin = $this->admin();
        [$pid, , $owner] = $this->place();
        $this->grantTrial($admin, $pid, 5)->assertCreated();
        $f = $this->actingAs($owner, 'sanctum')->getJson('/api/me/places')->assertOk()->json('places.0.featured');
        $this->assertTrue($f['active']);
        $this->assertSame('trial', $f['kind']);
        $this->assertTrue($f['renewal_due'], '5 days is inside the 7 day notice window');
    }

    public function test_admin_only_and_the_database_refuses_inconsistent_rows(): void
    {
        [$pid, $acct] = $this->place();
        $admin = $this->admin();
        foreach ([UserRole::Reviewer, UserRole::Owner, UserRole::User] as $role) {
            $this->actingAs(User::factory()->role($role)->create(), 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'trial'])->assertForbidden();
        }
        $base = ['place_id' => $pid, 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()];
        foreach ([
            ['kind' => 'trial', 'starts_at' => now(), 'ends_at' => now()->subDay()],
            ['kind' => 'paid', 'starts_at' => now(), 'ends_at' => now()->addDay()],
            ['kind' => 'trial', 'starts_at' => now(), 'ends_at' => now()->addDay(), 'canceled_at' => now()],
            ['kind' => 'bogus', 'starts_at' => now(), 'ends_at' => now()->addDay()],
        ] as $bad) {
            try {
                DB::table('featured_grants')->insert($base + $bad);
                $this->fail('The database accepted a bad grant row.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_admin_page_renders(): void
    {
        $this->get('/admin/featured')->assertOk()->assertSee('المميز');
    }
}
