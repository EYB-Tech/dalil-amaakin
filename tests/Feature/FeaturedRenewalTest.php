<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class FeaturedRenewalTest extends TestCase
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

    /** @return array{0: int, 1: User, 2: User, 3: int} place id, owner, admin, grant id */
    private function grantedPlace(int $endsInDays = 5): array
    {
        $owner = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $owner->id, 'display_name' => 'تجريبي '.$owner->id, 'tier' => 'verified']);
        $pid = $this->insertPlace(['name' => 'تجريبي تجديد '.$owner->id, 'location_status' => 'pinned', 'latitude' => '30.0450000', 'longitude' => '31.2360000',
            'claimed_business_account_id' => $acct->id, 'verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(5), 'badge_tier' => 'verified']);
        $admin = User::factory()->role(UserRole::Admin)->create();
        $gid = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/featured', ['place_id' => $pid, 'kind' => 'trial', 'days' => 30])->assertCreated()->json('id');
        DB::table('featured_grants')->where('id', $gid)->update(['starts_at' => now()->subDays(30 - $endsInDays), 'ends_at' => now()->addDays($endsInDays)]);

        return [$pid, $owner, $admin, $gid];
    }

    private function paidInvoice(int $pid, int $accountId, int $by, int $amount = 50000): Invoice
    {
        return Invoice::create(['business_account_id' => $accountId, 'place_id' => $pid, 'amount_minor' => $amount,
            'description' => 'تجديد اشتراك مميز', 'status' => InvoiceStatus::Paid, 'paid_at' => now(), 'paid_recorded_by' => $by,
            'payment_method' => 'cash', 'issued_at' => now(), 'issued_by' => $by]);
    }

    public function test_a_due_grant_gets_one_renewal_invoice_and_nothing_is_charged_or_extended(): void
    {
        [$pid, $owner, $admin, $gid] = $this->grantedPlace(5);
        $before = DB::table('featured_grants')->where('id', $gid)->first();

        // Nothing happens while auto-renew is off.
        $this->artisan('featured:renewals')->assertSuccessful();
        $this->assertNull(DB::table('featured_grants')->where('id', $gid)->value('renewal_invoice_id'));

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/$gid/auto-renew", ['auto_renew' => true])->assertOk()->assertJsonPath('auto_renew', true);
        $this->artisan('featured:renewals')->assertSuccessful();

        $row = DB::table('featured_grants')->where('id', $gid)->first();
        $this->assertNotNull($row->renewal_invoice_id);
        // The grant itself did not move, and no money moved: the invoice is issued, not paid.
        $this->assertEquals($before->starts_at, $row->starts_at);
        $this->assertEquals($before->ends_at, $row->ends_at);
        $this->assertSame(InvoiceStatus::Issued, Invoice::find($row->renewal_invoice_id)->status);
        $this->assertSame(1, Invoice::where('place_id', $pid)->count());

        // A second run does not issue a second invoice for the same grant.
        $this->artisan('featured:renewals')->assertSuccessful();
        $this->assertSame(1, Invoice::where('place_id', $pid)->count());
    }

    public function test_a_renewal_needs_a_paid_invoice_and_starts_where_the_old_grant_ends(): void
    {
        [$pid, $owner, $admin, $gid] = $this->grantedPlace(5);
        $acct = (int) DB::table('places')->where('id', $pid)->value('claimed_business_account_id');
        $endsAt = DB::table('featured_grants')->where('id', $gid)->value('ends_at');

        $unpaid = Invoice::create(['business_account_id' => $acct, 'place_id' => $pid, 'amount_minor' => 50000,
            'description' => 'تجديد اشتراك مميز', 'status' => InvoiceStatus::Issued, 'issued_at' => now(), 'issued_by' => $admin->id]);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/$gid/renew", ['invoice_id' => $unpaid->id])->assertStatus(422);

        $paid = $this->paidInvoice($pid, $acct, $admin->id);
        $new = $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/$gid/renew", ['invoice_id' => $paid->id])->assertCreated()->json();
        $this->assertSame($paid->id, $new['invoice_id']);
        // A trial is not renewed as a trial: the paid invoice buys a paid grant.
        $this->assertSame('paid', $new['kind']);
        $this->assertTrue(Carbon::parse($new['starts_at'])->equalTo(Carbon::parse($endsAt)), 'the new grant starts where the old one ends');
        $this->assertSame('scheduled', $new['state']);

        // The same invoice cannot pay for a second renewal.
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/$gid/renew", ['invoice_id' => $paid->id])->assertStatus(422);

        // A canceled grant is not renewed.
        DB::table('featured_grants')->where('id', $gid)->update(['canceled_at' => now(), 'canceled_by' => $admin->id, 'cancel_reason' => 'تجريبي']);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/$gid/renew", ['invoice_id' => $this->paidInvoice($pid, $acct, $admin->id)->id])->assertStatus(422);
    }

    public function test_the_featured_screen_offers_auto_renew_and_renewal(): void
    {
        $html = $this->get('/admin/featured')->assertOk()->getContent();
        $this->assertStringContainsString('تجديد تلقائي', $html);
        $this->assertStringContainsString('auto-renew', $html);
        $this->assertStringContainsString('data-renew', $html);
        $this->assertStringContainsString('admin-errors.js', $html);
    }

    public function test_only_an_admin_toggles_auto_renew_and_the_change_is_audited(): void
    {
        [, $owner, , $gid] = $this->grantedPlace(5);
        $this->actingAs($owner, 'sanctum')->postJson("/api/admin/featured/$gid/auto-renew", ['auto_renew' => true])->assertForbidden();

        $admin = User::factory()->role(UserRole::Admin)->create();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/featured/$gid/auto-renew", ['auto_renew' => true])->assertOk();
        $this->assertSame(1, DB::table('featured_grants')->where('id', $gid)->value('auto_renew'));
        $this->assertSame(1, DB::table('audit_log')->where('action', 'featured.auto_renew_changed')->count());
    }
}
