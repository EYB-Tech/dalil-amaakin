<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class PhotosTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
        Storage::fake('public');
    }

    private function ownerOf(int $placeId): User
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $a = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'Biz', 'tier' => 'free']);
        DB::table('places')->where('id', $placeId)->update(['claimed_business_account_id' => $a->id]);

        return $u;
    }

    public function test_owner_uploads_without_consent_and_it_waits_for_the_queue(): void
    {
        $placeId = $this->insertPlace();
        $owner = $this->ownerOf($placeId);

        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$placeId/photos", ['photo' => UploadedFile::fake()->image('a.jpg')])
            ->assertCreated()->assertJsonPath('status', 'pending');

        $photo = Photo::sole();
        $this->assertSame('owner', $photo->source->value);
        $this->assertNull($photo->consent_at);
        $this->assertNotNull(AuditLog::where('action', 'photo.uploaded')->first());

        // Approved: it shows on the place page and the public API.
        $this->actingAs(User::factory()->role(UserRole::Reviewer)->create(), 'sanctum')
            ->postJson("/api/admin/photos/{$photo->id}/decision", ['decision' => 'approve'])->assertOk();
        $this->getJson("/api/places/$placeId")->assertJsonPath('data.photos.0.source', 'owner');
        $this->get("/places/$placeId")->assertOk()->assertSee('gallery');
    }

    public function test_visitor_upload_needs_consent_and_a_rejection_deletes_the_file(): void
    {
        $placeId = $this->insertPlace();
        $user = User::factory()->create();

        // No consent: refused.
        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/photos", ['photo' => UploadedFile::fake()->image('a.jpg')])->assertStatus(422);
        // Not an image: refused.
        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/photos", ['photo' => UploadedFile::fake()->create('a.pdf', 10), 'consent' => '1'])->assertStatus(422);

        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/photos", ['photo' => UploadedFile::fake()->image('a.jpg'), 'consent' => '1'])->assertCreated();
        $photo = Photo::sole();
        $this->assertSame('visitor', $photo->source->value);
        $this->assertNotNull($photo->consent_at);

        // Rejection needs a reason and deletes the file.
        $this->actingAs(User::factory()->role(UserRole::Reviewer)->create(), 'sanctum')
            ->postJson("/api/admin/photos/{$photo->id}/decision", ['decision' => 'reject'])->assertStatus(422);
        $this->actingAs(User::factory()->role(UserRole::Reviewer)->create(), 'sanctum')
            ->postJson("/api/admin/photos/{$photo->id}/decision", ['decision' => 'reject', 'reason' => 'صورة مش واضحة'])->assertOk();
        Storage::disk('public')->assertMissing($photo->storage_key);
        $this->assertNotNull(AuditLog::where('action', 'photo.moderated')->first());
    }

    public function test_visitors_cannot_upload_and_the_owner_cannot_moderate_their_own_photos(): void
    {
        $placeId = $this->insertPlace();
        $this->postJson("/api/places/$placeId/photos", ['photo' => UploadedFile::fake()->image('a.jpg')])->assertUnauthorized();

        $owner = $this->ownerOf($placeId);
        $photo = Photo::create(['place_id' => $placeId, 'uploader_id' => User::factory()->create()->id, 'source' => 'visitor', 'status' => 'pending', 'storage_key' => 'x.jpg', 'consent_at' => now()]);
        $owner->update(['role' => UserRole::Reviewer]);
        $this->actingAs($owner, 'sanctum')->postJson("/api/admin/photos/{$photo->id}/decision", ['decision' => 'approve'])->assertForbidden();
    }
}
