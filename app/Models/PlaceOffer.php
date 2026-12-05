<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PlaceOffer extends Model
{
    protected $fillable = ['place_id', 'title', 'description', 'starts_on', 'ends_on', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'starts_on' => 'date', 'ends_on' => 'date'];
    }

    /** Active offers whose date window (if any) covers today. */
    public static function currentFor(int $placeId): Builder
    {
        $today = today();

        return static::where('place_id', $placeId)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->orderBy('ends_on')->orderBy('id');
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id, 'title' => $this->title, 'description' => $this->description,
            'starts_on' => $this->starts_on?->toDateString(), 'ends_on' => $this->ends_on?->toDateString(),
            'is_active' => $this->is_active,
        ];
    }
}
