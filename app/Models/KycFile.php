<?php

namespace App\Models;

use App\Enums\KycFileKind;
use Illuminate\Database\Eloquent\Model;

class KycFile extends Model
{
    protected $table = 'kyc_files';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['kind' => KycFileKind::class, 'encrypted' => 'boolean', 'deleted_at' => 'datetime'];
    }
}
