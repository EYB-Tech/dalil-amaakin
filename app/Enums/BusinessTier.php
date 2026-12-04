<?php

namespace App\Enums;

enum BusinessTier: string
{
    case Free = 'free';
    case Verified = 'verified';
    case Featured = 'featured';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
