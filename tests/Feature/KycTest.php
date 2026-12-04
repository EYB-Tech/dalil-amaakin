<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Category;
use App\Models\FileAccessLog;
use App\Models\KycFile;
use App\Models\KycSubmission;
use App\Models\Place;
use App\Models\ReviewDecision;
use App\Models\User;
use App\Services\Kyc\BadgeService;
use App\Services\Kyc\KycFileStore;
use App\Support\AppendOnlyViolation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class KycTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    private string $lastId = '';

    private string $lastReg = '';

    private const ID_NO = '29901011234567';

    private const REG_NO = '123456';

    private const TAX_NO = '987654321';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('kyc');
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    // ---- helpers ----

    /** Calls as a token-holder. Drops any user a previous actingAs() left on the guard. */
    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withToken($token);
    }

    /** Owner with a business account and an approved claim on a fresh published place. */
    private function ownerWithPlace(array $place = []): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'Biz '.$u->id, 'tier' => 'free']);
        $pid = $this->insertPlace($place + ['name' => 'تجريبي مكان '.$u->id, 'phone' => '+201000000000', 'claimed_business_account_id' => $acct->id]);

        return [$u->load('businessAccount'), Place::findOrFail($pid)];
    }

    private function reviewer(): array
    {
        $u = User::factory()->role(UserRole::Reviewer)->create();

        return [$u, $u->createToken('t')->plainTextToken];
    }

    /** A real JPEG with random noise so every call is a different image. */
    private function capture(int $w = 800, int $h = 500): array
    {
        $im = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 400; $i++) {
            imagefilledrectangle($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagejpeg($im, null, 80);
        $bytes = ob_get_clean();

        return ['data' => 'data:image/jpeg;base64,'.base64_encode($bytes), 'meta' => ['width' => $w, 'height' => $h, 'bytes' => strlen($bytes), 'sharpness' => 120.5, 'glare' => false]];
    }

    private function startAs(User $owner, Place $place, string $tier = 'basic'): TestResponse
    {
        return $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $place->id, 'tier' => $tier, 'consent' => true, 'consent_version' => 'test-consent-v0']);
    }

    private function addFile(User $owner, int $sid, string $kind): TestResponse
    {
        $c = $this->capture();

        return $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/files", ['kind' => $kind, 'image' => $c['data'], 'capture_meta' => $c['meta']]);
    }

    private function submitAs(User $owner, int $sid, array $over = []): TestResponse
    {
        return $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/submit", $over + [
            'owner_id_number' => self::ID_NO, 'owner_name_on_id' => 'تجريبي أحمد', 'register_no' => self::REG_NO, 'tax_no' => self::TAX_NO,
            'business_name_on_register' => 'تجريبي شركة',
        ]);
    }

    /** Owner takes a submission all the way to under_review. */
    private function submitted(User $owner, Place $place, string $tier = 'basic', array $over = []): int
    {
        $sid = $this->startAs($owner, $place, $tier)->assertCreated()->json('id');
        $kinds = ['id_front', 'id_back', 'selfie'] + ($tier === 'verified' ? [3 => 'tax_card', 4 => 'commercial_register'] : []);
        foreach ($kinds as $k) {
            $this->addFile($owner, $sid, $k)->assertCreated();
        }
        $this->submitAs($owner, $sid, $over)->assertOk()->assertJsonPath('status', 'under_review');

        return $sid;
    }

    private function openAll(string $token, int $sid): void
    {
        $detail = $this->bearer($token)->getJson("/api/admin/kyc/{$sid}")->assertOk()->json('files');
        foreach ($detail as $f) {
            $this->bearer($token)->get($f['url'])->assertOk();
        }
    }

    private function approvePayload(array $over = []): array
    {
        return $over + [
            'decision' => 'approved', 'callback_result' => 'reached_confirmed', 'observed_id_number' => self::ID_NO,
            'checklist' => ['face_matches' => true, 'id_valid' => true, 'no_tampering' => true, 'names_match' => true, 'place_matches' => true],
        ];
    }

    private function decide(string $token, int $sid, array $payload): TestResponse
    {
        return $this->bearer($token)->postJson("/api/admin/kyc/{$sid}/decision", $payload);
    }

    // ---- owner side ----

    public function test_submission_needs_an_approved_claim_and_a_configured_consent_version(): void
    {
        [$owner] = $this->ownerWithPlace();
        $stranger = $this->insertPlace();
        $this->actingAs($owner, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $stranger, 'tier' => 'basic', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertForbidden();

        [$o2, $p2] = $this->ownerWithPlace();
        config(['dalil.kyc.consent_version' => null]);
        $this->startAs($o2, $p2)->assertStatus(503); // fails closed until a lawyer-approved version exists
        config(['dalil.kyc.consent_version' => 'test-consent-v0']);
        $this->actingAs($o2, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $p2->id, 'tier' => 'basic', 'consent' => true, 'consent_version' => 'old'])->assertStatus(422);
        $this->actingAs($o2, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $p2->id, 'tier' => 'basic', 'consent_version' => 'test-consent-v0'])->assertStatus(422); // no consent flag
    }

    public function test_consent_is_recorded_with_version_time_and_ip(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->startAs($owner, $place)->assertCreated()->json('id');
        $s = KycSubmission::findOrFail($sid);
        $this->assertSame('test-consent-v0', $s->consent_version);
        $this->assertNotNull($s->consent_at);
        $this->assertNotNull($s->consent_ip);
        $this->assertSame('not_submitted', $s->status->value);
    }

    public function test_only_one_open_request_per_place(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $this->startAs($owner, $place)->assertCreated();
        $this->startAs($owner, $place)->assertStatus(409);
    }

    public function test_no_upload_path_multipart_is_refused_everywhere(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->startAs($owner, $place)->json('id');
        $file = UploadedFile::fake()->image('id.jpg', 800, 500);

        $this->actingAs($owner, 'sanctum')->post("/api/kyc/submissions/{$sid}/files", ['kind' => 'id_front', 'image' => $file], ['Accept' => 'application/json'])->assertStatus(415);
        $this->actingAs($owner, 'sanctum')->post('/api/kyc/submissions', ['place_id' => $place->id], ['Accept' => 'application/json'])->assertStatus(415);
        $this->assertSame(0, KycFile::count());
    }

    public function test_consent_endpoint_fails_closed_and_serves_the_capture_limits(): void
    {
        [$owner] = $this->ownerWithPlace();
        $this->getJson('/api/kyc/submissions/consent')->assertUnauthorized();
        config(['dalil.kyc.consent_version' => 'test-consent-v0', 'dalil.kyc.consent_file' => null]);
        $this->actingAs($owner, 'sanctum')->getJson('/api/kyc/submissions/consent')->assertStatus(503); // version but no text
        $f = tempnam(sys_get_temp_dir(), 'consent');
        file_put_contents($f, "placeholder text for the test only\n");
        config(['dalil.kyc.consent_file' => $f]);
        $this->actingAs($owner, 'sanctum')->getJson('/api/kyc/submissions/consent')->assertOk()
            ->assertJsonPath('version', 'test-consent-v0')->assertJsonPath('text', 'placeholder text for the test only')
            ->assertJsonPath('capture.min_sharpness', 60)->assertJsonPath('capture.min_width', 640);
        config(['dalil.kyc.consent_version' => null]);
        $this->actingAs($owner, 'sanctum')->getJson('/api/kyc/submissions/consent')->assertStatus(503); // text but no approved version
        unlink($f);
    }

    public function test_capture_page_is_camera_only_and_never_asks_for_location(): void
    {
        $id = $this->insertPlace();
        $this->get("/owner/verify/{$id}")->assertOk()->assertSee('/js/verify.js', false)->assertSee('/js/capture-quality.js', false);
        $js = file_get_contents(public_path('js/verify.js'));
        $this->assertStringContainsString('getUserMedia', $js);
        $this->assertDoesNotMatchRegularExpression('/geolocation|latitude|longitude/i', $js);
    }

    public function test_no_page_has_a_file_input(): void
    {
        // KYC identity captures are camera-only (PRD section 8). Place photos (PRD section 16) are ordinary
        // uploads and live on the place page, which is excluded here on purpose.
        $hits = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $f) {
            if ($f->isFile() && ! str_ends_with($f->getPathname(), 'place.blade.php')
                && preg_match('/type\s*=\s*["\']?file|capture\s*=|<input[^>]+accept\s*=/i', file_get_contents($f->getPathname()))) {
                $hits[] = $f->getPathname();
            }
        }
        foreach (glob(public_path('js').'/*.js') as $js) {
            if (! str_ends_with($js, 'photos.js') && preg_match('/type\s*=\s*["\']?file|type:\s*["\']file/i', file_get_contents($js))) {
                $hits[] = $js;
            }
        }
        $this->assertSame([], $hits);
    }

    public function test_capture_checks_run_on_the_server_too(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->startAs($owner, $place)->json('id');
        $url = "/api/kyc/submissions/{$sid}/files";
        $c = $this->capture();
        $post = fn (array $over = [], ?string $img = null) => $this->actingAs($owner, 'sanctum')->postJson($url, ['kind' => 'id_front', 'image' => $img ?? $c['data'], 'capture_meta' => $over + $c['meta']]);

        $post(['sharpness' => 10])->assertStatus(422)->assertJsonValidationErrors('image');   // blurry
        $post(['glare' => true])->assertStatus(422)->assertJsonValidationErrors('image');      // glare
        $post(['width' => 801])->assertStatus(422)->assertJsonValidationErrors('capture_meta'); // meta lies about size
        $post([], 'data:image/jpeg;base64,'.base64_encode('not an image'))->assertStatus(422);
        $post([], 'data:text/html;base64,'.base64_encode('<script>'))->assertStatus(422);
        $small = $this->capture(200, 100);
        $post($small['meta'], $small['data'])->assertStatus(422);                              // too small
        $post()->assertCreated();                                                               // the good one
    }

    public function test_same_image_cannot_stand_for_two_documents(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->startAs($owner, $place)->json('id');
        $c = $this->capture();
        $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/files", ['kind' => 'id_front', 'image' => $c['data'], 'capture_meta' => $c['meta']])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/files", ['kind' => 'id_back', 'image' => $c['data'], 'capture_meta' => $c['meta']])->assertStatus(422);
    }

    public function test_images_are_stored_encrypted_with_random_keys_and_capture_meta_is_kept(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->startAs($owner, $place)->json('id');
        $c = $this->capture();
        $this->actingAs($owner, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/files", ['kind' => 'id_front', 'image' => $c['data'], 'capture_meta' => $c['meta']], ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Mobile'])->assertCreated();

        $f = KycFile::firstOrFail();
        $stored = Storage::disk('kyc')->get($f->storage_key);
        $raw = base64_decode(substr($c['data'], strlen('data:image/jpeg;base64,')));
        $this->assertStringNotContainsString(substr($raw, 0, 64), $stored);        // ciphertext, not the JPEG
        $this->assertStringNotContainsString("\xFF\xD8\xFF", $stored);
        $this->assertSame(hash('sha256', $raw), $f->sha256);
        $this->assertTrue($f->encrypted);
        $this->assertMatchesRegularExpression('#^\d{4}/\d{2}/[A-Za-z0-9]{40}\.bin$#', $f->storage_key);
        $m = KycSubmission::findOrFail($sid)->capture_meta['id_front'];
        $this->assertTrue($m['mobile']);
        $this->assertSame(800, $m['width']);
        $this->assertSame('image/jpeg', $m['mime']);
        $this->assertSame(120.5, $m['sharpness']);
        $this->assertArrayHasKey('server_time', $m);
        $this->assertArrayHasKey('ip', $m);
    }

    public function test_submit_needs_every_required_capture(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->startAs($owner, $place)->json('id');
        $this->addFile($owner, $sid, 'id_front')->assertCreated();
        $this->submitAs($owner, $sid)->assertStatus(422)->assertJsonValidationErrors('files');

        [$o2, $p2] = $this->ownerWithPlace();
        $s2 = $this->startAs($o2, $p2, 'verified')->json('id');
        foreach (['id_front', 'id_back', 'selfie'] as $k) {
            $this->addFile($o2, $s2, $k);
        }
        $this->submitAs($o2, $s2)->assertStatus(422); // tax card and register still missing
        $this->addFile($o2, $s2, 'passport')->assertStatus(422); // not a kind
        $this->addFile($o2, $s2, 'tax_card')->assertCreated();
        $this->addFile($o2, $s2, 'commercial_register')->assertCreated();
        $this->submitAs($o2, $s2, ['register_no' => null])->assertStatus(422); // register number required for verified
        $this->submitAs($o2, $s2)->assertOk();
    }

    public function test_national_id_is_validated_but_never_echoed(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->startAs($owner, $place)->json('id');
        foreach (['id_front', 'id_back', 'selfie'] as $k) {
            $this->addFile($owner, $sid, $k);
        }
        $r = $this->submitAs($owner, $sid, ['owner_id_number' => '1234'])->assertStatus(422);
        $this->assertStringNotContainsString('1234', $r->getContent() ?: '');
        $this->submitAs($owner, $sid, ['owner_id_number' => '٢٩٩٠١٠١١٢٣٤٥٦٧'])->assertOk(); // Arabic digits normalise to the same number
    }

    public function test_owner_sees_status_but_never_hashes_and_cannot_see_others(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place);
        $body = $this->actingAs($owner, 'sanctum')->getJson("/api/kyc/submissions/{$sid}")->assertOk()->assertJsonPath('status', 'under_review')->getContent();
        $this->assertStringNotContainsString('hash', $body);
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $body);

        [$other] = $this->ownerWithPlace();
        $this->actingAs($other, 'sanctum')->getJson("/api/kyc/submissions/{$sid}")->assertNotFound();
        $this->actingAs($other, 'sanctum')->postJson("/api/kyc/submissions/{$sid}/submit", [])->assertNotFound();
    }

    public function test_no_raw_number_is_stored_anywhere(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place, 'verified');
        [, $token] = $this->reviewer();
        $this->openAll($token, $sid);
        $this->decide($token, $sid, $this->approvePayload())->assertOk();

        // Scan every text-like column of every table for the raw numbers and their Arabic-digit forms.
        $needles = [self::ID_NO, self::REG_NO, self::TAX_NO];
        $cols = DB::select("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('char','varchar','text','mediumtext','longtext','json','tinytext')");
        $checked = 0;
        foreach ($cols as $col) {
            foreach ($needles as $n) {
                $hit = DB::table($col->t)->where($col->c, 'like', "%{$n}%")->count();
                $this->assertSame(0, $hit, "raw number found in {$col->t}.{$col->c}");
            }
            $checked++;
        }
        $this->assertGreaterThan(40, $checked);
        $this->assertNotNull(KycSubmission::findOrFail($sid)->getRawOriginal('owner_id_hash')); // the hash is there instead
    }

    public function test_hashes_are_salted_hmacs_and_purposes_do_not_collide(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place, 'verified', ['register_no' => self::ID_NO, 'tax_no' => self::ID_NO]);
        $s = KycSubmission::findOrFail($sid);
        $this->assertSame(hash_hmac('sha256', 'owner_id:'.self::ID_NO, config('dalil.kyc.hmac_key')), $s->getRawOriginal('owner_id_hash'));
        $this->assertNotSame($s->getRawOriginal('owner_id_hash'), $s->getRawOriginal('register_no_hash'));
        $this->assertNotSame($s->getRawOriginal('register_no_hash'), $s->getRawOriginal('tax_no_hash'));
    }

    // ---- duplicates ----

    public function test_same_id_on_two_places_of_different_accounts_blocks_approval_and_shows_for_reviewer(): void
    {
        [$a, $pa] = $this->ownerWithPlace();
        [$b, $pb] = $this->ownerWithPlace();
        $first = $this->submitted($a, $pa);
        $second = $this->submitted($b, $pb); // allowed to enter the queue, but flagged
        [$rev, $token] = $this->reviewer();

        $q = $this->bearer($token)->getJson('/api/admin/queue')->assertOk()->json('data');
        $rows = collect($q)->where('type', 'kyc')->keyBy('id');
        $this->assertTrue($rows[$first]['duplicate_alert']);
        $this->assertTrue($rows[$second]['duplicate_blocks_approval']);

        $detail = $this->bearer($token)->getJson("/api/admin/kyc/{$second}")->json();
        $this->assertSame($pa->id, $detail['duplicates'][0]['place_id']);
        $this->assertSame('owner_id', $detail['duplicates'][0]['match']);

        $this->openAll($token, $second);
        $this->decide($token, $second, $this->approvePayload())->assertStatus(422)->assertSee('another business account');
        $this->assertSame('under_review', KycSubmission::findOrFail($second)->status->value);
        // Rejecting for the duplicate is allowed and recorded with the automatic checklist result.
        $this->decide($token, $second, ['decision' => 'rejected', 'reason_code' => 'duplicate_identity', 'callback_result' => 'not_done', 'checklist' => ['face_matches' => null]])->assertOk();
        $this->assertFalse(ReviewDecision::latest('id')->first()->checklist['no_duplicate']);
    }

    public function test_same_register_number_alone_also_flags(): void
    {
        [$a, $pa] = $this->ownerWithPlace();
        [$b, $pb] = $this->ownerWithPlace();
        $this->submitted($a, $pa, 'verified');
        $second = $this->submitted($b, $pb, 'verified', ['owner_id_number' => '29801011234568']); // different person, same register
        [, $token] = $this->reviewer();
        $d = $this->bearer($token)->getJson("/api/admin/kyc/{$second}")->json('duplicates');
        $this->assertSame('register_no', $d[0]['match']);
        $this->assertTrue($d[0]['blocks']);
    }

    public function test_one_person_with_two_places_is_flagged_but_not_blocked(): void
    {
        [$a, $pa] = $this->ownerWithPlace();
        $p2 = Place::findOrFail($this->insertPlace(['name' => 'تجريبي مكان تاني', 'claimed_business_account_id' => $a->businessAccount->id]));
        $this->submitted($a, $pa);
        $second = $this->submitted($a, $p2);
        [, $token] = $this->reviewer();
        $d = $this->bearer($token)->getJson("/api/admin/kyc/{$second}")->json('duplicates');
        $this->assertTrue($d[0]['same_account']);
        $this->assertFalse($d[0]['blocks']);
        $this->openAll($token, $second);
        $this->decide($token, $second, $this->approvePayload())->assertOk();
    }

    public function test_double_submit_for_the_same_place_is_stopped_by_the_database(): void
    {
        [$a, $pa] = $this->ownerWithPlace();
        $this->submitted($a, $pa);
        $hash = hash_hmac('sha256', 'owner_id:'.self::ID_NO, config('dalil.kyc.hmac_key'));
        $this->assertRejected(fn () => DB::table('kyc_submissions')->insert([
            'business_account_id' => $a->businessAccount->id, 'place_id' => $pa->id, 'tier_requested' => 'basic', 'status' => 'under_review',
            'owner_id_hash' => $hash, 'consent_version' => 'x', 'consent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    // ---- review ----

    public function test_queue_is_oldest_first_with_sla_and_only_for_reviewers(): void
    {
        [$a, $pa] = $this->ownerWithPlace();
        [$b, $pb] = $this->ownerWithPlace();
        $first = $this->submitted($a, $pa, 'basic', ['owner_id_number' => '29801011234561']);
        $second = $this->submitted($b, $pb, 'basic', ['owner_id_number' => '29801011234562']);
        DB::table('kyc_submissions')->where('id', $first)->update(['submitted_at' => now()->subHours(3), 'sla_due_at' => now()->addMinutes(120)]);
        DB::table('kyc_submissions')->where('id', $second)->update(['submitted_at' => now()->subHour(), 'sla_due_at' => now()->subMinutes(5)]);
        [, $token] = $this->reviewer();

        $rows = collect($this->bearer($token)->getJson('/api/admin/queue')->json('data'))->where('type', 'kyc')->values();
        $this->assertSame([$first, $second], $rows->pluck('id')->all());
        $this->assertSame('due_soon', $rows[0]['sla_state']);
        $this->assertSame('breached', $rows[1]['sla_state']);
        $this->assertLessThan(0, $rows[1]['sla_minutes_left']);
        $this->assertStringNotContainsString('hash', json_encode($rows));

        $admin = User::factory()->role(UserRole::Admin)->create();
        $adminRows = collect($this->actingAs($admin, 'sanctum')->getJson('/api/admin/queue')->json('data'))->where('type', 'kyc');
        $this->assertCount(0, $adminRows);
    }

    public function test_images_are_for_reviewers_only_not_admin_owner_or_visitor(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place);
        $admin = User::factory()->role(UserRole::Admin)->create();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson("/api/admin/kyc/{$sid}")->assertUnauthorized();
        $this->actingAs($owner, 'sanctum')->getJson("/api/admin/kyc/{$sid}")->assertForbidden();
        $this->actingAs($admin, 'sanctum')->getJson("/api/admin/kyc/{$sid}")->assertForbidden();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/kyc/{$sid}/decision", [])->assertForbidden();
    }

    public function test_every_image_opening_is_logged_and_links_are_bound_and_expire(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place);
        [$rev, $token] = $this->reviewer();
        [, $otherToken] = $this->reviewer();

        $files = $this->bearer($token)->getJson("/api/admin/kyc/{$sid}")->assertOk()->json('files');
        $this->assertCount(3, $files);
        $this->assertSame(0, FileAccessLog::count()); // looking at the list opens nothing

        $res = $this->bearer($token)->get($files[0]['url'])->assertOk();
        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertStringStartsWith("\xFF\xD8\xFF", $res->getContent());
        $this->bearer($token)->get($files[0]['url'])->assertOk();
        $this->assertSame(2, FileAccessLog::where('reviewer_id', $rev->id)->where('file_id', $files[0]['id'])->count());
        $this->assertNotNull(FileAccessLog::first()->ip);

        // tampered signature, another reviewer, another session of the same reviewer, no login, expired
        $this->bearer($token)->get($files[0]['url'].'x')->assertForbidden();
        $this->bearer($otherToken)->get($files[0]['url'])->assertForbidden();
        $second = $rev->createToken('other-device')->plainTextToken;
        $this->bearer($second)->get($files[0]['url'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->get($files[0]['url'], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->assertSame(2, FileAccessLog::count()); // refused requests logged nothing and sent no bytes

        $this->travel(config('dalil.kyc.url_ttl_minutes') + 1)->minutes();
        $this->app['auth']->forgetGuards();
        $this->bearer($token)->get($files[0]['url'])->assertForbidden();
    }

    public function test_approval_needs_the_checklist_the_callback_and_every_image_opened(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place, 'verified');
        [, $token] = $this->reviewer();

        $this->decide($token, $sid, $this->approvePayload())->assertStatus(422)->assertSee('open every image');
        $this->openAll($token, $sid);

        foreach (['face_matches', 'id_valid', 'no_tampering'] as $item) { // any "no" on items 1 to 3 blocks
            $p = $this->approvePayload();
            $p['checklist'][$item] = false;
            $this->decide($token, $sid, $p)->assertStatus(422);
        }
        foreach (['names_match', 'place_matches'] as $item) {
            $p = $this->approvePayload();
            $p['checklist'][$item] = null;
            $this->decide($token, $sid, $p)->assertStatus(422);
        }
        $this->decide($token, $sid, $this->approvePayload(['callback_result' => 'no_answer']))->assertStatus(422)->assertSee('confirmation call');
        $this->decide($token, $sid, $this->approvePayload(['observed_id_number' => '29901011234999']))->assertStatus(422)->assertSee('must match');
        $noNumber = $this->approvePayload();
        unset($noNumber['observed_id_number']);
        $this->decide($token, $sid, $noNumber)->assertStatus(422);
        $this->assertSame('under_review', KycSubmission::findOrFail($sid)->status->value);
        $this->assertSame(0, ReviewDecision::count());

        $this->decide($token, $sid, $this->approvePayload())->assertOk()->assertJsonPath('status', 'verified');
    }

    public function test_the_checklist_is_stored_with_every_item_and_the_decision_is_append_only(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place, 'verified');
        [$rev, $token] = $this->reviewer();
        $this->openAll($token, $sid);
        $this->decide($token, $sid, $this->approvePayload())->assertOk();

        $d = ReviewDecision::firstOrFail();
        $this->assertSame($rev->id, $d->reviewer_id);
        $this->assertSame('reached_confirmed', $d->callback_result->value);
        $this->assertNotNull($d->callback_at);
        foreach (['face_matches', 'id_valid', 'no_tampering', 'names_match', 'place_matches', 'files_complete', 'no_duplicate', 'callback_confirmed', 'id_number_matches_photo'] as $k) {
            $this->assertArrayHasKey($k, $d->checklist);
            $this->assertTrue($d->checklist[$k], $k);
        }
        $this->expectException(AppendOnlyViolation::class);
        $d->update(['reason_code' => 'other']);
    }

    public function test_rejection_and_needs_more_need_a_reason_code_from_the_fixed_list(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place);
        [, $token] = $this->reviewer();
        $base = ['callback_result' => 'not_done', 'checklist' => ['face_matches' => false]];

        $this->decide($token, $sid, ['decision' => 'rejected'] + $base)->assertStatus(422);
        $this->decide($token, $sid, ['decision' => 'rejected', 'reason_code' => 'because I said so'] + $base)->assertStatus(422);
        $this->decide($token, $sid, ['decision' => 'needs_more', 'reason_code' => 'blurry_image'] + $base)->assertOk()->assertJsonPath('status', 'needs_more');
        $s = KycSubmission::findOrFail($sid);
        $this->assertNotNull($s->files_delete_after); // abandoned requests are purged too

        // The owner sees a clear reason and can replace a capture and resubmit.
        $v = $this->actingAs($owner, 'sanctum')->getJson("/api/kyc/submissions/{$sid}")->json();
        $this->assertSame('blurry_image', $v['reason_code']);
        $this->assertNotEmpty($v['reason_label']);
        $this->addFile($owner, $sid, 'selfie')->assertCreated();
        $this->assertCount(3, KycFile::where('submission_id', $sid)->get()); // replaced, not added
        $this->submitAs($owner, $sid)->assertOk()->assertJsonPath('status', 'under_review');
        $this->assertNull(KycSubmission::findOrFail($sid)->files_delete_after);
    }

    public function test_a_replaced_image_must_be_opened_again_before_approval(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place);
        [, $token] = $this->reviewer();
        $this->openAll($token, $sid);
        $this->decide($token, $sid, ['decision' => 'needs_more', 'reason_code' => 'blurry_image', 'callback_result' => 'not_done', 'checklist' => ['face_matches' => null]])->assertOk();
        $this->travel(2)->seconds();
        $this->addFile($owner, $sid, 'id_front')->assertCreated();
        $this->submitAs($owner, $sid)->assertOk();
        $this->decide($token, $sid, $this->approvePayload())->assertStatus(422)->assertSee('open every image');
    }

    public function test_reviewer_cannot_review_their_own_request_and_decided_requests_are_final(): void
    {
        $rev = User::factory()->role(UserRole::Reviewer)->create();
        $acct = BusinessAccount::create(['user_id' => $rev->id, 'display_name' => 'Rev biz', 'tier' => 'free']);
        $place = Place::findOrFail($this->insertPlace(['claimed_business_account_id' => $acct->id]));
        // Reviewers cannot be owners through the API, so build the submission directly.
        $sid = DB::table('kyc_submissions')->insertGetId(['business_account_id' => $acct->id, 'place_id' => $place->id, 'tier_requested' => 'basic', 'status' => 'under_review',
            'consent_version' => 'x', 'consent_at' => now(), 'submitted_at' => now(), 'sla_due_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $token = $rev->createToken('t')->plainTextToken;
        $this->decide($token, $sid, ['decision' => 'rejected', 'reason_code' => 'other', 'callback_result' => 'not_done', 'checklist' => ['face_matches' => null]])->assertForbidden();
    }

    public function test_decided_request_cannot_be_decided_again(): void
    {
        [$owner, $place] = $this->ownerWithPlace();
        $sid = $this->submitted($owner, $place);
        [, $token] = $this->reviewer();
        $p = ['decision' => 'rejected', 'reason_code' => 'face_mismatch', 'callback_result' => 'not_done', 'checklist' => ['face_matches' => false]];
        $this->decide($token, $sid, $p)->assertOk();
        $this->decide($token, $sid, $p)->assertStatus(409);
        $this->assertSame(1, ReviewDecision::count());
        // A rejected owner can start again.
        $this->startAs($owner, $place)->assertCreated();
    }

    // ---- badge ----

    public function test_verified_tier_approval_grants_the_badge_basic_tier_does_not(): void
    {
        [$o1, $p1] = $this->ownerWithPlace();
        [$o2, $p2] = $this->ownerWithPlace();
        $basic = $this->submitted($o1, $p1, 'basic');
        $ver = $this->submitted($o2, $p2, 'verified', ['owner_id_number' => '29801011234568', 'register_no' => '777777']);
        [, $token] = $this->reviewer();
        foreach ([$basic, $ver] as $sid) {
            $this->openAll($token, $sid);
            $this->decide($token, $sid, $this->approvePayload(['observed_id_number' => $sid === $ver ? '29801011234568' : self::ID_NO]))->assertOk();
        }
        $this->assertFalse($p1->fresh()->hasBadge());
        $this->assertTrue($p2->fresh()->hasBadge());
        $this->assertSame('verified', $o2->businessAccount->fresh()->tier->value);
        $this->assertSame('free', $o1->businessAccount->fresh()->tier->value);

        $s = KycSubmission::findOrFail($ver);
        $this->assertEqualsWithDelta(now()->addDays(365)->timestamp, $s->valid_until->timestamp, 5);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $s->files_delete_after->timestamp, 5);

        $this->getJson("/api/places/{$p2->id}")->assertJsonPath('data.verified', true);
        $this->get("/places/{$p2->id}")->assertSee('موثّق')->assertSee('نشاط موثّق الهوية والسجل');
        $this->get("/places/{$p1->id}")->assertDontSee('نشاط موثّق الهوية والسجل');
    }

    private function verifiedPlace(): array
    {
        static $n = 0;
        $n++;
        $id = $this->lastId = '29901012'.sprintf('%06d', $n);
        $this->lastReg = 'REG'.$n;
        [$o, $p] = $this->ownerWithPlace();
        $sid = $this->submitted($o, $p, 'verified', ['owner_id_number' => $id, 'register_no' => $this->lastReg]);
        [$rev, $token] = $this->reviewer();
        $this->openAll($token, $sid);
        $this->decide($token, $sid, $this->approvePayload(['observed_id_number' => $id]))->assertOk();

        return [$o, $p->fresh(), $sid, $token, $rev];
    }

    public function test_badge_disappears_at_expiry_and_the_place_stays_published(): void
    {
        [$o, $p, $sid] = $this->verifiedPlace();
        $this->assertTrue($p->hasBadge());

        $this->travel(366)->days(); // no job has run: the badge is derived from the timestamp
        $this->assertFalse($p->fresh()->hasBadge());
        $this->assertSame('published', $p->fresh()->status->value);
        $this->getJson("/api/places/{$p->id}")->assertJsonPath('data.verified', false);

        $this->artisan('kyc:expire')->assertSuccessful();
        $this->assertSame('expired', KycSubmission::findOrFail($sid)->status->value);
        $this->assertNull($p->fresh()->verified_until);
    }

    public function test_owner_is_told_to_renew_30_days_before_the_end(): void
    {
        [$o, $p, $sid] = $this->verifiedPlace();
        $this->assertFalse($this->actingAs($o, 'sanctum')->getJson("/api/kyc/submissions/{$sid}")->json('renewal_due'));
        $this->travel(340)->days();
        $this->assertTrue($this->actingAs($o, 'sanctum')->getJson("/api/kyc/submissions/{$sid}")->json('renewal_due'));
    }

    public function test_changing_name_phone_location_or_address_suspends_the_badge(): void
    {
        foreach (['name' => 'تجريبي اسم جديد', 'phone' => '+201111111111'] as $field => $value) {
            [$o, $p, , $token] = $this->verifiedPlace();
            $r = $this->actingAs($o, 'sanctum')->patchJson("/api/places/{$p->id}", [$field => $value])->assertStatus(202);
            $this->assertTrue($p->fresh()->hasBadge(), 'a pending edit changes nothing yet');
            $this->bearer($token)->postJson('/api/admin/edits/'.$r->json('pending_edit_ids.0').'/decision', ['decision' => 'approve'])->assertOk();
            $this->app['auth']->forgetGuards();
            $p = $p->fresh();
            $this->assertFalse($p->hasBadge(), $field);
            $this->assertSame('changed_'.$field, $p->badge_suspended_reason);
            $this->assertSame('published', $p->status->value);
        }

        [$o, $p] = $this->verifiedPlace();
        $this->actingAs($o, 'sanctum')->patchJson("/api/places/{$p->id}", ['address_text' => 'عنوان جديد'])->assertOk();
        $this->assertFalse($p->fresh()->hasBadge());
        $this->assertSame(1, AuditLog::where('action', 'badge.suspended')->where('subject_id', $p->id)->count());

        [$o, $p, , $token] = $this->verifiedPlace();
        $r = $this->actingAs($o, 'sanctum')->putJson("/api/places/{$p->id}/location", ['latitude' => 30.05, 'longitude' => 31.23])->assertStatus(202);
        $this->bearer($token)->postJson('/api/admin/edits/'.$r->json('edit_id').'/decision', ['decision' => 'approve'])->assertOk();
        $this->assertFalse($p->fresh()->hasBadge());
    }

    public function test_a_rejected_edit_leaves_the_badge_alone(): void
    {
        [$o, $p, , $token] = $this->verifiedPlace();
        $r = $this->actingAs($o, 'sanctum')->patchJson("/api/places/{$p->id}", ['name' => 'تجريبي اسم تاني'])->assertStatus(202);
        $this->bearer($token)->postJson('/api/admin/edits/'.$r->json('pending_edit_ids.0').'/decision', ['decision' => 'reject', 'reason' => 'no'])->assertOk();
        $this->assertTrue($p->fresh()->hasBadge());
    }

    public function test_renewal_with_new_documents_restores_the_badge_and_replaces_the_old_approval(): void
    {
        [$o, $p, $old, $token] = $this->verifiedPlace();
        app(BadgeService::class)->suspendForChange($p, 'name');
        $this->assertFalse($p->fresh()->hasBadge());

        $new = $this->submitted($o, $p->fresh(), 'verified', ['owner_id_number' => $this->lastId, 'register_no' => $this->lastReg]); // same ID and register, same place: allowed because the first is no longer in flight
        $this->openAll($token, $new);
        $this->decide($token, $new, $this->approvePayload(['observed_id_number' => $this->lastId]))->assertOk();
        $this->assertTrue($p->fresh()->hasBadge());
        $this->assertSame('expired', KycSubmission::findOrFail($old)->status->value);
        $this->assertSame('verified', KycSubmission::findOrFail($new)->status->value);
    }

    public function test_reviewer_can_revoke_a_badge_with_a_reason(): void
    {
        [$o, $p, $sid, $token] = $this->verifiedPlace();
        $this->bearer($token)->postJson("/api/admin/kyc/{$sid}/revoke", [])->assertStatus(422);
        $this->bearer($token)->postJson("/api/admin/kyc/{$sid}/revoke", ['reason_code' => 'data_changed'])->assertOk();
        $this->assertFalse($p->fresh()->hasBadge());
        $this->assertSame(1, AuditLog::where('action', 'badge.revoked')->count());
        $this->assertSame(2, ReviewDecision::where('submission_id', $sid)->count());
    }

    // ---- retention ----

    public function test_files_are_deleted_on_schedule_and_the_decision_and_hashes_stay(): void
    {
        [$o, $p, $sid] = $this->verifiedPlace();
        $keys = KycFile::where('submission_id', $sid)->pluck('storage_key');
        $this->assertCount(5, $keys);
        $hash = KycSubmission::findOrFail($sid)->getRawOriginal('owner_id_hash');

        $this->artisan('kyc:purge-files')->assertSuccessful();
        foreach ($keys as $k) {
            Storage::disk('kyc')->assertExists($k); // not yet: 30 days have not passed
        }

        $this->travel(31)->days();
        $this->artisan('kyc:purge-files')->assertSuccessful();
        foreach ($keys as $k) {
            Storage::disk('kyc')->assertMissing($k);
        }
        $s = KycSubmission::findOrFail($sid);
        $this->assertNotNull($s->files_deleted_at);
        $this->assertSame($hash, $s->getRawOriginal('owner_id_hash'));
        $this->assertSame(1, ReviewDecision::where('submission_id', $sid)->count());
        $this->assertSame(5, KycFile::where('submission_id', $sid)->whereNotNull('deleted_at')->count());
        $this->assertSame(1, AuditLog::where('action', 'kyc.files_purged')->count());
        $this->assertGreaterThan(0, FileAccessLog::count()); // the access trail survives too

        // Idempotent, and the badge is untouched (it lives for a year, the images for a month).
        $this->artisan('kyc:purge-files')->assertSuccessful();
        $this->assertSame(1, AuditLog::where('action', 'kyc.files_purged')->count());
        $this->assertTrue($p->fresh()->hasBadge());
    }

    public function test_deleted_images_cannot_be_opened_and_renewal_needs_a_new_capture(): void
    {
        [$o, $p, $sid, $token, $rev] = $this->verifiedPlace();
        $fileId = KycFile::where('submission_id', $sid)->value('id');
        $this->travel(31)->days();
        $this->artisan('kyc:purge-files')->assertSuccessful();
        $this->app['auth']->forgetGuards();
        $this->bearer($token)->getJson("/api/admin/kyc/{$sid}")->assertOk()->assertJsonPath('files.0.url', null)->assertJsonPath('files.0.deleted', true);
        $before = FileAccessLog::count();
        $url = URL::temporarySignedRoute('kyc.file', now()->addMinutes(5), ['file' => $fileId, 'u' => $rev->id, 't' => $rev->tokens()->first()->id]);
        $this->bearer($token)->get($url)->assertStatus(410); // even a fresh, valid link says gone
        $this->assertSame($before, FileAccessLog::count());
    }

    public function test_unfinished_drafts_are_purged_and_a_failed_deletion_is_loud(): void
    {
        [$o, $p] = $this->ownerWithPlace();
        $sid = $this->startAs($o, $p)->json('id');
        $this->addFile($o, $sid, 'id_front')->assertCreated();
        $key = KycFile::firstOrFail()->storage_key;

        $this->travel(9)->days();
        $this->artisan('kyc:purge-files --check')->assertFailed(); // overdue by more than a day: nothing ran, the monitor sees it
        $this->artisan('kyc:purge-files')->assertSuccessful();
        Storage::disk('kyc')->assertMissing($key);
        $this->artisan('kyc:purge-files --check')->assertSuccessful();
        $this->assertSame('not_submitted', KycSubmission::findOrFail($sid)->status->value);
    }

    public function test_purge_failure_exits_non_zero_and_is_audited_and_retried(): void
    {
        [$o, $p] = $this->ownerWithPlace();
        $sid = $this->startAs($o, $p)->json('id');
        $this->addFile($o, $sid, 'id_front')->assertCreated();
        $this->travel(8)->days();

        $this->app->instance(KycFileStore::class, new class extends KycFileStore
        {
            public function delete(string $key): bool
            {
                return false;
            }
        });
        $this->artisan('kyc:purge-files')->assertFailed();
        $this->assertSame(1, AuditLog::where('action', 'kyc.purge_failed')->count());
        $this->assertNull(KycSubmission::findOrFail($sid)->files_deleted_at);
        $this->assertNull(KycFile::firstOrFail()->deleted_at);
    }

    public function test_badge_is_an_accessible_icon_everywhere_a_place_shows(): void
    {
        [$o, $p, $sid, $token] = $this->verifiedPlace();
        [$o2, $p2] = $this->ownerWithPlace(['name' => 'تجريبي بدون شارة']);

        $page = $this->get("/places/{$p->id}")->assertOk();
        $page->assertSee('class="vbadge"', false)->assertSee('aria-label="موثّق - Verified"', false)->assertSee('title="موثّق"', false)
            ->assertSee('نشاط موثّق الهوية والسجل')->assertDontSee('class="badge"', false);
        $this->get("/places/{$p2->id}")->assertDontSee('class="vbadge"', false);

        // list card
        $cat = Category::find($p->category_id)->slug;
        $this->get("/c/{$cat}")->assertOk()->assertSee('class="vbadge"', false);

        // the nearby script builds the same icon, the queue flags places with a valid badge
        $this->assertStringContainsString('verifiedBadge(p.badge)', file_get_contents(public_path('js/nearby.js')));
        $this->assertStringContainsString('vbadge', file_get_contents(public_path('js/badge.js')));
        $this->assertStringContainsString('--verified', file_get_contents(public_path('css/app.css')));
        $this->bearer($token)->getJson('/api/admin/queue')->assertOk();
        $r = $this->actingAs($o, 'sanctum')->patchJson("/api/places/{$p->id}", ['name' => 'تجريبي اسم جديد'])->assertStatus(202);
        $row = collect($this->bearer($token)->getJson('/api/admin/queue')->json('data'))->firstWhere('type', 'edit');
        $this->assertTrue($row['place_verified']);
        $this->assertArrayNotHasKey('verified_until', $row);
    }

    public function test_gold_badge_is_a_distinct_accessible_icon_on_every_surface_and_cannot_be_requested_yet(): void
    {
        [$o, $p, $sid, $token] = $this->verifiedPlace();
        $this->assertSame('verified', $p->fresh()->badgeLevel());
        $this->assertSame('verified', $this->getJson("/api/places/{$p->id}")->json('data.badge'));

        // a gold request is refused while the gold switch is off
        config(['dalil.gold.open' => false]);
        [$o2, $p2] = $this->ownerWithPlace();
        $this->actingAs($o2, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $p2->id, 'tier' => 'gold', 'consent' => true, 'consent_version' => 'test-consent-v0'])->assertStatus(422);

        // grant gold directly (the reviewer path for it does not exist yet)
        app(BadgeService::class)->grant($p->fresh(), now()->addYear(), 'gold');
        $this->assertSame('gold', $p->fresh()->badgeLevel());
        $this->get("/places/{$p->id}")->assertOk()->assertSee('vbadge vbadge--gold', false)
            ->assertSee('aria-label="موثّق ذهبي - Gold verified"', false)->assertSee('title="موثّق ذهبي"', false)->assertSee('توثيق ذهبي');
        $cat = Category::find($p->category_id)->slug;
        $this->get("/c/{$cat}")->assertSee('vbadge--gold', false);
        $this->assertSame('gold', $this->getJson("/api/places/{$p->id}")->json('data.badge'));
        $this->assertStringContainsString('vbadge--gold', file_get_contents(public_path('js/badge.js')));
        $this->assertStringContainsString('--verified-gold', file_get_contents(public_path('css/app.css')));

        // the queue shows the tier and still hides the raw columns
        $this->actingAs($o, 'sanctum')->patchJson("/api/places/{$p->id}", ['name' => 'تجريبي اسم تاني'])->assertStatus(202);
        $row = collect($this->bearer($token)->getJson('/api/admin/queue')->json('data'))->firstWhere('type', 'edit');
        $this->assertSame('gold', $row['place_badge']);
        $this->assertArrayNotHasKey('badge_tier', $row);

        // a revoke clears the tier with the rest of the badge
        app(BadgeService::class)->revoke($p->fresh(), 'test', $o);
        $this->assertNull($p->fresh()->badgeLevel());
        $this->assertNull($p->fresh()->badge_tier);
    }

    public function test_the_scheduler_has_the_kyc_jobs(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('kyc:purge-files')->expectsOutputToContain('kyc:expire')->assertSuccessful();
    }

    public function test_requests_are_rate_limited(): void
    {
        [$o, $p] = $this->ownerWithPlace();
        $codes = [];
        for ($i = 0; $i < 22; $i++) {
            $codes[] = $this->actingAs($o, 'sanctum')->postJson('/api/kyc/submissions', ['place_id' => $p->id, 'tier' => 'basic', 'consent' => true, 'consent_version' => 'test-consent-v0'])->status();
        }
        $this->assertContains(429, $codes);
    }

    public function test_audit_log_records_the_whole_trail_without_sensitive_values(): void
    {
        [$o, $p, $sid] = $this->verifiedPlace();
        $actions = AuditLog::pluck('action')->all();
        foreach (['kyc.started', 'kyc.file_added', 'kyc.submitted', 'kyc.approved'] as $a) {
            $this->assertContains($a, $actions);
        }
        $blob = AuditLog::all()->map(fn ($r) => json_encode([$r->before, $r->after]))->implode(' ');
        $this->assertStringNotContainsString(self::ID_NO, $blob);
        $this->assertStringNotContainsString('hash', $blob);
    }
}
