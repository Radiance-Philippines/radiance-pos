# radiance-pos

Radiance's point of sale for the shops that stay on it (₱1,999/mo): Open Source Point of Sale (RadOSPOS)
rewritten on **Trongate v2 + HTMX + Tailwind**, on **PHP 8.5**, with each shop in its own **SQLite** file (WAL),
the same business rules and the same look. (Until the SQLite store lands, sign-in and home still read a copy of an
OSPOS MySQL database.) Decisions: `DECISIONS.md`. Third-party code:
`VENDOR.md`.

## Layout
| Folder | What |
|---|---|
| `engine/` | Trongate v2 (vendored). One patch: `Core.php` picks vendor/module assets by the URL's path only, not its query string (a search containing `_module` reached the asset handler) |
| `config/` | reads the shop's `.env` (`config.php`), its database (`database.php`), routes |
| `core/` | plain-PHP domain services (`namespace Radiance`), no framework calls, unit-tested: `Auth`, `Grants`, `AppConfig`, `Lang`, `News`, then money, tax, stock... |
| `modules/` | one Trongate module per area: `guard` (runs first: headers, CSRF, sign-in), `login`, `home`, `templates` (the Radiance layout), `db` (database access) |
| `language/` | OSPOS's own wording (`en-US`, `tl-PH`) |
| `public/` | `boot.php` (a shop's entry), `index.php` (Trongate), CSS, JS (htmx), images |
| `deploy/` | `tenant.sh` (a shop's folder), `activate.sh` (switch releases, health check, roll back), `admin-cron.sh` (what admin.radianceph.com asks and shows), `new-shop-seed.sql` (a new shop's first rows) |
| `tests/` | PHPUnit (`php tools/phpunit.phar`) |
| `dev/` | local run shaped like Hostinger |

## One code, many shops
A shop is a folder on the website (`stay.radianceph.com/<slug>/`) holding a 4-line `index.php` that names the
shop and its settings folder, then loads `public/boot.php` from the current release. Its `.env`, sessions, cache
and logs are in `~/radiance-pos/tenants/<slug>/`, never in `public_html`. The shop's data is
`~/radiance-pos/tenants/<slug>/pos.sqlite` (DECISIONS.md: SQLite); its OSPOS data is copied in when it moves.

A **new shop** is made from admin.radianceph.com (POS v3 → New shop). The admin writes a request to
`~/radiance-pos/run/provision/requests/`, and `deploy/admin-cron.sh` (every minute) runs `tools/new-shop.php --queue`.
That builds the shop the way OSPOS's "Add a new client" did: OSPOS's own install rows (`deploy/new-shop-seed.sql`,
made by `tools/new-shop-seed.php`), every migration, the shop's details, its `.env` and its posv3 folder. By hand:
`php tools/new-shop.php --spec request.json`. The same cron writes `run/shops.json` (`tools/shops.php`), and
`tools/live-forward.php` writes `run/live-status.json`; these are the shops list and the live worker's state that
the admin shows. The admin never opens a shop's database.

## Tables
SQL names tables in braces: `SELECT ... FROM {sales} s JOIN {sales_items} i ...`. `Db::sql()` resolves them (no
prefix in a shop's SQLite file). Never write `ospos_` in the code. Money is whole centavos (INTEGER), quantities
thousandths; writes a cashier waits on use `BEGIN IMMEDIATE`; bulk writes commit in small batches with a short pause.

## Radiance support ("super")
Super has no password in any shop (#124). It signs in from admin.radianceph.com (POS v3 > a shop's tile > Sign in as
Radiance support, the owner's account only): the admin signs a 60-second, one-use pass with its Ed25519 private key
(its `shared/.env`, `POS_SUPPORT_SSO_KEY`) and the shop's `sso/support` checks it with the public key in
`config/support_sso.php` (empty: no pass is accepted). `core/Support` is the one definition of who super is.

## Run it locally
1. A copy of a shop's database in the local MariaDB (never a live one).
2. `cp dev/tenants/demo/.env.example dev/tenants/demo/.env` and fill in the database.
3. `dev/serve.sh`, then open http://127.0.0.1:8096/demo/
4. Tests: `php tools/phpunit.phar` (download `https://phar.phpunit.de/phpunit-11.phar` to `tools/`).
5. Radiance support, locally: `php tools/dev-support-pass.php demo` prints a sign-in address (a dev key only PHP's
   built-in server trusts).

## Deploy
A push to `main` runs CI (PHP 8.5 lint, PHPUnit) and builds the `deploy` branch. On the host:
`deploy/activate.sh <release>` switches `~/radiance-pos/core/current`, checks every shop's sign-in page answers,
and goes back to the previous release if one does not. While it runs, every open screen of the line's shops shows
Sinag's full-screen update notice (#129): it writes `public_html/rpos-update/state.json` (`tools/update-notice.php`),
"updating" before it migrates (then a 20 s grace, `RPOS_UPDATE_GRACE`), "done" with the line's release when it ends,
and the pages open again on it (`public/js/rpos-update.js`).
