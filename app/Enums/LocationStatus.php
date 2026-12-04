<?php

namespace App\Enums;

enum LocationStatus: string
{
    case NoPin = 'no_pin';
    case Pinned = 'pinned';
    case NeedsReview = 'needs_review';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
