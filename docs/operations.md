# Operations notes (Phase 0)

## Database
- MySQL 8.0.16 or newer (CHECK constraints are enforced from 8.0.16; the production host runs 8.0.46). MySQL 5.7 and MariaDB are not supported.
- Charset `utf8mb4`, collation `utf8mb4_0900_ai_ci` (accent-insensitive, case-insensitive, good for Arabic search).
- Needs only ordinary privileges on its own database: CREATE, ALTER, INDEX, DROP, REFERENCES, SELECT, INSERT, UPDATE, DELETE. No SUPER, no extensions.
- Rules MySQL has no native form for are built as generated columns:
  - "one approved claim per place", "one open claim per account and place", "one in-flight KYC per ID and place" are unique indexes on a generated column that is NULL for rows outside the rule.
  - Grid cells for "nearest" (`cell_x`, `cell_y`) are generated from the decimal coordinates. See `docs/geo-drivers.md`.

### Append-only audit tables
`audit_log`, `review_decisions` and `file_access_log` are never edited or deleted.
- Always on: the application layer. The models use `App\Models\Concerns\AppendOnly`, which refuses update, delete and bulk changes through Eloquent. Write only through `AuditLogger` and the review services. Raw SQL and `DB::table()` are not covered.
- Optional: database triggers (migration `2026_12_04_300000_optional_append_only_triggers`). With binary logging on, MySQL refuses `CREATE TRIGGER` for a user without SUPER unless `log_bin_trust_function_creators=1`. When refused, the migration prints a warning, logs it, and succeeds. To add the triggers later: set that variable (or ask the host to), then run
  `php artisan migrate:refresh --path=database/migrations/2026_12_04_300000_optional_append_only_triggers.php`. It is idempotent.
- MySQL does not fire triggers on `TRUNCATE`. Do not give the app user more privileges than it needs, and keep backups.
- Check what the host allows: `SHOW VARIABLES LIKE 'log_bin'; SHOW VARIABLES LIKE 'log_bin_trust_function_creators';`
- Not transactional DDL: MySQL commits each migration statement immediately. If a migration fails half way, run `php artisan migrate:fresh` on a dev database; on production restore from backup and fix forward.

## KYC_HMAC_KEY
- 32+ characters, random. Stored in the host's secret manager or a separate env var. Not in git, not in the database.
- `kyc_submissions.hash_key_version` records which key version produced each hash.
- Rotation (to be completed before KYC launches in Phase 2): add the new key as version N+1, hash new submissions with it, and re-hash old values only when the owner re-submits, because raw numbers are not kept. Duplicate checks must compare against every live version.
- If the key is lost, existing hashes can no longer be matched. Back it up separately from database backups.

## Governorates
All 27 are seeded. Only the launch governorate, Aswan (owner decision, 5 Dec 2026, `config('dalil.launch_governorate')`), starts active; the other 26 start inactive and a re-seed never changes an existing value. Switch another one on or off: `php artisan dalil:governorate <slug> [off]`. Each change is written to `audit_log`.

## Time zones

The MySQL connection is forced to UTC (`timezone` in `config/database.php`). Without it, `CURRENT_TIMESTAMP` defaults follow the host's own zone and disagree with the application clock. Business time (opening hours, SLA) is converted to Africa/Cairo only at the edges.

## KYC

See `docs/kyc.md`: consent version, private disk, scheduler cron, purge monitoring.
