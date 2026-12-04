<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public const ALL = [
        ['restaurants', 'مطاعم', 'Restaurants'],
        ['cafes', 'كافيهات', 'Cafes'],
        ['bakeries-sweets', 'مخابز وحلويات', 'Bakeries and sweets'],
        ['supermarkets', 'سوبر ماركت وبقالة', 'Supermarkets and groceries'],
        ['pharmacies', 'صيدليات', 'Pharmacies'],
        ['clinics', 'عيادات ومراكز طبية', 'Clinics and medical centers'],
        ['car-services', 'خدمات سيارات', 'Car services'],
        ['mechanics', 'ورش وصيانة', 'Workshops and repair'],
        ['salons', 'صالونات وعناية', 'Salons and personal care'],
        ['gyms', 'جيم ورياضة', 'Gyms and sports'],
        ['education', 'تعليم ومراكز تدريب', 'Education and training'],
        ['shops', 'محلات ومتاجر', 'Shops and stores'],
        ['electronics', 'إلكترونيات وموبايلات', 'Electronics and mobiles'],
        ['home-services', 'خدمات منزلية', 'Home services'],
        ['banks-atms', 'بنوك وصرافات', 'Banks and ATMs'],
        ['other', 'أخرى', 'Other'],
    ];

    public function run(): void
    {
        foreach (self::ALL as $i => [$slug, $ar, $en]) {
            Category::updateOrCreate(['slug' => $slug], ['name_ar' => $ar, 'name_en' => $en, 'sort_order' => ($i + 1) * 10]);
        }
    }
}
