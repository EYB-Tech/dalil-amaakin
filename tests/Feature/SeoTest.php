<?php

namespace Tests\Feature;

use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class SeoTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->whereIn('slug', ['cairo', 'giza'])->update(['is_active' => true]);
    }

    public function test_sitemap_lists_home_categories_and_published_places(): void
    {
        $category = Category::firstOrFail();
        $placeId = $this->insertPlace(['latitude' => '30.0450000', 'longitude' => '31.2360000', 'location_status' => 'pinned']);

        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml')
            ->assertSee('<loc>'.url('/').'</loc>', false)
            ->assertSee('<loc>'.url('/c/'.$category->slug).'</loc>', false)
            ->assertSee('<loc>'.url('/places/'.$placeId).'</loc>', false);
    }

    public function test_sitemap_excludes_unpublished_places(): void
    {
        $draftId = $this->insertPlace(['status' => 'draft', 'name' => 'Draft place']);
        $this->get('/sitemap.xml')->assertDontSee('/places/'.$draftId.'<', false);
    }

    public function test_robots_txt_allows_crawling_and_references_sitemap(): void
    {
        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee('User-agent: *', false)
            ->assertSee('Sitemap: '.url('/sitemap.xml'), false);
    }

    public function test_pages_expose_open_graph_and_twitter_tags(): void
    {
        $placeId = $this->insertPlace(['latitude' => '30.0450000', 'longitude' => '31.2360000', 'location_status' => 'pinned']);

        $this->get('/places/'.$placeId)
            ->assertOk()
            ->assertSee('<meta property="og:title"', false)
            ->assertSee('<meta property="og:description"', false)
            ->assertSee('<meta property="og:url"', false)
            ->assertSee('<meta name="twitter:card" content="summary">', false);
    }
}

