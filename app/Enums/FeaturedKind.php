<?php

namespace App\Enums;

enum FeaturedKind: string
{
    case Trial = 'trial';
    case Paid = 'paid';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
