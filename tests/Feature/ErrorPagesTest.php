<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use MakesPlaces, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    public function test_404_page_uses_site_layout_and_tone(): void
    {
        $this->get('/c/no-such-category')
            ->assertNotFound()
            ->assertSee('الصفحة غير موجودة')
            ->assertSee('العودة إلى الرئيسية')
            ->assertDontSee('Whoops');
    }

    public function test_403_page_uses_site_layout_and_tone(): void
    {
        $html = view('errors.403')->render();
        $this->assertStringContainsString('غير مسموح بالوصول', $html);
        $this->assertStringContainsString('دخول أصحاب الأماكن', $html);
    }

    public function test_500_page_renders_without_error(): void
    {
        $html = view('errors.500')->render();
        $this->assertStringContainsString('حدث خطأ غير متوقع', $html);
        $this->assertStringContainsString('العودة إلى الرئيسية', $html);
    }
}
