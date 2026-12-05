<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\PlaceEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class CountersTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    public function test_a_place_page_view_counts_once_per_hour_per_ip_and_stores_no_identity(): void
    {
        $placeId = $this->insertPlace(['location_status' => 'pinned', 'latitude' => 30.045, 'longitude' => 31.236]);

        $this->get("/places/$placeId")->assertOk();
        $this->get("/places/$placeId")->assertOk();

        $this->assertSame(1, PlaceEvent::where('kind', 'view')->count());
        // Nothing identifies the visitor: no IP, no user, no coordinates on the event row.
        $row = DB::table('place_events')->first();
        $this->assertEquals(['id', 'place_id', 'kind', 'created_at'], array_keys((array) $row));
    }

    public function test_tap_events_are_counted_and_limited(): void
    {
        $placeId = $this->insertPlace();

        $this->postJson("/api/places/$placeId/events", ['kind' => 'call'])->assertCreated();
        $this->postJson("/api/places/$placeId/events", ['kind' => 'call'])->assertCreated();
        $this->postJson("/api/places/$placeId/events", ['kind' => 'whatsapp'])->assertCreated();
        $this->postJson("/api/places/$placeId/events", ['kind' => 'pigeon'])->assertStatus(422);

        $this->assertSame(1, PlaceEvent::where('kind', 'call')->count());
        $this->assertSame(1, PlaceEvent::where('kind', 'whatsapp')->count());
    }

    public function test_owner_dashboard_counters_match_the_records(): void
    {
        $placeId = $this->insertPlace();
        $owner = User::factory()->role(UserRole::Owner)->create();
        $a = BusinessAccount::create(['user_id' => $owner->id, 'display_name' => 'Biz', 'tier' => 'free']);
        DB::table('places')->where('id', $placeId)->update(['claimed_business_account_id' => $a->id]);

        $this->get("/places/$placeId");
        $this->postJson("/api/places/$placeId/events", ['kind' => 'call']);
        $this->postJson("/api/places/$placeId/events", ['kind' => 'directions']);
        $this->postJson("/api/places/$placeId/events", ['kind' => 'directions']);

        $stats = $this->actingAs($owner, 'sanctum')->getJson('/api/me/places')->assertOk()->json('places.0.stats');
        $this->assertSame(1, $stats['view']['last_30_days']);
        $this->assertSame(1, $stats['call']['total']);
        $this->assertSame(1, $stats['directions']['total']);
        $this->assertSame(0, $stats['whatsapp']['total']);

        // A plain user has no dashboard.
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/me/places')->assertForbidden();
    }

    public function test_search_words_are_counted_anonymously_and_numbers_are_dropped(): void
    {
        $this->insertPlace(['name' => 'تجريبي قهوة']);

        $this->getJson('/api/places?q='.urlencode('قهوة'))->assertOk();
        $this->getJson('/api/places?q='.urlencode('  قهوة  '))->assertOk();
        $this->assertSame(2, (int) DB::table('place_search_terms')->where('term', 'قهوة')->value('hits'));
        // The row counts a word for a place and a day. Nothing about the visitor is stored.
        $row = (array) DB::table('place_search_terms')->first();
        $this->assertEquals(['id', 'place_id', 'term', 'day', 'hits', 'created_at', 'updated_at'], array_keys($row));

        // Phone numbers, ID numbers, emails and links are never stored.
        foreach (['01001234567', '+201001234567', 'a@b.com', 'https://example.com', '12345', ''] as $bad) {
            $this->getJson('/api/places?q='.urlencode($bad))->assertOk();
        }
        $this->assertSame(1, DB::table('place_search_terms')->distinct()->count('term'));
    }
}
