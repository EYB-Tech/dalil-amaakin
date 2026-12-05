# Legal pages

Four texts, built from the approved draft (owner approval, 5 Dec 2026):

| Key | Page | Body |
| --- | --- | --- |
| `terms` | `/terms` | Terms and conditions, 13 articles |
| `privacy` | `/privacy` | Privacy policy, 9 articles, with the data table |
| `consent` | `/kyc-consent` | The verification consent text, shown with its version |
| `sla` | `/sla` | The service level description |

## Where the text lives

- Bodies: `resources/legal/*.md`, seeded into `legal_documents` by
  `LegalDocumentsSeeder` on first run only, so an admin's later edit is never
  overwritten by a re-seed. An admin edits them in the database; the seeder uses
  `firstOrCreate`.
- The eight open decisions: `config/legal.php`, `decisions`. Each one names the
  documents that use it. A value saved from the admin page lands in the settings
  table as `legal.decision.<key>` and overrides the config value, so no deploy is
  needed to fill one in.
- SLA numbers are never written in the text: `{{uptime_percent}}`,
  `{{support_reply_hours}}` and `{{review_hours}}` are replaced at render time
  from `SlaSettings`, which reads the admin settings.

## Draft state

A document is public only when an admin published it **and** none of its
decisions is still open. Until then:

- the plain URL is a 404 for everyone; the admin page hands out a signed preview
  link (`URL::temporarySignedRoute`, valid 2 hours) that shows the page with a
  draft banner listing the open decisions;
- the page sends `noindex,nofollow`;
- the footer links only public documents.

Publishing a document that still has an open decision is refused with a 422 that
names the missing decisions.

## API

- `GET /api/admin/settings/legal` — decisions, their values, and each document's
  publish state.
- `PUT /api/admin/settings/legal` — `decisions` (key => value, empty clears) and
  `published` (document key => bool). Audited as `legal.settings_changed`.
- Admin page: `/admin/settings`, section «النصوص القانونية».

## Tests

`tests/Feature/LegalPagesTest.php`: draft is not readable by a guest, the admin
sees the draft with noindex and the open decisions, SLA numbers come from the
settings, publication needs every decision, the privacy table renders as HTML,
the consent page shows its version, the footer links only public documents, and
the admin endpoints are admin-only and audited.
