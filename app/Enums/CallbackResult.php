<?php

namespace App\Enums;

enum CallbackResult: string
{
    case ReachedConfirmed = 'reached_confirmed';
    case NoAnswer = 'no_answer';
    case Denied = 'denied';
    case NotDone = 'not_done';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
