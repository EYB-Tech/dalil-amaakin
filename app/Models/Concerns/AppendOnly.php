<?php

namespace App\Models\Concerns;

use App\Support\AppendOnlyBuilder;
use App\Support\AppendOnlyViolation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Application-layer append-only guard. Works on any host. Rows can be created, never changed or removed through
 * Eloquent or its query builder. Raw SQL and DB::table() are not covered; the optional database triggers
 * (migration 2026_12_04_300000) close that gap where the host allows triggers. See docs/operations.md.
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new AppendOnlyViolation(static::class.' is append-only: update refused.'));
        static::deleting(fn () => throw new AppendOnlyViolation(static::class.' is append-only: delete refused.'));
    }

    public function newEloquentBuilder($query): Builder
    {
        return new AppendOnlyBuilder($query);
    }
}
