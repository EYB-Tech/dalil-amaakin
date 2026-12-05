<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\KycSubmission;
use App\Models\Place;
use App\Models\User;
use App\Services\Kyc\GoldCriteria;
use App\Services\Kyc\SiteOwnershipChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

/**
 * Gold criterion 6: a place that lists a website is proven only by a passed check on that request. The checker is
 * replaced here, so no test ever reaches the network.
 */
class GoldSiteOwnershipTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    private const ID_NO = '29901017777777';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('kyc');
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
        config(['dalil.gold.open' => true]);
        $this->fakeCheck(['ok' => true, 'method' => 'dns_txt', 'error' => null]);
    }

    /** @param array{ok: bool, method: ?string, error: ?string} $result */
    private function fakeCheck(array $result): void
    {
        $this->app->instance(SiteOwnershipChecker::class, new class($result) extends SiteOwnershipChecker
        {
            /** @param array{ok: bool, method: ?string, error: ?string} $result */
            public function __construct(private readonly array $result) {}

            public function check(?string $website, string $token): array
            {
                return $this->result;
            }
        });
    }

    /** @return array{0: User, 1: Place} */
    private function ownerWithPlace(array $over = []): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'Biz '.$u->id, 'tier' => 'verified']);
        $pid = $this->insertPlace($over + [
            'name' => 'تجريبي موقع '.$u->id, 'phone' => '+201000000001', 'claimed_business_account_id' => $acct->id,
            'latitude' => 30.0444, 'longitude' => 31.2357, 'location_status' => 'pinned',
        ]);

        return [$u->load('businessAccount'), Place::findOrFail($pid)];
    }

    private function bluePlaceWithSite(string $site = 'https://example.test'): Place
    {
        [, $p] = $this->ownerWithPlace(['website' => $site]);
        $p->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(120), 'badge_tier' => 'verified']);

        return $p->fresh();
    }

    private function openGoldSubmission(Place $place): KycSubmission
    {
        return KycSubmission::create([
            'business_account_id' => $place->claimed_business_account_id, 'place_id' => $place->id,
            'tier_requested' => 'gold', 'status' => 'under_review', 'consent_version' => 'test-consent-v0', 'consent_at' => now(),
            'submitted_at' => now(), 'sla_due_at' => now()->addHours(48), 'hash_key_version' => 1,
            'site_token' => 'daliltesttoken12345678',
        ]);
    }

    private function reviewer(): string
    {
        $rev = User::factory()->role(UserRole::Reviewer)->create();
        $token = $rev->createToken('t')->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $token;
    }

    public function test_a_gold_request_gets_a_code_the_owner_can_publish(): void
    {
        [$owner, $place] = $this->ownerWithPlace(['website' => 'https://mysite.test']);
        $place->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(120), 'badge_tier' => 'verified']);

        $sid = $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions',
            ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertCreated()->json('id');

        $site = $this->actingAs($owner, 'sanctum')->getJson("/api/kyc/submissions/{$sid}")->assertOk()->json('site');
        $this->assertSame('https://mysite.test', $site['website']);
        $this->assertStringStartsWith('dalil', (string) $site['token']);
        $this->assertSame('dalil-verify='.$site['token'], $site['dns_value']);
        $this->assertNull($site['checked_at']);
    }

    public function test_a_place_without_a_website_has_nothing_to_prove(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $place->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(120), 'badge_tier' => 'verified']);
        $sid = $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions',
            ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertCreated()->json('id');

        $this->assertNull($this->actingAs($owner, 'sanctum')->getJson("/api/kyc/submissions/{$sid}")->assertOk()->json('site.token'));
        $sub = KycSubmission::findOrFail($sid);
        $this->assertTrue(app(GoldCriteria::class)->automatic($place->fresh(), $sub)['site_ownership']['ok']);

        // nothing to check, so the check refuses instead of passing
        $token = $this->reviewer();
        $this->withToken($token)->postJson("/api/admin/kyc/{$sid}/site-check")->assertStatus(422);
    }

    public function test_the_reviewer_check_records_the_result_and_audits_it(): void
    {
        $place = $this->bluePlaceWithSite();
        $sub = $this->openGoldSubmission($place);
        $token = $this->reviewer();

        $this->assertFalse(app(GoldCriteria::class)->automatic($place, $sub)['site_ownership']['ok']);

        $this->withToken($token)->postJson("/api/admin/kyc/{$sub->id}/site-check")
            ->assertOk()->assertJson(['ok' => true, 'method' => 'dns_txt']);

        $fresh = $sub->fresh();
        $this->assertTrue($fresh->site_check_ok);
        $this->assertSame('dns_txt', $fresh->site_check_method);
        $this->assertNotNull($fresh->site_checked_at);
        $this->assertSame(1, DB::table('audit_log')->where('action', 'kyc.site_check')->count());
        $this->assertTrue(app(GoldCriteria::class)->automatic($place, $fresh)['site_ownership']['ok']);

        // the reviewer sees where it landed
        $detail = $this->withToken($token)->getJson("/api/admin/kyc/{$sub->id}")->assertOk()->json('gold.site');
        $this->assertTrue($detail['ok']);
        $this->assertSame($fresh->site_token, $detail['token']);
    }

    public function test_a_failed_check_leaves_the_criterion_unmet(): void
    {
        $this->fakeCheck(['ok' => false, 'method' => null, 'error' => 'not_found']);
        $place = $this->bluePlaceWithSite();
        $sub = $this->openGoldSubmission($place);
        $token = $this->reviewer();

        $this->withToken($token)->postJson("/api/admin/kyc/{$sub->id}/site-check")->assertOk()->assertJson(['ok' => false]);

        $fresh = $sub->fresh();
        $this->assertFalse($fresh->site_check_ok);
        $this->assertSame('not_found', $fresh->site_check_error);
        $this->assertContains('site_ownership', app(GoldCriteria::class)->unmet($place, ['commercial_register' => true, 'premises_proof' => true], $fresh));
    }

    public function test_only_a_reviewer_can_run_the_check(): void
    {
        $place = $this->bluePlaceWithSite();
        $sub = $this->openGoldSubmission($place);

        $owner = User::query()->findOrFail(BusinessAccount::findOrFail($place->claimed_business_account_id)->user_id);
        $this->actingAs($owner, 'sanctum')->postJson("/api/admin/kyc/{$sub->id}/site-check")->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $admin = User::factory()->role(UserRole::Admin)->create();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/kyc/{$sub->id}/site-check")->assertStatus(403);
    }

    public function test_the_check_needs_an_open_gold_request(): void
    {
        $place = $this->bluePlaceWithSite();
        $sub = $this->openGoldSubmission($place);
        $token = $this->reviewer();

        $sub->update(['tier_requested' => 'verified']);
        $this->withToken($token)->postJson("/api/admin/kyc/{$sub->id}/site-check")->assertStatus(422);

        $sub->update(['tier_requested' => 'gold', 'status' => 'verified']);
        $this->withToken($token)->postJson("/api/admin/kyc/{$sub->id}/site-check")->assertStatus(409);
    }

    /** The whole path: without the site proof gold is refused, and after the check it goes through. */
    public function test_gold_approval_needs_the_site_proof_and_passes_after_it(): void
    {
        [$owner, $place] = $this->ownerWithPlace(['website' => 'https://mysite.test']);
        $place->update(['verified_until' => now()->addMonths(6), 'verified_at' => now()->subDays(120), 'badge_tier' => 'verified']);

        $sid = $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions',
            ['place_id' => $place->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertCreated()->json('id');
        foreach (['id_front', 'id_back', 'selfie', 'tax_card', 'commercial_register', 'premises_proof'] as $kind) {
            $c = $this->capture();
            $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/files",
                ['kind' => $kind, 'image' => $c['data'], 'capture_meta' => $c['meta']])->assertCreated();
        }
        $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/submit", ['owner_id_number' => self::ID_NO,
            'owner_name_on_id' => 'تجريبي أحمد', 'register_no' => 'REG-SITE', 'tax_no' => 'TAX-SITE',
            'business_name_on_register' => 'تجريبي شركة'])->assertOk();

        $token = $this->reviewer();
        foreach ($this->withToken($token)->getJson("/api/admin/kyc/{$sid}")->assertOk()->json('files') as $f) {
            $this->withToken($token)->get($f['url'])->assertOk();
        }

        $payload = ['decision' => 'approved', 'callback_result' => 'reached_confirmed', 'observed_id_number' => self::ID_NO,
            'checklist' => ['face_matches' => true, 'id_valid' => true, 'no_tampering' => true, 'names_match' => true,
                'place_matches' => true, 'commercial_register' => true, 'premises_proof' => true]];

        // the site criterion is unmet, so the approval is refused
        $this->withToken($token)->postJson("/api/admin/kyc/{$sid}/decision", $payload)->assertStatus(422);

        $this->withToken($token)->postJson("/api/admin/kyc/{$sid}/site-check")->assertOk()->assertJson(['ok' => true]);
        $this->withToken($token)->postJson("/api/admin/kyc/{$sid}/decision", $payload)->assertOk();

        $this->assertSame('gold', $place->fresh()->badgeLevel());
    }

    private function capture(): array
    {
        $im = imagecreatetruecolor(800, 500);
        for ($i = 0; $i < 400; $i++) {
            imagefilledrectangle($im, random_int(0, 800), random_int(0, 500), random_int(0, 800), random_int(0, 500), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagejpeg($im, null, 80);
        $bytes = ob_get_clean();

        return ['data' => 'data:image/jpeg;base64,'.base64_encode($bytes),
            'meta' => ['width' => 800, 'height' => 500, 'bytes' => strlen($bytes), 'sharpness' => 120.5, 'glare' => false]];
    }
}
