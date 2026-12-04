# Dalil Amaakin

Nearest-place directory with owner claims and human-reviewed verification. Laravel + MySQL 8.

Status: Phase 1 (places, nearby, claims, review queue, PWA shell). See `AGENTS.md` for rules and commands, `docs/operations.md` for setup and key handling.

## Requirements
- PHP 8.3+ with `pdo_mysql`
- MySQL 8.0.16+ (production runs 8.0.46). No extensions and no SUPER privilege needed. See `docs/operations.md`.

## Quick start
```sh
composer install
cp .env.example .env && php artisan key:generate
# set DB_* and KYC_HMAC_KEY in .env
php artisan migrate --seed
php artisan test
```
