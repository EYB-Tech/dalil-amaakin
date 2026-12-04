<?php

namespace App\Models;

use App\Enums\EditStatus;
use Illuminate\Database\Eloquent\Model;

class PlaceEdit extends Model
{
    protected $table = 'place_edits';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => EditStatus::class, 'decided_at' => 'datetime'];
    }
}
