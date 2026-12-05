<?php

namespace Tests\Feature;

use App\Enums\ModerationStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Photo;
use App\Models\Place;
use App\Models\PlaceMenuItem;
use App\Models\PlaceOffer;
use App\Models\PlaceSearchTerm;
use App\Models\Review;
use App\Models\User;
use App\Services\GoldFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class GoldFeaturesTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    private const KEYS = ['photos_extra', 'menu', 'offers', 'special_hours', 'branches', 'team', 'stats', 'review_priority', 'contact_buttons'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    private function admin(): User
    {
        return User::factory()->role(UserRole::Admin)->create();
    }

    /** @return array{0: int, 1: User} */
    private function place(string $tier): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي '.$u->id, 'tier' => 'verified']);
        $pid = $this->insertPlace(['name' => 'تجريبي ذهبي '.$u->id, 'location_status' => 'pinned', 'latitude' => '30.0450000', 'longitude' => '31.2360000',
            'claimed_business_account_id' => $acct->id, 'whatsapp' => '+201000000001', 'verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(5),
            'badge_tier' => $tier] + ($tier === 'gold' ? ['gold_until' => now()->addMonths(6)] : []));

        return [$pid, $u];
    }

    private function set(array $v)
    {
        return $this->actingAs($this->admin(), 'sanctum')->putJson('/api/admin/settings/gold-features', $v);
    }

    public function test_the_catalogue_is_exactly_the_nine_approved_items_and_all_start_on(): void
    {
        $this->assertEqualsCanonicalizing(self::KEYS, app(GoldFeatures::class)->keys());
        $this->assertNotContains('featured', app(GoldFeatures::class)->keys());
        $all = $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/settings/gold-features')->assertOk()->json('data');
        $this->assertSame(array_fill_keys(self::KEYS, true), $all);
    }

    public function test_each_switch_is_independent_and_audited(): void
    {
        $this->set(['menu' => false, 'stats' => false])->assertOk();
        $now = app(GoldFeatures::class)->all();
        $this->assertFalse($now['menu']);
        $this->assertFalse($now['stats']);
        foreach (array_diff(self::KEYS, ['menu', 'stats']) as $k) {
            $this->assertTrue($now[$k], "$k must be untouched");
        }
        $log = AuditLog::where('action', 'gold.features_changed')->sole();
        $this->assertTrue($log->before['menu']);
        $this->assertFalse($log->after['menu']);
    }

    public function test_only_admin_and_only_known_boolean_keys(): void
    {
        $this->set(['nonsense' => true])->assertStatus(422);
        $this->set(['menu' => 'perhaps'])->assertStatus(422);
        foreach ([UserRole::Reviewer, UserRole::Owner, UserRole::User] as $role) {
            $u = User::factory()->role($role)->create();
            $this->actingAs($u, 'sanctum')->putJson('/api/admin/settings/gold-features', ['menu' => false])->assertForbidden();
            $this->actingAs($u, 'sanctum')->getJson('/api/admin/settings/gold-features')->assertForbidden();
        }
        $this->assertTrue(app(GoldFeatures::class)->all()['menu']);
    }

    public function test_a_feature_needs_the_gold_badge_and_its_switch(): void
    {
        [$gold] = $this->place('gold');
        [$blue] = $this->place('verified');
        $svc = app(GoldFeatures::class);
        $this->assertTrue($svc->placeHas(Place::find($gold), 'menu'));
        $this->assertFalse($svc->placeHas(Place::find($blue), 'menu'));
        DB::table('places')->where('id', $gold)->update(['gold_until' => now()->subDay()]);
        $this->assertFalse(app(GoldFeatures::class)->placeHas(Place::find($gold)->refresh(), 'menu'), 'expired gold has nothing');
    }

    public function test_booking_link_is_gold_only_https_and_hidden_when_the_switch_is_off(): void
    {
        [$gold, $owner] = $this->place('gold');
        [$blue, $blueOwner] = $this->place('verified');
        $url = 'https://example.com/book';

        $this->actingAs($blueOwner, 'sanctum')->patchJson("/api/places/{$blue}", ['booking_url' => $url])->assertStatus(422)->assertJsonValidationErrors('booking_url');
        $this->actingAs($owner, 'sanctum')->patchJson("/api/places/{$gold}", ['booking_url' => 'http://example.com'])->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->patchJson("/api/places/{$gold}", ['booking_url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->patchJson("/api/places/{$gold}", ['booking_url' => $url])->assertOk();
        $this->assertSame($url, DB::table('places')->where('id', $gold)->value('booking_url'));

        $this->getJson("/api/places/{$gold}")->assertOk()->assertJsonPath('data.booking_url', $url);
        $html = $this->get("/places/{$gold}")->assertOk()->getContent();
        $this->assertStringContainsString('احجز', $html);
        $this->assertStringContainsString($url, $html);

        $this->set(['contact_buttons' => false])->assertOk();
        $this->getJson("/api/places/{$gold}")->assertOk()->assertJsonPath('data.booking_url', null);
        $this->assertStringNotContainsString('احجز', $this->get("/places/{$gold}")->getContent());
        $this->actingAs($owner, 'sanctum')->patchJson("/api/places/{$gold}", ['booking_url' => 'https://example.com/other'])->assertStatus(422);
    }

    public function test_a_place_that_lost_gold_keeps_the_stored_link_but_does_not_show_it(): void
    {
        [$gold] = $this->place('gold');
        DB::table('places')->where('id', $gold)->update(['booking_url' => 'https://example.com/book']);
        DB::table('places')->where('id', $gold)->update(['gold_until' => now()->subDay()]);
        $this->getJson("/api/places/{$gold}")->assertOk()->assertJsonPath('data.booking_url', null);
        $this->assertStringNotContainsString('احجز', $this->get("/places/{$gold}")->getContent());
    }

    public function test_the_owner_sees_which_gold_features_each_place_has(): void
    {
        [$gold, $owner] = $this->place('gold');
        $this->set(['menu' => false])->assertOk();
        $row = $this->actingAs($owner, 'sanctum')->getJson('/api/me/places')->assertOk()->json('places.0.gold_features');
        $this->assertNotContains('menu', $row);
        $this->assertContains('contact_buttons', $row);
    }

    public function test_the_settings_page_lists_the_switches(): void
    {
        $this->get('/admin/settings')->assertOk()->assertSee('ميزات الباقة الذهبية');
    }

    private function upload(User $u, int $pid)
    {
        return $this->actingAs($u, 'sanctum')->post("/api/places/{$pid}/photos", ['photo' => UploadedFile::fake()->image('a.jpg', 200, 200)], ['Accept' => 'application/json']);
    }

    public function test_photo_limit_is_5_for_free_15_for_gold_and_follows_the_switch(): void
    {
        Storage::fake('public');
        [$blue, $blueOwner] = $this->place('verified');
        [$gold, $goldOwner] = $this->place('gold');
        foreach (range(1, 5) as $i) {
            $this->upload($blueOwner, $blue)->assertCreated();
        }
        $this->upload($blueOwner, $blue)->assertStatus(422)->assertJsonValidationErrors('photo');

        foreach (range(1, 15) as $i) {
            $this->upload($goldOwner, $gold)->assertCreated();
        }
        $this->upload($goldOwner, $gold)->assertStatus(422);

        // A rejected photo frees a slot; the switch off puts gold back to the free cap.
        Photo::where('place_id', $gold)->first()->forceFill(['status' => 'rejected'])->save();
        $this->upload($goldOwner, $gold)->assertCreated();
        $this->set(['photos_extra' => false])->assertOk();
        $this->upload($goldOwner, $gold)->assertStatus(422);
    }

    public function test_visitor_photos_are_not_counted_in_the_owner_limit(): void
    {
        Storage::fake('public');
        [$blue, $blueOwner] = $this->place('verified');
        $visitor = User::factory()->role(UserRole::User)->create();
        foreach (range(1, 6) as $i) {
            $this->actingAs($visitor, 'sanctum')->post("/api/places/{$blue}/photos", ['photo' => UploadedFile::fake()->image('v.jpg', 200, 200), 'consent' => '1'], ['Accept' => 'application/json'])->assertCreated();
        }
        $this->upload($blueOwner, $blue)->assertCreated();
    }

    public function test_menu_is_owner_only_gold_only_and_follows_the_switch(): void
    {
        [$gold, $owner] = $this->place('gold');
        [$blue, $blueOwner] = $this->place('verified');
        [, $stranger] = $this->place('gold');

        $this->actingAs($blueOwner, 'sanctum')->postJson("/api/places/$blue/menu", ['name' => 'x'])->assertStatus(422);
        $this->actingAs($stranger, 'sanctum')->postJson("/api/places/$gold/menu", ['name' => 'x'])->assertForbidden();
        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/menu", ['name' => 'x', 'price_minor' => -1])->assertStatus(422);

        $id = $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/menu", ['name' => 'تجريبي شاي', 'price_minor' => 1550, 'sort' => 1])
            ->assertCreated()->assertJsonPath('data.price', '15.50')->json('data.id');
        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/menu", ['name' => 'تجريبي قهوة', 'price_minor' => 2000, 'sort' => 0])->assertCreated();
        $this->actingAs($owner, 'sanctum')->patchJson("/api/places/$gold/menu/$id", ['is_available' => false])->assertOk();

        $this->getJson("/api/places/$gold/menu")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'تجريبي قهوة');
        $this->get("/places/$gold")->assertOk()->assertSee('القائمة والأسعار')->assertSee('تجريبي قهوة')->assertDontSee('تجريبي شاي');

        $this->set(['menu' => false])->assertOk();
        $this->getJson("/api/places/$gold/menu")->assertOk()->assertJsonCount(0, 'data');
        $this->get("/places/$gold")->assertOk()->assertDontSee('القائمة والأسعار');
        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/menu", ['name' => 'y'])->assertStatus(422);
        $this->assertSame(2, DB::table('place_menu_items')->where('place_id', $gold)->count());

        $this->assertSame(3, AuditLog::whereIn('action', ['menu.item_added', 'menu.item_changed'])->count());
    }

    public function test_an_owner_cannot_touch_an_item_of_another_place(): void
    {
        [$a, $ownerA] = $this->place('gold');
        [$b] = $this->place('gold');
        $item = PlaceMenuItem::create(['place_id' => $b, 'name' => 'تجريبي']);

        $this->actingAs($ownerA, 'sanctum')->patchJson("/api/places/$a/menu/{$item->id}", ['name' => 'z'])->assertNotFound();
        $this->actingAs($ownerA, 'sanctum')->deleteJson("/api/places/$a/menu/{$item->id}")->assertNotFound();
    }

    public function test_offers_are_owner_only_gold_only_and_follow_the_switch(): void
    {
        [$gold, $owner] = $this->place('gold');
        [$blue, $blueOwner] = $this->place('verified');
        [, $stranger] = $this->place('gold');

        $this->actingAs($blueOwner, 'sanctum')->postJson("/api/places/$blue/offers", ['title' => 'x'])->assertStatus(422);
        $this->actingAs($stranger, 'sanctum')->postJson("/api/places/$gold/offers", ['title' => 'x'])->assertForbidden();
        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/offers", ['title' => 'x', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'])->assertJsonValidationErrors('ends_on');

        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/offers", ['title' => 'تجريبي خصم حالي', 'description' => 'على كل المنيو'])->assertCreated();
        $old = $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/offers", ['title' => 'تجريبي عرض منتهي', 'starts_on' => '2020-01-01', 'ends_on' => '2020-02-01'])->assertCreated()->json('data.id');
        $this->actingAs($owner, 'sanctum')->patchJson("/api/places/$gold/offers/$old", ['is_active' => false])->assertOk();

        // Public list and page show only current active offers.
        $this->getJson("/api/places/$gold/offers")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'تجريبي خصم حالي');
        $this->get("/places/$gold")->assertOk()->assertSee('العروض والخصومات')->assertSee('تجريبي خصم حالي')->assertDontSee('تجريبي عرض منتهي');
        // The owner sees everything, with the enabled flag.
        $this->actingAs($owner, 'sanctum')->getJson("/api/me/places/$gold/offers")->assertOk()->assertJsonPath('enabled', true)->assertJsonCount(2, 'data');

        $this->set(['offers' => false])->assertOk();
        $this->getJson("/api/places/$gold/offers")->assertOk()->assertJsonCount(0, 'data');
        $this->get("/places/$gold")->assertOk()->assertDontSee('العروض والخصومات');
        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$gold/offers", ['title' => 'y'])->assertStatus(422);
        $this->assertSame(2, DB::table('place_offers')->where('place_id', $gold)->count());

        $this->assertSame(3, AuditLog::whereIn('action', ['offer.added', 'offer.changed'])->count());
    }

    public function test_special_hours_beyond_the_free_limit_are_gold_only(): void
    {
        [$gold, $goldOwner] = $this->place('gold');
        [$blue, $blueOwner] = $this->place('verified');

        $ex = fn (int $n) => collect(range(1, $n))->map(fn ($i) => ['date' => '2027-01-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'closed' => true])->all();
        $weekly = [1 => [['open' => '09:00', 'close' => '17:00']]];
        $put = fn ($user, $place, $n) => $this->actingAs($user, 'sanctum')->putJson("/api/places/$place/hours", ['weekly' => $weekly, 'exceptions' => $ex($n)]);

        $put($blueOwner, $blue, 5)->assertOk();
        $put($blueOwner, $blue, 6)->assertStatus(422)->assertJsonValidationErrors('exceptions');
        $put($goldOwner, $gold, 6)->assertOk();

        $this->set(['special_hours' => false])->assertOk();
        $put($goldOwner, $gold, 6)->assertStatus(422);
        // The saved exceptions stay; only new saves beyond the free cap are refused.
        $this->assertSame(6, DB::table('place_hour_exceptions')->where('place_id', $gold)->count());
    }

    public function test_branches_list_the_other_places_of_the_same_account_and_follow_the_switch(): void
    {
        [$gold] = $this->place('gold');
        $acct = Place::find($gold)->claimed_business_account_id;
        $this->insertPlace(['name' => 'تجريبي فرع التجمع', 'claimed_business_account_id' => $acct]);
        $this->insertPlace(['name' => 'تجريبي فرع معلق', 'claimed_business_account_id' => $acct, 'status' => 'pending']);
        [$other] = $this->place('gold');
        [$blue] = $this->place('verified');
        $this->insertPlace(['name' => 'تجريبي فرع أزرق', 'claimed_business_account_id' => Place::find($blue)->claimed_business_account_id]);

        $this->get("/places/$gold")->assertOk()->assertSee('الفروع')->assertSee('تجريبي فرع التجمع')
            ->assertDontSee('تجريبي فرع معلق')->assertDontSee(Place::find($other)->name)->assertDontSee('تجريبي فرع أزرق');
        // A place without the gold badge shows no branch group.
        $this->get("/places/$blue")->assertOk()->assertDontSee('تجريبي فرع أزرق');

        $this->set(['branches' => false])->assertOk();
        $this->get("/places/$gold")->assertOk()->assertDontSee('تجريبي فرع التجمع');
    }

    public function test_team_members_work_on_gold_places_and_editors_cannot_delete(): void
    {
        [$gold, $owner] = $this->place('gold');
        [$blue, $blueOwner] = $this->place('verified');
        $manager = User::factory()->role(UserRole::User)->create();
        $editor = User::factory()->role(UserRole::User)->create();

        // Team management is owner-only and needs a gold place on the account plus the switch.
        $this->actingAs($blueOwner, 'sanctum')->postJson('/api/me/team', ['email' => $manager->email, 'role' => 'manager'])->assertStatus(422);
        $mid = $this->actingAs($owner, 'sanctum')->postJson('/api/me/team', ['email' => $manager->email, 'role' => 'manager'])->assertCreated()->json('data.id');
        $eid = $this->actingAs($owner, 'sanctum')->postJson('/api/me/team', ['email' => $editor->email, 'role' => 'editor'])->assertCreated()->json('data.id');
        $this->actingAs($owner, 'sanctum')->postJson('/api/me/team', ['email' => $manager->email, 'role' => 'editor'])->assertStatus(422);
        $this->actingAs($manager, 'sanctum')->postJson('/api/me/team', ['email' => 'a@b.c', 'role' => 'editor'])->assertForbidden();

        // Members act on the account's gold places; an editor cannot delete, a manager can.
        $item = $this->actingAs($editor, 'sanctum')->postJson("/api/places/$gold/menu", ['name' => 'تجريبي عصير'])->assertCreated()->json('data.id');
        $this->actingAs($editor, 'sanctum')->deleteJson("/api/places/$gold/menu/$item")->assertForbidden();
        $this->actingAs($manager, 'sanctum')->deleteJson("/api/places/$gold/menu/$item")->assertNoContent();

        // Members get nothing on a place that is not gold.
        $this->actingAs($manager, 'sanctum')->postJson("/api/places/$blue/menu", ['name' => 'x'])->assertForbidden();

        // The switch off suspends member access; the rows stay.
        $this->set(['team' => false])->assertOk();
        $this->actingAs($manager, 'sanctum')->postJson("/api/places/$gold/menu", ['name' => 'x'])->assertForbidden();
        $this->assertSame(2, DB::table('business_account_members')->count());

        // Role change and removal are audited.
        $this->set(['team' => true])->assertOk();
        $this->actingAs($owner, 'sanctum')->patchJson("/api/me/team/$eid", ['role' => 'manager'])->assertOk();
        $this->actingAs($owner, 'sanctum')->deleteJson("/api/me/team/$mid")->assertNoContent();
        $this->assertSame(1, AuditLog::where('action', 'team.member_removed')->count());
        $this->assertSame(1, AuditLog::where('action', 'team.member_role_changed')->count());
        $this->assertSame(2, AuditLog::where('action', 'team.member_added')->count());
    }

    public function test_gold_stats_show_the_search_words_and_follow_the_switch(): void
    {
        [$gold, $owner] = $this->place('gold');
        [$blue, $blueOwner] = $this->place('verified');

        PlaceSearchTerm::record([Place::find($gold)], 'قهوة مختصة');
        PlaceSearchTerm::record([Place::find($gold)], 'قهوة مختصة');
        PlaceSearchTerm::record([Place::find($gold)], 'فطار');
        $this->assertEquals(['id', 'place_id', 'term', 'day', 'hits', 'created_at', 'updated_at'], Schema::getColumnListing('place_search_terms'));

        $d = $this->actingAs($owner, 'sanctum')->getJson("/api/me/places/$gold/stats")->assertOk()->json();
        $this->assertSame('قهوة مختصة', $d['search_terms']['top'][0]['term']);
        $this->assertSame(2, $d['search_terms']['top'][0]['hits']);
        $this->assertSame(2, $d['search_terms']['distinct']);
        $this->assertArrayHasKey('view', $d['counters']);

        // A free place has no search words, and another owner never reaches this place.
        $this->actingAs($blueOwner, 'sanctum')->getJson("/api/me/places/$blue/stats")->assertStatus(422)->assertJsonValidationErrors('stats');
        $this->actingAs($blueOwner, 'sanctum')->getJson("/api/me/places/$gold/stats")->assertForbidden();

        // The switch off refuses the screen; the rows stay.
        $this->set(['stats' => false])->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson("/api/me/places/$gold/stats")->assertStatus(422);
        $this->assertSame(3, (int) DB::table('place_search_terms')->sum('hits'));

        // Gold over refuses it too, and the rows are still there.
        $this->set(['stats' => true])->assertOk();
        DB::table('places')->where('id', $gold)->update(['gold_until' => now()->subDay()]);
        $this->actingAs($owner, 'sanctum')->getJson("/api/me/places/$gold/stats")->assertStatus(422);
        $this->assertSame(2, DB::table('place_search_terms')->count());
    }

    public function test_review_priority_puts_gold_rows_first_and_labels_the_official_reply(): void
    {
        [$gold, $owner] = $this->place('gold');
        [$blue] = $this->place('verified');
        $author = User::factory()->role(UserRole::User)->create();

        // The review of the free place is older: the gold one still comes first while the switch is on.
        $old = Review::create(['place_id' => $blue, 'user_id' => $author->id, 'rating' => 4, 'body' => 'تجريبي', 'status' => ModerationStatus::Pending]);
        DB::table('reviews')->where('id', $old->id)->update(['created_at' => now()->subDays(2)]);
        Review::create(['place_id' => $gold, 'user_id' => $author->id, 'rating' => 5, 'body' => 'تجريبي', 'status' => ModerationStatus::Pending]);

        $reviewer = User::factory()->role(UserRole::Reviewer)->create();
        $rows = collect($this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/queue')->assertOk()->json('data'))->where('type', 'review')->values();
        $this->assertSame($gold, $rows[0]['place_id']);
        $this->assertTrue($rows[0]['priority']);
        $this->assertFalse($rows[1]['priority']);

        // The switch off puts the queue back to plain oldest first.
        $this->set(['review_priority' => false])->assertOk();
        $rows = collect($this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/queue')->assertOk()->json('data'))->where('type', 'review')->values();
        $this->assertSame($blue, $rows[0]['place_id']);
        $this->assertFalse($rows[0]['priority']);
        $this->set(['review_priority' => true])->assertOk();

        // The owner's reply is labelled official on a gold place, and a plain reply elsewhere.
        Review::create(['place_id' => $gold, 'user_id' => User::factory()->create()->id, 'rating' => 5, 'body' => 'تجريبي',
            'status' => ModerationStatus::Published, 'owner_reply' => 'شكرًا لزيارتك.']);
        $this->getJson("/api/places/$gold")->assertOk()->assertJsonPath('data.reviews.0.official_reply', true);
        $this->assertStringContainsString('رد رسمي من صاحب المكان', $this->get("/places/$gold")->assertOk()->getContent());

        $this->set(['review_priority' => false])->assertOk();
        $this->getJson("/api/places/$gold")->assertOk()->assertJsonPath('data.reviews.0.official_reply', false);
        $html = $this->get("/places/$gold")->assertOk()->getContent();
        $this->assertStringNotContainsString('رد رسمي من صاحب المكان', $html);
        $this->assertStringContainsString('رد صاحب المكان', $html);
    }

    public function test_an_owner_cannot_touch_an_offer_of_another_place(): void
    {
        [$a, $ownerA] = $this->place('gold');
        [$b] = $this->place('gold');
        $offer = PlaceOffer::create(['place_id' => $b, 'title' => 'تجريبي']);

        $this->actingAs($ownerA, 'sanctum')->patchJson("/api/places/$a/offers/{$offer->id}", ['title' => 'z'])->assertNotFound();
        $this->actingAs($ownerA, 'sanctum')->deleteJson("/api/places/$a/offers/{$offer->id}")->assertNotFound();
    }
}
