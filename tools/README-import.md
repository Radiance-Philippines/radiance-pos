# Moving a shop from MySQL to SQLite

Two tools, plain PHP 8.1+ with PDO (pdo_mysql + pdo_sqlite), no Composer. MySQL is only ever read.

| Tool | What |
|---|---|
| `tools/schema-from-mysql.php` | reads a shop database's schema (information_schema) and writes `migrations/0001_schema.sql` + `core/schema_map.php` |
| `tools/import-mysql.php` | copies one shop's database into a new SQLite file, then proves the copy is exact |

## Regenerate the schema
Only when the shops' MySQL schema changes. Several `--db` give the union of their tables and columns (the first is the
reference); a column defined differently in two of them stops the run for the owner to decide.

    php tools/schema-from-mysql.php --socket <mysql socket> --user root \
        --db <database>,<database 2>,<database 3>

The tables' prefix is read from each database (its table ending in `app_config`); `--prefix` sets it instead.

## Copy a shop

    php tools/import-mysql.php --env ~/radiance-pos/tenants/<slug>/.env --to ~/radiance-pos/tenants/<slug>/pos.sqlite

or `--socket PATH | --host HOST[:PORT]`, `--user`, `--password`, `--db`. Rehearse with `--preflight-only` first.
The file is built as `<to>.partial` and renamed only when every check passed; an existing target is refused
unless `--replace` (never while it has a `-wal`/`-shm`: a shop may have it open). Exit 0 = exact, 1 = a
difference, 2 = refused (schema mismatch, ENUM/NOT NULL values, target exists), 3 = error. Keep the printed report.

What it checks: before writing, every foreign key on the source (byte for byte, as SQLite compares), ENUM
values and NOT NULLs. ENUM and NOT NULL problems stop the run with the rows listed; nothing is changed or dropped.
**Rows whose parent is gone** (MySQL let them in: 6 of the 23 client databases have some, e.g. stock
movements of items deleted long ago) are listed and **carried as they are**: the copy runs with `foreign_keys`
OFF on its own connection, and the verify step requires `PRAGMA foreign_key_check` to find exactly those rows per
key, no more, no fewer. SQLite checks keys on every new write, so no new orphan can appear; reports join to the
parent, so these rows stay out of them exactly as before the copy. `--refuse-orphans` stops on them instead (an orphan
of the trigger-enforced key always stops the run). After: row counts, the exact SUM of every DECIMAL column on
both sides, 50 random rows per table and every row (column by column, after conversion), `PRAGMA
foreign_key_check` equal to the carried rows, the trigger-enforced key clean, `PRAGMA integrity_check`, the
AUTOINCREMENT counters (set from MySQL's AUTO_INCREMENT so ids are never reused).

Locally pdo_mysql is not loaded by default:
`php -d extension=$HOME/.local/share/rentusbcd-mysql/php-ext/x/usr/lib/php/20240924/mysqlnd.so -d extension=$HOME/.local/share/rentusbcd-mysql/php-ext/x/usr/lib/php/20240924/pdo_mysql.so tools/...`

After the copy, bring the file up to this release's migrations (0002 adds the report roll-ups; `deploy/activate.sh`
also runs this for every shop whenever a release goes live):

    php tools/migrate.php ~/radiance-pos/tenants/<slug>/pos.sqlite

### Besides the database (moving a shop)

- **Uploads:** copy the shop's `public/uploads/` (the logo, `item_pics/*`) into `tenants/<slug>/uploads/`. Item pictures
  without an extension are still found.
- **Encryption key:** the shop's `.env` must carry the shop's own `ENCRYPTION_KEY`. Without it the saved
  SMTP, SMS and Mailchimp secrets can be neither read nor saved (Settings warns). Read it server-side; never print it.
- **The way back** refuses any text longer than its MySQL column (see below); Settings already refuses a value over 500.

## How values are stored
DECIMAL(p,s) is an INTEGER = value x 10^s (centavos, thousandths...), converted by string arithmetic, never a
float, never rounded (more decimals than the scale is refused). FLOAT stays REAL. Dates and times are TEXT
exactly as MySQL shows them in its own time zone (the shops never set one), zero dates included. Tables are STRICT.

## The way back: tools/export-mysql.php
Copies a shop's pos.sqlite into an EMPTY MySQL database that has the shop's MySQL structure (DECISIONS.md: SQLite,
"Going back"). Make the target from the shop's frozen MySQL database, then export:

    mysqldump --no-data --skip-triggers <the shop's frozen MySQL db> | mysql <new empty db>
    php tools/export-mysql.php --from ~/radiance-pos/tenants/<slug>/pos.sqlite --env <the new db's .env>

It refuses a target that has any row, and any text longer than its MySQL column (`varchar(N)`: MySQL would refuse or cut it). It copies in foreign-key order, turns scaled integers back into DECIMAL text by
exact string arithmetic, and sets each AUTO_INCREMENT past the SQLite counter. Then it runs the import's verification:
counts, every DECIMAL sum, sampled and all rows, integrity_check. Tested 2026-10-21 on pgt: a MySQL to SQLite
to MySQL round trip gave per-table CHECKSUMs identical to the original for all 42 tables, apart from one setting
added to the original afterwards. The next item id was 3104 on both. The export took 17 s.
