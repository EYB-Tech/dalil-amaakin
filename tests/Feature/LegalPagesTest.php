<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\LegalTextService;
use App\Services\SlaSettings;
use Database\Seeders\LegalDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LegalDocumentsSeeder::class);
    }

    private function admin(): User
    {
        return User::factory()->role(UserRole::Admin)->create();
    }

    private function setSetting(string $key, mixed $value): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => $key],
            ['value' => json_encode($value), 'updated_at' => now()],
        );
    }

    private function preview(string $key): string
    {
        return URL::temporarySignedRoute('legal.'.$key, now()->addMinutes(10));
    }

    private function fillDecisions(string $document): void
    {
        foreach (app(LegalTextService::class)->decisions() as $key => $decision) {
            if (in_array($document, $decision['documents'], true)) {
                $this->setSetting(LegalTextService::DECISION_PREFIX.$key, 'قيمة '.$key);
            }
        }
    }

    public function test_a_draft_is_not_readable_by_a_guest(): void
    {
        foreach (['/terms', '/privacy', '/kyc-consent', '/sla'] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_a_signed_preview_shows_the_draft_with_noindex_and_the_open_decisions(): void
    {
        $response = $this->get($this->preview('terms'));

        $response->assertOk()
            ->assertSee('مسودة غير منشورة')
            ->assertSee('noindex,nofollow', false)
            ->assertSee('قرار مطلوب', false)
            ->assertSee('السن الأدنى لإنشاء حساب')
            ->assertSee('اسم الجهة المشغلة وبياناتها وعنوانها')
            ->assertDontSee('href="/terms"', false);
    }

    public function test_sla_numbers_are_read_from_the_admin_settings_not_from_the_text(): void
    {
        app(SlaSettings::class)->update(
            ['uptime_percent' => 99.5, 'support_reply_hours' => 12, 'review_hours' => 36],
            $this->admin(),
        );

        $html = $this->get($this->preview('sla'))->assertOk()->getContent();

        $this->assertStringContainsString('99.5%', $html);
        $this->assertStringContainsString('12 ساعة عمل', $html);
        $this->assertStringContainsString('36 ساعة عمل', $html);
        $this->assertStringNotContainsString('{{uptime_percent}}', $html);
        $this->assertStringNotContainsString('{{support_reply_hours}}', $html);
    }

    public function test_a_document_becomes_public_only_when_it_is_published_and_every_decision_is_filled(): void
    {
        $this->setSetting(LegalTextService::PUBLISH_PREFIX.'terms', true);

        $this->get('/terms')->assertNotFound();

        $this->fillDecisions('terms');

        $this->get('/terms')->assertOk()
            ->assertDontSee('noindex', false)
            ->assertDontSee('مسودة غير منشورة')
            ->assertDontSee('قرار مطلوب', false)
            ->assertSee('قيمة min_age')
            ->assertSee('href="/terms"', false);

        $public = array_column(app(LegalTextService::class)->publicDocuments(), 'key');
        $this->assertContains('terms', $public);
        $this->assertNotContains('privacy', $public);
    }

    public function test_the_privacy_data_table_renders_as_an_html_table(): void
    {
        $html = $this->get($this->preview('privacy'))->assertOk()->getContent();

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<th>', $html);
        $this->assertStringContainsString('الغرض', $html);
        $this->assertStringContainsString('لا تُخزَّن إحداثيات الزائر', $html);
    }

    public function test_the_consent_page_shows_the_document_version(): void
    {
        $this->get($this->preview('consent'))
            ->assertOk()
            ->assertSee('نسخة النص')
            ->assertDontSee('[[version]]', false);
    }

    public function test_the_footer_links_only_public_documents(): void
    {
        $this->setSetting(LegalTextService::PUBLISH_PREFIX.'consent', true);
        $this->fillDecisions('consent');

        $html = $this->get('/kyc-consent')->assertOk()->getContent();

        $this->assertStringContainsString('href="/kyc-consent"', $html);
        $this->assertStringNotContainsString('href="/terms"', $html);
    }

    public function test_an_admin_saves_the_decisions_and_publishes_a_document(): void
    {
        $admin = $this->admin();
        $decisions = [];
        foreach (app(LegalTextService::class)->decisions() as $key => $decision) {
            $decisions[$key] = 'قيمة '.$key;
        }

        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings/legal', [
            'decisions' => $decisions,
            'published' => ['terms' => true],
        ])->assertOk()->assertJsonPath('data.documents.0.is_public', true);

        $this->assertTrue(DB::table('audit_log')->where('action', 'legal.settings_changed')->exists());
        $this->get('/terms')->assertOk()->assertSee('قيمة entity_name');
    }

    public function test_publishing_is_refused_while_a_decision_is_still_open(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->putJson('/api/admin/settings/legal', ['published' => ['terms' => true]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('published');

        $this->assertFalse(app(LegalTextService::class)->isPublished('terms'));

        $this->get('/terms')->assertNotFound();
        $this->get($this->preview('terms'))->assertOk()->assertSee('مسودة غير منشورة');
        $this->assertFalse(app(LegalTextService::class)->isPublic('terms'));
    }

    public function test_a_non_admin_cannot_read_or_change_the_legal_settings(): void
    {
        $owner = User::factory()->role(UserRole::Owner)->create();

        $this->actingAs($owner, 'sanctum')->getJson('/api/admin/settings/legal')->assertForbidden();
        $this->actingAs($owner, 'sanctum')->putJson('/api/admin/settings/legal', ['decisions' => ['min_age' => '18']])->assertForbidden();
    }
}
