# Geo drivers

The place layer works in two modes, chosen per database. Same API, same tests.

| | `postgis` | `cells` (no extension) |
|---|---|---|
| Needs | PostGIS 3 and `CREATE EXTENSION` rights | stock PostgreSQL 12+ |
| Storage | `places.location` generated `geography(Point,4326)` | generated `cell_x`, `cell_y` integers (0.01 degree grid, about 1.1 km) |
| Index | GiST `places_location_gist`, partial GiST `places_nearby_gist` | btree `places_cells_idx (cell_y, cell_x)`, partial on published + pinned |
| Nearby | `ST_DWithin` (box, then exact), `ST_Distance` | cell window range scan, then haversine in SQL on the survivors |
| Distance | spheroid | sphere (mean radius). Differs from PostGIS by under 0.5% |

`DALIL_GEO_DRIVER=auto` (default) installs PostGIS if the server offers it and the role may create it, otherwise falls back to `cells`
without failing the migration. `postgis` fails loudly if it cannot be enabled. `cells` never touches the extension.
The mode is decided when the `places` table is created. Moving a live database between modes needs a new migration; do not flip the setting.

## Measured (5000 places, 4500 live and pinned, Cairo-sized spread, local PostgreSQL 16)
| Mode | radius 1.5 km | radius 10 km |
|---|---|---|
| postgis | 4.5 ms (EXPLAIN ANALYZE) | n/a |
| cells | 0.2 ms (EXPLAIN ANALYZE, 21 rows) | 1.6 ms (808 rows scanned) |

The PRD target is 300 ms. Both modes pass with a large margin; tests assert it in both modes.

## Hosting limits that apply either way
- No always-on workers: use `QUEUE_CONNECTION=database` with a cron entry running `php artisan queue:work --stop-when-empty` every minute.
- Scheduled work (file deletion after KYC decisions, badge expiry warnings) needs one cron entry per minute: `php artisan schedule:run`.
  If the host has no cron, Phase 2 deletion cannot be guaranteed. Confirm cron exists before KYC launches.
- Sessions and cache: `database` or `file` drivers. No Redis assumed.
- Storage for KYC files must be a private directory outside the web root, with disk encryption or application-level encryption (Phase 2).
