<?php

namespace App\Services\Kyc;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Due time after N working hours. Weekend days (Friday and Saturday in Egypt) do not count. Uses the business timezone. */
final class SlaCalculator
{
    /** @param list<int> $weekendDays Carbon dayOfWeek values */
    public function __construct(private readonly array $weekendDays, private readonly string $timezone) {}

    public static function fromConfig(): self
    {
        return new self(config('dalil.kyc.weekend_days'), config('dalil.timezone'));
    }

    public function dueAt(CarbonInterface $start, int $workingHours): CarbonImmutable
    {
        $t = CarbonImmutable::instance($start)->setTimezone($this->timezone);
        $left = $workingHours * 60;

        while (true) {
            if (in_array($t->dayOfWeek, $this->weekendDays, true)) {
                $t = $t->addDay()->startOfDay();

                continue;
            }
            $minutesToMidnight = (int) $t->diffInMinutes($t->addDay()->startOfDay(), true);
            if ($left <= $minutesToMidnight) {
                return $t->addMinutes($left)->utc();
            }
            $left -= $minutesToMidnight;
            $t = $t->addDay()->startOfDay();
        }
    }
}
