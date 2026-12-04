<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FileAccessLog extends Model
{
    protected $table = 'file_access_log';

    protected $guarded = ['id'];

    public $timestamps = false;
}
