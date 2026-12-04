# Operations notes (Phase 0)

## Database
- PostgreSQL 14+ with PostGIS 3. Managed hosts that allow PostGIS: most do; confirm before choosing hosting.
- First migration runs `CREATE EXTENSION IF NOT EXISTS postgis`. If the app role is not allowed to, create it once as superuser:
  `CREATE EXTENSION postgis;` then run migrations.
- Rolling back never drops the extension.

## KYC_HMAC_KEY
- 32+ characters, random. Stored in the host's secret manager or a separate env var. Not in git, not in the database.
- `kyc_submissions.hash_key_version` records which key version produced each hash.
- Rotation (to be completed before KYC launches in Phase 2): add the new key as version N+1, hash new submissions with it, and re-hash old values only when the owner re-submits, because raw numbers are not kept. Duplicate checks must compare against every live version.
- If the key is lost, existing hashes can no longer be matched. Back it up separately from database backups.

## Governorates
All 27 are seeded inactive. Switch on the launch governorate: `php artisan dalil:governorate <slug>`. Each change is written to `audit_log`.
