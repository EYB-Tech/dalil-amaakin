<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** Eloquent builder that refuses bulk update and delete, which skip model events. */
final class AppendOnlyBuilder extends Builder
{
    public function update(array $values)
    {
        throw new AppendOnlyViolation('Append-only table: update refused.');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new AppendOnlyViolation('Append-only table: upsert refused.');
    }

    public function delete()
    {
        throw new AppendOnlyViolation('Append-only table: delete refused.');
    }

    public function forceDelete()
    {
        throw new AppendOnlyViolation('Append-only table: delete refused.');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw new AppendOnlyViolation('Append-only table: update refused.');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw new AppendOnlyViolation('Append-only table: update refused.');
    }
}
