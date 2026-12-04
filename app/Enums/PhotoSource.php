<?php

namespace App\Enums;

enum PhotoSource: string
{
    case Owner = 'owner';
    case Visitor = 'visitor';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
