# rpos-report: the radiance-pos report engine

Every report of the Reports page, computed in Rust from a shop's SQLite file, figure for figure the same as the
reference recordings (PHP 7.4, MariaDB; DECISIONS.md: "The report engine is written in Rust, called from PHP").
radiance-pos calls it through `core/Reports.php`; the proof is `tests/reports-golden/` (results below).

## Build

    cd reports
    nice -n 19 cargo build --release -j 3          # local: x86_64-unknown-linux-gnu, target/release/rpos-report
    nice -n 19 cargo test --release -j 3 -- --test-threads=2
    RPOS_PHP74=<path to php 7.4> cargo test --release --test php74_floats   # against PHP 7.4

The workspace builds into its own `reports/target/` (never a shared CARGO_TARGET_DIR). Dependencies: rusqlite with
`bundled` (SQLite 3.51 compiled in, statically) and serde_json; no network, no `unsafe`.

**Release = static musl.** Hostinger runs glibc 2.34; this laptop's glibc is newer, so a gnu binary built here does not
run there. The release binary is `x86_64-unknown-linux-musl`, fully static (the bundled SQLite is C, so the build
needs a musl C compiler: `musl-tools`). Not built on this laptop (no musl-gcc here; the target's Rust std is
installed). CI step (add to the deploy workflow; this repository's `.github/` was not touched):

```yaml
      - name: Report engine (static musl)
        run: |
          sudo apt-get update && sudo apt-get install -y musl-tools
          rustup target add x86_64-unknown-linux-musl
          cargo test --release --manifest-path reports/Cargo.toml -- --test-threads=2
          CC_x86_64_unknown_linux_musl=musl-gcc \
            cargo build --release --target x86_64-unknown-linux-musl --manifest-path reports/Cargo.toml
          mkdir -p bin
          cp reports/target/x86_64-unknown-linux-musl/release/rpos-report bin/rpos-report
          file bin/rpos-report | grep -q 'statically linked'
          bin/rpos-report --version
      # then PHPUnit runs tests/ReportsBridgeTest.php against bin/rpos-report, and bin/ goes into the deploy branch
```

Binary: 3.6 MB (3,572,264 bytes) stripped (gnu, release, no LTO, SQLite included).

## Command line

    rpos-report <report> --db <pos.sqlite> --params '<json>' [--threads N] [--no-rollup] [--timeout <s>]
    rpos-report rollup --db <pos.sqlite> [--today YYYY-MM-DD] [--pause-ms 20] [--rebuild]
    rpos-report --list | --version

- The file is opened read-only (`SQLITE_OPEN_READ_ONLY`, `PRAGMA query_only = ON`, `busy_timeout 5000`): in WAL a
  report never blocks a cashier. Only `rollup` writes, and only its own roll-up tables.
- Answer: JSON on stdout. Failure: `{"error": "..."}` on stderr and exit code 1 (2: wrong command line, 124: stopped
  by `--timeout`).
- `--threads N` (default 2, never more than cores - 2): the sales are read in month shards on a small pool, each shard
  on its own read-only connection; small ranges (one month or less) are read on one connection.

Reports (`--list`): `summary_sales`, `summary_categories`, `summary_expenses_categories`, `summary_customers`,
`summary_suppliers`, `summary_items`, `summary_employees`, `summary_taxes`, `summary_sales_taxes`,
`summary_discounts`, `summary_payments`, `summary_dashboards`, every `graphical_summary_*` (the same data plus the
chart series), `specific_customer`, `specific_employee`, `specific_discount`, `specific_supplier`,
`detailed_sales`, `detailed_receivings`, `inventory_low`, `inventory_summary`, `inventory_rating`.

Params (as the Reports controller's URL segments):

| param | reports | values |
|---|---|---|
| `start_date`, `end_date` | every dated report | `YYYY-MM-DD` (`DATE(sale_time) BETWEEN`); with the shop setting `date_or_time_format`: `YYYY-MM-DD HH:MM:SS` |
| `sale_type` | sales reports | `complete`, `sales`, `quotes`, `work_orders`, `canceled`, `returns`; anything else: every sale |
| `location_id` | sales, discounts, receivings, inventory | `all` or a location id (the sale *lines* are filtered) |
| `locations` | receivings, inventory (low stock, summary, ratings) | the locations the person may read, ids separated by commas (empty: none), sent for someone who holds only some of the shop's locations of the module; absent: every location |
| `discount_type` | `summary_discounts`, `specific_discount` | `0` percent, `1` fixed |
| `customer_id` / `employee_id` / `supplier_id` | specific reports | an id |
| `discount` | `specific_discount` | `0`..`100` (lines with discount >= it) |
| `payment_type` | `specific_customer` | `all`, `cash`, `due`, `check`, `credit`, `debit`, `invoices` |
| `receiving_type` | `detailed_receivings` | `all`, `receiving`, `returns`, `requisitions` |
| `item_count` | `inventory_summary` | `all`, `zero_and_less`, `more_than_zero` |
| `now` | `inventory_rating` | `YYYY-MM-DD HH:MM:SS`: "today" for the 7- and 30-day windows (reproducible runs) |
| `labels` | all | the wording that ends up inside figures (type codes, payment groups, the gift card name); the bridge passes the shop's language, en-US otherwise |
| `config` | all | test only: shop settings to use instead of app_config (`tax_included`, `currency_decimals`, ...) |
| `exact` | all | `true`: each row also carries `_exact` (the value the reference model gave, MySQL's DECIMAL text or PHP's float) and `_order` (its sort key), for the golden master |
| `by_location` | `graphical_summary_taxes`, `graphical_summary_sales_taxes`, `graphical_summary_payments` | radiance-pos #114, `true` with every location: the answer also holds `by_location`, `{"<location id>": {"rows": [...], "summary": {...}}}`, the report worked out by its own code over each location's part of the sales (`src/reports/branches.rs`): a line's figures and taxes are its `item_location`'s; a sale's payments and sales taxes its location's, a sale with lines at two or more by each location's share of its sale prices, every part cut to the amount's decimals and what is left to the largest share. Read live; the answer's own figures are unchanged |

Answer:

```json
{"report": "summary_sales", "params": {...},
 "columns": [{"key": "sale_date", "kind": "date", "format": "date"},
             {"key": "subtotal", "kind": "money", "scale": 2, "format": "currency"}, ...],
 "rows": [{"sale_date": "2025-03-01", "sales": 1, "quantity": 7, "subtotal": 36900, ...}],
 "summary_columns": [...], "summary": {"subtotal": 857200, ..., "profit": 210400, "profit_after_tax": 118550},
 "detail_columns": [...], "details": {"3079": [{"name": "...", "quantity": 4, ...}]},   (detailed / specific)
 "chart": {"type": "line", "labels": [...], "series": [{"meta": "...", "value": "329.46"}]}, (graphical_*)
 "timing_ms": 52.3}
```

- `kind`: `text`, `money`, `quantity`, `percent`, `date` (`format` `date` or `datetime`), `int`. Money, quantities
  and percents are **integers at the column's `scale`** (the shop's currency / tax / quantity decimals), never floats:
  ₱1,234.56 is `123456` at scale 2. The integer is the figure the page **shows**, so PHP only formats it (core/Money.php).
- `format` says how the page prints it: `currency` (to_currency), `currency_tax` (to_currency_tax), `quantity`
  (to_quantity_decimals), `plain` (MySQL's text, e.g. `12.0000`; `total_quantity` of inventory_summary: PHP's text of
  the float, trailing zeros dropped), `percent` (value and `%`), `discount` (percent discount `10.00%` when the row's
  `discount_type` is 0, else to_currency), `text`.
- A summary NULL (a report with no rows) is `0` (the page shows ₱0.00); a row NULL is `null` (the page shows nothing).
- Every summary with a profit and a tax (all the sales summaries, detailed sales, the specific reports) also has
  `profit_after_tax`: the smaller "After tax" figure printed under the Profit total, exactly as the page
  prints it (`to_currency(bcsub(profit, tax, 4))`: the exact profit less the exact tax, cut after 4 decimals, then
  rounded half even), or `null` where the page prints none (a report without rows). Draw that value; do not
  subtract the two shown figures, which can be a centavo off on a half (profit 10.005, tax 0.01: the page says
  10.00, 10.00 - 0.01 = 9.99). My Dashboard's summary has no tax, so no After tax line.
- Dates are ISO (`2025-03-01`, `2025-03-01 13:18:24`, the shop's stored local time); PHP formats them with the shop's
  date and time formats.
- Rows come in the reports' order; where the ORDER BY has equal keys (two customers with the same last name, items with
  the same name, sales at the same second) MariaDB orders them its own way and the engine orders them by id.

## How the figures are made

- **MariaDB's DECIMAL arithmetic on integers** (`src/dec.rs`): `+ - *` exact with MySQL's scales; division cut (not
  rounded) after the fraction digits MariaDB keeps (9-digit words plus `div_precision_increment` 4: `100 / 112.0000`
  = 0.892857142, `1/3*3` = 1.0000); `ROUND` half away from zero; a value sent back rounded to its expression's
  scale. Checked against MariaDB 11.4.
- **The report queries' temporary tables** rebuilt in memory (`src/sales.rs`): `sales_items_taxes_temp` (SUM(ROUND(tax)) per line,
  joined on sale and line only, so a tax row counts once per line with that number), `sales_payments_temp` (payments,
  cash adjustments counted once per line, the payment list), `sales_items_temp`, the receivings and payments temps.
