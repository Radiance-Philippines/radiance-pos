# radiance-pos

[![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=Radiance-Philippines_radiance-pos&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=Radiance-Philippines_radiance-pos)
[![Security Rating](https://sonarcloud.io/api/project_badges/measure?project=Radiance-Philippines_radiance-pos&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=Radiance-Philippines_radiance-pos)
[![Scanned by Aikido](https://img.shields.io/badge/security-scanned%20by%20Aikido-6551F5)](https://www.aikido.dev)

Radiance POS V3, Radiance's point of sale for the shops that stay on it (₱1,999/mo): built on **Trongate v2 + HTMX +
Tailwind**, on **PHP 8.5**, with each shop in its own **SQLite** file (WAL). Decisions: `DECISIONS.md`. Third-party
code: `VENDOR.md`.

## Where it wins, and where it loses (compared 2026-10-28)
Against Tovrika (tovrika.com/pos: ₱599 / ₱1,099 / ₱3,999 a month) and TinyPOS (buddyapp.net, a phone app),
with Radiance Store beside it. Public pages state our own facts only and never name either.

| Wins | |
|---|---|
| **No ceilings** | No limit on products, sales or staff. Tovrika's plans stop at 50 / 150 / 1,500 products and 10,000 / 25,000 / 150,000 transactions. |
| **Big shops** | hss holds 299,911 sales and jvmpharmacy 178,467, both imported and verified total for total. That is more than Tovrika's top plan allows. |
| **History kept** | Nothing deletes a sale: every install holds its sales back to its first day, the oldest to July 2022. Tovrika keeps 3 months / 1 year / 3+ years by plan. The BIR minimum is 5 years from the year's filing deadline (NIRC Sec. 235 as amended by EOPT, RA 11976; RR 7-2024 §4), longer while a case is open, and a fraud case reaches back 10 (Sec. 222), so we keep it all. Gap: the 14 nightly copies sit on the same Hostinger server, in Singapore (#163). |
| **Real clients** | 20 pharmacies (12 on pos.radianceph.com, Rassel's Pharmacy and 7 of its clients on pos.rasselspharmacy.com), on 22 shop installs. |
| **Philippine rules** | Senior citizen and PWD sales at 20% off with the VAT removed (RR 7-2010; a shop setting, off by default, see `DECISIONS.md`). The BIR Compliant badge comes only after a shop's setup checks pass (#100); never "BIR accredited". |

| Loses | |
|---|---|
| **Offline** | It runs on Hostinger, so a shop without internet can't sell. Tovrika (web + Android) and TinyPOS keep selling offline. |
| **Price for one small shop** | ₱1,999 a month is more than Tovrika's ₱1,099 Standard plan and TinyPOS's about ₱1,750 lifetime licence. |
| **Printers and phones** | Receipts print through the browser. TinyPOS prints to Bluetooth thermal printers and scans with the phone camera. |

## Layout
| Folder | What |
|---|---|
| `engine/` | Trongate v2 (vendored). One patch: `Core.php` picks vendor/module assets by the URL's path only, not its query string (a search containing `_module` reached the asset handler) |
| `config/` | reads the shop's `.env` (`config.php`), its database (`database.php`), routes |
| `core/` | plain-PHP domain services (`namespace Radiance`), no framework calls, unit-tested: `Auth`, `Grants`, `AppConfig`, `Lang`, `News`, then money, tax, stock... |
| `modules/` | one Trongate module per area: `guard` (runs first: headers, CSRF, sign-in), `login`, `home`, `templates` (the Radiance layout), `db` (database access) |
| `language/` | the wording (`en-US`, `tl-PH`) |
| `ts/` | the browser code in TypeScript (strict), one script per file as the pages load it; `ts/types/` the globals they share and the vendored libraries' types. Built into `public/js/rpos*.js` (not in git) by `tools/build-js.sh` |
| `public/` | `boot.php` (a shop's entry), `index.php` (Trongate), CSS, JS (`public/js/lib`: htmx and the other vendored libraries; `public/js/rpos*.js`: built from `ts/`), images |
| `deploy/` | `tenant.sh` (a shop's folder), `activate.sh` (switch releases, health check, roll back), `admin-cron.sh` (what admin.radianceph.com asks and shows), `new-shop-seed.sql` (a new shop's first rows) |
| `tests/` | PHPUnit (`php tools/phpunit.phar`) |
| `dev/` | local run shaped like Hostinger |

## One code, many shops
A shop is a folder on the website (`stay.radianceph.com/<slug>/`) holding a short `index.php` that names the
shop, its settings folder and its release line, then loads `public/boot.php` from the release the line's link points
at, read on every request so a new release answers at once (#330; `tools/shop-index.php` rewrites an older one). Its `.env`, sessions, cache
and logs are in `~/radiance-pos/tenants/<slug>/`, never in `public_html`. The shop's data is
`~/radiance-pos/tenants/<slug>/pos.sqlite` (DECISIONS.md: SQLite); a shop coming from MySQL is copied in by `tools/import-mysql.php`.

A **new shop** is made from admin.radianceph.com (POS v3 → New shop). The admin writes a request to
`~/radiance-pos/run/provision/requests/`, and `deploy/admin-cron.sh` (every minute) runs `tools/new-shop.php --queue`.
That builds the shop: the starting install's rows (`deploy/new-shop-seed.sql`,
made by `tools/new-shop-seed.php`), every migration, the shop's details, its `.env` and its posv3 folder. By hand:
`php tools/new-shop.php --spec request.json`. The same cron writes `run/shops.json` (`tools/shops.php`), and
`tools/live-forward.php` writes `run/live-status.json`; these are the shops list and the live worker's state that
the admin shows. The admin never opens a shop's database.

## Tables
SQL names tables in braces: `SELECT ... FROM {sales} s JOIN {sales_items} i ...`. `Db::sql()` resolves them (no
prefix in a shop's SQLite file). Never write a table prefix in the code. Money is whole centavos (INTEGER), quantities
thousandths; writes a cashier waits on use `BEGIN IMMEDIATE`; bulk writes commit in small batches with a short pause.

## Radiance support ("super")
Super has no password in any shop (#124). It signs in from admin.radianceph.com (POS v3 > a shop's tile > Sign in as
Radiance support, the owner's account only): the admin signs a 60-second, one-use pass with its Ed25519 private key
(its `shared/.env`, `POS_SUPPORT_SSO_KEY`) and the shop's `sso/support` checks it with the public key in
`config/support_sso.php` (empty: no pass is accepted). `core/Support` is the one definition of who super is.

## Run it locally
1. A copy of a shop's database in the local MariaDB (never a live one).
2. `cp dev/tenants/demo/.env.example dev/tenants/demo/.env` and fill in the database.
3. `tools/build-js.sh` (ts/ into public/js; `--check` runs tsc strict first; on ribs02, not the laptop: it needs
   Node and `npm ci`), then `dev/serve.sh`, then open http://127.0.0.1:8096/demo/
4. Tests: `tools/build-js.sh --check && php tools/phpunit.phar` (download `https://phar.phpunit.de/phpunit-11.phar` to
   `tools/`). The tests read the scripts' sources in `ts/`; the pages they load need the build.
5. The browser code is TypeScript that esbuild only strips (no enums, namespaces or parameter properties:
   `erasableSyntaxOnly`), so what ships is the code as written. `node tools/js-same.mjs <dir>` compares a release's
   minified output with an older `public/js` byte for byte (how the move to TypeScript was checked, #291).
6. Radiance support, locally: `php tools/dev-support-pass.php demo` prints a sign-in address (a dev key only PHP's
   built-in server trusts).

## Deploy
A push to `main` runs CI (PHP 8.5 lint, tsc strict, PHPUnit) and builds the `deploy` branch (the JS compiled from `ts/` and minified, the CSS minified). On the host:
`deploy/activate.sh <release>` switches `~/radiance-pos/core/current`, checks every shop's sign-in page answers
(and waits, up to 150 s, until each answers from the new release: its `X-Rpos-Release` header; one that doesn't is
reported), and goes back to the previous release if one does not answer. While it runs, every open screen of the line's shops shows
Sinag's full-screen update notice (#129): it writes `public_html/rpos-update/state.json` (`tools/update-notice.php`),
"updating" before it migrates (then a 20 s grace, `RPOS_UPDATE_GRACE`), "done" with the line's release when it ends,
and the pages open again on it (`ts/rpos-update.ts`).
