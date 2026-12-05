<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LegalDocument extends Model
{
    protected $fillable = ['key', 'title', 'body', 'version', 'is_published', 'published_at'];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public static function find(string $key): ?self
    {
        return static::query()->where('key', $key)->first();
    }
}
