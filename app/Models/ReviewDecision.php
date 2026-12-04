<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReviewDecision extends Model
{
    protected $table = 'review_decisions';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['checklist' => 'array', 'decided_at' => 'datetime', 'callback_at' => 'datetime'];
    }
}
