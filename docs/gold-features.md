# Gold features (approved catalogue, 5 Dec 2026)

Nine features. Each has its own admin switch (`/admin/settings`, `GET/PUT /api/admin/settings/gold-features`, audited as
`gold.features_changed`). Defaults are in `config/dalil.php` (`gold.features`), live values in the `settings` table
(`gold.feature.<key>`). A feature works for a place only while its switch is on AND the place shows the gold badge now
(`GoldFeatures::placeHas`). Account-level features use `GoldFeatures::accountHas` (any gold place on the account).
Turning one off hides it and rejects its endpoints; nothing else depends on it. **Featured is separate and not part of gold.**

| Key | Feature | Status |
|---|---|---|
| `contact_buttons` | Direct WhatsApp button (primary style) and a booking link (https only) | built |
| `photos_extra` | Up to 15 owner photos (free places: 5; pending and published count) | built |
| `menu` | Menu or product list with prices | built: `place_menu_items`, owner CRUD (max 100 items), public list and a section on the place page; price in piastres, shown in EGP; hidden (not deleted) when the switch or gold is off |
| `offers` | Offers and discounts on the place page | built: `place_offers`, owner CRUD (max 20 offers), optional start/end dates, public list and place-page section show current active offers only; hidden (not deleted) when the switch or gold is off |
| `special_hours` | Exceptional hours and holidays beyond the normal limit | built: free places keep `special_hours_free_max` (5) date exceptions on their hours; gold raises the cap to 60; saved exceptions stay, only new saves beyond the free cap are refused |
| `branches` | Several places under one account | built: a gold place page shows a "الفروع" section linking the other published places of the same business account (up to 20); hidden when the switch or gold is off |
| `team` | Team members with roles | built: `business_account_members` (manager, editor; max 10), owner-only management API (`/api/me/team`), members work on the account's gold places through the owner APIs, editors cannot delete; membership rows stay, access only suspends, when the switch or gold is off |
| `stats` | Views, call taps, direction taps, search words | built: the four 30-day counters stay open to every owner (they shipped before gold); gold adds the search words: `place_search_terms` (one anonymous row per place, cleaned term and day, with a hit count; phone-like, email-like and link-like terms are never stored, nothing identifies the visitor), recorded by the public search for the first 10 results, and the owner screen `/owner/stats/{place}` (`GET /api/me/places/{place}/stats`, top 10 words of the last 30 days) refuses when the switch or gold is off; rows stay, only hidden |
| `review_priority` | Reviews and reports go first, official reply to reviews | built: the moderation queue lists pending reviews and reports of gold places first, then everything else, each group oldest first (the row carries `priority`); the owner's reply on a gold place is labelled "رد رسمي من صاحب المكان" on the place page and `official_reply: true` in the API; nothing changes in the data when the switch or gold goes off, only the order and the label |

Decision: free places keep the plain WhatsApp link they already had. Gold adds the primary-style button and the booking link.
Stored data is kept when gold ends or a switch is off; it is only hidden.
