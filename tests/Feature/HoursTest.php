<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Place;
use App\Models\User;
use App\Services\OpeningHours;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class HoursTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    private function ownerOf(int $placeId): User
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $a = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'Biz', 'tier' => 'free']);
        DB::table('places')->where('id', $placeId)->update(['claimed_business_account_id' => $a->id]);

        return $u->load('businessAccount');
    }

    private function at(string $cairo): CarbonImmutable
    {
        return CarbonImmutable::parse($cairo, 'Africa/Cairo');
    }

    private function set(int $placeId, array $weekly, array $exceptions = []): void
    {
        $p = Place::findOrFail($placeId);
        app(OpeningHours::class)->replace($p, User::factory()->role(UserRole::Owner)->create(), $weekly, $exceptions);
    }

    private function open(int $id, string $cairo): ?bool
    {
        return app(OpeningHours::class)->status($id, $this->at($cairo))['open'] ?? null;
    }

    public function test_open_now_across_midnight_two_slots_and_a_place_without_hours(): void
    {
        $id = $this->insertPlace();
        // Sunday (7) 10:00 to 02:00 the next morning. Saturday (6) has a lunch break. Friday (5) has no slot: closed.
        $this->set($id, [7 => [['open' => '10:00', 'close' => '02:00']], 6 => [['open' => '09:00', 'close' => '13:00'], ['open' => '17:00', 'close' => '23:00']]]);

        // 2026-12-06 is a Sunday, 2026-12-05 a Saturday, 2026-12-04 a Friday.
        $this->assertSame(7, $this->at('2026-12-06')->dayOfWeekIso);
        $this->assertFalse($this->open($id, '2026-12-06 09:59'));
        $this->assertTrue($this->open($id, '2026-12-06 10:00'));
        $this->assertTrue($this->open($id, '2026-12-06 23:30'));
        $this->assertTrue($this->open($id, '2026-12-07 01:59'), 'still open after midnight');
        $this->assertFalse($this->open($id, '2026-12-07 02:00'), 'closing time is exclusive');
        $this->assertSame('02:00', app(OpeningHours::class)->status($id, $this->at('2026-12-07 01:00'))['until']);

        $this->assertTrue($this->open($id, '2026-12-05 12:59'));
        $this->assertFalse($this->open($id, '2026-12-05 13:30'));
        $this->assertTrue($this->open($id, '2026-12-05 17:30'));
        $this->assertFalse($this->open($id, '2026-12-05 23:00'));
        $this->assertFalse($this->open($id, '2026-12-04 12:00'), 'Friday has no slot');

        // The server works in Cairo time whatever zone the caller's clock carries.
        $this->assertTrue(app(OpeningHours::class)->status($id, CarbonImmutable::parse('2026-12-06 11:00', 'Africa/Cairo')->utc())['open']);

        $none = $this->insertPlace();
        $this->assertNull(app(OpeningHours::class)->status($none, $this->at('2026-12-06 12:00')));
    }

    public function test_holiday_closes_the_day_and_special_hours_replace_the_pattern(): void
    {
        $id = $this->insertPlace();
        $this->set($id, [7 => [['open' => '10:00', 'close' => '02:00']], 1 => [['open' => '09:00', 'close' => '17:00']]], [
            ['date' => '2026-12-13', 'closed' => true, 'note' => 'اجازة'],
            ['date' => '2026-12-14', 'closed' => false, 'open' => '12:00', 'close' => '14:00'],
        ]);
        $this->assertFalse($this->open($id, '2026-12-13 23:00'), 'holiday');
        $this->assertFalse($this->open($id, '2026-12-14 01:00'), 'no spill from a closed holiday');
        $this->assertFalse($this->open($id, '2026-12-14 10:00'), 'special hours replace Monday 09-17');
        $this->assertTrue($this->open($id, '2026-12-14 13:00'));
        $this->assertTrue($this->open($id, '2026-12-20 23:00'), 'the next Sunday is normal again');
    }

    public function test_an_all_day_slot_is_00_00_to_23_59(): void
    {
        $id = $this->insertPlace();
        $this->set($id, [3 => [['open' => '00:00', 'close' => '23:59']]]);
        $this->assertTrue($this->open($id, '2026-12-09 03:00')); // Wednesday
        $this->assertTrue($this->open($id, '2026-12-09 23:59'), 'the all-day slot has no one-minute gap');
        $this->assertFalse($this->open($id, '2026-12-10 00:00'), 'Thursday has no slot');
    }

    public function test_nearby_open_now_filter_and_labels(): void
    {
        $pin = ['latitude' => '30.0450000', 'longitude' => '31.2360000', 'location_status' => 'pinned'];
        $open = $this->insertPlace($pin + ['name' => 'تجريبي مفتوح']);
        $shut = $this->insertPlace($pin + ['name' => 'تجريبي مقفول']);
        $none = $this->insertPlace($pin + ['name' => 'تجريبي بلا ساعات']);
        $all = [7 => [['open' => '10:00', 'close' => '23:00']]];
        $this->set($open, $all);
        $this->set($shut, [7 => [['open' => '10:00', 'close' => '11:00']]]);

        $this->travelTo($this->at('2026-12-06 15:00'));
        $q = '/api/places/nearby?lat=30.0444&lng=31.2357';
        $all = $this->getJson($q)->assertOk();
        $by = collect($all->json('places'))->keyBy('id');
        $this->assertTrue($by[$open]['open_now']);
        $this->assertFalse($by[$shut]['open_now']);
        $this->assertNull($by[$none]['open_now'], 'no hours means no status');

        $f = $this->getJson($q.'&open_now=1')->assertOk();
        $this->assertSame([$open], collect($f->json('places'))->pluck('id')->all());
        $this->travelBack();
    }

    public function test_owner_sets_hours_which_are_audited_and_shown_on_the_page_and_api(): void
    {
        $id = $this->insertPlace(['name' => 'تجريبي ساعات']);
        $owner = $this->ownerOf($id);
        $body = ['weekly' => [7 => [['open' => '10:00', 'close' => '23:00']], 6 => [['open' => '09:00', 'close' => '13:00'], ['open' => '17:00', 'close' => '23:00']]],
            'exceptions' => [['date' => '2026-12-25', 'closed' => true, 'note' => 'اجازة']]];

        $this->putJson("/api/places/{$id}/hours", $body)->assertUnauthorized();
        $stranger = User::factory()->role(UserRole::Owner)->create();
        BusinessAccount::create(['user_id' => $stranger->id, 'display_name' => 'Other', 'tier' => 'free']);
        $this->actingAs($stranger->fresh('businessAccount'), 'sanctum')->putJson("/api/places/{$id}/hours", $body)->assertForbidden();

        $this->travelTo($this->at('2026-12-06 15:00'));
        $this->actingAs($owner, 'sanctum')->putJson("/api/places/{$id}/hours", $body)->assertOk()
            ->assertJsonPath('status.open', true)->assertJsonPath('weekly.6.1.open', '17:00')->assertJsonPath('exceptions.0.date', '2026-12-25');
        $log = AuditLog::where('action', 'place.hours_updated')->first();
        $this->assertNotNull($log);
        $this->assertNotNull($log);

        $api = $this->getJson("/api/places/{$id}")->assertOk();
        $this->assertTrue($api->json('data.open_now'));
        $this->assertSame('23:00', $api->json('data.open_until'));
        $this->get("/places/{$id}")->assertOk()->assertSee('مفتوح دلوقتي')->assertSee('مواعيد العمل')->assertSee('اجازة');

        // replacing with nothing removes the status
        $this->actingAs($owner, 'sanctum')->putJson("/api/places/{$id}/hours", ['weekly' => []])->assertOk();
        $this->get("/places/{$id}")->assertDontSee('مفتوح دلوقتي')->assertDontSee('مقفول دلوقتي');
        $this->travelBack();
    }

    public function test_owner_hours_page_renders_and_posts_to_the_hours_api_only(): void
    {
        $id = $this->insertPlace();
        $this->get("/owner/hours/{$id}")->assertOk()->assertSee('/js/hours.js', false);
        $js = file_get_contents(public_path('js/hours.js'));
        $this->assertStringContainsString("'PUT', `/places/\${id}/hours`", $js);
        $this->assertDoesNotMatchRegularExpression('/geolocation|latitude|longitude/i', $js);
    }

    public function test_bad_hours_are_refused(): void
    {
        $id = $this->insertPlace();
        $o = $this->ownerOf($id);
        $put = fn ($b) => $this->actingAs($o, 'sanctum')->putJson("/api/places/{$id}/hours", $b);
        $s = fn ($a, $b) => ['open' => $a, 'close' => $b];
        $put(['weekly' => [1 => [$s('09:00', '12:00'), $s('13:00', '14:00'), $s('15:00', '16:00')]]])->assertStatus(422);   // three slots
        $put(['weekly' => [1 => [$s('09:00', '12:00'), $s('11:00', '14:00')]]])->assertStatus(422);                         // overlap
        $put(['weekly' => [1 => [$s('20:00', '03:00')], 2 => [$s('02:00', '05:00')]]])->assertStatus(422);                // overnight spill into Monday's slot
        $put(['weekly' => [7 => [$s('20:00', '03:00')], 1 => [$s('02:00', '05:00')]]])->assertStatus(422);                // Sunday spills into Monday (week wraps)
        $put(['weekly' => [1 => [$s('09:00', '09:00')]]])->assertStatus(422);                                               // opens and closes together
        $put(['weekly' => [8 => [$s('09:00', '12:00')]]])->assertStatus(422);                                               // no such weekday
        $put(['weekly' => [1 => [$s('9am', '12:00')]]])->assertStatus(422);                                                 // not HH:MM
        $put(['weekly' => [1 => [$s('09:00', '12:00')]], 'exceptions' => [['date' => '2026-12-25', 'closed' => false]]])->assertStatus(422); // special hours need times
        $this->assertSame(0, DB::table('place_hours')->where('place_id', $id)->count(), 'a refused request changes nothing');
    }

    public function test_database_refuses_a_bad_weekday(): void
    {
        $id = $this->insertPlace();
        $this->assertRejected(fn () => DB::table('place_hours')->insert(['place_id' => $id, 'weekday' => 8, 'slot' => 1, 'opens_at' => '09:00', 'closes_at' => '10:00']));
    }
}
