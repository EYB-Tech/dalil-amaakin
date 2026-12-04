<?php

namespace App\Support;

final class Phone
{
    /** Egyptian mobile in any common spelling (Arabic digits too) to E.164 "+201XXXXXXXXX", or null. */
    public static function normalize(string $raw): ?string
    {
        $d = str_replace(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9), $raw);
        $d = preg_replace('/[^\d+]/', '', $d) ?? '';
        $d = preg_replace('/^(\+?20|0020)/', '', $d) ?? '';
        $d = ltrim($d, '0');
        if (preg_match('/^1[0125]\d{8}$/', $d) !== 1) {
            return null;
        }

        return '+20'.$d;
    }
}
