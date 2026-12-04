<?php

namespace App\Enums;

enum PlaceEventKind: string
{
    case View = 'view';
    case Call = 'call';
    case Whatsapp = 'whatsapp';
    case Directions = 'directions';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
