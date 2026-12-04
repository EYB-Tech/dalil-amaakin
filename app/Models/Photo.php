<?php

namespace App\Models;

use App\Enums\ModerationStatus;
use App\Enums\PhotoSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Photo extends Model
{
    protected $table = 'photos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => ModerationStatus::class, 'source' => PhotoSource::class, 'consent_at' => 'datetime'];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
