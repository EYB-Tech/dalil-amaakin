<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\KycSubmission;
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

    public function test_reviewer_queue_shows_the_gold_criteria_and_answers_them(): void
    {
        $place = $this->bluePlace();
        [$rev, $token] = [User::factory()->role(UserRole::Reviewer)->create(), null];
        $token = $rev->createToken('t')->plainTextToken;
        $sid = KycSubmission::create([
            'business_account_id' => $place->claimed_business_account_id, 'place_id' => $place->id,
            'tier_requested' => 'gold', 'status' => 'under_review', 'consent_version' => 'test-consent-v0', 'consent_at' => now(),
            'submitted_at' => now(), 'sla_due_at' => now()->addHours(48), 'hash_key_version' => 1,
        ]);
        $this->app['auth']->forgetGuards();
        $detail = $this->withToken($token)->getJson("/api/admin/kyc/{$sid->id}")->assertOk()->json();
        $this->assertTrue($detail['gold']['criteria']['blue_valid']['ok']);
        $this->assertArrayHasKey('commercial_register', $detail['gold']['reviewer_items']);

        // the queue page carries the kyc branch and its checklist keys
        $page = file_get_contents(resource_path('views/pages/queue.blade.php'));
        $this->assertStringContainsString("i.type==='kyc'", $page);
        $this->assertStringContainsString('/admin/kyc/', $page);
        $this->assertStringContainsString('reviewer_items', $page);
    }

    private const ID_NO = '29901017777777';

    private function capture(): array
    {
        $im = imagecreatetruecolor(800, 500);
        for ($i = 0; $i < 400; $i++) {
            imagefilledrectangle($im, random_int(0, 800), random_int(0, 500), random_int(0, 800), random_int(0, 500), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagejpeg($im, null, 80);
        $bytes = ob_get_clean();

        return ['data' => 'data:image/jpeg;base64,'.base64_encode($bytes), 'meta' => ['width' => 800, 'height' => 500, 'bytes' => strlen($bytes), 'sharpness' => 120.5, 'glare' => false]];
    }

    /** Gold goes all the way through the reviewer path and the place ends up gold with its own end date. */
    public function test_a_reviewer_grants_gold_and_the_place_carries_both_dates(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $place->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(120), 'badge_tier' => 'verified']);
        $sid = $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertCreated()->json('id');
        foreach (['id_front', 'id_back', 'selfie', 'tax_card', 'commercial_register', 'premises_proof'] as $kind) {
            $c = $this->capture();
            $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/files", ['kind' => $kind, 'image' => $c['data'], 'capture_meta' => $c['meta']])->assertCreated();
        }
        $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/submit", ['owner_id_number' => self::ID_NO, 'owner_name_on_id' => 'تجريبي أحمد',
            'register_no' => 'REG-GOLD', 'tax_no' => 'TAX-GOLD', 'business_name_on_register' => 'تجريبي شركة'])->assertOk();

        $rev = User::factory()->role(UserRole::Reviewer)->create();
        $token = $rev->createToken('t')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $files = $this->withToken($token)->getJson("/api/admin/kyc/{$sid}")->assertOk()->json('files');
        foreach ($files as $f) {
            $this->withToken($token)->get($f['url'])->assertOk();
        }

        $payload = ['decision' => 'approved', 'callback_result' => 'reached_confirmed', 'observed_id_number' => self::ID_NO,
            'checklist' => ['face_matches' => true, 'id_valid' => true, 'no_tampering' => true, 'names_match' => true, 'place_matches' => true,
                'commercial_register' => true, 'premises_proof' => true]];

        // a gold approval with a reviewer criterion unanswered is refused
        $bad = $payload;
        $bad['checklist']['premises_proof'] = false;
        $this->withToken($token)->postJson("/api/admin/kyc/{$sid}/decision", $bad)->assertStatus(422);

        $this->withToken($token)->postJson("/api/admin/kyc/{$sid}/decision", $payload)->assertOk();
        $fresh = $place->fresh();
        $this->assertSame('gold', $fresh->badgeLevel());
        $this->assertNotNull($fresh->gold_until);
        $this->assertTrue($fresh->gold_until->lte($fresh->verified_until));
    }

    public function test_an_upheld_report_ends_gold_and_blue_stays(): void
    {
        $place = $this->bluePlace();
        app(BadgeService::class)->grantGold($place, now()->addMonths(12));
        $rid = DB::table('reports')->insertGetId(['place_id' => $place->id, 'reason' => 'spam', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $rev = User::factory()->role(UserRole::Reviewer)->create();
        $this->app['auth']->forgetGuards();
        $this->actingAs($rev, 'sanctum')->postJson("/api/admin/reports/{$rid}/decision", ['decision' => 'actioned', 'reason' => 'مخالف'])->assertOk();

        $this->assertSame('verified', $place->fresh()->badgeLevel());
        $this->assertNull($place->fresh()->gold_until);
    }

    public function test_the_report_rule_can_be_switched_off_on_its_own(): void
    {
        config(['dalil.gold.rules.report_ends_gold' => false]);
        $place = $this->bluePlace();
        app(BadgeService::class)->grantGold($place, now()->addMonths(12));
        $rid = DB::table('reports')->insertGetId(['place_id' => $place->id, 'reason' => 'spam', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $rev = User::factory()->role(UserRole::Reviewer)->create();
        $this->app['auth']->forgetGuards();
        $this->actingAs($rev, 'sanctum')->postJson("/api/admin/reports/{$rid}/decision", ['decision' => 'actioned'])->assertOk();
        $this->assertSame('gold', $place->fresh()->badgeLevel());
    }

    public function test_the_owner_sees_a_gold_renewal_notice_before_gold_until(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $place->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(120), 'badge_tier' => 'verified']);
        app(BadgeService::class)->grantGold($place->fresh(), now()->addDays(10));

        $this->app['auth']->forgetGuards();
        $row = collect($this->actingAs($owner, 'sanctum')->getJson('/api/me/places')->assertOk()->json('places'))->firstWhere('id', $place->id);
        $this->assertTrue($row['gold_renewal_due']);

        $place->fresh()->update(['gold_until' => now()->addDays(90)]);
        $row = collect($this->actingAs($owner, 'sanctum')->getJson('/api/me/places')->assertOk()->json('places'))->firstWhere('id', $place->id);
        $this->assertFalse($row['gold_renewal_due']);
    }

    public function test_gold_ends_at_the_premises_proof_date_when_that_comes_first(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $place->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(120), 'badge_tier' => 'verified']);
        $sid = $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertCreated()->json('id');
        foreach (['id_front', 'id_back', 'selfie', 'tax_card', 'commercial_register', 'premises_proof'] as $kind) {
            $c = $this->capture();
            $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/files", ['kind' => $kind, 'image' => $c['data'], 'capture_meta' => $c['meta']])->assertCreated();
        }
        $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/submit", ['owner_id_number' => self::ID_NO, 'owner_name_on_id' => 'تجريبي أحمد',
            'register_no' => 'REG-PREM', 'tax_no' => 'TAX-PREM', 'business_name_on_register' => 'تجريبي شركة'])->assertOk();

        $rev = User::factory()->role(UserRole::Reviewer)->create();
        $token = $rev->createToken('t')->plainTextToken;
        $this->app['auth']->forgetGuards();
        foreach ($this->withToken($token)->getJson("/api/admin/kyc/{$sid}")->assertOk()->json('files') as $f) {
            $this->withToken($token)->get($f['url'])->assertOk();
        }
        $premisesEnd = now()->addMonths(3)->toDateString();
        $this->withToken($token)->postJson("/api/admin/kyc/{$sid}/decision", ['decision' => 'approved', 'callback_result' => 'reached_confirmed',
            'observed_id_number' => self::ID_NO, 'premises_valid_until' => $premisesEnd,
            'checklist' => ['face_matches' => true, 'id_valid' => true, 'no_tampering' => true, 'names_match' => true, 'place_matches' => true,
                'commercial_register' => true, 'premises_proof' => true]])->assertOk();

        $this->assertSame('gold', $place->fresh()->badgeLevel());
        $this->assertSame($premisesEnd, $place->fresh()->gold_until->toDateString());
    }

    public function test_a_renewal_is_a_full_review_again(): void
    {
        // A gold place asking again is a fresh gold submission: same documents, same criteria, no shortcut.
        $place = $this->bluePlace();
        app(BadgeService::class)->grantGold($place, now()->addMonths(12));
        $owner = BusinessAccount::findOrFail($place->claimed_business_account_id)->user;
        $this->app['auth']->forgetGuards();
        $sid = $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertCreated()->json('id');
        $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/submit", ['owner_id_number' => self::ID_NO, 'owner_name_on_id' => 'تجريبي أحمد',
            'register_no' => 'REG-RENEW', 'tax_no' => 'TAX-RENEW', 'business_name_on_register' => 'تجريبي شركة'])->assertStatus(422); // documents missing
        $this->assertSame('gold', $place->fresh()->badgeLevel());
    }

    public function test_paid_features_are_off_until_approved(): void
    {
        foreach (['branches', 'team_members', 'bulk_edit', 'stats', 'queue_priority', 'report_reply', 'api'] as $f) {
            $this->assertFalse((bool) config("dalil.gold.features.{$f}"), "{$f} must stay off");
        }
    }
}
