# The money engine (core/Pos)

What a cashier's cart costs, how it is paid and what saving it writes, computed the way RadOSPOS (release
fb1918e / bd1359f, with the five money fixes and the optional SC/PWD VAT exemption) computes it, to the centavo.
Plain PHP (`namespace Radiance\Pos`): no framework, no database, no session. Proven against the golden master
(`tests/golden`, 395 recorded scenarios): **all 395 pass** (`php tools/phpunit.phar`, `tests/GoldenTest.php`).

## Numbers

| Where | How |
|---|---|
| Working amounts | `Num`: an exact decimal held as an integer and its scale. OSPOS computes with bcmath at the working scale `max(2, currency + tax decimals)`, which **truncates** (75 / 1.12 = 66.9642); `Num::bc_add/sub/mul/div` do the same on integers. Values stay normalised (no trailing zeros), and an intermediate that does not fit in 64 bits is computed on digit strings. |
| OSPOS floats | Where OSPOS uses PHP floats (`round()`, `$a - $b`, the cascade basis, typed amounts, points), `Num::round` is PHP's `round()` on the decimal value (PHP 7.4 pre-rounds, so 1.045 → 1.05) and `add/sub/mul/div` are exact then cut to the 14 significant digits a PHP 7.4 float keeps in text (9,999,999,999,999.99 → 10,000,000,000,000). Only round up / round down really run in IEEE floats, because their quirk depends on it (`ceil(100 × 0.07) = 8`). |
| Stored columns | `Schema` + `core/schema_map.php`: DECIMAL(p,s) columns are integers (centavos, thousandths, ten-thousandths). Storing rounds half away from zero to the column (10.555 → 10.56, an INT 66.666 → 67) and refuses a value beyond the column's precision, undoing the whole sale, as MySQL strict mode did. |
| What the page prints | `Display`: ICU's half-to-even (15.425 shows ₱15.42), thousands grouping unless switched off, "-₱32.14"; typed amounts read like `parse_decimals()` ("1,234.50" is 1 with the separator off). |

## Pieces

| Class | OSPOS | What |
|---|---|---|
| `Num` | bcmath, PHP 7.4 floats | exact decimal arithmetic (above) |
| `Rounding` | `Rounding_mode`, `Tax_lib::round_taxes` | every rounding code per line and per tax group, with the recorded quirks |
| `Shop` | `app_config`, locale helpers, `load_config` | the money settings, the working scale, whether cash is rounded |
| `Tax` | `Tax_lib`, `Tax` | base system and destination tax: codes by mode / customer / city and state, categories, jurisdictions, included and added types, cascade, per line and per group rounding, the SC/PWD VAT-free unit price |
| `Line`, `Cart` | `Sale_lib` (cart) | lines, add (kits with price / print options, merging a scan), edit (typed fields, amount entry), customer discount, discounts, subtotals, receipt order |
| `Payment`, `Payments` | `Sale_lib` (payments) | payments by type, cash adjustment, the `cash_rounding` / `cash_mode` flags |
| `Totals` | `Sale_lib::get_totals / get_total / get_amount_due` | subtotal, taxes, total half up to the currency, cash total, amount due / change, cover threshold |
| `Coverage` | Radiance's own (#99) | which goods each special-discount code covers: an item's own mark, else its category's, else covered; the register gives the code's discount and VAT exemption only on covered lines, a sale with an uncovered line keeps how each item was rung |
| `Register` | `Sales` controller | the cashier's actions; gift cards, reward points, complete (receipt, invoice, quote, work order), suspend / resume, cancel, delete, reprint; returns the page as a view model |
| `SaveRows` | `Sale::save` and friends | the rows a sale writes: sales, sales_items, sales_items_taxes, sales_taxes, sales_payments, inventory, item_quantities, giftcards, customers.points, sales_reward_points (all or nothing) |
| `Numbering` | `Token_lib`, `models/tokens` | invoice / quote / work order numbers: `{CO} {ISEQ} {QSEQ} {WSEQ} {YCO} {QCO} {SCO} {CU}`, widths, `%` date codes |
| `Takings` | `Sale::get_info`, `Customer::get_stats` | the sales list row and a customer's total, the way OSPOS's SQL adds them up |
| `Receiving` | `Receivings`, `Receiving_lib`, `Receiving::save` | receiving in packs at SRP, cost / SRP updates, returns of a whole receiving, kits |
| `Store`, `MemoryStore` | the models' queries | what the engine reads and writes, shaped like the shop's tables; `MemoryStore` holds them in arrays (tests, replay), the shop's SQLite file will implement the same interface |

A cashier action is one call: `$register->add('1')`, `->edit_item(1, $post)`, `->add_payment('Cash', '200')`,
`->complete()`. The engine keeps OSPOS's order of side effects (a Cash payment reads the cash mode the previous
page left; `get_payments_total()` turns cash mode on), because the recorded amounts depend on it.

## The golden replay

`tests/golden/GoldenReplay.php` rebuilds each scenario's shop from `harness/baseline.json`, the scenario and the
fixture's `effective` block (settings, tax tables, reward packages), with the fixture's ids. It plays every step
with what the browser actually sent (`request.post`: typed amounts, the line form as shown; a step the register
did not offer, `ui_blocked`, is not sent), and the harness's extra requests (opening the register before the first
sales step and after each sale; the reprint and the takings after a saved sale). It compares:

- every field of every page the fixture recorded: amounts **by value at 4 decimals** (OSPOS's working scale; a
  float such as `0.030000000000001` is 0.03; `"300.0000"` equals 300.00), lines, taxes, line taxes, payments,
  messages (in en-US wording), and **as text**: `display` (what the page prints) and `ui` (Complete offered, the
  amount tendered field);