- **Profit never deducts the tax** (the owner, 2026-10-22: "TAX IS JUST SUGGESTIVE"): a summary
  row's profit is `ROUND(SUM(sale price)) + cash adjustments - cost`, whatever `tax_included` says; a detailed or
  specific line's is its `total - cost`.
- **What the page shows** (`src/php.rs`): `to_currency()` hands MySQL's text to ICU as a PHP float, which rounds the
  float's shortest form HALF EVEN (`492211.745` shows `492,211.74`); PHP floats where the controller computes
  (detailed sales profit = total - cost, inventory totals, gift card sums) and PHP 7.4's 14-digit float text and
  `round()`. Fuzzed against PHP 7.4 / ICU 67.1 (10,000 values, `tests/php74_floats.rs`).
- **Text order and equality** (`src/collate.rs`): utf8mb3_general_ci (weights read from MariaDB, PAD SPACE) for every
  GROUP BY, ORDER BY, MAX() and LIKE on text.
- **Sharding** (`src/sales.rs`): `MAX(sale_id)`, `MAX(payment_id)`, `MAX(receiving_id)` are read once when the report
  starts and bound every shard, so a sale saved while the report runs is in none of them; shards are merged in sale
  order, so the answer is the same byte for byte with any number of threads (`tests/reports-golden/threads.php`).

