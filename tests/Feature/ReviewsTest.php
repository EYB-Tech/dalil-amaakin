<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BusinessAccount;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class ReviewsTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    private function ownerOf(int $placeId): User
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $a = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'Biz', 'tier' => 'free']);
        DB::table('places')->where('id', $placeId)->update(['claimed_business_account_id' => $a->id]);

        return $u;
    }

    private function reviewer(): User
    {
        return User::factory()->role(UserRole::Reviewer)->create();
    }

    public function test_registered_user_posts_one_review_per_place_and_it_waits_for_the_queue(): void
    {
        $placeId = $this->insertPlace();
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/reviews", ['rating' => 5, 'body' => 'مكان جميل'])
            ->assertCreated()->assertJsonPath('status', 'pending');

        // One review per user per place.
        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/reviews", ['rating' => 4])->assertStatus(422);

        // The review waits in the reviewer queue, and is not public yet.
        $this->getJson("/api/places/$placeId")->assertJsonPath('data.rating_count', 0);
        $queue = $this->actingAs($this->reviewer(), 'sanctum')->getJson('/api/admin/queue')->assertOk()->json('data');
        $this->assertCount(1, array_filter($queue, fn ($r) => $r['type'] === 'review' && $r['rating'] === 5));

        // Approved: it shows on the place page and the public API.
        $reviewId = Review::where('place_id', $placeId)->value('id');
        $this->actingAs($this->reviewer(), 'sanctum')->postJson("/api/admin/reviews/$reviewId/decision", ['decision' => 'approve'])->assertOk();
        $this->getJson("/api/places/$placeId")->assertJsonPath('data.rating_count', 1)->assertJsonPath('data.reviews.0.body', 'مكان جميل');
        $this->get("/places/$placeId")->assertOk()->assertSee('مكان جميل');

        $this->assertNotNull(AuditLog::where('action', 'review.created')->first());
        $this->assertNotNull(AuditLog::where('action', 'review.moderated')->where('subject_id', $reviewId)->first());
    }

    public function test_rejection_needs_a_reason_and_a_reviewer_cannot_moderate_their_own_place(): void
    {
        $placeId = $this->insertPlace();
        $owner = $this->ownerOf($placeId);
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/reviews", ['rating' => 1, 'body' => 'سيء'])->assertCreated();
        $reviewId = Review::where('place_id', $placeId)->value('id');

        // Rejection without a reason is refused.
        $this->actingAs($this->reviewer(), 'sanctum')->postJson("/api/admin/reviews/$reviewId/decision", ['decision' => 'reject'])->assertStatus(422);

        // A reviewer who owns the place cannot moderate its reviews.
        $owner->update(['role' => UserRole::Reviewer]);
        $this->actingAs($owner, 'sanctum')->postJson("/api/admin/reviews/$reviewId/decision", ['decision' => 'approve'])->assertForbidden();

        // A proper rejection hides the review.
        $this->actingAs($this->reviewer(), 'sanctum')->postJson("/api/admin/reviews/$reviewId/decision", ['decision' => 'reject', 'reason' => 'كلام مسيء'])->assertOk();
        $this->getJson("/api/places/$placeId")->assertJsonPath('data.rating_count', 0);
    }

    public function test_visitors_cannot_post_and_owners_cannot_review_their_own_place(): void
    {
        $placeId = $this->insertPlace();
        $this->postJson("/api/places/$placeId/reviews", ['rating' => 5])->assertUnauthorized();

        $owner = $this->ownerOf($placeId);
        $this->actingAs($owner, 'sanctum')->postJson("/api/places/$placeId/reviews", ['rating' => 5])->assertForbidden();
    }

    public function test_links_and_spam_words_are_refused_before_the_queue(): void
    {
        config(['dalil.review.spam_words' => ['ربح مضمون']]);
        $placeId = $this->insertPlace();
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/reviews", ['rating' => 5, 'body' => 'شوف http://spam.example'])->assertStatus(422);
        $this->actingAs($user, 'sanctum')->postJson("/api/places/$placeId/reviews", ['rating' => 5, 'body' => 'ربح مضمون من هنا'])->assertStatus(422);
        $this->assertSame(0, Review::count());
    }

    public function test_owner_replies_but_never_deletes(): void
    {
        $placeId = $this->insertPlace();
        $owner = $this->ownerOf($placeId);
        $reviewId = Review::create(['place_id' => $placeId, 'user_id' => User::factory()->create()->id, 'rating' => 4, 'body' => 'كويس', 'status' => 'published'])->id;

        // A stranger cannot reply.
        $this->actingAs(User::factory()->create(), 'sanctum')->putJson("/api/places/$placeId/reviews/$reviewId/reply", ['reply' => 'x'])->assertForbidden();

        // The owner replies, and the reply shows publicly.
        $this->actingAs($owner, 'sanctum')->putJson("/api/places/$placeId/reviews/$reviewId/reply", ['reply' => 'شكرًا ليك'])->assertOk();
        $this->getJson("/api/places/$placeId")->assertJsonPath('data.reviews.0.owner_reply', 'شكرًا ليك');

        // There is no delete route for owners.
        $this->assertContains($this->actingAs($owner, 'sanctum')->deleteJson("/api/places/$placeId/reviews/$reviewId")->getStatusCode(), [404, 405]);
        $this->assertNotNull(AuditLog::where('action', 'review.replied')->first());
    }

    public function test_reported_reviews_are_decided_in_the_queue(): void
    {
        $placeId = $this->insertPlace();
        $reviewId = Review::create(['place_id' => $placeId, 'user_id' => User::factory()->create()->id, 'rating' => 1, 'body' => 'سب', 'status' => 'published'])->id;

        // A visitor reports the review; it shows in the queue with the review text.
        $this->postJson("/api/reviews/$reviewId/report", ['reason' => 'فيه شتايم'])->assertCreated();
        $queue = $this->actingAs($this->reviewer(), 'sanctum')->getJson('/api/admin/queue')->assertOk()->json('data');
        $this->assertCount(1, array_filter($queue, fn ($r) => $r['type'] === 'report' && $r['review_id'] === $reviewId));

        // Actioned: the review is removed from the public page.
        $reportId = Report::where('review_id', $reviewId)->value('id');
        $this->actingAs($this->reviewer(), 'sanctum')->postJson("/api/admin/reports/$reportId/decision", ['decision' => 'actioned'])->assertOk();
        $this->getJson("/api/places/$placeId")->assertJsonPath('data.rating_count', 0);
        $this->assertNotNull(AuditLog::where('action', 'report.decided')->first());
    }

    public function test_mine_returns_only_the_signed_in_users_review(): void
    {
        $placeId = $this->insertPlace();
        $author = User::factory()->create();
        Review::create(['place_id' => $placeId, 'user_id' => $author->id, 'rating' => 4, 'body' => 'كويس', 'status' => 'pending']);

        $this->getJson("/api/places/$placeId/reviews/mine")->assertUnauthorized();
        $this->actingAs($author, 'sanctum')->getJson("/api/places/$placeId/reviews/mine")
            ->assertOk()->assertJsonPath('review.status', 'pending')->assertJsonPath('review.rating', 4);
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson("/api/places/$placeId/reviews/mine")
            ->assertOk()->assertJsonPath('review', null);
    }

    public function test_review_rate_limit(): void
    {
        $user = User::factory()->create();
        $ids = collect(range(1, 6))->map(fn () => $this->insertPlace());
        foreach ($ids->take(5) as $id) {
            $this->actingAs($user, 'sanctum')->postJson("/api/places/$id/reviews", ['rating' => 3])->assertCreated();
        }
        $this->actingAs($user, 'sanctum')->postJson("/api/places/{$ids->last()}/reviews", ['rating' => 3])->assertStatus(429);
    }
}
