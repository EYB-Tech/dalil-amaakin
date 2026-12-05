<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\Place;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class Phase1Test extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    private const LAT = 30.0444;

    private const LNG = 31.2357;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    private function pinned(array $attrs = []): int
    {
        return $this->insertPlace($attrs + ['latitude' => '30.0450000', 'longitude' => '31.2360000', 'location_status' => 'pinned']);
    }

    private function nearby(array $q = []): TestResponse
    {
        return $this->getJson('/api/places/nearby?'.http_build_query($q + ['lat' => self::LAT, 'lng' => self::LNG]));
    }

    private function owner(): User
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'Biz', 'tier' => 'free']);

        return $u->load('businessAccount');
    }

    private function reviewer(): User
    {
        return User::factory()->role(UserRole::Reviewer)->create();
    }

    private function approvedOwnerOf(int $placeId): User
    {
        $o = $this->owner();
        DB::table('places')->where('id', $placeId)->update(['claimed_business_account_id' => $o->businessAccount->id]);

        return $o;
    }

    // ---- nearby ----

    public function test_nearby_returns_only_pinned_published_places_in_active_governorates_sorted_by_distance(): void
    {
        $near = $this->pinned(['name' => 'near']);
        $far = $this->pinned(['name' => 'far', 'latitude' => '30.0500000', 'longitude' => '31.2400000']);
        $this->insertPlace(['name' => 'nopin']);
        $this->pinned(['name' => 'closed', 'status' => 'closed']);
        $this->pinned(['name' => 'review', 'location_status' => 'needs_review']);
        $this->pinned(['name' => 'pending', 'status' => 'pending']);
        $this->pinned(['name' => 'other-gov', 'governorate_id' => DB::table('governorates')->where('slug', 'giza')->value('id')]);

        $r = $this->nearby()->assertOk();
        $this->assertSame([$near, $far], array_column($r->json('places'), 'id'));
        $this->assertSame($r->json('places')[0]['distance_m'] <= $r->json('places')[1]['distance_m'], true);
        $this->assertFalse($r->json('outside_coverage'));
    }

    public function test_nothing_outside_the_active_governorate_is_ever_returned_even_next_door(): void
    {
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => false]);
        $this->pinned();
        $this->nearby()->assertOk()->assertJsonCount(0, 'places')->assertJsonPath('outside_coverage', true);
    }

    public function test_a_visitor_far_from_every_live_place_is_told_they_are_outside_coverage(): void
    {
        $this->pinned();
        $this->nearby(['lat' => 31.2001, 'lng' => 29.9187])->assertOk()->assertJsonPath('outside_coverage', true); // Alexandria
        $this->nearby(['radius' => 100, 'lat' => 30.06, 'lng' => 31.26])->assertOk()->assertJsonPath('outside_coverage', false); // nearby, just nothing within 100 m
    }

    public function test_category_filter_and_radius(): void
    {
        $cat = DB::table('categories')->where('slug', 'cafes')->value('id');
        $this->pinned(['category_id' => $cat]);
        $this->pinned();
        $this->pinned(['latitude' => '30.0600000', 'longitude' => '31.2600000']); // about 2.7 km away
        $this->nearby(['category' => $cat])->assertJsonCount(1, 'places');
        $this->nearby()->assertJsonCount(2, 'places');
        $this->nearby(['radius' => 5000])->assertJsonCount(3, 'places');
    }

    public function test_low_accuracy_is_flagged_and_bad_input_is_rejected(): void
    {
        $this->nearby(['accuracy' => 250])->assertOk()->assertJsonPath('accuracy_warning', true)->assertJsonPath('accuracy_m', 250);
        $this->nearby(['accuracy' => 20])->assertJsonPath('accuracy_warning', false);
        $this->getJson('/api/places/nearby')->assertUnprocessable();
        $this->getJson('/api/places/nearby?lat=95&lng=31')->assertUnprocessable();
        $this->getJson('/api/places/nearby?lat=abc&lng=31')->assertUnprocessable();
        $this->nearby(['radius' => 99999])->assertUnprocessable();
    }

    public function test_the_visitor_location_is_not_stored_anywhere(): void
    {
        $this->pinned();
        $before = [DB::table('audit_log')->count(), DB::table('reports')->count()];
        $this->nearby(['lat' => 30.123456, 'lng' => 31.654321])->assertOk();

        $this->assertSame($before, [DB::table('audit_log')->count(), DB::table('reports')->count()]);
        $dump = json_encode([DB::table('audit_log')->get(), DB::table('sessions')->get(), DB::table('cache')->get()]);
        $this->assertStringNotContainsString('30.123456', $dump);
    }

    public function test_nearby_is_fast_on_5000_places_through_the_api(): void
    {
        $cat = DB::table('categories')->value('id');
        $gov = DB::table('governorates')->where('slug', 'cairo')->value('id');
        DB::statement('SET SESSION cte_max_recursion_depth = 6000');
        DB::statement("INSERT INTO places (name, category_id, governorate_id, status, location_status, source, latitude, longitude, created_at, updated_at)
            WITH RECURSIVE seq (g) AS (SELECT 1 UNION ALL SELECT g + 1 FROM seq WHERE g < 5000)
            SELECT CONCAT('p', g), ?, ?, 'published', 'pinned', 'seed', ROUND(29.85 + RAND() * 0.4, 7), ROUND(31.05 + RAND() * 0.4, 7), NOW(), NOW() FROM seq", [$cat, $gov]);
        DB::statement('ANALYZE TABLE places');

        $this->nearby()->assertOk(); // warm
        $t = hrtime(true);
        $this->nearby(['radius' => 3000])->assertOk();
        $ms = (hrtime(true) - $t) / 1e6;
        $this->assertLessThan(300, $ms, "nearby API took {$ms} ms");
    }

    public function test_browse_search_and_detail(): void
    {
        DB::table('governorates')->where('slug', 'aswan')->update(['is_active' => false]); // the seeder starts Aswan on; this test counts one active governorate
        $id = $this->pinned(['name' => 'مخبز السلام']);
        $this->insertPlace(['name' => 'hidden', 'status' => 'draft']);
        $this->getJson('/api/places?q='.urlencode('السلام'))->assertJsonCount(1, 'data');
        $this->getJson('/api/places?q=%25')->assertJsonCount(0, 'data'); // wildcard is escaped
        $this->getJson("/api/places/{$id}")->assertOk()->assertJsonPath('data.name', 'مخبز السلام');
        $this->getJson('/api/places/'.DB::table('places')->where('name', 'hidden')->value('id'))->assertNotFound();
        $this->getJson('/api/categories')->assertOk();
        $this->getJson('/api/areas')->assertOk()->assertJsonCount(1, 'governorates');
    }

    // ---- claims ----

    public function test_owner_claims_and_cannot_stack_or_claim_an_owned_place(): void
    {
        $place = $this->pinned();
        Sanctum::actingAs($owner = $this->owner());
        $this->postJson("/api/places/{$place}/claims", ['evidence_note' => 'my shop'])->assertCreated();
        $this->postJson("/api/places/{$place}/claims")->assertUnprocessable();

        Sanctum::actingAs($this->owner());
        $owned = $this->pinned();
        DB::table('places')->where('id', $owned)->update(['claimed_business_account_id' => $owner->businessAccount->id]);
        $this->postJson("/api/places/{$owned}/claims")->assertUnprocessable();
    }

    public function test_only_owners_can_claim(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/places/'.$this->pinned().'/claims')->assertForbidden();
    }

    public function test_approval_needs_a_recorded_confirmation_call(): void
    {
        $place = $this->pinned();
        Sanctum::actingAs($this->owner());
        $claim = $this->postJson("/api/places/{$place}/claims")->json('id');

        Sanctum::actingAs($this->reviewer());
        foreach (['not_done', 'no_answer', 'denied'] as $result) {
            $this->postJson("/api/admin/claims/{$claim}/decision", ['decision' => 'approve', 'callback_result' => $result])->assertUnprocessable();
        }
        $this->assertNull(Place::find($place)->claimed_business_account_id);

        $this->postJson("/api/admin/claims/{$claim}/decision", ['decision' => 'approve', 'callback_result' => 'reached_confirmed'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertNotNull(Place::find($place)->claimed_business_account_id);
        $row = DB::table('claims')->find($claim);
        $this->assertSame('reached_confirmed', $row->callback_result);
        $this->assertNotNull($row->callback_at);
        $this->assertNotNull(DB::table('audit_log')->where('action', 'claim.approved')->first());
    }

    public function test_the_database_also_refuses_an_approval_without_a_call(): void
    {
        $place = $this->pinned();
        $acct = $this->owner()->businessAccount->id;
        $this->expectException(QueryException::class);
        DB::table('claims')->insert(['place_id' => $place, 'business_account_id' => $acct, 'status' => 'approved', 'decided_by' => $this->reviewer()->id,
            'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_only_one_claim_can_be_approved_per_place_and_revoking_frees_it(): void
    {
        $place = $this->pinned();
        Sanctum::actingAs($a = $this->owner());
        $c1 = $this->postJson("/api/places/{$place}/claims")->json('id');
        Sanctum::actingAs($this->owner());
        $c2 = $this->postJson("/api/places/{$place}/claims")->json('id');

        Sanctum::actingAs($this->reviewer());
        $ok = ['callback_result' => 'reached_confirmed'];
        $this->postJson("/api/admin/claims/{$c1}/decision", ['decision' => 'approve'] + $ok)->assertOk();
        $this->postJson("/api/admin/claims/{$c2}/decision", ['decision' => 'approve'] + $ok)->assertStatus(409);

        $this->postJson("/api/admin/claims/{$c1}/decision", ['decision' => 'revoke'] + $ok)->assertUnprocessable(); // reason required
        $this->postJson("/api/admin/claims/{$c1}/decision", ['decision' => 'revoke', 'reason' => 'real owner appeared'] + $ok)->assertOk();
        $this->assertNull(Place::find($place)->claimed_business_account_id);
        $this->postJson("/api/admin/claims/{$c2}/decision", ['decision' => 'approve'] + $ok)->assertOk();
        $this->assertSame(1, DB::table('claims')->where('place_id', $place)->where('status', 'approved')->count());
    }

    public function test_a_reviewer_cannot_decide_their_own_claim(): void
    {
        $place = $this->pinned();
        $u = User::factory()->role(UserRole::Reviewer)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'x', 'tier' => 'free']);
        $claim = DB::table('claims')->insertGetId(['place_id' => $place, 'business_account_id' => $acct->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($u);
        $this->postJson("/api/admin/claims/{$claim}/decision", ['decision' => 'approve', 'callback_result' => 'reached_confirmed'])->assertForbidden();
    }

    public function test_review_endpoints_are_closed_to_owners_and_visitors(): void
    {
        $this->getJson('/api/admin/queue')->assertUnauthorized();
        Sanctum::actingAs($this->owner());
        $this->getJson('/api/admin/queue')->assertForbidden();
    }

    public function test_adding_a_new_place_creates_a_pending_place_and_claim_and_approval_publishes_it(): void
    {
        Sanctum::actingAs($this->owner());
        $payload = ['name' => 'Cafe Nile', 'category_id' => DB::table('categories')->value('id'), 'governorate_id' => DB::table('governorates')->where('slug', 'cairo')->value('id'), 'phone' => '+201012345678'];
        $id = $this->postJson('/api/places', $payload)->assertCreated()->json('data.id');
        $this->getJson("/api/places/{$id}")->assertNotFound(); // not public yet

        Sanctum::actingAs($this->reviewer());
        $claim = DB::table('claims')->where('place_id', $id)->value('id');
        $this->postJson("/api/admin/claims/{$claim}/decision", ['decision' => 'approve', 'callback_result' => 'reached_confirmed'])->assertOk();
        $this->getJson("/api/places/{$id}")->assertOk();
    }

    // ---- edits and pin ----

    public function test_name_and_phone_edits_wait_for_review_and_are_audited(): void
    {
        $id = $this->pinned(['name' => 'Old', 'phone' => '+201000000001']);
        Sanctum::actingAs($this->approvedOwnerOf($id));

        $this->patchJson("/api/places/{$id}", ['name' => 'New', 'phone' => '+201000000002', 'website' => 'https://example.com'])->assertStatus(202)->assertJsonCount(2, 'pending_edit_ids');
        $p = Place::find($id);
        $this->assertSame('Old', $p->name);
        $this->assertSame('+201000000001', $p->phone);
        $this->assertSame('https://example.com', $p->website); // non-sensitive field applies, audited
        $this->assertSame(2, DB::table('place_edits')->where('place_id', $id)->where('status', 'pending')->count());
        $this->assertSame(2, DB::table('audit_log')->where('action', 'place.edit_proposed')->count());
        $this->assertSame(1, DB::table('audit_log')->where('action', 'place.updated')->count());

        Sanctum::actingAs($this->reviewer());
        $queue = $this->getJson('/api/admin/queue')->assertOk()->json('data');
        $this->assertCount(2, $queue);
        $nameEdit = collect($queue)->firstWhere('field', 'name')['id'];
        $phoneEdit = collect($queue)->firstWhere('field', 'phone')['id'];

        $this->postJson("/api/admin/edits/{$nameEdit}/decision", ['decision' => 'approve'])->assertOk();
        $this->postJson("/api/admin/edits/{$phoneEdit}/decision", ['decision' => 'reject'])->assertUnprocessable();
        $this->postJson("/api/admin/edits/{$phoneEdit}/decision", ['decision' => 'reject', 'reason' => 'number does not match call'])->assertOk();
        $this->postJson("/api/admin/edits/{$phoneEdit}/decision", ['decision' => 'reject', 'reason' => 'again'])->assertStatus(409);

        $p = Place::find($id);
        $this->assertSame('New', $p->name);
        $this->assertSame('+201000000001', $p->phone);
        $this->assertSame(['place.edit_approved', 'place.edit_rejected'], DB::table('audit_log')->whereIn('action', ['place.edit_approved', 'place.edit_rejected'])->orderBy('id')->pluck('action')->all());
    }

    public function test_only_the_approved_owner_may_edit(): void
    {
        $id = $this->pinned();
        $this->approvedOwnerOf($id);
        Sanctum::actingAs($this->owner());
        $this->patchJson("/api/places/{$id}", ['name' => 'Hijack'])->assertForbidden();
        $this->putJson("/api/places/{$id}/location", ['latitude' => 30.1, 'longitude' => 31.1])->assertForbidden();
        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/places/{$id}", ['name' => 'Hijack'])->assertForbidden();
    }

    public function test_the_first_pin_is_reviewed_before_the_place_enters_nearby(): void
    {
        $id = $this->insertPlace();
        Sanctum::actingAs($this->approvedOwnerOf($id));
        $this->putJson("/api/places/{$id}/location", ['latitude' => 30.0450, 'longitude' => 31.2360])->assertStatus(202)->assertJsonPath('drift_m', null);
        $this->nearby()->assertJsonCount(0, 'places');

        Sanctum::actingAs($this->reviewer());
        $edit = DB::table('place_edits')->where('place_id', $id)->value('id');
        $this->postJson("/api/admin/edits/{$edit}/decision", ['decision' => 'approve'])->assertOk();
        $this->nearby()->assertJsonCount(1, 'places');
        $this->assertSame('pinned', Place::find($id)->location_status->value);
    }

    public function test_a_pin_move_over_200m_pulls_the_place_from_nearby_until_review(): void
    {
        $id = $this->pinned();
        Sanctum::actingAs($this->approvedOwnerOf($id));

        $this->putJson("/api/places/{$id}/location", ['latitude' => 30.0452, 'longitude' => 31.2362])->assertStatus(202)->assertJsonPath('needs_review', false);
        $this->nearby()->assertJsonCount(1, 'places'); // small move: still listed at the registered point

        $r = $this->putJson("/api/places/{$id}/location", ['latitude' => 30.0600, 'longitude' => 31.2600])->assertStatus(202);
        $this->assertGreaterThan(200, $r->json('drift_m'));
        $this->assertTrue($r->json('needs_review'));
        $this->nearby()->assertJsonCount(0, 'places');
        $this->assertNotNull(DB::table('audit_log')->where('action', 'place.pin_drift_flagged')->first());

        Sanctum::actingAs($this->reviewer());
        $edit = DB::table('place_edits')->where('place_id', $id)->where('new_value', 'like', '30.0600000%')->value('id');
        $this->postJson("/api/admin/edits/{$edit}/decision", ['decision' => 'reject', 'reason' => 'too far from the address'])->assertOk();
        $this->assertSame('pinned', Place::find($id)->location_status->value);
        $this->assertSame('30.0450000', Place::find($id)->latitude);
        $this->nearby()->assertJsonCount(1, 'places');
    }

    public function test_pin_validation(): void
    {
        $id = $this->pinned();
        Sanctum::actingAs($this->approvedOwnerOf($id));
        $this->putJson("/api/places/{$id}/location", ['latitude' => 99, 'longitude' => 31])->assertUnprocessable();
        $this->putJson("/api/places/{$id}/location", [])->assertUnprocessable();
    }

    public function test_reports_are_accepted_from_visitors(): void
    {
        $id = $this->pinned();
        $this->postJson("/api/places/{$id}/reports", ['reason' => 'closed down'])->assertCreated();
        $this->postJson("/api/places/{$id}/reports", [])->assertUnprocessable();
        $this->assertSame(1, DB::table('reports')->where('place_id', $id)->whereNull('reporter_id')->count());
    }
}
