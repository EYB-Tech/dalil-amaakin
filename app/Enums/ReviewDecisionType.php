<?php

namespace App\Enums;

enum ReviewDecisionType: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
    case NeedsMore = 'needs_more';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
