<?php

namespace App\Models;

use App\Enums\ReportStatus;
use App\Services\Kyc\SlaCalculator;
use App\Services\SlaSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Report extends Model
{
    protected $table = 'reports';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => ReportStatus::class, 'sla_due_at' => 'datetime'];
    }

    /** The review time promised for reports comes from the admin's `review_hours` service level, set once on arrival. */
    protected static function booted(): void
    {
        static::creating(function (Report $report) {
            if ($report->sla_due_at === null) {
                $report->sla_due_at = SlaCalculator::fromConfig()->dueAt(now(), (int) app(SlaSettings::class)->get('review_hours'));
            }
        });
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
