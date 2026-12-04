<?php

namespace App\Models;

use App\Enums\BusinessTier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessAccount extends Model
{
    protected $table = 'business_accounts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tier' => BusinessTier::class];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
