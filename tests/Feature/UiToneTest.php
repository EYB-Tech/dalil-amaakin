<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class UiToneTest extends TestCase
{
    /** The UI speaks simple Modern Standard Arabic. Colloquial words must not come back. */
    public function test_ui_strings_use_no_colloquial_words(): void
    {
        $banned = ['مفيش', 'لسه', 'بتظهر', 'ضيف', 'عايز', 'كده', 'اتحفظ', 'استنى', 'مقدرناش', 'مينفعش', 'ده', 'دي', 'حاجة', 'كتير', 'تاني', 'تانية', 'غلط', 'بيظهر', 'بتبان', 'هيظهر', 'اتبعت', 'لحد', 'رايح', 'فاضي', 'هيتصل', 'من غير', 'مش', 'ليك', 'ليا', 'الوش', 'ضهر', 'التليفون', 'الموبايل', 'الإيميل', 'كلمة السر', 'تمام', 'محتاجين', 'تقدر', 'قايمة', 'عندنا', 'مقفول', 'اختار', 'زي', 'برّه', 'الفلتر', 'بنجيب', 'حصلت', 'بنحدد', 'بنرفع', 'لازم', 'الاتنين', 'التلات', 'الأربع', 'شوية', 'شيل', 'بيتم', 'بس', 'محدش', 'اتنفت', 'هنكلمك'];
        $files = array_merge(
            File::glob(resource_path('views/**/*.blade.php')),
            File::glob(public_path('js/*.js')),
            File::glob(app_path('**/*.php')),
        );
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $content = file_get_contents($file);
            foreach ($banned as $word) {
                $pattern = '/(?<![\p{L}\p{N}_])'.preg_quote($word, '/').'(?![\p{L}\p{N}_])/u';
                $this->assertSame(0, preg_match($pattern, $content), "Found banned word «{$word}» in {$file}");
            }
        }
    }
}
