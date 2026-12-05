# Product decisions

Decisions taken by the owner, with the date. Each one overrides anything older in the PRD or in other docs.

| Date | Decision |
|---|---|
| 5 Dec 2026 | First governorate: **Aswan**. The seeder switches it on; the other 26 start off. |
| 5 Dec 2026 | **No OTP, ever.** Phone ownership is checked by the reviewer's confirmation call to the number published for the place (see `docs/kyc.md`). Nothing sends or checks one-time codes, and none is planned. |
| 5 Dec 2026 | **No Google Places import.** Places come from owners, visitors and the review queue only. The import is removed from the plan for good. |
| 5 Dec 2026 | KYC level 3 and a payment gateway stay **deferred** until real money flows. Billing stays manual (`docs/billing.md`). |
| 5 Dec 2026 | Coupons are created by an admin only. An owner may type a code when requesting a subscription; the admin approves in the end (`docs/coupons.md`). |
| 5 Dec 2026 | Gold feature catalogue: waiting for the owner's approval. Nothing from it is built. |
| 5 Dec 2026 | Legal texts are drafted for the owner to review with a lawyer. Nothing legal is published from this repo before that. |
