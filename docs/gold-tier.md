# Gold badge (approved by the parent on the owner's silence, 4 Dec 2026)

## Built: the grant path

Every criterion and every feature is its own switch, so one item can change without touching the rest.

- `config/dalil.php` → `gold.open` (off by default), `gold.criteria.*` (one switch per criterion), `gold.features.*` (one switch per paid feature, all off), `gold.validity_months`, `gold.seasoning_days`, `gold.clean_report_days`.
- `App\Services\Kyc\GoldCriteria` computes the automatic criteria (`blue_valid`, `seasoning_clean`, `second_callback`, `site_ownership`) and lists what is unmet; reviewer criteria (`commercial_register`, `premises_proof`) are answered in the decision checklist under the same keys.
- `BadgeService::grantGold()` / `endGold()`: gold has its own `places.gold_until`, capped at the end of the blue badge, so gold can end without touching blue. `Place::badgeLevel()` falls back to `verified` once `gold_until` passes, with no job.
- Gold submissions need the verified documents plus a premises proof capture; the reviewer approval is refused while any enabled criterion is unmet.
- Paid features (branches, team members, bulk edit, stats, queue priority, report reply, API) are config switches, all off. Nothing priced and nothing that changes search order is built.

Original proposal below (kept for reference).

Built earlier: the `gold` value in `KycTier`, `places.badge_tier` (`verified` or `gold`), `Place::badgeLevel()`, a gold icon on every surface (same component, `--verified-gold`, plus an inner ring so it differs by shape, not only colour). Requests for gold are refused (422) and no reviewer path grants it. Nothing paid is wired.

## Proposed eligibility (all of it, on top of the blue tier)

| # | Requirement | Check |
|---|---|---|
| 1 | Blue is valid today | automatic |
| 2 | 90 days or more as blue with no upheld report in the last 180 days | automatic, from timestamps |
| 3 | Commercial register extract issued in the last 90 days, business name matches the place name or a registered trade name | reviewer checklist |
| 4 | Proof of premises at the place address: lease or ownership deed, or a utility bill under 3 months old, in the entity's name | reviewer checklist, address compared by the reviewer |
| 5 | Second callback to the published phone, answered by the owner | reviewer records `reached_confirmed` again |
| 6 | If the place lists a website or social page: ownership proven (DNS TXT record or a code placed in the page bio) | automatic check, reviewer sees the result |

## Proposed account features it unlocks (not built)

| Feature | Technical effect |
|---|---|
| Several branches under one account | `places` already hangs off a business account; needs a branch group id and a per-branch gold check, since premises proof is per address |
| Team members with roles (owner, editor, viewer) | new `account_members` table, role middleware, audit of who changed what |
| Bulk edit | CSV import/export with a preview step; every row still goes through `PlaceEditService` so badge suspension rules apply |
| Stats | counts of views, calls and direction taps per place per day, no visitor identity or coordinates stored |
| Review priority | queue sort key; the SLA clock is unchanged |
| Reply to reports | a response field on a report, shown to the reviewer; does not remove the report |
| API | read-only token per account, rate limited; defer |

## Falling back (proposal)

- Name, phone, address or pin change: both badges are hidden, as today. New documents restore them (gold needs items 3 and 4 again if the address changed).
- Premises proof expires or lease ends: gold drops to blue on that date, automatically. Blue is not affected.
- Upheld report: gold is removed, blue goes to review.
- Reviewer revoke: removes whatever the reviewer names, with a reason code.
- Coming back: submit the missing documents, a reviewer approves. Needs a separate `gold_until` next to `verified_until`, so gold can end without touching blue.

## Validity and renewal (proposal)

12 months, capped at the end date of the premises proof. Renewal notice 30 days before, same as blue. A gold renewal is a full review of items 3 to 5.
