<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    private function admin(): User
    {
        return User::factory()->role(UserRole::Admin)->create();
    }

    private function account(): BusinessAccount
    {
        $u = User::factory()->role(UserRole::Owner)->create();

        return BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي حساب '.$u->id, 'tier' => 'free']);
    }

    private function issue(User $admin, BusinessAccount $acct, array $over = []): array
    {
        return $this->actingAs($admin, 'sanctum')->postJson('/api/admin/invoices', $over + [
            'business_account_id' => $acct->id, 'amount_minor' => 150000, 'description' => 'تجريبي: فاتورة اختبار',
        ])->assertCreated()->json();
    }

    public function test_only_admin_can_use_billing(): void
    {
        $acct = $this->account();
        foreach ([UserRole::Reviewer, UserRole::Owner, UserRole::User] as $role) {
            $this->actingAs(User::factory()->role($role)->create(), 'sanctum')
                ->postJson('/api/admin/invoices', ['business_account_id' => $acct->id, 'amount_minor' => 100, 'description' => 'x'])->assertForbidden();
        }
    }

    public function test_billing_needs_a_login(): void
    {
        $this->getJson('/api/admin/invoices')->assertUnauthorized();
    }

    public function test_admin_issues_an_invoice_with_a_number_and_an_audit_row(): void
    {
        $admin = $this->admin();
        $inv = $this->issue($admin, $this->account());

        $this->assertSame('issued', $inv['status']);
        $this->assertSame('1500.00', $inv['amount']);
        $this->assertSame('EGP', $inv['currency']);
        $this->assertMatchesRegularExpression('/^INV-\d{6}$/', $inv['number']);
        $log = AuditLog::where('action', 'invoice.issued')->firstOrFail();
        $this->assertSame($admin->id, (int) $log->actor_id);
        $this->assertSame(150000, $log->after['amount_minor']);
    }

    public function test_amount_must_be_a_positive_whole_number_of_piasters(): void
    {
        $admin = $this->admin();
        $acct = $this->account();
        foreach ([0, -5, 'abc', 12.5, 100000001] as $bad) {
            $this->actingAs($admin, 'sanctum')->postJson('/api/admin/invoices', ['business_account_id' => $acct->id, 'amount_minor' => $bad, 'description' => 'x'])->assertStatus(422);
        }
    }

    public function test_the_place_must_belong_to_the_account(): void
    {
        $admin = $this->admin();
        $a = $this->account();
        $b = $this->account();
        $pid = $this->insertPlace(['claimed_business_account_id' => $b->id]);

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/invoices', ['business_account_id' => $a->id, 'place_id' => $pid, 'amount_minor' => 100, 'description' => 'x'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/invoices', ['business_account_id' => $b->id, 'place_id' => $pid, 'amount_minor' => 100, 'description' => 'x'])->assertCreated();
    }

    public function test_marking_paid_records_who_when_and_how_and_is_audited(): void
    {
        $admin = $this->admin();
        $inv = $this->issue($admin, $this->account());

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'bank_transfer', 'payment_reference' => 'TRX-8841'])
            ->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('payment_method', 'bank_transfer');

        $row = Invoice::findOrFail($inv['id']);
        $this->assertSame($admin->id, (int) $row->paid_recorded_by);
        $this->assertNotNull($row->paid_at);
        $log = AuditLog::where('action', 'invoice.paid')->firstOrFail();
        $this->assertSame('issued', $log->before['status']);
        $this->assertSame('paid', $log->after['status']);
    }

    public function test_a_paid_invoice_cannot_be_paid_again_or_voided(): void
    {
        $admin = $this->admin();
        $inv = $this->issue($admin, $this->account());
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'cash'])->assertOk();

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'cash'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/void", ['reason' => 'خطأ'])->assertStatus(422);
        $this->assertSame(1, AuditLog::where('action', 'invoice.paid')->count());
    }

    public function test_voiding_needs_a_reason_and_blocks_payment(): void
    {
        $admin = $this->admin();
        $inv = $this->issue($admin, $this->account());

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/void", [])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/void", ['reason' => 'أصدرت بالخطأ'])->assertOk()->assertJsonPath('status', 'void');
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'cash'])->assertStatus(422);
        $this->assertSame('أصدرت بالخطأ', AuditLog::where('action', 'invoice.voided')->firstOrFail()->after['void_reason']);
    }

    public function test_a_card_number_cannot_be_stored_in_the_payment_reference(): void
    {
        $admin = $this->admin();
        $inv = $this->issue($admin, $this->account());

        foreach (['4111 1111 1111 1111', '4111-1111-1111-1111', '4111111111111111'] as $ref) {
            $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'other', 'payment_reference' => $ref])->assertStatus(422);
        }
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'other', 'payment_reference' => 'TRX-8841'])->assertOk();
    }

    public function test_paying_an_invoice_changes_no_tier_and_no_badge(): void
    {
        $admin = $this->admin();
        $acct = $this->account();
        $pid = $this->insertPlace(['claimed_business_account_id' => $acct->id]);
        $inv = $this->issue($admin, $acct, ['place_id' => $pid]);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/invoices/{$inv['id']}/paid", ['payment_method' => 'cash'])->assertOk();

        $this->assertSame('free', $acct->fresh()->tier->value);
        $this->assertNull(DB::table('places')->where('id', $pid)->value('verified_until'));
        $this->assertSame('none', (string) (DB::table('places')->where('id', $pid)->value('badge_tier') ?? 'none'));
    }

    public function test_an_owner_sees_only_their_own_invoices(): void
    {
        $admin = $this->admin();
        $mine = $this->account();
        $other = $this->account();
        $this->issue($admin, $mine);
        $this->issue($admin, $other);

        $res = $this->actingAs($mine->user, 'sanctum')->getJson('/api/me/invoices')->assertOk()->json('data');
        $this->assertCount(1, $res);
        $this->assertArrayNotHasKey('business_account_id', $res[0]);
        $this->actingAs(User::factory()->role(UserRole::User)->create(), 'sanctum')->getJson('/api/me/invoices')->assertForbidden();
    }

    public function test_the_database_refuses_bad_money_and_inconsistent_states(): void
    {
        $acct = $this->account();
        $admin = $this->admin();
        $base = ['business_account_id' => $acct->id, 'description' => 'x', 'issued_by' => $admin->id, 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now()];

        foreach ([['amount_minor' => 0], ['amount_minor' => 100, 'currency' => 'USD'], ['amount_minor' => 100, 'status' => 'paid'], ['amount_minor' => 100, 'status' => 'void']] as $bad) {
            try {
                DB::table('invoices')->insert($base + $bad);
                $this->fail('The database accepted a bad invoice row.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_no_card_or_gateway_columns_exist(): void
    {
        foreach (Schema::getColumnListing('invoices') as $col) {
            $this->assertDoesNotMatchRegularExpression('/card|cvv|pan|iban|gateway|token/i', $col);
        }
    }

    public function test_billing_page_renders_and_accounts_list_is_admin_only(): void
    {
        $this->get('/admin/billing')->assertOk()->assertSee('الفواتير');
        $acct = $this->account();
        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/billing/accounts')->assertOk()->assertJsonPath('data.0.id', $acct->id);
        $this->actingAs(User::factory()->role(UserRole::Reviewer)->create(), 'sanctum')->getJson('/api/admin/billing/accounts')->assertForbidden();
    }
}
