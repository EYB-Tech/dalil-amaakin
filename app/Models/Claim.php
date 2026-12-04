<?php

namespace App\Models;

use App\Enums\CallbackResult;
use App\Enums\ClaimStatus;
use Illuminate\Database\Eloquent\Model;

class Claim extends Model
{
    protected $table = 'claims';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => ClaimStatus::class, 'decided_at' => 'datetime', 'callback_result' => CallbackResult::class, 'callback_at' => 'datetime'];
    }
}
