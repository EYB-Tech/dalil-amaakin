<?php

namespace App\Enums;

enum KycStatus: string
{
    case NotSubmitted = 'not_submitted';
    case UnderReview = 'under_review';
    case NeedsMore = 'needs_more';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Expired = 'expired';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
