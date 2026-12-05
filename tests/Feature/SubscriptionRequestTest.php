<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\FeaturedGrant;
use App\Models\Invoice;
use App\Models\SubscriptionRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class SubscriptionRequestTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    /** @return array{0: User, 1: int} */
    private function ownerWithPlace(bool $badge = true): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي '.$u->id, 'tier' => 'verified']);
        $pid = $this->insertPlace(['name' => 'تجريبي اشتراك '.$u->id, 'location_status' => 'pinned', 'latitude' => '30.0450000', 'longitude' => '31.2360000',
            'claimed_business_account_id' => $acct->id] + ($badge ? ['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(3), 'badge_tier' => 'verified'] : []));

        return [$u, $pid];
    }

    private function admin(): User
    {
        return User::factory()->role(UserRole::Admin)->create();
    }

    private function coupon(array $over = []): Coupon
    {
        return Coupon::create($over + ['code' => 'ABCD2345', 'type' => 'percent', 'value' => 20, 'max_total_uses' => 5, 'created_by' => $this->admin()->id]);
    }

    private function submit(User $u, int $pid, ?string $code = null)
    {
        return $this->actingAs($u, 'sanctum')->postJson("/api/places/{$pid}/subscription-requests", ['coupon_code' => $code]);
    }

    public function test_a_request_without_a_code_is_pending_and_changes_nothing(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $this->submit($u, $pid)->assertCreated()->assertJsonPath('status', 'pending');
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, FeaturedGrant::count());
        $this->assertSame(1, AuditLog::where('action', 'subscription_request.created')->count());
    }

    public function test_a_code_is_checked_but_not_consumed_when_the_owner_submits(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $c = $this->coupon();
        $this->submit($u, $pid, ' abcd2345 ')->assertCreated();
        $this->assertSame(0, (int) $c->fresh()->uses_count);
        $this->assertSame(0, CouponRedemption::count());
        $this->assertSame('ABCD2345', SubscriptionRequest::first()->coupon_code);
    }

    public function test_every_bad_code_gets_the_same_answer(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $this->coupon(['code' => 'AFFX2345', 'enabled' => false]);
        $this->coupon(['code' => 'EXPX2345', 'expires_at' => now()->subDay()]);
        $this->coupon(['code' => 'FULX2345', 'max_total_uses' => 1, 'uses_count' => 1]);
        $answers = [];
        foreach (['NXPE2345', 'AFFX2345', 'EXPX2345', 'FULX2345', 'bad code!'] as $code) {
            $r = $this->submit($u, $pid, $code)->assertStatus(422);
            $answers[] = $r->json('errors');
        }
        $this->assertCount(1, array_unique(array_map('json_encode', $answers)), 'codes must not reveal which ones exist');
        $this->assertSame(0, SubscriptionRequest::count());
    }

    public function test_a_code_already_used_on_this_place_is_refused_like_any_other(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $c = $this->coupon();
        $this->submit($u, $pid, 'ABCD2345')->assertCreated();
        $req = SubscriptionRequest::first();
        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertOk();
        $this->submit($u, $pid, 'ABCD2345')->assertStatus(422)->assertJsonValidationErrors('coupon_code');
        $this->assertSame(1, (int) $c->fresh()->uses_count);
    }

    public function test_only_the_owner_of_the_place_can_ask_and_one_pending_per_place(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        [$other] = $this->ownerWithPlace();
        $this->submit($other, $pid)->assertForbidden();
        $visitor = User::factory()->role(UserRole::User)->create();
        $this->submit($visitor, $pid)->assertForbidden();
        $this->submit($u, $pid)->assertCreated();
        $this->submit($u, $pid)->assertStatus(422)->assertJsonValidationErrors('place');
        $this->assertSame(1, SubscriptionRequest::count());
    }

    public function test_approval_consumes_the_coupon_once_and_issues_the_discounted_invoice(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $c = $this->coupon();
        $this->submit($u, $pid, 'ABCD2345')->assertCreated();
        $req = SubscriptionRequest::first();
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(1, (int) $c->fresh()->uses_count);
        $inv = Invoice::sole();
        $this->assertSame(50000, (int) $inv->list_amount_minor);
        $this->assertSame(40000, (int) $inv->amount_minor);
        $this->assertSame($inv->id, $req->fresh()->invoice_id);
        $this->assertSame(1, AuditLog::where('action', 'subscription_request.approved')->count());
        $this->assertSame(1, AuditLog::where('action', 'coupon.redeemed')->count());

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertStatus(422);
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, (int) $c->fresh()->uses_count);
    }

    public function test_a_free_period_code_gives_a_grant_and_no_invoice(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $this->coupon(['code' => 'FREE2345', 'type' => 'free_period', 'value' => 30]);
        $this->submit($u, $pid, 'FREE2345')->assertCreated();
        $req = SubscriptionRequest::first();
        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertOk();
        $this->assertSame(0, Invoice::count());
        $this->assertSame('coupon', FeaturedGrant::sole()->kind->value);
        $this->assertNotNull($req->fresh()->featured_grant_id);
    }

    public function test_without_a_code_approval_issues_an_invoice_at_the_list_price(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $this->submit($u, $pid)->assertCreated();
        $req = SubscriptionRequest::first();
        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertOk();
        $inv = Invoice::sole();
        $this->assertSame(50000, (int) $inv->amount_minor);
        $this->assertNull($inv->coupon_id);
    }

    public function test_a_code_that_stopped_working_blocks_approval_until_the_admin_drops_it(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $c = $this->coupon();
        $this->submit($u, $pid, 'ABCD2345')->assertCreated();
        $req = SubscriptionRequest::first();
        $c->forceFill(['enabled' => false])->save();
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertStatus(422);
        $this->assertSame('pending', $req->fresh()->status);
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, (int) $c->fresh()->uses_count);

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve", ['drop_coupon' => true])->assertOk()->assertJsonPath('coupon_dropped', true);
        $this->assertSame(50000, (int) Invoice::sole()->amount_minor);
        $this->assertSame(0, (int) $c->fresh()->uses_count);
    }

    public function test_a_failed_approval_rolls_back_the_coupon_use(): void
    {
        [$u, $pid] = $this->ownerWithPlace(badge: false);
        $c = $this->coupon(['code' => 'FREE2345', 'type' => 'free_period', 'value' => 30]);
        $this->submit($u, $pid, 'FREE2345')->assertCreated();
        $req = SubscriptionRequest::first();
        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertStatus(422);
        $this->assertSame(0, (int) $c->fresh()->uses_count);
        $this->assertSame(0, CouponRedemption::count());
        $this->assertSame('pending', $req->fresh()->status);
    }

    public function test_reject_and_cancel_end_the_request_and_free_the_place_for_a_new_one(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $admin = $this->admin();
        $this->submit($u, $pid)->assertCreated();
        $req = SubscriptionRequest::first();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/reject", [])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/reject", ['reason' => 'بيانات ناقصة'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(1, AuditLog::where('action', 'subscription_request.rejected')->count());

        $this->submit($u, $pid)->assertCreated();
        $second = SubscriptionRequest::orderByDesc('id')->first();
        $this->actingAs($u, 'sanctum')->postJson("/api/subscription-requests/{$second->id}/cancel")->assertOk()->assertJsonPath('status', 'canceled');
        $this->actingAs($u, 'sanctum')->postJson("/api/subscription-requests/{$second->id}/cancel")->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/subscription-requests/{$second->id}/approve")->assertStatus(422);
    }

    public function test_an_owner_cannot_cancel_or_see_another_owners_request(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        [$other] = $this->ownerWithPlace();
        $this->submit($u, $pid)->assertCreated();
        $req = SubscriptionRequest::first();
        $this->actingAs($other, 'sanctum')->postJson("/api/subscription-requests/{$req->id}/cancel")->assertForbidden();
        $this->actingAs($other, 'sanctum')->getJson('/api/me/subscription-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($u, 'sanctum')->getJson('/api/me/subscription-requests')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_only_admin_decides_requests(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $this->submit($u, $pid)->assertCreated();
        $req = SubscriptionRequest::first();
        foreach ([UserRole::Owner, UserRole::Reviewer, UserRole::User] as $role) {
            $x = User::factory()->role($role)->create();
            $this->actingAs($x, 'sanctum')->getJson('/api/admin/subscription-requests')->assertForbidden();
            $this->actingAs($x, 'sanctum')->postJson("/api/admin/subscription-requests/{$req->id}/approve")->assertForbidden();
        }
        $this->assertSame('pending', $req->fresh()->status);
    }

    public function test_the_database_allows_only_one_pending_request_per_place(): void
    {
        [$u, $pid] = $this->ownerWithPlace();
        $acct = $u->businessAccount;
        $row = ['place_id' => $pid, 'business_account_id' => $acct->id, 'requested_by' => $u->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
        DB::table('subscription_requests')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('subscription_requests')->insert($row);
    }

    public function test_the_pages_load_in_arabic_and_use_the_error_mapper(): void
    {
        $html = $this->get('/admin/subscriptions')->assertOk()->getContent();
        $this->assertStringContainsString('admin-errors.js', $html);
        $this->get('/owner')->assertOk()->assertSee('اشتراك مميز');
    }
}
