# radiance-pos

Radiance's point of sale for the shops that stay on it (₱1,999/mo): Open Source Point of Sale (RadOSPOS)
rewritten on **Trongate v2 + HTMX + Tailwind + MySQL**, on **PHP 8.5**, running on each shop's existing OSPOS
database with the same business rules and the same look. Decisions: `DECISIONS.md`. Third-party code:
`VENDOR.md`.

## Layout
| Folder | What |
|---|---|
| `engine/` | Trongate v2 (vendored, unpatched) |
| `config/` | reads the shop's `.env` (`config.php`), its database (`database.php`), routes |
| `core/` | plain-PHP domain services (`namespace Radiance`), no framework calls, unit-tested: `Auth`, `Grants`, `AppConfig`, `Lang`, `News`, then money, tax, stock... |
| `modules/` | one Trongate module per area: `guard` (runs first: headers, CSRF, sign-in), `login`, `home`, `templates` (the Radiance layout), `db` (database access) |
| `language/` | OSPOS's own wording (`en-US`, `tl-PH`) |
| `public/` | `boot.php` (a shop's entry), `index.php` (Trongate), CSS, JS (htmx), images |
| `deploy/` | `tenant.sh` (a shop's folder), `activate.sh` (switch releases, health check, roll back) |
| `tests/` | PHPUnit (`php tools/phpunit.phar`) |
| `dev/` | local run shaped like Hostinger |

## One code, many shops
A shop is a folder on the website (`stay.radianceph.com/<slug>/`) holding a 4-line `index.php` that names the
shop and its settings folder, then loads `public/boot.php` from the current release. Its `.env`, sessions, cache
and logs are in `~/radiance-pos/tenants/<slug>/`, never in `public_html`. The `.env` keys are the ones the OSPOS
shared core already uses (`MYSQL_HOST_NAME`, `MYSQL_USERNAME`, `MYSQL_PASSWORD`, `MYSQL_DB_NAME`,
`ENCRYPTION_KEY`) plus `BASE_URL` and `DB_PREFIX`, so a shop moves by copying its settings.

## Tables
SQL names tables in braces: `SELECT ... FROM {sales} s JOIN {sales_items} i ...`. `Db::sql()` adds the shop's
prefix (`DB_PREFIX`, `ospos_` while old OSPOS shares the database). Never write `ospos_` in the code.

## Run it locally
1. A copy of a shop's database in the local MariaDB (never a live one).
2. `cp dev/tenants/demo/.env.example dev/tenants/demo/.env` and fill in the database.
3. `dev/serve.sh`, then open http://127.0.0.1:8096/demo/
4. Tests: `php tools/phpunit.phar` (download `https://phar.phpunit.de/phpunit-11.phar` to `tools/`).

## Deploy
A push to `main` runs CI (PHP 8.5 lint, PHPUnit) and builds the `deploy` branch. On the host:
`deploy/activate.sh <release>` switches `~/radiance-pos/core/current`, checks every shop's sign-in page answers,
and goes back to the previous release if one does not.
