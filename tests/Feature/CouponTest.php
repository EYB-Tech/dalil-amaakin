<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Coupon;
use App\Models\FeaturedGrant;
use App\Models\Invoice;
use App\Models\User;
use App\Support\AppendOnlyViolation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class CouponTest extends TestCase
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

    private function place(bool $badge = true): int
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي '.$u->id, 'tier' => 'verified']);

        return $this->insertPlace(['name' => 'تجريبي كوبون '.$u->id, 'location_status' => 'pinned', 'latitude' => '30.0450000', 'longitude' => '31.2360000',
            'claimed_business_account_id' => $acct->id] + ($badge ? ['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(3), 'badge_tier' => 'verified'] : []));
    }

    private function make(User $admin, array $over = [])
    {
        return $this->actingAs($admin, 'sanctum')->postJson('/api/admin/coupons', $over + ['type' => 'percent', 'value' => 20, 'max_total_uses' => 5]);
    }

    private function redeem(User $admin, string $code, int $placeId, array $extra = [])
    {
        return $this->actingAs($admin, 'sanctum')->postJson('/api/admin/coupons/redeem', ['code' => $code, 'place_id' => $placeId] + $extra);
    }

    public function test_only_admin_manages_coupons(): void
    {
        $pid = $this->place();
        foreach ([UserRole::Reviewer, UserRole::Owner, UserRole::User] as $role) {
            $u = User::factory()->role($role)->create();
            $this->make($u)->assertForbidden();
            $this->actingAs($u, 'sanctum')->getJson('/api/admin/coupons')->assertForbidden();
            $this->redeem($u, 'ABCD', $pid)->assertForbidden();
        }
    }

    public function test_generated_codes_use_only_the_safe_alphabet(): void
    {
        $admin = $this->admin();
        for ($i = 0; $i < 30; $i++) {
            $code = $this->make($admin)->assertCreated()->json('code');
            $this->assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}$/', $code);
            $this->assertDoesNotMatchRegularExpression('/[IO01]/', $code);
        }
    }

    public function test_manual_codes_are_uppercased_and_validated(): void
    {
        $admin = $this->admin();
        $this->make($admin, ['code' => 'ramadan26'])->assertCreated()->assertJsonPath('code', 'RAMADAN26');
        foreach (['AB', 'HELLO0', 'ONE1', 'IOIO', 'bad-code', 'مرحبا', str_repeat('A', 21)] as $bad) {
            $this->make($admin, ['code' => $bad])->assertStatus(422);
        }
        $this->make($admin, ['code' => 'RAMADAN26'])->assertStatus(422); // duplicate
    }

    public function test_type_and_value_are_bounded(): void
    {
        $admin = $this->admin();
        foreach ([['type' => 'percent', 'value' => 100], ['type' => 'percent', 'value' => 0], ['type' => 'free_period', 'value' => 366], ['type' => 'fixed', 'value' => 0],
            ['type' => 'bogus', 'value' => 5], ['max_total_uses' => 0], ['expires_on' => '2020-01-01']] as $bad) {
            $this->make($admin, $bad)->assertStatus(422);
        }
    }

    public function test_free_period_coupon_gives_a_featured_grant_for_its_days(): void
    {
        $admin = $this->admin();
        $pid = $this->place();
        $code = $this->make($admin, ['type' => 'free_period', 'value' => 45])->json('code');

        $res = $this->redeem($admin, strtolower($code), $pid)->assertCreated();
        $this->assertNull($res->json('invoice'));
        $g = FeaturedGrant::firstOrFail();
        $this->assertSame('coupon', $g->kind->value);
        $this->assertEqualsWithDelta(45, $g->starts_at->diffInDays($g->ends_at), 0.01);
        $this->assertNull($g->invoice_id);
        $this->assertNotNull($g->coupon_redemption_id);
    }

    public function test_a_free_period_coupon_does_not_burn_a_use_when_the_place_is_not_eligible(): void
    {
        $admin = $this->admin();
        $noBadge = $this->place(false);
        $code = $this->make($admin, ['type' => 'free_period', 'value' => 10, 'max_total_uses' => 1])->json('code');

        $this->redeem($admin, $code, $noBadge)->assertStatus(422);
        $this->assertSame(0, (int) Coupon::firstOrFail()->uses_count);
        $this->assertSame(0, DB::table('coupon_redemptions')->count());
        $this->redeem($admin, $code, $this->place())->assertCreated();
    }

    public function test_percent_coupon_makes_a_discounted_invoice(): void
    {
        $admin = $this->admin();
        $pid = $this->place();
        $code = $this->make($admin, ['type' => 'percent', 'value' => 20])->json('code');

        $inv = $this->redeem($admin, $code, $pid, ['list_amount_minor' => 50000])->assertCreated()->json('invoice');
        $this->assertSame(50000, $inv['list_amount_minor']);
        $this->assertSame(10000, $inv['discount_minor']);
        $this->assertSame(40000, $inv['amount_minor']);
        $this->assertSame('issued', $inv['status']);
        $this->assertNotNull($inv['coupon_id']);
    }

    public function test_fixed_coupon_and_the_default_list_price_come_from_the_featured_price_setting(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', ['price_minor' => 80000])->assertOk();
        $code = $this->make($admin, ['type' => 'fixed', 'value' => 15000])->json('code');

        $inv = $this->redeem($admin, $code, $this->place())->assertCreated()->json('invoice');
        $this->assertSame([80000, 15000, 65000], [$inv['list_amount_minor'], $inv['discount_minor'], $inv['amount_minor']]);
    }

    public function test_a_discount_cannot_cover_the_whole_invoice_and_burns_no_use(): void
    {
        $admin = $this->admin();
        $code = $this->make($admin, ['type' => 'fixed', 'value' => 60000, 'max_total_uses' => 1])->json('code');
        $this->redeem($admin, $code, $this->place(), ['list_amount_minor' => 50000])->assertStatus(422);
        $this->assertSame(0, (int) Coupon::firstOrFail()->uses_count);
        $this->assertSame(0, Invoice::count());
    }

    public function test_a_coupon_is_never_applied_twice_to_the_same_place_even_with_uses_left(): void
    {
        $admin = $this->admin();
        $pid = $this->place();
        $code = $this->make($admin, ['max_total_uses' => 50])->json('code');

        $this->redeem($admin, $code, $pid)->assertCreated();
        $this->redeem($admin, $code, $pid)->assertStatus(422);
        $c = Coupon::firstOrFail();
        $this->assertSame(1, (int) $c->uses_count, 'the failed second try must not burn a use');
        $this->assertSame(1, Invoice::count());
        $this->redeem($admin, $code, $this->place())->assertCreated();
    }

    public function test_the_coupon_closes_by_itself_when_the_count_runs_out(): void
    {
        $admin = $this->admin();
        $code = $this->make($admin, ['max_total_uses' => 2])->json('code');
        $this->redeem($admin, $code, $this->place())->assertCreated();
        $this->redeem($admin, $code, $this->place())->assertCreated()->assertJsonPath('coupon.state', 'exhausted');
        $this->redeem($admin, $code, $this->place())->assertStatus(422);
        $this->assertSame(2, (int) Coupon::firstOrFail()->uses_count);
    }

    public function test_an_expired_coupon_cannot_be_used(): void
    {
        $admin = $this->admin();
        $code = $this->make($admin, ['expires_on' => now()->addDays(2)->toDateString()])->json('code');
        $this->redeem($admin, $code, $this->place())->assertCreated();

        Carbon::setTestNow(now()->addDays(4));
        $this->redeem($admin, $code, $this->place())->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/coupons')->assertJsonPath('data.0.state', 'expired');
    }

    public function test_a_disabled_coupon_cannot_be_used_and_can_be_switched_back_on(): void
    {
        $admin = $this->admin();
        $c = $this->make($admin)->json();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/coupons/{$c['id']}/disable")->assertOk()->assertJsonPath('state', 'disabled');
        $this->redeem($admin, $c['code'], $this->place())->assertStatus(422);
        $this->assertSame(0, DB::table('coupon_redemptions')->count());

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/coupons/{$c['id']}/enable")->assertOk()->assertJsonPath('state', 'active');
        $this->redeem($admin, $c['code'], $this->place())->assertCreated();
        $this->assertSame(1, AuditLog::where('action', 'coupon.disabled')->count());
        $this->assertSame(1, AuditLog::where('action', 'coupon.enabled')->count());
    }

    public function test_unknown_code_is_refused(): void
    {
        $this->redeem($this->admin(), 'NOSUCHCODE', $this->place())->assertStatus(422);
    }

    public function test_every_use_is_audited_with_who_which_place_and_which_invoice(): void
    {
        $admin = $this->admin();
        $pid = $this->place();
        $code = $this->make($admin)->json('code');
        $inv = $this->redeem($admin, $code, $pid)->assertCreated()->json('invoice');

        $log = AuditLog::where('action', 'coupon.redeemed')->firstOrFail();
        $this->assertSame($admin->id, (int) $log->actor_id);
        $this->assertSame($pid, $log->after['place_id']);
        $this->assertSame($inv['id'], $log->after['invoice_id']);
        $this->assertSame($admin->id, $log->after['redeemed_by']);
        $this->assertNotNull($log->after['business_account_id']);

        $row = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/coupons/'.Coupon::firstOrFail()->id.'/redemptions')->assertOk()->json('data.0');
        $this->assertSame([$pid, $inv['id'], $admin->id], [$row['place_id'], $row['invoice_id'], $row['redeemed_by']]);
    }

    public function test_a_coupon_invoice_cannot_be_edited_after_it_is_created(): void
    {
        $admin = $this->admin();
        $code = $this->make($admin)->json('code');
        $id = $this->redeem($admin, $code, $this->place())->assertCreated()->json('invoice.id');
        $invoice = Invoice::findOrFail($id);

        foreach (['amount_minor' => 1, 'discount_minor' => 99999, 'list_amount_minor' => 5, 'description' => 'x', 'place_id' => null, 'coupon_id' => null] as $col => $val) {
            try {
                $invoice->forceFill([$col => $val])->save();
                $this->fail("Invoice column $col was editable.");
            } catch (AppendOnlyViolation) {
                $invoice->refresh();
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(AppendOnlyViolation::class);
        $invoice->delete();
    }

    public function test_status_still_moves_on_a_coupon_invoice(): void
    {
        $admin = $this->admin();
        $code = $this->make($admin)->json('code');
        $id = $this->redeem($admin, $code, $this->place())->json('invoice.id');
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/$id/paid", ['payment_method' => 'cash'])->assertOk()->assertJsonPath('status', 'paid');
    }

    public function test_the_database_refuses_bad_coupon_rows(): void
    {
        $admin = $this->admin();
        $base = ['type' => 'percent', 'value' => 10, 'max_total_uses' => 1, 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()];
        foreach ([['code' => 'ABC'], ['code' => 'abcd2345'], ['code' => 'OOOO1111'], ['code' => 'GRAPE234', 'value' => 100],
            ['code' => 'GRAPE234', 'uses_count' => 2], ['code' => 'GRAPE234', 'max_total_uses' => 0], ['code' => 'GRAPE234', 'type' => 'free_period', 'value' => 400]] as $bad) {
            try {
                DB::table('coupons')->insert($bad + $base);
                $this->fail('The database accepted a bad coupon row: '.json_encode($bad));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        DB::table('coupons')->insert(['code' => 'GRAPE234'] + $base);
        $couponId = DB::table('coupons')->value('id');
        $pid = $this->place();
        $row = ['coupon_id' => $couponId, 'place_id' => $pid, 'redeemed_by' => $admin->id, 'redeemed_at' => now()];
        DB::table('coupon_redemptions')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('coupon_redemptions')->insert($row); // same coupon, same place
    }

    public function test_admin_page_renders(): void
    {
        $this->get('/admin/coupons')->assertOk()->assertSee('الكوبونات');
    }

    public function test_admin_pages_never_show_raw_english_errors(): void
    {
        foreach (['coupons', 'featured', 'billing'] as $page) {
            $html = file_get_contents(resource_path("views/pages/$page.blade.php"));
            $this->assertStringContainsString('admin-errors.js', $html);
            $this->assertStringNotContainsString('x.data?.message', $html, "$page shows raw API messages");
        }
    }

    public function test_the_price_is_frozen_when_the_coupon_is_applied_not_when_it_is_read(): void
    {
        $admin = $this->admin();
        $code = $this->make($admin, ['type' => 'fixed', 'value' => 10000, 'max_total_uses' => 5])->json('code');

        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', ['price_minor' => 50000])->assertOk();
        $first = $this->redeem($admin, $code, $this->place())->assertCreated()->json('invoice');
        $this->assertSame([50000, 10000, 40000], [$first['list_amount_minor'], $first['discount_minor'], $first['amount_minor']]);

        // The admin raises the Featured price afterwards. The old invoice must not move, in any read path.
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/featured/settings', ['price_minor' => 90000])->assertOk();
        $listed = collect($this->actingAs($admin, 'sanctum')->getJson('/api/admin/invoices')->json('data'))->firstWhere('id', $first['id']);
        $this->assertSame([50000, 10000, 40000], [$listed['list_amount_minor'], $listed['discount_minor'], $listed['amount_minor']]);
        $row = DB::table('invoices')->where('id', $first['id'])->first();
        $this->assertSame([50000, 10000, 40000], [(int) $row->list_amount_minor, (int) $row->discount_minor, (int) $row->amount_minor]);
        $this->assertSame(10000, (int) DB::table('coupon_redemptions')->value('discount_minor'));

        // A new use takes the new price.
        $second = $this->redeem($admin, $code, $this->place())->assertCreated()->json('invoice');
        $this->assertSame([90000, 10000, 80000], [$second['list_amount_minor'], $second['discount_minor'], $second['amount_minor']]);
    }
}
