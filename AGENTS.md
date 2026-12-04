# AGENTS.md - Dalil Amaakin

Directory of nearby places for Egypt. Laravel API + server-rendered pages, PostgreSQL with PostGIS.
Product spec: the PRD (Arabic), kept in the Slack thread for `#dalil-amaakin`. Phase 0 is the foundation only.

## Ground rules
- All Markdown files and code comments are in English. Product UI text is Arabic (RTL), with English fallback.
- Push straight to `main`. No branches or pull requests (owner decision). Every push must keep CI green.
- Every change ships with tests. Tests run against real PostgreSQL + PostGIS, never SQLite.
- Raw ID, register and tax numbers are never stored, logged or put in a response. Only salted HMAC hashes (`App\Services\IdentifierHasher`).
- Anything that touches KYC files, roles, claims or places goes through `AuditLogger`. `audit_log`, `review_decisions` and `file_access_log` are append-only at the database level.
- Legal text (consent, retention, registration duties under PDPL 151/2020) is not written here. It needs a lawyer.

## Database rules
- Two geo modes (`docs/geo-drivers.md`): `postgis` (generated `places.location` geography + GiST) and `cells` (generated `cell_x`/`cell_y` + btree, no extension). Never write the generated columns. Never assume PostGIS in app code: go through `App\Services\NearbyService` and `App\Support\Geo`.
- Nearby queries must keep the predicates `status = 'published' AND location_status = 'pinned'` so they match the partial indexes. `NearbyQueryPlanTest` fails if the plan stops using the index, in both modes.
- Tests must pass in both modes: `DB_DATABASE=<db without postgis> DALIL_GEO_DRIVER=cells php artisan test`.
- Enum-like columns are `varchar` with a `CHECK` constraint built from the PHP enum (`App\Support\EnumCheck`). Add a value in the enum and in a new migration that replaces the constraint.
- Timestamps are `timestamptz` in UTC. Opening hours are Africa/Cairo wall-clock (`config('dalil.timezone')`). Weekdays are ISO-8601 (1 = Monday).
- Migrations must be reversible. CI runs fresh, full rollback, then migrate again.

## Commands
```sh
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate --seed          # reference data only: governorates, categories
php artisan db:seed --class=DemoUsersSeeder   # local only, one user per role
php artisan dalil:governorate giza  # switch a governorate on for "nearby" (off: add `off`)
php artisan test
vendor/bin/pint
```

## Layout
- `app/Enums` - string-backed enums, one per constrained column.
- `app/Services` - `IdentifierHasher`, `AuditLogger`.
- `app/Support` - `EnumCheck` (constraints, append-only triggers), `Phone`.
- `app/Http/Middleware/EnsureUserRole.php` - `role:admin` style route middleware. Gates live in `AppServiceProvider`.
- `tests/Feature/Database` - schema, constraints, nearby query plan, seeders. `tests/Feature/Auth` - register, login, roles.
