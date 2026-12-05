<?php

namespace App\Services\Kyc;

use App\Enums\KycTier;
use App\Models\KycSubmission;
use App\Models\Place;
use App\Models\Report;

/**
 * Gold eligibility, one criterion at a time. Each criterion is its own switch in config('dalil.gold.criteria'), so a
 * single item can be changed or turned off without touching the rest. Criteria marked automatic are computed from data;
 * the rest are answered by the reviewer and stored in the decision checklist under the same key.
 *
 * Nothing here prices anything or changes search order: Featured is a separate, approved item (see docs/featured.md).
 */
final class GoldCriteria
{
    /** Checklist keys the reviewer answers for gold. Same strings as config('dalil.gold.criteria'). */
    public const REVIEWER_ITEMS = ['commercial_register', 'premises_proof'];

    public static function enabled(string $key): bool
    {
        return (bool) config("dalil.gold.criteria.{$key}", false);
    }

    /** @return array<string, bool> */
    public static function reviewerItems(): array
    {
        $out = [];
        foreach (self::REVIEWER_ITEMS as $k) {
            $out[$k] = self::enabled($k);
        }

        return $out;
    }

    /**
     * The automatic criteria, computed now. A criterion that is switched off is left out, so it neither blocks nor counts.
     *
     * @return array<string, array{ok: bool, why: string}>
     */
    public function automatic(Place $place, ?KycSubmission $submission = null): array
    {
        $out = [];

        if (self::enabled('blue_valid')) {
            $out['blue_valid'] = [
                'ok' => $place->hasBadge() && $place->badgeLevel() !== 'gold',
                'why' => 'blue badge must be valid today',
            ];
        }

        if (self::enabled('seasoning_clean')) {
            $days = (int) config('dalil.gold.seasoning_days', 90);
            $clean = (int) config('dalil.gold.clean_report_days', 180);
            $longEnough = $place->verified_at !== null && $place->verified_at->lte(now()->subDays($days));
            $upheld = Report::query()->where('place_id', $place->id)->where('status', 'actioned')
                ->where('created_at', '>=', now()->subDays($clean))->exists();
            $out['seasoning_clean'] = [
                'ok' => $longEnough && ! $upheld,
                'why' => "at least {$days} days as blue and no upheld report in {$clean} days",
            ];
        }

        if (self::enabled('second_callback')) {
            // Recorded by the reviewer as reached_confirmed on the gold submission itself; see KycReviewService.
            $out['second_callback'] = ['ok' => true, 'why' => 'second callback is recorded by the reviewer'];
        }

        if (self::enabled('site_ownership')) {
            $hasSite = filled($place->website);
            $out['site_ownership'] = [
                'ok' => ! $hasSite || $this->siteOwnershipProven($place, $submission),
                'why' => $hasSite ? 'website ownership must be proven' : 'no website listed, nothing to prove',
            ];
        }

        return $out;
    }

    /**
     * A place that lists no website has nothing to prove. One that does is proven only by a passed check on this
     * submission: the DNS TXT record or the code on the page, run by the reviewer (SiteOwnershipChecker).
     */
    private function siteOwnershipProven(Place $place, ?KycSubmission $submission): bool
    {
        return $submission !== null && $submission->site_check_ok === true;
    }

    /**
     * Every enabled criterion must be satisfied: the automatic ones computed here and the reviewer ones answered yes.
     *
     * @param  array<string, bool|null>  $checklist
     * @return list<string> the criterion keys that are not satisfied
     */
    public function unmet(Place $place, array $checklist, ?KycSubmission $submission = null): array
    {
        $missed = [];
        foreach ($this->automatic($place, $submission) as $key => $r) {
            if (! $r['ok']) {
                $missed[] = $key;
            }
        }
        foreach (self::REVIEWER_ITEMS as $key) {
            if (self::enabled($key) && ($checklist[$key] ?? null) !== true) {
                $missed[] = $key;
            }
        }

        return $missed;
    }

    /** Gold for a submission, or null when the tier is not gold. */
    public function forSubmission(KycSubmission $s): ?self
    {
        return $s->tier_requested === KycTier::Gold ? $this : null;
    }
}