## Roll-ups (daily + monthly)

`migrations/0002_report_rollups.sql` (additive, safe on a shop file that already has data) adds roll-up tables and
triggers on `sales`, `sales_items`, `sales_items_taxes`, `sales_payments`, `sales_taxes` that mark a sale's day dirty
(the old and the new day when it moves). `rpos-report rollup --db <file>` builds every closed day that is dirty or
was never built (today = the shop's date in its app_config time zone, or `--today`), then every closed month whose
days are built and clean, from those days. It reads one period, then writes it in `BEGIN IMMEDIATE` transactions of
at most 200 rows with a 20 ms pause after each (DECISIONS.md's bulk rule; a cashier waits at most one short commit),
with the owner's PRAGMAs on its write connection (WAL, synchronous FULL, busy_timeout 5000, foreign_keys,
wal_autocheckpoint 1000). A period counts as built only in its last transaction, so a report never reads a half
written one (a day being rebuilt is still dirty, a month being rebuilt is older than its days). A day read while a
cashier changes it stays dirty (a change counter). Run it niced, once a night (proposal: `deploy/rollup-all.sh`).

The tables hold the same per-line values the live report adds up (`src/facts.rs`), as scaled integers, keyed by ids
(names, categories and suppliers are looked up live, so renaming an item or moving it to another category is shown
at once), plus the same lines added up per location, sale status and type only (`rollup_totals`, a few rows a day:
all that sales by day and the summary row of the discounts, taxes and payments reports add; a day's `rollup_lines`
rows are almost as many as its sale lines). A summary, graphical, discount, tax, payment or dashboard report then
reads closed months and clean days from the roll-ups and the rest live (today, dirty days, days not built); rounding
and percentages happen after the adding, so the answer is the same byte for byte (`tests/reports-golden/rollup.php`).
Detailed, specific and inventory reports are always live. `--no-rollup` reads everything live; a shop file without
0002 is simply read live; roll-ups built with another layout or other currency decimals are ignored (and rebuilt by
the next `rollup`).

## The golden master (tests/reports-golden)

The reference side is the reference code under PHP 7.4, as tests/golden does for the cashier:

    tests/reports-golden/setup.sh        # scratch copy of the <reference checkout>, its own .env, and a MariaDB
                                         # account with SELECT + CREATE TEMPORARY TABLES only (the reference report
                                         # models build MEMORY temp tables; MariaDB refuses them in a READ ONLY
                                         # transaction, so the account is what guarantees no shop row can change)
    $RPOS_PHP74 tests/reports-golden/matrix.php --dataset=pgt --db=<pgt database>
    $RPOS_PHP74 tests/reports-golden/matrix.php --dataset=hss --db=<hss database> --heavy
    $RPOS_PHP74 tests/reports-golden/record.php --dataset=pgt --workers=2
    RG_MEMORY=4G $RPOS_PHP74 tests/reports-golden/record.php --dataset=hss2y --workers=1
    # after a change in the reference code: setup.sh again, then record the reports whose code changed again, e.g.
    $RPOS_PHP74 tests/reports-golden/record.php --dataset=hss --force \
        --skip=detailed_receivings,inventory_ --workers=2
    php tests/reports-golden/compare.php --dataset=pgt --results      # every figure, exact, writes RESULTS-pgt.md
    php tests/reports-golden/threads.php --dataset=hss --extra=two_years   # --threads 1 vs 2 vs 3, byte for byte
    php tests/reports-golden/rollup.php --dataset=hss                 # roll-ups vs live, before and after edits
    php tests/reports-golden/timing.php --dataset=hss --ids=... --markdown [--rollup-db=<copy>]

- `record.php` runs each input as one PHP 7.4 process (a fresh framework and connection, as one browser request):
  the harness controller extends the real Reports controller, the report's model is wrapped (every value it returned
  and its time), the report templates are recorders (the data, the summary as printed, and the After tax figure as
  the reference's `report_profit_after_tax_html` prints it). Fixtures hold client data
  and are written **outside git** (`~/.local/share/radiance-pos-bench/report-fixtures/<dataset>/`); the matrices
  (ids and dates only) and the RESULTS files (counts only) are committed.
- `compare.php` runs rpos-report through `core/Reports.php` on the SQLite copy of the same shop and checks every
  displayed figure (read back at the column's scale: equal or different, nothing in between), every model value
  exactly (bcmath at 40 digits), every text and date, and the order (equal sort keys may be in MariaDB's order).
- Datasets: **pgt** = a frozen MySQL copy of pgt's database (the live copy is written by other agents) and its SQLite
  copy by tools/import-mysql.php; **hss** = a MySQL benchmark copy of hss (300k sales, 2023-08 to 2026-09) and
  `~/.local/share/radiance-pos-bench/hss/pos.sqlite`; **hss2y** = the owner's headline case, sales over 2 years.
- Inputs: the busiest day, the last day, the busiest month, the last full year and all time; every sale type; all
  locations and each location; both discount types; the 3 customers / employees / suppliers with the most sales;
  discounts 0/10/20; every payment type; every receiving type and item count; two "now"s; and the other branch of
  the settings on the same rows (prices with tax included, reports by date and time). `--heavy` (hss) leaves out the
  per-sale reports over all time (the reference runs one query per sale and needs GBs of PHP memory).

## Results

Measured 2026-10-22 on the owner's laptop (i5-8265U held at about 800 MHz by power saving: about 5 times slower than
the same CPU at full speed, so every time below, the reference's and the engine's, is slow by about that factor; both ran on
the same machine, which other agents were also using). The reference: its checkout at 17ace1a (the owner's profit =
total - cost, and the After tax figure under it) for every report that reads `Sale::create_temp_table` or
`Summary_report`; detailed receivings and the inventory reports, whose code did not change, keep their recordings
from 15024df (pgt) and 850e450 (hss). PHP 7.4.33 / ICU 67.1, MariaDB 11.4.13. Per report:
`tests/reports-golden/RESULTS-<dataset>.md`.

**Figures: identical to the reference everywhere the reference answers.**

| dataset | runs | equal | figures compared | exact model values | texts and dates | reference failed, engine answered | both refuse | different |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| pgt (3,333 sales, 2025-01 to 2026-10) | 1,133 | 1,132 | 1,437,607 | 1,384,128 | 941,897 | 0 | 1 | **0** |
| hss (299,911 sales, 441,597 lines, 2023-08 to 2026-09) | 1,257 | 1,102 | 5,377,026 | 5,361,004 | 3,859,971 | 154 | 1 | **0** |
| hss2y (sales over 2 full years) | 3 | 2 | 3,878,327 | 3,655,549 | 2,659,554 | 1 | 0 | **0** |

- "Reference failed": the 154 hss runs over all time (and the 2-year summary with MariaDB's default settings) end in
  "table ... is full" (see below); the third hss2y run is the same 2-year summary sales recorded with
  `max_heap_table_size` raised to 1 GB, and it is equal. "Both refuse": the payments chart for one location.
- Every displayed figure is read back at its column's scale and must be equal (".27 must be .27"), the After tax
  figure included (537 shown on pgt, 458 on hss; where the page shows none the engine gives null), every value the
  model returned is compared exactly, every text and date too. The comparer accepts only three kinds of non-identity,
  all counted in the RESULTS files: equal sort keys in MariaDB's order (37 hss runs, 30 pgt), a multi-payment sale's
  payment list in another order (20 lists on pgt), and a text xss_clean altered on the page where the model's text is
  the engine's (123 pgt, 5 hss).

**Threads and roll-ups give the same bytes.** Threads (`threads.php`): every run of the matrix with `--threads 1`, 2
and 3: pgt 1,133 runs, hss 1,259 runs (with the two 2-year runs), all identical byte for byte. Roll-ups (`rollup.php`,
on copies of the shop files): every run of the matrix with the roll-ups built and with `--no-rollup`, then after three
edits (a sale moved to another day, a payment changed, a sale deleted) while the 4 days are dirty, then after the
rebuild: pgt 1,135 / 548 / 548 runs, hss 1,259 / 698 / 698 runs, all identical byte for byte.

**Speed.** The reference: the Reports controller method as recorded (all its queries, its PHP loops, the page data) / its
model calls alone. rpos-report: the engine's own `timing_ms` (in brackets the whole process as PHP's `exec()` sees
it), best of 2 (hss) or 3 (pgt) runs, `--no-rollup` for "live"; "rolled up" is the same run on a copy whose roll-ups
are built (detailed, specific and inventory reports are always live, so that column only repeats them). The month
shards pay off on big ranges of a big shop (hss: 2 threads about 25% faster than 1, 3 threads about 30%); on a small
shop one thread is as fast (the extra connections cost a few ms).

The owner's headline, **a sales report for 2 years** (hss, 2024-01-01 to 2025-12-31, completed sales, all
locations: 222,776 sales, 330,543 lines):

| run | reference (controller / model) | live, 1 thread | 2 threads | 3 threads | rolled up, 2 threads | answer |
|---|---:|---:|---:|---:|---:|---:|
| summary_sales.two_years.complete.all | 62.2 s / 60.5 s | 4984 ms (5057 ms) | 3688 ms (3796 ms) | 3330 ms (3430 ms) | 84 ms (91 ms) | 0.1 MB |
| detailed_sales.two_years.complete.all | 2614.9 s / 900.4 s | 12.1 s (13.3 s) | 11.4 s (12.4 s) | 10.9 s (11.8 s) | 11.4 s (12.2 s) | 132.9 MB |

(The reference's 2-year summary only runs with `max_heap_table_size` raised to 1 GB; with MariaDB's default it fails. Its
2-year detailed sales needed 1.6 GB of PHP memory; an earlier recording of the same two runs, on a quieter machine,
took 43.1 s and 1,545 s.)

hss, the last full year (2025: 79,167 completed sales), one run per report:

| run | reference (controller / model) | live, 1 thread | 2 threads | 3 threads | rolled up, 2 threads | answer |
|---|---:|---:|---:|---:|---:|---:|
| summary_sales.year.complete.all | 36.0 s / 34.8 s | 1794 ms (1833 ms) | 1338 ms (1382 ms) | 1287 ms (1327 ms) | 41 ms (47 ms) | 0.0 MB |
| summary_categories.year.complete.all | 29.8 s / 29.8 s | 1786 ms (1826 ms) | 1372 ms (1419 ms) | 1234 ms (1283 ms) | 221 ms (229 ms) | 0.0 MB |
| summary_customers.year.complete.all | 18.6 s / 17.9 s | 1649 ms (1686 ms) | 1235 ms (1278 ms) | 1134 ms (1185 ms) | 182 ms (190 ms) | 0.1 MB |
| summary_suppliers.year.complete.all | 16.5 s / 16.5 s | 1632 ms (1669 ms) | 1238 ms (1280 ms) | 1119 ms (1164 ms) | 175 ms (181 ms) | 0.0 MB |
| summary_items.year.complete.all | 21.0 s / 19.3 s | 1705 ms (1743 ms) | 1295 ms (1338 ms) | 1183 ms (1226 ms) | 215 ms (222 ms) | 0.2 MB |
| summary_employees.year.complete.all | 26.9 s / 26.8 s | 1688 ms (1730 ms) | 1266 ms (1309 ms) | 1199 ms (1243 ms) | 192 ms (199 ms) | 0.0 MB |
| summary_taxes.year.complete.all | 20.2 s / 20.2 s | 1786 ms (1823 ms) | 1382 ms (1416 ms) | 1290 ms (1332 ms) | 9 ms (15 ms) | 0.0 MB |
| summary_sales_taxes.year.complete.all | 20.0 s / 20.0 s | 1699 ms (1727 ms) | 1269 ms (1314 ms) | 1115 ms (1159 ms) | 11 ms (18 ms) | 0.0 MB |
| detailed_sales.year.complete.all | 761.4 s / 274.9 s | 4225 ms (4522 ms) | 3927 ms (4213 ms) | 3758 ms (4077 ms) | 3999 ms (4381 ms) | 48.3 MB |
| summary_discounts.year.complete.all.dt0 | 16.2 s / 16.2 s | 1523 ms (1556 ms) | 1099 ms (1139 ms) | 987 ms (1026 ms) | 8 ms (14 ms) | 0.0 MB |
| summary_payments.year | 25.8 s / 25.7 s | 2129 ms (2164 ms) | 1692 ms (1738 ms) | 1487 ms (1536 ms) | 9 ms (15 ms) | 0.0 MB |
| summary_expenses_categories.year | 7 ms / 3 ms | 5 ms (11 ms) | 5 ms (12 ms) | 5 ms (12 ms) | 6 ms (12 ms) | 0.0 MB |
| summary_dashboards.year | 5281 ms / 5274 ms | 802 ms (816 ms) | 778 ms (798 ms) | 724 ms (746 ms) | 11 ms (18 ms) | 0.0 MB |
| detailed_receivings.year.all.all | 19.5 s / 4030 ms | 152 ms (164 ms) | 148 ms (160 ms) | 158 ms (170 ms) | 156 ms (170 ms) | 1.6 MB |
| graphical_summary_items.year.complete.all | 39.6 s / 38.2 s | 1707 ms (1744 ms) | 1291 ms (1333 ms) | 1221 ms (1263 ms) | 220 ms (228 ms) | 0.2 MB |
| specific_customer.year.c173.complete.all | 32.0 s / 31.8 s | 335 ms (345 ms) | 107 ms (114 ms) | 96 ms (104 ms) | 103 ms (111 ms) | 0.0 MB |
| specific_employee.year.e9.complete | 223.0 s / 90.3 s | 1278 ms (1348 ms) | 1578 ms (1657 ms) | 1384 ms (1465 ms) | 1513 ms (1611 ms) | 12.4 MB |
| specific_supplier.year.s20.complete | 32.9 s / 32.9 s | 2036 ms (2077 ms) | 1574 ms (1622 ms) | 1379 ms (1431 ms) | 1571 ms (1614 ms) | 0.0 MB |
| specific_discount.year.d10.dt0.complete | 63.3 s / 43.0 s | 2071 ms (2114 ms) | 1626 ms (1674 ms) | 1444 ms (1495 ms) | 1600 ms (1649 ms) | 1.4 MB |
| inventory_low.all | 695 ms / 49 ms | 31 ms (38 ms) | 30 ms (37 ms) | 31 ms (39 ms) | 31 ms (38 ms) | 0.2 MB |
| inventory_summary.all.all | 2024 ms / 50 ms | 45 ms (53 ms) | 47 ms (54 ms) | 47 ms (54 ms) | 47 ms (53 ms) | 0.3 MB |
| inventory_rating.all.all | 7238 ms / 7164 ms | 600 ms (608 ms) | 613 ms (621 ms) | 610 ms (618 ms) | 604 ms (613 ms) | 0.0 MB |

pgt, the last full year (2025):

| run | reference (controller / model) | live, 1 thread | 2 threads | 3 threads | rolled up, 2 threads | answer |
|---|---:|---:|---:|---:|---:|---:|
| summary_sales.year.complete.all | 1097 ms / 567 ms | 66 ms (76 ms) | 78 ms (87 ms) | 84 ms (93 ms) | 28 ms (38 ms) | 0.0 MB |
| summary_categories.year.complete.all | 698 ms / 668 ms | 72 ms (82 ms) | 84 ms (93 ms) | 67 ms (75 ms) | 24 ms (31 ms) | 0.0 MB |
| summary_customers.year.complete.all | 370 ms / 365 ms | 56 ms (63 ms) | 61 ms (69 ms) | 62 ms (70 ms) | 23 ms (30 ms) | 0.0 MB |
| summary_suppliers.year.complete.all | 432 ms / 422 ms | 59 ms (66 ms) | 62 ms (71 ms) | 62 ms (71 ms) | 25 ms (32 ms) | 0.0 MB |
| summary_items.year.complete.all | 1488 ms / 588 ms | 64 ms (72 ms) | 75 ms (82 ms) | 74 ms (83 ms) | 34 ms (41 ms) | 0.1 MB |
| summary_employees.year.complete.all | 570 ms / 561 ms | 60 ms (68 ms) | 61 ms (69 ms) | 63 ms (70 ms) | 26 ms (32 ms) | 0.0 MB |
| summary_taxes.year.complete.all | 498 ms / 490 ms | 57 ms (64 ms) | 64 ms (72 ms) | 64 ms (72 ms) | 8 ms (14 ms) | 0.0 MB |
| summary_sales_taxes.year.complete.all | 546 ms / 540 ms | 59 ms (66 ms) | 58 ms (65 ms) | 63 ms (72 ms) | 11 ms (19 ms) | 0.0 MB |
| detailed_sales.year.complete.all | 26.3 s / 9917 ms | 135 ms (147 ms) | 153 ms (166 ms) | 159 ms (172 ms) | 149 ms (163 ms) | 1.6 MB |
| summary_discounts.year.complete.all.dt0 | 395 ms / 389 ms | 49 ms (56 ms) | 54 ms (62 ms) | 55 ms (63 ms) | 9 ms (15 ms) | 0.0 MB |
| summary_payments.year | 672 ms / 657 ms | 68 ms (77 ms) | 71 ms (80 ms) | 72 ms (81 ms) | 8 ms (14 ms) | 0.0 MB |
| summary_expenses_categories.year | 8 ms / 3 ms | 6 ms (12 ms) | 5 ms (12 ms) | 6 ms (12 ms) | 6 ms (13 ms) | 0.0 MB |
| summary_dashboards.year | 142 ms / 136 ms | 31 ms (38 ms) | 41 ms (48 ms) | 39 ms (45 ms) | 8 ms (14 ms) | 0.0 MB |
| detailed_receivings.year.all.all | 2492 ms / 1080 ms | 28 ms (35 ms) | 27 ms (35 ms) | 27 ms (35 ms) | 30 ms (37 ms) | 0.3 MB |
| graphical_summary_items.year.complete.all | 1124 ms / 581 ms | 71 ms (78 ms) | 76 ms (84 ms) | 76 ms (84 ms) | 34 ms (41 ms) | 0.1 MB |
| specific_customer.year.c7.complete.all | 1014 ms / 1005 ms | 12 ms (18 ms) | 24 ms (30 ms) | 31 ms (38 ms) | 31 ms (38 ms) | 0.0 MB |
| specific_employee.year.e9.complete | 23.7 s / 7952 ms | 104 ms (115 ms) | 148 ms (161 ms) | 132 ms (146 ms) | 140 ms (153 ms) | 1.3 MB |
| specific_supplier.year.s5.complete | 1037 ms / 1002 ms | 67 ms (75 ms) | 73 ms (81 ms) | 76 ms (84 ms) | 78 ms (88 ms) | 0.0 MB |
| specific_discount.year.d10.dt0.complete | 1059 ms / 1043 ms | 67 ms (74 ms) | 75 ms (82 ms) | 77 ms (84 ms) | 79 ms (88 ms) | 0.0 MB |
| inventory_low.all | 418 ms / 20 ms | 22 ms (29 ms) | 21 ms (27 ms) | 20 ms (27 ms) | 21 ms (28 ms) | 0.1 MB |
| inventory_summary.all.all | 1835 ms / 40 ms | 37 ms (44 ms) | 37 ms (43 ms) | 39 ms (47 ms) | 41 ms (48 ms) | 0.3 MB |
| inventory_rating.all.all | 512 ms / 127 ms | 20 ms (27 ms) | 22 ms (30 ms) | 20 ms (27 ms) | 22 ms (28 ms) | 0.1 MB |

The roll-ups: built from nothing in 87 s for hss (1,135 days, 37 months: three years of sales, with the 20 ms
pauses) and 19 s for pgt (660 days, 21 months); a nightly build with nothing changed takes 0.05 s; rebuilding the 4 days and 4 months the edits dirtied takes 0.3 s (pgt) and 3.5 s (hss).

## Where the reference looks wrong (reproduced exactly, for the owner)

The engine gives the reference's figures even here (that is what the golden master proves); each one is a question for the
owner before radiance-pos changes it. Counts are from the two shops (no names).

1. **Long ranges fail on a big shop.** Every summary/graphical report over all time on hss, and summary sales over 2
   years, die with `The table '<prefix>sales_items_taxes_temp' is full` (the MEMORY temp tables hit MariaDB's
   default `max_heap_table_size` of 16 MB): 154 of the 1,257 hss runs. The engine answers them (the 2-year summary
   was checked against the reference with the limit raised to 1 GB: equal).
2. **Payments chart for one location** (`graphical_summary_payments` with a location; the tabular one always uses
   every location): the query names `sales_items.item_location` without joining `sales_items`, MySQL says "Unknown
   column" and the page dies. The engine refuses it with that reason.
3. **The page rounds half even, the database half up.** to_currency() turns MySQL's exact text into a PHP float and
   ICU rounds it HALF EVEN: a figure of `x.745` shows `x.74` (seen on hss's dashboard base price), while
   `ROUND()` in the same report rounds half up.
4. **Summary discounts (percent) ignores the quantity.** Each line counts `price x discount / 100` once, not
   `quantity x price x discount / 100`: on hss 9,461 of the 9,756 percent-discount lines have a quantity above 1, so
   the discount shown is far below what was given (a year's 20% row shows about a tenth of 20% of the lines' value).
5. **Summary taxes with a fixed discount.** The subtotal takes `quantity x (price - discount)`, the total
   `quantity x price - discount`: the two disagree on a fixed-discount line with quantity above 1 (1 line in each shop).
6. **Dashboard (Radiance summary_dashboards).** It treats every discount as a percent (a fixed ₱10 off counts as
   10% off), and its end bound is `<= end + 1 day 00:00:00`, so sales at exactly midnight after the last day count
   (5 such sales on hss).
7. **Item ratings (Radiance inventory_rating, 7 vs 30 days).** Items sold in the last 30 days but not in the last 7
   are missing; items never sold are listed with 0; deleted items are listed (hss: 130 deleted and never sold);
   today is not in either window; the 30-day count includes canceled and suspended sales, the 7-day one does not.
8. **Summary totals that are not the sum of the rows.** The summary row of the customers / suppliers / items /
   categories / employees summaries runs without the report's own joins, so it also counts lines without a customer
   (walk-in sales), without a supplier, of a deleted category ... the rows leave them out.
9. **Prices without tax (Radiance C-042): total = subtotal - tax.** With `tax_included` 0 the summaries show the
   total as the sale price less the tax (as Radiance changed it), not plus.
10. **Cash adjustments counted once per line** of the sale, not once per sale (sales_payments_temp joins the lines);
    no cash adjustment rows in either shop yet, so no figure is off today.
11. **Specific customer, payment type**: the filter is `LIKE '%Cash%'`, so "Cash" also keeps GCash sales.
12. **Detailed sales details** group a sale's lines by item (`MAX()` per column), so the same item on two lines of a
    sale would show as one line; none in either shop.
13. **Discount and discount type picked separately** (`MAX(discount)`, `MAX(discount_type)`) in the detailed sales
    details and the specific supplier rows: where a group mixes lines, the pair shown may belong to no line.
14. **Requisitions** (detailed_receivings): the list keeps receivings whose quantities sum to 0, the total adds the
    lines whose quantity is 0: the two are different sets.
15. **Payment list order is unstable.** "Cash ₱100, GCash ₱50" or "GCash ₱50, Cash ₱100" for the same sale depending
    on the run (GROUP_CONCAT follows MariaDB's filesort); 4 multi-payment sales on pgt, 3 on hss. The engine lists
    them in payment order; the comparer accepts either.
16. **xss_clean changes names on the page**: a tab becomes a space and text such as `% 1x` is cut (123 texts on pgt).
    The engine gives the stored text.
17. **A row refreshed after an edit**: `get_detailed_sales_row` / `get_detailed_receivings_row` (the row the detailed
    report reloads after you edit a sale or receiving from it) read an undefined `$row` for the date, so that row
    shows 01/01/1970 until the page is reloaded (not a report figure; not in the engine).
18. **Summary items unit price** is the item's current price, not the price it was sold at.
