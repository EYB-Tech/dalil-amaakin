<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Kyc\SlaCalculator;
use App\Services\SlaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SlaSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->role(UserRole::Admin)->create();
    }

    public function test_defaults_are_the_owner_numbers(): void
    {
        $this->getJson('/api/sla')->assertOk()->assertExactJson(['uptime_percent' => 99, 'support_reply_hours' => 24, 'review_hours' => 48]);
    }

    public function test_an_admin_edit_changes_what_customers_read_at_once_and_is_audited(): void
    {
        $this->actingAs($this->admin(), 'sanctum')->putJson('/api/admin/settings/sla', ['uptime_percent' => 99.5, 'support_reply_hours' => 12, 'review_hours' => 72])->assertOk();
        $this->getJson('/api/sla')->assertOk()->assertExactJson(['uptime_percent' => 99.5, 'support_reply_hours' => 12, 'review_hours' => 72]);
        $page = $this->get('/service-levels')->assertOk()->getContent();
        $this->assertStringContainsString('99.5%', $page);
        $this->assertStringContainsString('12 ساعة عمل', $page);
        $this->assertStringContainsString('72 ساعة عمل', $page);
        $log = AuditLog::where('action', 'sla.settings_changed')->sole();
        $this->assertSame(48, $log->before['review_hours']);
        $this->assertSame(72, $log->after['review_hours']);
    }

    public function test_values_are_bounded_and_only_admin_may_change_them(): void
    {
        $admin = $this->admin();
        foreach ([['uptime_percent' => 50], ['uptime_percent' => 101], ['support_reply_hours' => 0], ['review_hours' => 241], ['review_hours' => 'x']] as $bad) {
            $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings/sla', $bad)->assertStatus(422);
        }
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings/sla', [])->assertStatus(422);
        foreach ([UserRole::Reviewer, UserRole::Owner, UserRole::User] as $role) {
            $u = User::factory()->role($role)->create();
            $this->actingAs($u, 'sanctum')->putJson('/api/admin/settings/sla', ['review_hours' => 10])->assertForbidden();
            $this->actingAs($u, 'sanctum')->getJson('/api/admin/settings/sla')->assertForbidden();
        }
        $this->assertSame(48, app(SlaSettings::class)->get('review_hours'));
    }

    public function test_review_hours_drive_the_kyc_due_time_for_new_submissions(): void
    {
        $this->actingAs($this->admin(), 'sanctum')->putJson('/api/admin/settings/sla', ['review_hours' => 24])->assertOk();
        $start = now()->setTimezone('Africa/Cairo')->next('Monday')->setTime(9, 0);
        $due = SlaCalculator::fromConfig()->dueAt($start, app(SlaSettings::class)->get('review_hours'));
        $this->assertSame($start->copy()->addDay()->utc()->toIso8601String(), $due->toIso8601String());
    }

    public function test_no_hard_coded_numbers_in_the_public_page_or_the_settings_page(): void
    {
        $this->actingAs($this->admin(), 'sanctum')->putJson('/api/admin/settings/sla', ['uptime_percent' => 98, 'support_reply_hours' => 7, 'review_hours' => 9])->assertOk();
        $html = $this->get('/service-levels')->getContent();
        $this->assertStringNotContainsString('99%', $html);
        $this->assertStringNotContainsString('24 ساعة', $html);
        $this->assertStringNotContainsString('48 ساعة', $html);
        $this->assertStringContainsString('admin-errors.js', $this->get('/admin/settings')->assertOk()->getContent());
    }
}
