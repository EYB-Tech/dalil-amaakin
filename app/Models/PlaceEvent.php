<?php

namespace App\Models;

use App\Enums\PlaceEventKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class PlaceEvent extends Model
{
    protected $table = 'place_events';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['kind' => PlaceEventKind::class, 'created_at' => 'datetime'];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /** Count at most one event per kind per place per hour per visitor IP. The IP is never stored. */
    public static function record(Place $place, PlaceEventKind $kind, string $ip): ?self
    {
        $key = 'pev|'.$kind->value.'|'.$place->id.'|'.sha1($ip.'|'.date('YmdH'));
        if (! Cache::add($key, 1, now()->addHour())) {
            return null;
        }

        return self::create(['place_id' => $place->id, 'kind' => $kind, 'created_at' => now()]);
    }

    /** @return array<string, array{total: int, last_30_days: int}> */
    public static function statsFor(Place $place): array
    {
        $rows = self::where('place_id', $place->id)
            ->selectRaw('kind, count(*) as total, sum(created_at >= ?) as last_30', [now()->subDays(30)])
            ->groupBy('kind')->get()->keyBy(fn ($r) => $r->kind->value);

        $out = [];
        foreach (PlaceEventKind::cases() as $k) {
            $out[$k->value] = ['total' => (int) ($rows[$k->value]->total ?? 0), 'last_30_days' => (int) ($rows[$k->value]->last_30 ?? 0)];
        }

        return $out;
    }
}
