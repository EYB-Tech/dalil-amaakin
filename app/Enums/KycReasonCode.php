<?php

namespace App\Enums;

/** Fixed reasons a reviewer can give (PRD section 9). Free text is never accepted in place of a code. */
enum KycReasonCode: string
{
    case Blurry = 'blurry_image';
    case Glare = 'glare_on_image';
    case ExpiredId = 'expired_id';
    case FaceMismatch = 'face_mismatch';
    case TamperingSuspected = 'tampering_suspected';
    case NameMismatch = 'name_mismatch';
    case BusinessMismatch = 'business_mismatch';
    case DuplicateIdentity = 'duplicate_identity';
    case CallbackDenied = 'callback_denied';
    case CallbackNoAnswer = 'callback_no_answer';
    case DocumentsIncomplete = 'documents_incomplete';
    case DocumentsExpired = 'documents_expired';
    case DataChanged = 'data_changed';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    /** Short owner-facing label. */
    public function label(): string
    {
        return match ($this) {
            self::Blurry => 'الصورة مش واضحة',
            self::Glare => 'في لمعان على الصورة',
            self::ExpiredId => 'البطاقة منتهية',
            self::FaceMismatch => 'الوش في السيلفي مش مطابق للبطاقة',
            self::TamperingSuspected => 'في شك في سلامة الصورة',
            self::NameMismatch => 'الاسم مش مطابق',
            self::BusinessMismatch => 'بيانات المنشأة مش مطابقة لصفحة المكان',
            self::DuplicateIdentity => 'البيانات دي مستخدمة في طلب تاني',
            self::CallbackDenied => 'مكالمة التأكيد اتنفت',
            self::CallbackNoAnswer => 'محدش رد على مكالمة التأكيد',
            self::DocumentsIncomplete => 'المستندات ناقصة',
            self::DocumentsExpired => 'مستندات منتهية',
            self::DataChanged => 'بيانات المكان اتغيرت',
            self::Other => 'سبب تاني، هنكلمك',
        };
    }
}
