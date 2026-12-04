# Owner dashboard counters

PRD sections 14 and 19 (phase 3: "the counters match the records"). Anonymous by
design: no visitor identity, no IP, no coordinates are ever stored.

## How counting works

- `place_events` holds one row per counted event: `place_id`, `kind`
  (`view` / `call` / `whatsapp` / `directions`), `created_at`. Nothing else.
- A page view is recorded when the public place page renders. Taps on the call,
  WhatsApp and directions buttons are beaconed to `POST /api/places/{place}/events`.
- At most one event per kind per place per hour per visitor IP is counted
  (cache key from a hashed IP plus the hour; the IP itself is never stored).
  The endpoint is also throttled at 60/hour per IP.
- `GET /api/me/places` returns per-place `stats`: totals and last-30-days counts
  per kind, matching the `place_events` rows exactly.

## Display

The owner page (`/owner`) shows the last-30-days counters on each place card.
