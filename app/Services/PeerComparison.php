<?php

namespace App\Services;

use App\Enums\PlaceEventKind;
use App\Enums\PlaceStatus;
use App\Models\Place;
use Illuminate\Support\Facades\DB;

/**
 * Owner dashboard comparison (PRD section 14, phase 3): how a place does against the others in the same category and
 * area. Aggregates only. It never names, links or ranks a single competitor, and it shows nothing when the group is
 * too small, because a small group would point at one specific place.
 */
final class PeerComparison
{
    /** Below this many other places the comparison is withheld. */
    public const MIN_PEERS = 5;

    /** @return array<string, mixed> */
    public function for(Place $place): array
    {
        $peerIds = Place::query()
            ->where('status', PlaceStatus::Published)
            ->where('category_id', $place->category_id)
            ->where('governorate_id', $place->governorate_id)
            ->when($place->area_id, fn ($q) => $q->where('area_id', $place->area_id))
            ->whereKeyNot($place->id)
            ->pluck('id');

        $scope = $place->area_id ? 'area' : 'governorate';
        if ($peerIds->count() < self::MIN_PEERS) {
            return ['available' => false, 'scope' => $scope, 'min_peers' => self::MIN_PEERS];
        }

        $since = now()->subDays(30);
        $views = fn ($ids) => DB::table('place_events')->whereIn('place_id', $ids)->where('kind', PlaceEventKind::View->value)
            ->where('created_at', '>=', $since)->groupBy('place_id')->pluck(DB::raw('count(*)'), 'place_id');

        $peerViews = $views($peerIds);
        $counts = $peerIds->map(fn ($id) => (int) ($peerViews[$id] ?? 0))->sort()->values();
        $mine = (int) ($views([$place->id])[$place->id] ?? 0);

        $ratings = fn ($ids) => DB::table('reviews')->whereIn('place_id', $ids)->where('status', 'published')
            ->selectRaw('count(*) as n, avg(rating) as avg')->first();
        $peerRating = $ratings($peerIds);
        $myRating = $ratings([$place->id]);

        return [
            'available' => true,
            'scope' => $scope,
            'peers' => $peerIds->count(),
            'views_30_days' => [
                'mine' => $mine,
                'peer_median' => $this->median($counts->all()),
                // Share of the other places this one out-viewed. A percentage, never a position in a named list.
                'ahead_of_percent' => (int) round(100 * $counts->filter(fn ($c) => $c < $mine)->count() / $counts->count()),
            ],
            'rating' => [
                'mine' => $myRating->n > 0 ? round((float) $myRating->avg, 1) : null,
                'mine_count' => (int) $myRating->n,
                'peer_average' => $peerRating->n > 0 ? round((float) $peerRating->avg, 1) : null,
            ],
        ];
    }

    /** @param list<int> $sorted */
    private function median(array $sorted): float
    {
        $n = count($sorted);
        $mid = intdiv($n, 2);

        return $n % 2 ? (float) $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2;
    }
}
