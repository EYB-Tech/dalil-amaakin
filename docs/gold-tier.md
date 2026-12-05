# Gold badge (approved by the parent on the owner's silence, 4 Dec 2026)

## Built: the grant path

Every criterion and every feature is its own switch, so one item can change without touching the rest.

- `config/dalil.php` → `gold.open` (off by default), `gold.criteria.*` (one switch per criterion), `gold.features.*` (one switch per paid feature, all off), `gold.validity_months`, `gold.seasoning_days`, `gold.clean_report_days`.
- `App\Services\Kyc\GoldCriteria` computes the automatic criteria (`blue_valid`, `seasoning_clean`, `second_callback`, `site_ownership`) and lists what is unmet; reviewer criteria (`commercial_register`, `premises_proof`) are answered in the decision checklist under the same keys.
- `BadgeService::grantGold()` / `endGold()`: gold has its own `places.gold_until`, capped at the end of the blue badge, so gold can end without touching blue. `Place::badgeLevel()` falls back to `verified` once `gold_until` passes, with no job.
- Gold submissions need the verified documents plus a premises proof capture; the reviewer approval is refused while any enabled criterion is unmet.
- The owner approved a catalogue of nine features on 5 Dec 2026 (see `docs/gold-features.md`). The old config switches (bulk edit, API) are gone: they were not in the approved list.

Built earlier: the `gold` value in `KycTier`, `places.badge_tier` (`verified` or `gold`), `Place::badgeLevel()`, a gold icon on every surface (same component, `--verified-gold`, plus an inner ring so it differs by shape, not only colour). Requests for gold are refused (422) and no reviewer path grants it. Nothing paid is wired.

## Eligibility (all of it, on top of the blue tier)

Built: `GoldCriteria::automatic()` computes items 1 and 2 from data, passes item 5 through (the reviewer records the
second callback on the gold submission), and `GoldCriteria::unmet()` refuses the approval while any enabled item is
missing; items 3 and 4 are reviewer checklist answers under the same keys.

| # | Requirement | Check |
|---|---|---|
| 1 | Blue is valid today | automatic |
| 2 | 90 days or more as blue with no upheld report in the last 180 days | automatic, from timestamps |
| 3 | Commercial register extract issued in the last 90 days, business name matches the place name or a registered trade name | reviewer checklist |
| 4 | Proof of premises at the place address: lease or ownership deed, or a utility bill under 3 months old, in the entity's name | reviewer checklist, address compared by the reviewer |
| 5 | Second callback to the published phone, answered by the owner | reviewer records `reached_confirmed` again |
| 6 | If the place lists a website or social page: ownership proven (DNS TXT record or a code placed in the page bio) | built: the request carries a code (`kyc_submissions.site_token`), the owner publishes it as `dalil-verify=<code>` in a DNS TXT record or anywhere on the page, and the reviewer runs `POST /api/admin/kyc/{id}/site-check` (`SiteOwnershipChecker`, audited as `kyc.site_check`). A place with no website has nothing to prove |

## Account features it unlocks

The four that the owner approved are built as gold features, each with its own admin switch (`docs/gold-features.md`):
a feature works only while its switch is on AND the place shows the gold badge now.

| Feature | Status | Technical effect |
|---|---|---|
| Several branches under one account | built (`branches`) | a gold place page shows the other published places of the same business account, up to 20; hidden when the switch or gold is off |
| Team members with roles | built (`team`) | `business_account_members` with the roles manager and editor, max 10, owner-only management API, audited; editors cannot delete. No viewer role was built: read access stays with the owner |
| Stats | built (`stats`) | the four 30-day counters stay open to every owner; gold adds anonymous search words per place and the owner screen `/owner/stats/{place}`; no visitor identity or coordinates stored |
| Review priority | built (`review_priority`) | reviews and reports of gold places go first in the moderation queue, and the owner's reply carries the official label; the SLA clock is unchanged |
| Bulk edit | not built | CSV import/export with a preview step; every row still goes through `PlaceEditService` so badge suspension rules apply |
| Reply to reports | not built | a response field on a report, shown to the reviewer; does not remove the report |
| API | not built | read-only token per account, rate limited |

## Falling back

Built:

- Name, phone, address or pin change: both badges are hidden, as today. New documents restore them (gold needs items 3
  and 4 again if the address changed).
- Upheld report: gold is removed and blue goes to review (`gold.rules.report_ends_gold`, its own switch).
- Reviewer revoke: removes whatever the reviewer names, with a reason code.
- Coming back: submit the missing documents and a reviewer approves. `gold_until` sits next to `verified_until`, so gold
  can end without touching blue, and the place falls back to blue on that date with no job.

Not built:

- Premises proof expires or lease ends: gold would drop to blue on that date. `gold_until` is capped at the end of the
  blue badge today, not at the date of the premises proof.
- The renewal notice.

## Validity and renewal

Built: 12 months (`gold.validity_months`), capped at the end date of the blue badge.

Not built: the renewal notice 30 days before (`gold.rules.renewal_notice_days`), and the gold renewal review of items 3
to 5 as its own flow; a renewal today is a fresh reviewer decision.
