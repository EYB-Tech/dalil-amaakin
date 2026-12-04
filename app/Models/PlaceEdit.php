<?php

namespace App\Models;

use App\Enums\EditStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlaceEdit extends Model
{
    protected $table = 'place_edits';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => EditStatus::class, 'decided_at' => 'datetime'];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
