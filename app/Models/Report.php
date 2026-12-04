<?php

namespace App\Models;

use App\Enums\ReportStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Report extends Model
{
    protected $table = 'reports';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => ReportStatus::class];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }
}
