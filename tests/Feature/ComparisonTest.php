<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class ComparisonTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    private function owner(): array
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي '.$u->id, 'tier' => 'free']);

        return [$u, $acct, $this->insertPlace(['name' => 'تجريبي مكاني', 'claimed_business_account_id' => $acct->id])];
    }

    private function views(int $placeId, int $n, ?string $at = null): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('place_events')->insert(['place_id' => $placeId, 'kind' => 'view', 'created_at' => $at ?? now()]);
        }
    }

    public function test_a_small_group_is_withheld(): void
    {
        [$u, , $pid] = $this->owner();
        foreach (range(1, 4) as $i) {
            $this->insertPlace(['name' => 'تجريبي منافس '.$i]);
        }
        $this->actingAs($u, 'sanctum')->getJson("/api/me/places/{$pid}/comparison")->assertOk()->assertJson(['available' => false])->assertJsonMissingPath('views_30_days');
    }

    public function test_numbers_are_aggregates_and_name_no_competitor(): void
    {
        [$u, , $pid] = $this->owner();
        $peers = [];
        foreach (range(1, 5) as $i) {
            $peers[] = $this->insertPlace(['name' => 'تجريبي منافس سري '.$i]);
        }
        foreach ([0, 1, 2, 3, 4] as $i => $n) {
            $this->views($peers[$i], $n);
        }
        $this->views($pid, 3);
        $this->views($pid, 50, now()->subDays(40)); // outside the 30 day window

        $res = $this->actingAs($u, 'sanctum')->getJson("/api/me/places/{$pid}/comparison")->assertOk();
        $res->assertJsonPath('available', true)->assertJsonPath('peers', 5)
            ->assertJsonPath('views_30_days.mine', 3)->assertJsonPath('views_30_days.peer_median', 2)
            ->assertJsonPath('views_30_days.ahead_of_percent', 60);
        $this->assertStringNotContainsString('سري', $res->getContent());
        $this->assertStringNotContainsString((string) $peers[0], json_encode(array_keys($res->json())));
    }

    public function test_peers_are_the_same_category_and_exclude_unpublished_places(): void
    {
        [$u, , $pid] = $this->owner();
        $other = Category::where('id', '<>', DB::table('places')->where('id', $pid)->value('category_id'))->value('id');
        foreach (range(1, 3) as $i) {
            $this->insertPlace(['name' => 'تجريبي ن'.$i]);
        }
        $this->insertPlace(['name' => 'تجريبي مسودة', 'status' => 'draft']);
        $this->insertPlace(['name' => 'تجريبي تصنيف آخر', 'category_id' => $other]);
        $this->actingAs($u, 'sanctum')->getJson("/api/me/places/{$pid}/comparison")->assertJson(['available' => false]);
        foreach (range(1, 2) as $i) {
            $this->insertPlace(['name' => 'تجريبي زيادة '.$i]);
        }
        $this->actingAs($u, 'sanctum')->getJson("/api/me/places/{$pid}/comparison")->assertJsonPath('peers', 5);
    }

    public function test_ratings_use_published_reviews_only(): void
    {
        [$u, , $pid] = $this->owner();
        $peers = array_map(fn ($i) => $this->insertPlace(['name' => 'تجريبي ر'.$i]), range(1, 5));
        $reviewer = User::factory()->create();
        $mk = fn ($place, $rating, $status, $uid) => DB::table('reviews')->insert(['place_id' => $place, 'user_id' => $uid, 'rating' => $rating, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $mk($pid, 5, 'published', $reviewer->id);
        $mk($peers[0], 3, 'published', $reviewer->id);
        $mk($peers[1], 1, 'pending', $reviewer->id);

        $this->actingAs($u, 'sanctum')->getJson("/api/me/places/{$pid}/comparison")
            ->assertJsonPath('rating.mine', 5)->assertJsonPath('rating.mine_count', 1)->assertJsonPath('rating.peer_average', 3);
    }

    public function test_only_the_owner_of_the_place_can_read_it(): void
    {
        [, , $pid] = $this->owner();
        [$stranger] = $this->owner();
        $this->actingAs($stranger, 'sanctum')->getJson("/api/me/places/{$pid}/comparison")->assertForbidden();
        $this->actingAs(User::factory()->role(UserRole::User)->create(), 'sanctum')->getJson("/api/me/places/{$pid}/comparison")->assertForbidden();
    }
}
