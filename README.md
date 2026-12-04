# Dalil Amaakin

Nearest-place directory with owner claims and human-reviewed verification. Laravel + PostgreSQL/PostGIS.

Status: Phase 0 (foundation). No UI yet. See `AGENTS.md` for rules and commands, `docs/operations.md` for setup and key handling.

## Requirements
- PHP 8.3+ with `pdo_pgsql`
- PostgreSQL 14+ with PostGIS 3. The database role that runs migrations must be able to `CREATE EXTENSION postgis` (or the extension must be created once by a superuser).

## Quick start
```sh
composer install
cp .env.example .env && php artisan key:generate
# set DB_* and KYC_HMAC_KEY in .env
php artisan migrate --seed
php artisan test
```
