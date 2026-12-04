# Manual billing

PRD section 14: in phase 1 payment is manual (a transfer or an invoice). There is no payment gateway, and online
payment stays out of scope.

## What exists

- `invoices` table. Amounts are integer piasters (`amount_minor`), currency is fixed to EGP by a CHECK constraint.
- Statuses: `issued`, `paid`, `void`. The database refuses a `paid` row without who, when and how, and a `void` row
  without who, when and a reason.
- Admin only (`role:admin`, reviewers are excluded):
  - `GET /api/admin/billing/accounts` accounts and their places, for the picker.
  - `GET /api/admin/invoices?status=` list.
  - `POST /api/admin/invoices` issue (`business_account_id`, `amount_minor`, `description`, optional `place_id`, `due_date`).
  - `POST /api/admin/invoices/{id}/paid` record payment (`payment_method`: bank_transfer, cash, other; optional `payment_reference`).
  - `POST /api/admin/invoices/{id}/void` cancel an issued invoice, with a reason.
- Owner: `GET /api/me/invoices`, read only, own invoices only.
- Pages: `/admin/billing` (admin) and an "invoices" section on `/owner`.

## Rules

- Every step writes `audit_log` with actor, before and after (`invoice.issued`, `invoice.paid`, `invoice.voided`).
- Only an issued invoice can change. A paid invoice stays on record and cannot be voided or paid again. A mistake is
  handled by a new invoice, not by editing history.
- A place on an invoice must be claimed by the same business account.
- `payment_reference` rejects anything that looks like a card number (13 to 19 digits, spaces and dashes allowed).
  There are no card, bank or token columns anywhere.
- Marking an invoice paid does NOT change a tier, a badge or a ranking. Money and badges are separate decisions.

## Not built on purpose

- Any price list, plan or amount default. The admin types the amount.
- Featured placement and its ranking rule. It waits for the owner's approval of a written proposal.
