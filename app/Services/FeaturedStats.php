<?php

namespace App\Services;

use App\Models\Place;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Impressions and clicks for Featured placements, as daily totals per place. Anonymous by design: a visitor is only
 * ever a hash of the IP and the current hour, held in the cache for that hour to stop repeats, never in the database.
 * Only places that are featured right now are counted.
 */
final class FeaturedStats
{
    public function __construct(private readonly FeaturedService $featured) {}

    /** @param list<int> $placeIds the places a visitor was just shown in a Featured slot */
    public function impressions(array $placeIds, ?string $ip): void
    {
        foreach (array_unique($placeIds) as $id) {
            $this->bump((int) $id, 'impressions', $ip);
        }
    }

    public function click(Place $place, ?string $ip): bool
    {
        if (! $this->featured->isFeatured($place)) {
            return false;
        }

        return $this->bump($place->id, 'clicks', $ip);
    }

    private function bump(int $placeId, string $col, ?string $ip): bool
    {
        // An unknown IP is not counted: we cannot tell repeats from new visitors.
        if ($ip === null || $ip === '') {
            return false;
        }
        if (! Cache::add('fst|'.$col.'|'.$placeId.'|'.sha1($ip.'|'.date('YmdH')), 1, now()->addHour())) {
            return false;
        }
        $day = now(config('dalil.timezone'))->toDateString();
        DB::statement("INSERT INTO featured_stats (place_id, day, $col) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE $col = $col + 1", [$placeId, $day]);

        return true;
    }

    /** @return array{impressions: int, clicks: int, ctr_percent: ?float} last 30 days (Cairo days) */
    public function last30(Place $place): array
    {
        $since = now(config('dalil.timezone'))->subDays(29)->toDateString();
        $r = DB::table('featured_stats')->where('place_id', $place->id)->where('day', '>=', $since)->selectRaw('COALESCE(SUM(impressions),0) i, COALESCE(SUM(clicks),0) c')->first();
        $i = (int) $r->i;
        $c = (int) $r->c;

        return ['impressions' => $i, 'clicks' => $c, 'ctr_percent' => $i > 0 ? round($c * 100 / $i, 1) : null];
    }
}
