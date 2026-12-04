<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Support\AppendOnlyViolation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends Model
{
    protected $guarded = ['id'];

    /** Columns that are fixed when the invoice is created. Only the status and its payment or void fields move. */
    private const FROZEN = ['business_account_id', 'place_id', 'coupon_id', 'amount_minor', 'list_amount_minor', 'discount_minor', 'currency',
        'description', 'issued_by', 'issued_at', 'due_date'];

    protected static function booted(): void
    {
        static::updating(function (Invoice $invoice) {
            foreach (self::FROZEN as $col) {
                if ($invoice->isDirty($col)) {
                    throw new AppendOnlyViolation("An invoice cannot be edited after it is issued ({$col}). Void it and issue a new one.");
                }
            }
        });
        static::deleting(fn () => throw new AppendOnlyViolation('An invoice cannot be deleted. Void it instead.'));
    }

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'payment_method' => PaymentMethod::class,
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
            'due_date' => 'date',
        ];
    }

    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function number(): string
    {
        return 'INV-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> */
    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number(),
            'business_account_id' => $this->business_account_id,
            'place_id' => $this->place_id,
            'amount' => number_format($this->amount_minor / 100, 2, '.', ''),
            'amount_minor' => (int) $this->amount_minor,
            'list_amount_minor' => $this->list_amount_minor === null ? null : (int) $this->list_amount_minor,
            'discount_minor' => $this->discount_minor === null ? null : (int) $this->discount_minor,
            'coupon_id' => $this->coupon_id,
            'currency' => $this->currency,
            'description' => $this->description,
            'status' => $this->status->value,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'due_date' => $this->due_date?->toDateString(),
            'payment_method' => $this->payment_method?->value,
            'payment_reference' => $this->payment_reference,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'void_reason' => $this->void_reason,
            'voided_at' => $this->voided_at?->toIso8601String(),
        ];
    }
}
