# Moving a shop from OSPOS MySQL to SQLite

Two tools, plain PHP 8.1+ with PDO (pdo_mysql + pdo_sqlite), no Composer. MySQL is only ever read.

| Tool | What |
|---|---|
| `tools/schema-from-ospos.php` | reads OSPOS's schema (information_schema) and writes `migrations/0001_ospos_schema.sql` + `core/schema_map.php` |
| `tools/import-ospos.php` | copies one shop's database into a new SQLite file, then proves the copy is exact |

## Regenerate the schema
Only when OSPOS's schema changes. Several `--db` give the union of their tables and columns (the first is the
reference); a column defined differently in two of them stops the run for the owner to decide.

    php tools/schema-from-ospos.php --socket ~/.local/share/ospos-dev/run/mysql.sock --user root \
        --db ospos_pgt,ospos_rpmtrece_copy,ospos_demo_copy

## Copy a shop

    php tools/import-ospos.php --env ~/radiance-pos/tenants/<slug>/.env --to ~/radiance-pos/tenants/<slug>/pos.sqlite

or `--socket PATH | --host HOST[:PORT]`, `--user`, `--password`, `--db`. Rehearse with `--preflight-only` first.
The file is built as `<to>.partial` and renamed only when every check passed; an existing target is refused
unless `--replace` (never while it has a `-wal`/`-shm`: a shop may have it open). Exit 0 = exact, 1 = a
difference, 2 = refused (orphan rows, schema mismatch, target exists), 3 = error. Keep the printed report.

What it checks: before writing, every foreign key on the source (byte for byte, as SQLite compares), ENUM
values and NOT NULLs: problem rows are listed and nothing is changed or dropped. After: row counts, the exact
SUM of every DECIMAL column on both sides, 50 random rows per table and every row (column by column, after
conversion), `PRAGMA foreign_key_check` plus the trigger-enforced key, `PRAGMA integrity_check`, the
AUTOINCREMENT counters (set from MySQL's AUTO_INCREMENT so ids are never reused).

Locally pdo_mysql is not loaded by default:
`php -d extension=$HOME/.local/share/rentusbcd-mysql/php-ext/x/usr/lib/php/20240924/mysqlnd.so -d extension=$HOME/.local/share/rentusbcd-mysql/php-ext/x/usr/lib/php/20240924/pdo_mysql.so tools/...`

## How values are stored
DECIMAL(p,s) is an INTEGER = value x 10^s (centavos, thousandths...), converted by string arithmetic, never a
float, never rounded (more decimals than the scale is refused). FLOAT stays REAL. Dates and times are TEXT
exactly as MySQL shows them in its own time zone (OSPOS never sets one), zero dates included. Tables are STRICT.
