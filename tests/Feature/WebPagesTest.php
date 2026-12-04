<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Category;
use App\Models\Governorate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class WebPagesTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        DB::table('governorates')->whereIn('slug', ['cairo', 'giza'])->update(['is_active' => true]);
    }

    private function publishedPlace(array $attrs = []): int
    {
        return $this->insertPlace($attrs + [
            'latitude' => '30.0450000',
            'longitude' => '31.2360000',
            'location_status' => 'pinned',
        ]);
    }

    public function test_home_page_renders_rtl_with_manifest_and_categories(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('manifest.webmanifest')
            ->assertSee('sw.js')
            ->assertSee('التصنيفات');
    }

    public function test_nearby_page_has_immediate_area_picker_fallback(): void
    {
        // The area picker must be present in the served HTML (not only after JS),
        // so a denied location permission shows it immediately.
        $this->get('/nearby')
            ->assertOk()
            ->assertSee('الأقرب ليا')
            ->assertSee('اختار منطقتك');
    }

    public function test_category_page_lists_published_place(): void
    {
        $id = $this->publishedPlace(['name' => 'Test Cafe One']);
        $slug = Category::query()->orderBy('id')->value('slug');

        $this->get('/c/'.$slug)
            ->assertOk()
            ->assertSee('Test Cafe One');

        $this->get('/c/no-such-category')->assertNotFound();
    }

    public function test_governorate_and_area_pages_render(): void
    {
        $area = Area::create([
            'governorate_id' => Governorate::query()->where('slug', 'giza')->value('id'),
            'slug' => 'dokki',
            'name_ar' => 'الدقي',
        ]);
        $this->publishedPlace(['name' => 'Dokki Spot', 'area_id' => $area->id,
            'governorate_id' => $area->governorate_id]);

        $this->get('/g/giza')->assertOk()->assertSee('الدقي');
        $this->get('/g/giza/dokki')->assertOk()->assertSee('Dokki Spot');
        $this->get('/g/giza/nowhere')->assertNotFound();
        // Inactive governorate must not be browsable.
        $this->get('/g/luxor')->assertNotFound();
    }

    public function test_place_page_renders_and_unpublished_is_404(): void
    {
        $id = $this->publishedPlace(['name' => 'Pinned Place']);
        $this->get('/places/'.$id)->assertOk()->assertSee('Pinned Place');

        $draft = $this->insertPlace(['name' => 'Draft Place', 'status' => 'draft']);
        $this->get('/places/'.$draft)->assertNotFound();
    }

    public function test_sitemap_includes_place_urls(): void
    {
        $id = $this->publishedPlace();
        $response = $this->get('/sitemap.xml');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/xml');
        $response->assertSee('/places/'.$id, false);
    }

    public function test_pwa_assets_are_served(): void
    {
        // Static files are not routed through the framework in tests, so verify them on disk.
        $manifestPath = public_path('manifest.webmanifest');
        $this->assertFileExists($manifestPath);
        $manifest = json_decode(file_get_contents($manifestPath), true);
        $this->assertSame('دليل الأماكن', $manifest['name']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('rtl', $manifest['dir']);

        $swPath = public_path('sw.js');
        $this->assertFileExists($swPath);
        $sw = file_get_contents($swPath);
        $this->assertStringContainsString('/offline', $sw);
        // The service worker must never cache API responses.
        $this->assertStringContainsString('/api/', $sw);

        $this->get('/offline')->assertOk();
    }

    public function test_owner_pin_and_queue_pages_render(): void
    {
        $id = $this->publishedPlace();
        $this->get('/owner')->assertOk();
        $this->get('/owner/pin/'.$id)->assertOk();
        $this->get('/admin/queue')->assertOk();
    }

    public function test_place_without_pin_never_appears_in_nearby_results(): void
    {
        $this->insertPlace(['name' => 'No Pin Place', 'latitude' => null, 'longitude' => null, 'location_status' => 'no_pin']);
        $pinned = $this->publishedPlace(['name' => 'Pinned Place']);

        $response = $this->getJson('/api/places/nearby?lat=30.0444&lng=31.2357');
        $response->assertOk();
        $names = collect($response->json('places'))->pluck('name');
        $this->assertContains('Pinned Place', $names);
        $this->assertNotContains('No Pin Place', $names);
    }
}
