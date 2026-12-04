<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    public function test_spellings_normalise_to_e164(): void
    {
        foreach (['01012345678', '+201012345678', '201012345678', '0020 101 234 5678', '٠١٠١٢٣٤٥٦٧٨', '010-1234-5678'] as $raw) {
            $this->assertSame('+201012345678', Phone::normalize($raw), $raw);
        }
    }

    public function test_non_mobile_numbers_are_rejected(): void
    {
        foreach (['0233445566', '01312345678', '1234', '', 'abc', '+14155550100'] as $raw) {
            $this->assertNull(Phone::normalize($raw), $raw);
        }
    }
}
