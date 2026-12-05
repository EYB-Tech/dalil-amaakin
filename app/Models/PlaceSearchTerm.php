<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Anonymous search words (gold feature "stats"). One row per place, cleaned term and day, with a hit count.
 * Nothing identifies the visitor: no user id, no IP, no coordinates. A term that looks like a phone number, an ID
 * number, an email address or a link is never stored, and a term is never cut short (a cut term would merge two
 * different searches into one).
 */
class PlaceSearchTerm extends Model
{
    protected $table = 'place_search_terms';

    protected $guarded = ['id'];

    /** Longest term kept. Longer queries are dropped. */
    public const MAX_LEN = 60;

    /** How many of the results of one search are credited with its word. */
    public const RESULTS_CREDITED = 10;

    /** Rows the owner sees. */
    public const TOP_TERMS = 10;

    /** Days the owner report covers. */
    public const REPORT_DAYS = 30;

    protected function casts(): array
    {
        return ['day' => 'date'];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /** A raw query as a storable term, or null when it must not be kept. */
    public static function clean(?string $raw): ?string
    {
        $t = preg_replace('/\s+/u', ' ', trim((string) $raw)) ?? '';
        $t = mb_strtolower($t);
        if ($t === '' || mb_strlen($t) > self::MAX_LEN) {
            return null;
        }
        // Phone numbers, ID numbers, emails and links are never stored, not even inside a longer word.
        if (str_contains($t, '@') || preg_match('/\d{6,}/u', $t) === 1 || preg_match('#://|www\.#u', $t) === 1) {
            return null;
        }
        // Nothing but digits and separators, or mostly digits: a number with a stray letter is still a number.
        if (preg_match('/^[\d\s\+\-\(\)\.]+$/u', $t) === 1) {
            return null;
        }
        $digits = (int) preg_match_all('/\d/u', $t);
        if ($digits > 0 && $digits / mb_strlen($t) > 0.5) {
            return null;
        }

        return $t;
    }

    /**
     * Credit one search to the places it returned. Safe to call on every search: the word is cleaned first, and only
     * the first few results are credited, so one search never writes more than RESULTS_CREDITED rows.
     *
     * @param  iterable<int, Place>  $places
     */
    public static function record(iterable $places, ?string $raw): void
    {
        $term = self::clean($raw);
        if ($term === null) {
            return;
        }

        $now = now();
        $day = $now->toDateString();
        $n = 0;
        foreach ($places as $place) {
            if ($n++ >= self::RESULTS_CREDITED) {
                return;
            }
            // One atomic statement per place: MySQL 8 counts the hit even when two searches land together.
            DB::statement(
                'INSERT INTO place_search_terms (place_id, term, day, hits, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)
                 ON DUPLICATE KEY UPDATE hits = hits + 1, updated_at = VALUES(updated_at)',
                [$place->id, $term, $day, $now, $now]
            );
        }
    }

    /** @return array{top: list<array{term: string, hits: int}>, distinct: int, days: int} */
    public static function reportFor(Place $place, int $days = self::REPORT_DAYS): array
    {
        $since = now()->subDays($days)->toDateString();
        $base = fn () => self::where('place_id', $place->id)->where('day', '>=', $since);

        $top = $base()->orderByDesc('hits')->orderBy('term')->limit(self::TOP_TERMS)->get(['term', 'hits'])
            ->map(fn ($r) => ['term' => (string) $r->term, 'hits' => (int) $r->hits])->all();

        return ['top' => $top, 'distinct' => (int) $base()->distinct()->count('term'), 'days' => $days];
    }
}
