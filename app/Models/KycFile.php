<?php

namespace App\Models;

use App\Enums\KycFileKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KycFile extends Model
{
    protected $table = 'kyc_files';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['kind' => KycFileKind::class, 'encrypted' => 'boolean', 'deleted_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(KycSubmission::class, 'submission_id');
    }
}
