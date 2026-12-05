<?php

namespace Tests\Feature;

use App\Enums\ModerationStatus;
use App\Enums\UserRole;
use App\Models\Review;
use App\Models\User;
use App\Services\Kyc\SlaCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class ReportSlaTest extends TestCase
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

    private function review(): int
    {
        $pid = $this->insertPlace(['name' => 'تجريبي بلاغ']);
        $author = User::factory()->create();

        return Review::create(['place_id' => $pid, 'user_id' => $author->id, 'rating' => 3, 'body' => 'تجريبي',
            'status' => ModerationStatus::Published])->id;
    }

    public function test_a_report_due_time_comes_from_the_review_hours_setting(): void
    {
        $review = $this->review();
        $this->actingAs(User::factory()->create(), 'sanctum')->postJson("/api/reviews/$review/report", ['reason' => 'تجريبي'])->assertCreated();

        $due = DB::table('reports')->orderByDesc('id')->value('sla_due_at');
        $this->assertNotNull($due);
        $this->assertTrue(Carbon::parse($due)->equalTo(SlaCalculator::fromConfig()->dueAt(now(), 48)), '48 working hours by default');

        // An admin change of the service level moves the due time of the next report.
        $admin = User::factory()->role(UserRole::Admin)->create();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings/sla', ['uptime_percent' => 99, 'support_reply_hours' => 24, 'review_hours' => 10])->assertOk();
        $this->actingAs(User::factory()->create(), 'sanctum')->postJson("/api/reviews/$review/report", ['reason' => 'تجريبي'])->assertCreated();

        $due = DB::table('reports')->orderByDesc('id')->value('sla_due_at');
        $this->assertTrue(Carbon::parse($due)->equalTo(SlaCalculator::fromConfig()->dueAt(now(), 10)), '10 working hours after the change');
    }

    public function test_the_queue_shows_the_due_time_and_flags_a_late_report(): void
    {
        $review = $this->review();
        $this->actingAs(User::factory()->create(), 'sanctum')->postJson("/api/reviews/$review/report", ['reason' => 'تجريبي'])->assertCreated();
        $onTime = collect($this->actingAs(User::factory()->role(UserRole::Reviewer)->create(), 'sanctum')->getJson('/api/admin/queue')->assertOk()->json('data'))->firstWhere('type', 'report');
        $this->assertFalse($onTime['sla_overdue']);
        $this->assertNotNull($onTime['sla_due_at']);

        DB::table('reports')->update(['sla_due_at' => now()->subDay()]);
        $late = collect($this->actingAs(User::factory()->role(UserRole::Reviewer)->create(), 'sanctum')->getJson('/api/admin/queue')->assertOk()->json('data'))->firstWhere('type', 'report');
        $this->assertTrue($late['sla_overdue']);
    }
}
