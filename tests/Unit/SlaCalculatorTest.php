<?php

namespace Tests\Unit;

use App\Services\Kyc\SlaCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SlaCalculatorTest extends TestCase
{
    private function calc(): SlaCalculator
    {
        return new SlaCalculator([5, 6], 'Africa/Cairo'); // Friday, Saturday off
    }

    private function due(string $startCairo, int $hours): string
    {
        return $this->calc()->dueAt(CarbonImmutable::parse($startCairo, 'Africa/Cairo'), $hours)->setTimezone('Africa/Cairo')->format('D Y-m-d H:i');
    }

    public function test_midweek_start_adds_calendar_hours(): void
    {
        // 2026-12-06 is a Sunday.
        $this->assertSame('Tue 2026-12-08 10:00', $this->due('2026-12-06 10:00', 48));
    }

    public function test_weekend_hours_do_not_count(): void
    {
        // Wed 2026-12-09 10:00 + 48 working hours: Wed 14h left, Thu 24h, then Fri and Sat skipped, Sun 10h.
        $this->assertSame('Sun 2026-12-13 10:00', $this->due('2026-12-09 10:00', 48));
    }

    public function test_submitted_on_a_weekend_starts_counting_on_sunday(): void
    {
        $this->assertSame('Tue 2026-12-15 00:00', $this->due('2026-12-11 15:00', 48)); // Friday afternoon
        $this->assertSame('Tue 2026-12-15 00:00', $this->due('2026-12-12 03:00', 48)); // Saturday night
    }

    public function test_zero_hours_is_now(): void
    {
        $this->assertSame('Sun 2026-12-06 10:00', $this->due('2026-12-06 10:00', 0));
    }
}
