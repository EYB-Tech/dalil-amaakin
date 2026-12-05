# Subscription requests

An owner asks for a Featured subscription for one of their places and may type a coupon code. An admin decides.
Pages: `/owner` (section "اشتراك مميز") and `/admin/subscriptions`.

## Flow

1. Owner: `POST /api/places/{id}/subscription-requests` with an optional `coupon_code`. Only the owner of the place can ask.
   One pending request per place, enforced by the database (a generated column that is NULL unless the request is pending, with a UNIQUE index).
2. The code is only **checked**, never consumed: it must exist, be on, not expired, not used up, and not already used on this place.
   Every failure gives the same answer (`coupon_code: This code cannot be used.`), so an owner cannot learn which codes exist.
   The route is throttled (10 per hour per user, 30 per hour per IP).
3. Admin: `POST /api/admin/subscription-requests/{id}/approve`.
   - With a code: `CouponService::redeem` runs inside the same transaction. A free-period code creates a Featured grant, a percent or fixed code issues the discounted invoice. All coupon rules (parallel safety, once per place, expiry) apply there, unchanged.
   - Without a code: an invoice at the list price from the Featured settings. Payment and Featured grants stay separate admin steps, as before.
   - If the code stopped working, approval fails, nothing is consumed and the request stays pending. The admin can approve with `drop_coupon: true` (invoice at the list price, recorded as `coupon_dropped`) or reject.
4. Admin may instead `reject` with a reason. The owner may `cancel` while pending. A decided request cannot be decided again.

## Audit

`subscription_request.created`, `.approved`, `.rejected`, `.canceled`, plus the existing `coupon.redeemed` and `invoice.issued`.
