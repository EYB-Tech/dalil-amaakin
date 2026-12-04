<?php

namespace Database\Seeders;

use App\Models\Area;
use App\Models\Category;
use App\Models\Governorate;
use App\Models\Place;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * FAKE demo data for screenshots and local work. Every name starts with "تجريبي" and source_ref is "demo".
 * Activates Cairo and Giza locally. Refuses to run in production.
 */
class DemoPlacesSeeder extends Seeder
{
    private const AREAS = [
        ['cairo', 'downtown', 'وسط البلد', 30.0444, 31.2357],
        ['cairo', 'zamalek', 'الزمالك', 30.0626, 31.2197],
        ['cairo', 'nasr-city', 'مدينة نصر', 30.0561, 31.3301],
        ['giza', 'dokki', 'الدقي', 30.0383, 31.2118],
        ['giza', 'mohandessin', 'المهندسين', 30.0561, 31.2005],
    ];

    private const NAMES = [
        'restaurants' => ['مطعم الأمل', 'مطعم النيل', 'كشري الحارة'],
        'cafes' => ['كافيه الركن', 'قهوة الميدان'],
        'pharmacies' => ['صيدلية الشفاء', 'صيدلية الحياة'],
        'supermarkets' => ['سوبر ماركت الخير'],
        'clinics' => ['عيادة النور'],
        'salons' => ['صالون الأناقة'],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoPlacesSeeder must not run in production.');
        }
        $this->call([GovernorateSeeder::class, CategorySeeder::class]);
        Governorate::whereIn('slug', ['cairo', 'giza'])->update(['is_active' => true]);

        mt_srand(7);
        foreach (self::AREAS as [$gov, $slug, $name, $lat, $lng]) {
            $g = Governorate::where('slug', $gov)->first();
            $area = Area::firstOrCreate(['governorate_id' => $g->id, 'slug' => $slug], ['name_ar' => $name]);
            $n = 0;
            foreach (self::NAMES as $catSlug => $names) {
                foreach ($names as $nm) {
                    $n++;
                    $ref = "demo:{$slug}:{$catSlug}:{$n}";
                    $pinned = $n % 7 !== 0; // some demo places have no pin and must never show in nearby
                    Place::updateOrCreate(['source_ref' => $ref], [
                        'name' => "تجريبي - {$nm} ({$name})", 'category_id' => Category::where('slug', $catSlug)->value('id'),
                        'governorate_id' => $g->id, 'area_id' => $area->id, 'address_text' => "شارع تجريبي {$n}، {$name}",
                        'phone' => '+2010'.str_pad((string) (10000000 + $n * 137 + strlen($slug)), 8, '0'), 'status' => 'published', 'source' => 'seed',
                        'latitude' => $pinned ? round($lat + (mt_rand(-900, 900) / 100000), 7) : null,
                        'longitude' => $pinned ? round($lng + (mt_rand(-900, 900) / 100000), 7) : null,
                        'location_status' => $pinned ? 'pinned' : 'no_pin',
                    ]);
                }
            }
        }
    }
}
