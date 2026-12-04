<?php

namespace App\Enums;

enum FileAccessAction: string
{
    case View = 'view';
    case Download = 'download';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
