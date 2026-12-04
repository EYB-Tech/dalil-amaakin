<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;

/** One row per coupon use. Append-only: a use is never edited or removed. */
class CouponRedemption extends Model
{
    use AppendOnly;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['redeemed_at' => 'datetime'];
    }
}
