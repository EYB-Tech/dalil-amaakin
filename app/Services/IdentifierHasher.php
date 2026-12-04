<?php

namespace App\Services;

use RuntimeException;

/**
 * Salted HMAC-SHA256 of sensitive identifiers (national ID, commercial register, tax number).
 * The raw number is normalised, hashed, and then discarded by the caller. Never stored, never logged.
 */
final class IdentifierHasher
{
    private const ARABIC_INDIC = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    private const EASTERN_ARABIC_INDIC = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    public function __construct(private readonly ?string $key)
    {
        if ($key === null || strlen($key) < 32) {
            throw new RuntimeException('KYC_HMAC_KEY must be set to a secret of at least 32 characters.');
        }
    }

    public static function fromConfig(): self
    {
        return new self(config('dalil.kyc.hmac_key'));
    }

    /** Latin digits, no whitespace, dashes, dots or slashes. Letters are upper-cased (register numbers may contain them). */
    public function normalize(string $number): string
    {
        $n = str_replace(self::ARABIC_INDIC, range(0, 9), $number);
        $n = str_replace(self::EASTERN_ARABIC_INDIC, range(0, 9), $n);
        $n = preg_replace('/[\s\-_.\/\\\\\x{200E}\x{200F}\x{202A}-\x{202E}\x{00A0}]+/u', '', $n) ?? '';

        return mb_strtoupper($n);
    }

    /** @return string 64 lowercase hex characters */
    public function hash(string $number, string $purpose): string
    {
        $normalized = $this->normalize($number);
        if ($normalized === '') {
            throw new \InvalidArgumentException('Identifier is empty after normalisation.');
        }

        // The purpose prefix keeps an ID hash from ever equalling a register or tax hash of the same digits.
        return hash_hmac('sha256', $purpose.':'.$normalized, $this->key);
    }
}
