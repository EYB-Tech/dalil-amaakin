<?php

namespace App\Enums;

enum CouponType: string
{
    /** Free Featured subscription for `value` days. */
    case FreePeriod = 'free_period';
    /** `value` percent off a subscription invoice (1 to 99). */
    case Percent = 'percent';
    /** `value` piasters off a subscription invoice. */
    case Fixed = 'fixed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
