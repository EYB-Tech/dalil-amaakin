<?php

namespace Database\Seeders;

use App\Models\Governorate;
use Illuminate\Database\Seeder;

/**
 * The 27 governorates of Egypt. All start inactive: the launch governorate is Aswan (owner decision, 5 Dec 2026)
 * and the others are switched on with `php artisan dalil:activate-governorate <slug>` or in admin.
 */
class GovernorateSeeder extends Seeder
{
    public const ALL = [
        ['cairo', 'القاهرة', 'Cairo'],
        ['giza', 'الجيزة', 'Giza'],
        ['alexandria', 'الإسكندرية', 'Alexandria'],
        ['qalyubia', 'القليوبية', 'Qalyubia'],
        ['port-said', 'بورسعيد', 'Port Said'],
        ['suez', 'السويس', 'Suez'],
        ['damietta', 'دمياط', 'Damietta'],
        ['dakahlia', 'الدقهلية', 'Dakahlia'],
        ['sharqia', 'الشرقية', 'Sharqia'],
        ['gharbia', 'الغربية', 'Gharbia'],
        ['monufia', 'المنوفية', 'Monufia'],
        ['beheira', 'البحيرة', 'Beheira'],
        ['kafr-el-sheikh', 'كفر الشيخ', 'Kafr El Sheikh'],
        ['ismailia', 'الإسماعيلية', 'Ismailia'],
        ['fayoum', 'الفيوم', 'Fayoum'],
        ['beni-suef', 'بني سويف', 'Beni Suef'],
        ['minya', 'المنيا', 'Minya'],
        ['assiut', 'أسيوط', 'Assiut'],
        ['sohag', 'سوهاج', 'Sohag'],
        ['qena', 'قنا', 'Qena'],
        ['luxor', 'الأقصر', 'Luxor'],
        ['aswan', 'أسوان', 'Aswan'],
        ['red-sea', 'البحر الأحمر', 'Red Sea'],
        ['new-valley', 'الوادي الجديد', 'New Valley'],
        ['matrouh', 'مطروح', 'Matrouh'],
        ['north-sinai', 'شمال سيناء', 'North Sinai'],
        ['south-sinai', 'جنوب سيناء', 'South Sinai'],
    ];

    public function run(): void
    {
        foreach (self::ALL as [$slug, $ar, $en]) {
            // is_active is never overwritten on re-seed: it may have been switched on or off in production.
            // Only the launch governorate (owner decision: Aswan) starts on; the other 26 start off.
            Governorate::firstOrCreate(['slug' => $slug], ['name_ar' => $ar, 'name_en' => $en, 'is_active' => $slug === config('dalil.launch_governorate')]);
        }
    }
}
