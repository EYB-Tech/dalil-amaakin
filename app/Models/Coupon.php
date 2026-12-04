<?php

namespace App\Models;

use App\Enums\CouponType;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    /** No I, O, 0 or 1: they are easy to misread when a code is read out or typed. */
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['type' => CouponType::class, 'expires_at' => 'datetime', 'enabled' => 'boolean'];
    }

    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', $code));
    }

    public static function isValidCode(string $code): bool
    {
        return (bool) preg_match('/^['.self::ALPHABET.']{4,20}$/', $code);
    }

    public static function generate(int $length = 8): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }

    /** Derived, never stored: a coupon closes by itself when the count runs out or the date passes. */
    public function state(): string
    {
        return match (true) {
            ! $this->enabled => 'disabled',
            $this->expires_at !== null && $this->expires_at->isPast() => 'expired',
            $this->uses_count >= $this->max_total_uses => 'exhausted',
            default => 'active',
        };
    }

    /** @return array<string, mixed> */
    public function toAdmin(): array
    {
        return [
            'id' => $this->id, 'code' => $this->code, 'type' => $this->type->value, 'value' => (int) $this->value,
            'max_total_uses' => (int) $this->max_total_uses, 'uses_count' => (int) $this->uses_count,
            'uses_left' => max(0, $this->max_total_uses - $this->uses_count),
            'expires_at' => $this->expires_at?->toIso8601String(), 'enabled' => $this->enabled, 'state' => $this->state(),
        ];
    }
}
