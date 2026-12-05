# Dalil Amaakin

Nearest-place directory with owner claims and human-reviewed verification. Laravel + MySQL 8.

Status: phases 0 to 3 built, plus the nine gold features (each with its own admin switch), Featured placement with automatic renewal, and manual billing. Places, nearby, claims, review queue, PWA, KYC with blue and gold badges, hours, photos, reviews, owner counters, search words and peer comparison. Docs per feature are in `docs/`.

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
