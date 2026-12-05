# Coupons

Admin-run, on top of manual billing (`docs/billing.md`) and Featured (`docs/featured.md`). Page: `/admin/coupons`.

## Types

- `free_period`: a free Featured period of `value` days (1 to 365). Creates a Featured grant of kind `coupon`, with no invoice.
- `percent`: `value` percent off a subscription invoice (1 to 99).
- `fixed`: `value` piasters off a subscription invoice.
  A discount must be above zero and below the invoice amount. To waive an invoice fully use a free-period coupon.

The list price for a discount is the Featured monthly price setting, unless the admin gives `list_amount_minor`.

## Codes

Typed or generated. Uppercase letters and digits only, without I, O, 0 and 1 (4 to 20 characters). Input is trimmed and
uppercased. The database enforces the character set.

## Limits (enforced by the database, not only by code)

- `max_total_uses` (required, at least 1). The count moves with ONE conditional UPDATE that only succeeds while the
  coupon is enabled, not expired and `uses_count < max_total_uses`. Ten processes racing for the last use give exactly one
  winner. A CHECK keeps `uses_count <= max_total_uses`.
- A coupon is never applied twice to the same place: `UNIQUE (coupon_id, place_id)` on `coupon_redemptions`. There is no
  per-place limit setting, because the rule is absolute.
- `expires_at` (end of the chosen day, Cairo time) and an on/off switch. A coupon closes by itself when the count runs
  out or the date passes (the state is derived).
- A use is all or nothing. If the invoice or the Featured grant cannot be created (for example the place has no valid badge),
  the count and the redemption roll back and no use is lost.

## What a use records

`coupon_redemptions` is append-only: coupon, place, business account, who redeemed it (admin), the invoice, the discount.
`audit_log` gets `coupon.redeemed` with the same facts. Creating, enabling and disabling a coupon are audited too.

## Immutability

A coupon cannot be edited after it is created. Switch it off and create a new one. An invoice cannot be edited after it is
created either (amount, list amount, discount, coupon, place, account, description, dates): the model refuses it. Only the
status moves (paid or void), as before. A mistake is fixed by voiding and issuing a new invoice.

## API (admin only)

`GET/POST /api/admin/coupons`, `POST /api/admin/coupons/{id}/enable|disable`, `GET /api/admin/coupons/{id}/redemptions`,
`POST /api/admin/coupons/redeem` (`code`, `place_id`, optional `list_amount_minor`).

## Decision (owner, 5 Dec 2026)

Coupons are created and applied by an admin. An owner may type a code, but only when requesting a subscription, never on
a public page and never to generate codes. The coupon rules do not change (once per place, total limit, expiry, on/off).
The admin approves in the end: nothing is consumed until then. See `docs/subscription-requests.md`.
