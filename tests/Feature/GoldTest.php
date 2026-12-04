<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\Place;
use App\Models\User;
use App\Services\Kyc\BadgeService;
use App\Services\Kyc\GoldCriteria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class GoldTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('kyc');
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
        config(['dalil.gold.open' => true]);
    }

    private function ownerWithPlace(array $place = []): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'Biz '.$u->id, 'tier' => 'verified']);
        $pid = $this->insertPlace($place + ['name' => 'تجريبي ذهبي '.$u->id, 'phone' => '+201000000000', 'claimed_business_account_id' => $acct->id]);

        return [$u->load('businessAccount'), Place::findOrFail($pid)];
    }

    /** A place that already carries a blue badge for $days days. */
    private function bluePlace(int $days = 120, array $over = []): Place
    {
        [, $p] = $this->ownerWithPlace($over);
        $p->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays($days), 'badge_tier' => 'verified']);

        return $p->fresh();
    }

    public function test_gold_requests_open_only_when_the_switch_is_on(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        config(['dalil.gold.open' => false]);
        $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertStatus(422);
        config(['dalil.gold.open' => true]);
        $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertCreated();
    }

    public function test_each_criterion_is_its_own_switch(): void
    {
        $place = $this->bluePlace();
        $this->assertSame([], app(GoldCriteria::class)->unmet($place, ['commercial_register' => true, 'premises_proof' => true]));

        config(['dalil.gold.criteria.commercial_register' => false]);
        $this->assertSame([], app(GoldCriteria::class)->unmet($place, ['premises_proof' => true]));
        config(['dalil.gold.criteria.premises_proof' => false]);
        $this->assertSame([], app(GoldCriteria::class)->unmet($place, []));

        config(['dalil.gold.criteria.commercial_register' => true]);
        $this->assertSame(['commercial_register'], app(GoldCriteria::class)->unmet($place, ['premises_proof' => true]));
        config(['dalil.gold.criteria.premises_proof' => true]);
        $this->assertSame(['commercial_register', 'premises_proof'], app(GoldCriteria::class)->unmet($place, []));
    }

    public function test_blue_must_be_valid_and_old_enough_with_no_upheld_report(): void
    {
        $young = $this->bluePlace(days: 10);
        $this->assertContains('seasoning_clean', app(GoldCriteria::class)->unmet($young, ['commercial_register' => true, 'premises_proof' => true]));

        $old = $this->bluePlace(days: 120);
        DB::table('reports')->insert(['place_id' => $old->id, 'reason' => 'spam', 'status' => 'actioned', 'created_at' => now()->subDays(5), 'updated_at' => now()]);
        $this->assertContains('seasoning_clean', app(GoldCriteria::class)->unmet($old->fresh(), ['commercial_register' => true, 'premises_proof' => true]));

        $noBadge = $this->ownerWithPlace()[1];
        $this->assertContains('blue_valid', app(GoldCriteria::class)->unmet($noBadge, ['commercial_register' => true, 'premises_proof' => true]));
    }

    public function test_gold_ends_on_its_own_date_and_blue_survives(): void
    {
        $place = $this->bluePlace();
        app(BadgeService::class)->grantGold($place, now()->addMonths(12));
        $this->assertSame('gold', $place->fresh()->badgeLevel());
        $this->assertNotNull($place->fresh()->gold_until);

        $place->fresh()->update(['gold_until' => now()->subMinute()]);
        $this->assertSame('verified', $place->fresh()->badgeLevel());
    }

    public function test_gold_never_outlives_blue(): void
    {
        $place = $this->bluePlace();
        $place->update(['verified_until' => now()->addDays(30)]);
        app(BadgeService::class)->grantGold($place->fresh(), now()->addMonths(12));
        $this->assertTrue($place->fresh()->gold_until->lte(now()->addDays(30)->endOfMinute()));
    }

    public function test_reviewer_ending_gold_leaves_blue_in_place(): void
    {
        $reviewer = User::factory()->role(UserRole::Reviewer)->create();
        $place = $this->bluePlace();
        app(BadgeService::class)->grantGold($place, now()->addMonths(12));
        app(BadgeService::class)->endGold($place->fresh(), 'reviewer_other', $reviewer);
        $this->assertSame('verified', $place->fresh()->badgeLevel());
        $this->assertNull($place->fresh()->gold_until);
    }

    public function test_paid_features_are_off_until_approved(): void
    {
        foreach (['branches', 'team_members', 'bulk_edit', 'stats', 'queue_priority', 'report_reply', 'api'] as $f) {
            $this->assertFalse((bool) config("dalil.gold.features.{$f}"), "{$f} must stay off");
        }
    }
}
