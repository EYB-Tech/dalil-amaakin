<?php

namespace Tests\Unit;

use App\Services\IdentifierHasher;
use PHPUnit\Framework\TestCase;

class IdentifierHasherTest extends TestCase
{
    private const KEY = 'unit-test-key-0123456789abcdef-0123456789';

    public function test_normalisation_makes_spellings_equal(): void
    {
        $h = new IdentifierHasher(self::KEY);
        $latin = $h->hash('29901011234567', 'national_id');

        foreach (['٢٩٩٠١٠١١٢٣٤٥٦٧', '2990 1011 2345 67', '29901-0112-34567', ' 29901011234567 ', '۲۹۹۰۱۰۱۱۲۳۴۵۶۷'] as $variant) {
            $this->assertSame($latin, $h->hash($variant, 'national_id'), "variant {$variant}");
        }
    }

    public function test_normalise_handles_letters_slashes_and_invisible_marks(): void
    {
        $h = new IdentifierHasher(self::KEY);
        $this->assertSame('AB12345', $h->normalize("ab/123\u{200F}-45"));
    }

    public function test_output_is_64_hex_and_does_not_contain_the_number(): void
    {
        $out = (new IdentifierHasher(self::KEY))->hash('29901011234567', 'national_id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $out);
        $this->assertStringNotContainsString('29901011234567', $out);
    }

    public function test_it_is_keyed_and_purpose_separated(): void
    {
        $a = new IdentifierHasher(self::KEY);
        $b = new IdentifierHasher('another-key-0123456789abcdef-0123456789');

        $this->assertNotSame($a->hash('123456', 'national_id'), $b->hash('123456', 'national_id'));
        $this->assertNotSame($a->hash('123456', 'national_id'), $a->hash('123456', 'commercial_register'));
        $this->assertSame($a->hash('123456', 'tax'), $a->hash('123456', 'tax'));
    }

    public function test_a_missing_or_short_key_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        new IdentifierHasher('too-short');
    }

    public function test_a_null_key_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        new IdentifierHasher(null);
    }

    public function test_an_empty_number_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new IdentifierHasher(self::KEY))->hash(' - - ', 'national_id');
    }
}
