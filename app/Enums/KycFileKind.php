<?php

namespace App\Enums;

enum KycFileKind: string
{
    case IdFront = 'id_front';
    case IdBack = 'id_back';
    case Selfie = 'selfie';
    case BusinessOwnerId = 'business_owner_id';
    case TaxCard = 'tax_card';
    case CommercialRegister = 'commercial_register';
    case PremisesProof = 'premises_proof';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