- after a saved sale, the reprinted receipt and the takings row;
- at the end, every row of every table the fixture lists, each column at its own scale (FLOAT columns to about 6
  significant digits, as MySQL prints them), datetimes as `{NOW}`, and the last used document numbers.

Not compared (UI only, or OSPOS internals no amount depends on): `session` (the PHP types OSPOS kept), the
`php_messages` notices, `db_errors` (the engine refuses the same rows; the fixture's `db` shows the outcome), a
suspend's success message, and what the harness already strips (cart keys, stock on hand, line cost, form fields
other than `ui`).

### Results

| Family | Pass | Family | Pass |
|---|---:|---|---:|
| ph_vat | 40 / 40 | kits | 18 / 18 |
| base_incl | 25 / 25 | returns | 14 / 14 |
| base_excl | 25 / 25 | payments | 16 / 16 |
| dest_multi | 25 / 25 | giftcards | 12 / 12 |
| tax_rounding | 35 / 35 | rewards | 10 / 10 |
| cash_rounding | 32 / 32 | sc_pwd | 12 / 12 |
| decimals | 24 / 24 | zero_large | 10 / 10 |
| discounts | 25 / 25 | documents | 14 / 14 |
| quantity | 15 / 15 | receivings | 12 / 12 |
| edge | 31 / 31 | **total** | **395 / 395** |

Scenarios that do not pass: none. The comparison was checked to bite: changing one rounding mode, the takings'
adjustment-per-line rule, the display's half-even rounding, the round-up float quirk or the sign of an inventory
row each makes scenarios fail.

### OSPOS behaviour the fixtures show that tests/golden/README.md does not list

1. **A tax rate is cut to the working scale before it is used**: with tax decimals 0 (scale 2) a 7.25% tax is
   charged as 7% (1,234.56 is taxed 86 instead of 90) and a 1.5% City tax as 1% (9,999.99 taxed 100 instead of
   150); with tax decimals 1, 7.25% is 7.2%. `tax_rounding-0029`, `-0030`, `base_excl-0023`, `base_excl-0025`.
2. **A customer's fixed discount becomes a percent on lines that keep their own type**: choosing a customer with
   3.00 off each item puts "3.00" on a line still marked percent; the line shows 45.00 - 3.00 = 42.00, but the
   sale takes 3% (1.35) and saves 3.00 as a percent. `discounts-0022-customer`.
3. **Scanning an item again shows its line without its discount but charges it**: the merged line's own total is
   recomputed with the scan's discount (none) while the line keeps its fixed 1.00 off each, so the line shows
   ₱0.04 and the sale takes -3.96 for it. `ph_vat-0037`.
4. **Tax groups printed at the same position are ordered by the groups themselves**: `array_multisort` sorts the
   tax array as a second key, so equal print sequences fall back to tax type, then the group name in byte order,
   then the basis: "8.25% Sales" is listed before "0.5% Tax" although Tax was rung up first, and of two "VAT"
   groups the one with the smaller basis comes first. `base_excl-0006`, `-0009`, `base_incl-0004`, `-0005`.
5. **Payments are read back by payment type, not in the order paid** (the payment_sale index): the reprint and the
   takings show "Cash 0.53, GCash 0.54" for GCash paid first. `ph_vat-0001`.
6. **A reprint, and a resumed sale, take the lines last-first and renumber them**: the default receipt order loads
   saved lines by line descending, so the last item becomes line 1; a resumed suspended sale is saved again with
   its lines renumbered that way. `documents-0013` (item 2 saved as line 1), every multi-line reprint.
7. **"-₱0.00"**: a zero OSPOS holds as decimal text keeps a minus sign when shown negated: the reprinted
   receipt's change row prints "Cash -₱0.00" (the receipt at completion printed "Cash ₱0.00"), and the discount
   line prints "-₱0.00" once a line has a discount that comes to nothing. `cash_rounding-0006`, `discounts-0007`,
   `payments-0005`, `edge-0007`, `discounts-0024`.
8. **Destination tax works on floats at 14 digits**: the basis of 9,999,999,999,999.99 is 10,000,000,000,000 and
   its tax 1,071,428,571,428.57 prints 1,071,428,571,428.60; a GCash payment typed 9999999999999.99 is taken as
   10,000,000,000,000.00, which is why that sale is then refused. `zero_large-0009`.

Seen in the code, not exercised: the stock warning for a kit's own item is looked up with the kit's id as an item
id; in return mode a kit's components are added with positive quantities; an item number (not an id) finds no
stock row for the warning; a failed "complete" (duplicate invoice number) shows the register with the receipt's
extra fields.

### Not covered (no scenario; ported only as far as the code paths above need)

Barcode price / weight formats (`barcode_formats` is off at the shops: quantity is 1, no price from the barcode),
temporary items, dinner tables, multi-pack names, attributes, more than one stock location (requisitions), the
receivings' SRP notices, the sales edit form. Float noise beyond the 14th digit is not reproduced (compared at 4
decimals), nor PHP 7.4's bcmath reading a float printed in exponent form ("1.0E-5") as 0. A value whose working
scale needs more than 18 digits (beyond 9,223,372 million million units) throws `OverflowException`.

## Next

The engine is ready to be wired: a `Store` over the shop's SQLite file (`modules/db`), the register state kept in
the session between requests, and the view models rendered by the register's views (messages are language keys;
`Display` gives the shop's formatting).
