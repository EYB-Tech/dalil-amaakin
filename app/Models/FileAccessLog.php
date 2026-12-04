<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;

class FileAccessLog extends Model
{
    use AppendOnly;

    protected $table = 'file_access_log';

    protected $guarded = ['id'];

    public $timestamps = false;
}
