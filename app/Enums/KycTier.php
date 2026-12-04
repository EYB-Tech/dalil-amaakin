<?php

namespace App\Enums;

enum KycTier: string
{
    case Basic = 'basic';
    case Verified = 'verified';
    /** Higher standard than Verified. Criteria are still a proposal, so requests for it are refused for now. */
    case Gold = 'gold';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
