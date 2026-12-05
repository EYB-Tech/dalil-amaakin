# Featured ("مميز")

A labelled ad slot. Approved by the owner on 5 Dec 2026. It never changes the order of organic results and never the
order of "nearest to me".

## Where it shows

- Category page and governorate/area listings: a separate strip above the list, at most `max_category` places
  (default 2). It matches the visitor's filters (category, governorate, area).
- "Nearest to me" (`GET /api/places/nearby`): a separate `featured` list in the response, at most `max_nearby`
  places (default 1), inside the same radius and obeying the category and "open now" filters. `places` is untouched.
- The place page and `GET /api/places/{id}` (`is_featured`) carry the label.
- Every featured card carries the visible tag «مميز», and the strip says it is an ad space.
- When several places qualify they rotate at random on every request, with no weight for who paid more.

## When a place is featured

All of these hold, checked at read time (no scheduled job): the feature is on, a grant is running (started, not ended,
not canceled), the place is published and pinned in an active governorate, and its verified badge is valid and not
suspended. If the badge lapses the place drops out at once. It comes back if the badge does.

## Grants (admin only, audited)

- `trial`: free. Length is per place (`days`, up to 90) or the default `trial_days` (14). One trial per place.
- `paid`: needs a PAID invoice of the same account (and the same place if the invoice names one). One invoice buys
  one grant. Length is `duration_days` (30) unless the admin overrides it.
- A place cannot hold two grants at once. Paying an invoice alone features nothing: the admin activates it.
- Cancel needs a reason, takes effect at once and leaves no public trace. History stays in `featured_grants` and
  `audit_log` (`featured.granted`, `featured.canceled`, `featured.settings_changed`).

## Settings (admin panel `/admin/featured`, `settings` table, no deploy)

`enabled`, `price_minor` (piasters), `duration_days`, `trial_days`, `max_category` (0 to 3), `max_nearby` (0 to 2),
`renewal_notice_days`. Defaults live in `config/dalil.php`. The price is a default shown in the billing form
("fill the Featured price"); the invoice amount is still typed by the admin and can differ.

## API

`GET/PUT /api/admin/featured/settings`, `GET /api/admin/featured`, `POST /api/admin/featured`
(`place_id`, `kind`, `days?`, `invoice_id?`), `POST /api/admin/featured/{id}/cancel` (`reason`),
`POST /api/admin/featured/{id}/auto-renew` (`auto_renew`), `POST /api/admin/featured/{id}/renew` (`invoice_id`).
Owners see `featured` (active, kind, ends_at, renewal_due) per place in `GET /api/me/places`.

## Automatic renewal

`featured_grants.auto_renew` is off by default and is set by an admin only (`featured.auto_renew_changed`).

The daily command `featured:renewals` (03:00) looks at grants that renew automatically and end within
`renewal_notice_days` (the existing Featured setting, 0 to 60). For each one it issues **one** renewal invoice for the
Featured price and stores it on the grant as `renewal_invoice_id`; a second run issues nothing more. It never charges a
card, never marks an invoice paid and never moves a grant: no money moves without an admin recording the payment.

Renewal itself is `POST /api/admin/featured/{id}/renew` with a paid invoice of the same account and place. The new grant
starts exactly at the old grant's `ends_at`, runs for the same number of days as the old one, keeps the same kind and the
auto-renew flag, and is audited as `featured.renewed`. An invoice that already paid for a grant is refused, and a canceled
grant cannot be renewed. Every issued renewal invoice is audited as `featured.renewal_invoice_issued`.

## Not built

None of the Featured plan is left open. A payment gateway is not part of it: payments stay manual.

## Impressions and clicks

Table `featured_stats`: one row per place per Cairo day, with `impressions` and `clicks`. Nothing about the visitor is stored.

- An impression is counted when a place is actually served in a Featured slot (category and area pages, and the "nearest" API).
- A click is a tap on a card inside a Featured slot (`POST /api/places/{id}/featured-click`, sent by `public/js/featured-click.js`). It counts only while the place is featured right now.
- Each is counted once per visitor per place per hour. A visitor is a hash of IP and hour kept in the cache for that hour, never in the database.
- The owner sees the last 30 days and the click rate on the place card (`featured_stats` in `GET /api/me/places`). Bots that do not run JavaScript never produce clicks, but a crawler can produce impressions; the hourly dedupe limits that.
