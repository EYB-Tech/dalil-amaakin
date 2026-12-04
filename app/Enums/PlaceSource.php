<?php

namespace App\Enums;

enum PlaceSource: string
{
    case Owner = 'owner';
    case Seed = 'seed';
    case Visitor = 'visitor';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
