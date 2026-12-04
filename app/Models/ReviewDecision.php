<?php

namespace App\Models;

use App\Enums\CallbackResult;
use App\Enums\ReviewDecisionType;
use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;

class ReviewDecision extends Model
{
    use AppendOnly;

    protected $table = 'review_decisions';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['decision' => ReviewDecisionType::class, 'callback_result' => CallbackResult::class, 'checklist' => 'array', 'decided_at' => 'datetime', 'callback_at' => 'datetime'];
    }
}
