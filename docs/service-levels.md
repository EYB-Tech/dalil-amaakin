# Service levels

Owner decision, 5 Dec 2026: availability 99%, support reply 24 working hours, KYC and report review 48 working hours.
These are the defaults in `config/dalil.php` (`sla.defaults`). The live values are rows in the `settings` table
(`sla.uptime_percent`, `sla.support_reply_hours`, `sla.review_hours`), edited by an admin at `/admin/settings`
(`GET/PUT /api/admin/settings/sla`, bounded, audited as `sla.settings_changed`). No number is written anywhere else.

- Customers read them at `/service-levels` and `GET /api/sla`. Both read the settings table, so an edit shows at once.
- `review_hours` sets `sla_due_at` of new KYC submissions (`SlaSettings`). Existing submissions keep the due time they got.
- Working hours skip Friday and Saturday (Africa/Cairo), see `SlaCalculator`.
- The legal wording of the SLA is not in this repository. Any text that quotes a number must read it from `SlaSettings`.
