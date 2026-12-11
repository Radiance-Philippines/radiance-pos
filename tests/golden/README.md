# Golden master: what the reference app computes

radiance-pos must reproduce the money behaviour of the reference app (CodeIgniter 3, PHP 7.4) to the
centavo. This folder holds that behaviour as recorded facts: **scenarios** (what a cashier does) and **fixtures**
(what the reference app showed and saved, every amount as the string the reference app made of it). Nothing here is fixed or judged:
where the reference app looks wrong it is recorded as it is and listed at the end for the owner to decide.

| Folder | What |
|---|---|
| `scenarios/*.json` | the inputs: shop settings, catalogue, customers, gift cards, and the cashier's steps |
| `fixtures/*.json` | the recorded outputs, one per scenario (same file name) |
| `harness/` | the recorder (PHP 7.4, runs the real reference app code; not part of the release) |

Recorded from the reference app's `release` at commit `00b29ea` (application files hash `158470e3402989e9`), PHP 7.4.33 with
ICU 67.1, MariaDB 11.4.13; each fixture names its source in `recorded_from`.

## How the recording works

The harness does not reimplement or stub the reference app's money code. It runs the reference app itself:

- `harness/setup.sh` copies the reference app (`application/`, `public/index.php`, `vendor/`) into a scratch folder
  (`/tmp/claude-1000/gm/app`, never a repository), gives it its own `.env`, and builds throwaway databases:
  `golden_base` from the **structure** of a real shop copy (`$SOURCE_DB`, read only; its table prefix is read from the
  copy) plus its reference rows
  (modules, permissions, stock location, tax tables, reward packages, app_config with secrets blanked) and one
  synthetic cashier holding every grant; then `golden_w1..N`, one per parallel runner. Only `golden_*`
  databases are ever written or dropped.
- Every cashier action is **one request in its own PHP 7.4 process** (`harness/boot.php`), exactly as the browser
  drives the reference app: fresh CodeIgniter, fresh database connection, fresh form validation, and the session carried
  between requests in a file (PHP `serialize`, so floats stay floats and strings stay strings, as in the reference app's session
  table). The route names a harness controller (`harness/reference/Golden_sales.php`, `Golden_receivings.php`) that
  extends the real `Sales` / `Receivings` controller and only adds `_remap`, so `golden_sales/edit_item/2` runs
  `Sales::edit_item(2)` unchanged, with the reference app's hooks (`load_config`, which sets `bcscale`), language, helpers,
  `xss_clean` and MySQL in strict mode, as in production.
- The page templates are replaced by recorders (`harness/views/`, added as a CodeIgniter package path): instead of
  rendering, they hand the data the reference app passed to the page to `harness/lib/golden.php`, which keeps it (as text: the reference app
  passes page data through `xss_clean`, which turns every number into the string PHP makes of it) and adds what the
  page would display, formatted by the reference app's own `to_currency()` family.
- The browser is emulated where it matters to money: editing a cart line posts **every field of the line form as
  the page shows it** (price `to_currency_no_money`, quantity `to_quantity_decimals`, discount as shown), with only
  the step's changes typed in; the discount type is posted only when the toggle is flipped; a payment posts what the
  cashier types; Complete is only pressed if the register offers it (`ui_blocked` otherwise, unless the step says
  `"force": true`). After each saved sale the harness also reads it back: the reprinted receipt (`Sales::receipt`)
  and the takings row (`Sale::get_info`, the sales list), with throwaway copies of the session.
- At the end of the scenario every row the reference app wrote is read from the database.

Datetimes are replaced by `{NOW}` and today's date by `{TODAY}`. Number formats with `%y`/`%Y` use the recording
date (`clock.recorded`); only `documents-*` scenarios use them.

### Re-running

```
tests/golden/harness/setup.sh                                  # scratch copy + databases (WORKERS=6 for 6 runners)
php tests/golden/harness/generate.php                          # rewrite the generated scenarios (deterministic)
$PHP74 tests/golden/harness/run.php            # record every fixture
$PHP74 tests/golden/harness/run.php --check    # replay and compare, exit 1 on a difference
```

Options of `run.php`: `--filter=text` (scenario ids containing it), `--workers=N`, `--out=dir`,
`--scenarios=dir`. Settings come from the environment: `REF_SRC` (the reference checkout), `GM_ROOT`
(`/tmp/claude-1000/gm`), `SOURCE_DB` (the shop copy), `WORKERS` (4), `PHP74`, `MYSQL_BIN`, `GM_SOCKET` (the local
MariaDB socket), `REF_ENV_EXTRA` (extra `.env` lines the reference app needs to run as a paid, open shop); all but
`GM_ROOT` and `WORKERS` are required. A full run (390 scenarios, about 3,200 requests) takes about 5 minutes with 6 runners. After a
change to the reference app, `--check` shows which recorded behaviour moved. The per-request files of the last run (request,
result, session) stay in `$GM_ROOT/runs/` for debugging.

`generate.php` writes every family except `edge-*`; the `edge-*` scenarios are written by hand.

## Scenario format

```json
{
  "family": "ph_vat",
  "title": "what the cashier does, in words",
  "config": {"tax_included": "1", "cash_decimals": "0"},
  "tax_setup": {"codes": [...], "categories": [...], "jurisdictions": [...], "rates": [...]},
  "items": [{"key": "A", "unit_price": "112.00", "cost_price": "80.00", "stock": "100",
             "taxes": [{"name": "VAT", "percent": "12"}], "tax_category_id": 1, "stock_type": 0,
             "item_type": 0, "is_serialized": 0, "receiving_quantity": "1", "deleted": 0}],
  "kits": [{"key": "K", "item": "A", "discount": "150", "discount_type": 1, "price_option": 0,
            "print_option": 0, "components": [{"item": "B", "quantity": "2"}]}],
  "customers": [{"key": "C", "discount": "20", "discount_type": 0, "discount_code": "SC", "taxable": 1,
                 "package_id": 2, "points": "50", "sales_tax_code_id": null, "city": "", "state": ""}],
  "giftcards": [{"number": "1001", "value": "500.00", "customer": "C"}],
  "suppliers": [{"key": "S", "company_name": "..."}],
  "steps": [{"op": "add", "item": "A"}, {"op": "pay", "type": "Cash", "amount": "@total"}, {"op": "complete"}]
}
```

- `config` is written over `harness/baseline.json`, the shops' own money settings (destination-based tax with a
  12% VAT jurisdiction of type 0, i.e. included in the price; `tax_included` off; 2 currency, tax and cash
  decimals; quantity decimals 0; locale `en_PH`, `₱`; payment options Cash and GCash). `tax_setup` replaces the
  baseline tax tables (rates: `{code, category, jurisdiction, rate, rounding}`, rounding = `Rounding_mode` code).
  Item ids are 1, 2, ... in list order, customers 101, 102, ..., suppliers 201, ...; the fixture's `ids` maps keys.
- Item taxes (`items[].taxes`) are what the item form would have saved; they are used only when destination-based
  tax is off. `default_tax_rate` and `default_tax_1_rate` play no part in a sale (they only pre-fill the item form).
- Steps (sales register): `mode` (`sale`, `return`, `sale_quote`, `sale_work_order`, `sale_invoice`), `customer`,
  `remove_customer`, `add` (`item`, `kit`, `receipt` such as `"POS 1"`, or a raw `scan`; `times` repeats the scan),
  `edit` (`line`, and any of `price`, `quantity`, `discount`, `discount_type`, `discounted_total`, typed as text),
  `delete_item`, `pay` (`type` as the reference app names it: `Cash`, `GCash`, `Gift Card` with `giftcard`, `Reward Points`,
  `Debit Card`, `Credit Card`, `Cash Deposit`; `amount` typed), `delete_payment`, `comment`, `invoice_number`,
  `price_work_orders`, `payment_type`, `complete` (`force`), `suspend`, `unsuspend` (`sale`), `cancel`,
  `delete_sale` (`sale`). Receivings: `recv_mode`, `recv_supplier`, `recv_add`, `recv_edit` (`quantity`, `cost`,
  `srp`, `receiving_quantity`), `recv_complete` (`payment_type`, `amount_tendered`).
- A payment `amount` may be read off the screen: `@total` (the total shown for that payment type, the cash-rounded
  one in cash mode), `@remaining` (that less the payments shown), `@half`, `@roundup:N` (the remaining amount rounded
  up to a bill of N). The fixture's `request` shows what was actually typed.
- The register is opened before the first sales step and again after each completed sale, as a cashier does.

## Fixture format

| Field | Meaning |
|---|---|
| `recorded_from` | the reference app commit and application hash, PHP / ICU and database versions |
| `effective` | the money settings, tax tables and reward packages in force, as stored |
| `ids` | the database ids the scenario's keys became |
| `steps[]` | one entry per scenario step: `input` (the step), `request` (`route` and `post`, exactly what was sent; `requests` when a step is several scans), `page` (what the reference app produced, below), and when present `ui_blocked`, `php_messages` (PHP notices and warnings the reference app hides in production), `db_errors` (failed queries the reference app hides), `session` (the PHP type the reference app keeps each cart amount and payment in), and after a saved sale `reprint` (the receipt printed again from the database) and `takings` |
| `db` | every row written to `sales`, `sales_items`, `sales_items_taxes`, `sales_taxes`, `sales_payments`, `sales_reward_points`, `inventory`, `item_quantities`, `receivings`, `receivings_items`, and the changed columns of `items` (cost, price, deleted), `giftcards` (value), `customers` (points), `app_config` (last used invoice / quote / work order numbers) |

`page` (register, receipt, quote, work order, invoice; `page: null` means the reference app rendered nothing):

| Field | Meaning (the reference app's own variable) |
|---|---|
| `lines[]` | each cart line: `line`, `item_id`, `quantity`, `price`, `discount`, `discount_type` (0 percent, 1 fixed per unit), `total` (quantity × price), `discounted_total` (after the discount), `discount_amount` (the rounded line discount `Sale_lib::get_item_discount` uses), `print_option`, `stock_type`, `item_type`, `tax_category_id`, `taxed_flag` |
| `taxes[]` | the tax groups shown and saved (`sales_taxes`): `tax_group`, `tax_type` (0 included, 1 added), `tax_rate`, `sale_tax_basis`, `sale_tax_amount` (after `Tax_lib::round_taxes`), `rounding_code`, `print_sequence` |
| `item_taxes[]` | register only: the per line taxes Tax_lib computes for the cart (`sales_items_taxes`): `item_tax_amount` per line and tax |
| `subtotal`, `tax_exclusive_subtotal`, `discount`, `prediscount_subtotal`, `total` | `Sale_lib::get_totals` (`discount` is `get_discount`) |
| `non_cash_total`, `cash_total` | the total without / with cash rounding |
| `amount_due`, `non_cash_amount_due`, `cash_amount_due`, `amount_change` | what the register shows as due / change (see behaviour 14) |
| `payments[]`, `payments_total`, `payments_cover_total` | payments as kept (`payment_amount`, `cash_refund`, `cash_adjustment` flag), their total without cash adjustments, and whether they cover the sale |
| `cash_rounding`, `cash_mode` | the shop rounds cash at all / this sale is being rounded (all payments cash) |
| `item_count`, `total_units`, `invoice_number`, `quote_number`, `work_order_number`, `sale_id_num`, `sale_status`, `cur_giftcard_value`, `customer_*`, `error`, `warning` | as the reference app passed them |
| `display` | the amounts as the page prints them: `to_currency()` of the totals, each tax line as printed, each cart line (price, quantity, total, discounted total), each payment |
| `ui` | register only: `complete_offered` (the register shows Complete), the default of the amount-tendered field |

`takings`: the sales-list row of the saved sale (`amount_due`, `amount_tendered`, `change_due`, `cash_refund`,
`cash_adjustment`, `payment_type`), computed by MySQL from the stored rows.

All amounts are the exact text the reference app produced: bcmath results keep their scale (`"112.0000"`), floats print with
PHP 7.4's 14 significant digits (`"0.030000000000001"`), stored DECIMAL columns read back as stored (`"12.00"`).

## Scenario families

| Family | Scenarios | What |
|---|---:|---|
| `ph_vat` | 40 | the shops' own setup (destination VAT 12% included): random carts of 1-4 lines, quantities, discounts, cash / GCash / split payments |
| `base_incl` | 25 | no destination tax, item taxes included in the price (`tax_included` on): VAT 12, 5, 7.5, 12.5, two taxes, untaxed items; tax decimals 0-4 |
| `base_excl` | 25 | no destination tax, item taxes added to the price: 8.25%, 12%, two and three taxes, untaxed items; tax decimals 0-4 |
| `dest_multi` | 25 | destination tax: excluded VAT, a cascade (state then city on price + state tax), included VAT + added excise, tax categories (zero-rated, exempt, none), two included taxes, a customer's own tax code / code found by city and state, by register mode |
| `tax_rounding` | 35 | every `Rounding_mode` (half up, half down, half even, half odd, round up, round down, half five) on an added and an included tax, one line and three lines; tax decimals 0, 1, 3, 4; round up / down on exact amounts |
| `cash_rounding` | 32 | every `cash_rounding_code` with cash decimals 0 and 1 (and -1, and half five at 2), on item VAT included and on the shops' setup; mixed cash / GCash, two cash payments, a return |
| `decimals` | 24 | currency decimals 0-2 × tax decimals 0-4; quantity decimals 0-3 with fractional quantities |
| `discounts` | 25 | percent and fixed line discounts (0.01 to above the price, 100%, more decimals than shown), the default sales discount, customer discounts before / after the items, toggling the type, zero-price lines |
| `quantity` | 15 | fractional, zero, negative, large and separator-typed quantities; a fraction re-posted by a later edit; repeated scans; serialized and service items; an amount-entry item |
| `kits` | 18 | every price option × print option, with a kit item and fixed kit discount or without and a percent discount |
| `returns` | 14 | return mode, whole receipts (with discounts, with an SC customer), refunds by GCash, exchanges and net refunds in sale mode, item taxes included / added, a deleted item, an underpaid refund |
| `payments` | 16 | exact, change, separators, GCash exact / over, splits, repeated and deleted payments, underpaid (blocked, forced), editing after paying, debit / credit, change taken from an empty cash payment |
| `giftcards` | 12 | covering, partial, exact, on the shops' setup, other customer's / own / unknown / empty card, a return onto the card |
| `rewards` | 10 | earning per package, spending points (part, all, with GCash), integer points, two sales in a row, rewards off |
| `sc_pwd` | 12 | Radiance `discount_code` customers: SC / PWD 20%, BNPC 5%, fixed, not taxable, chosen before / after the items, removed |
| `zero_large` | 10 | zero prices, one centavo, 99,999,999.99, quantity 999, eight lines of 9,999.99 × 99, the column's limit |
| `documents` | 14 | quotes, work orders, invoices and their numbers (`{CO}`, `{ISEQ}`, `{YCO}`, `%y`), typed invoice numbers, tax invoice, unsuspending a quote / work order into a sale, suspend and resume, deleting a sale |
| `receivings` | 12 | receiving at own / new cost and price, packs, fractions, more decimals, large, free goods, return mode, a kit, the same item twice, receive-then-sell |
| `edge` | 26 | hand-written cases, mostly the behaviours listed below |
| **total** | **390** | |

## Behaviour of the reference app that looks surprising or wrong (recorded, not fixed: the owner decides)

Each item names a fixture where it shows.

**The shops' tax setup (destination tax, VAT jurisdiction type 0 "included", `tax_included` off)**

1. **Fixed in the reference app at fb1918e (2026-10-21; still in upstream 3.4.2).** `Sale_lib::get_total()` adds every tax to the total whenever `tax_included` is off, also taxes of type 0 that are
   already inside the price. The register's own total is right (`get_totals()` handles the type), but
   `get_total()` decides the amount taken from a **gift card** or **reward points** (`min(amount due, balance)`)
   and the **cash rounding adjustment**. A card or points balance larger than the sale is charged the sale plus its
   VAT again (300.00 + 32.14 VAT), which overpays, which then fails to save (2). `giftcards-0004-ph-vat-covers`,
   `rewards-0004-spend-all`; a card worth less than that is fine (`giftcards-0005`, `edge-0023`). With cash rounding
   on this setup the adjustment is computed on total + VAT (132.44 shown as 132 cash, adjustment +0.37 instead of
   -0.44): `cash_rounding-*-ph-vat`.
2. **Changed by the owner, 2026-12-11 (Aikido: non-cash overpayments, see "Changed by the owner" below).** Fixed in the reference app at fb1918e (upstream fixed it in 3.3.9, lost again in the CI4 rewrite). **Overpaying with no Cash payment fails the sale.** `complete()` adds a Cash row for the change without its
   `cash_adjustment` value; the INSERT of NULL into that NOT NULL column fails, the whole sale is rolled back and
   `complete()` shows a blank page with the cart still open (`db_errors` in the fixture). GCash 200 for 157.45:
   `payments-0005-gcash-over`; also 1 above. (`zero_large-0009-max-price` fails the same way, there because the
   amounts no longer fit their columns.)
3. **Changed by the owner, 2026-12-11 (see below).** When a Cash payment exists, the change for a GCash overpayment is refunded from it, even from a Cash payment of
   0.00: the takings then read "Cash -42.55, GCash 200.00". `payments-0016-cash-zero-gcash-over`.

**Tax**

4. Rounding of a tax group's total (`Tax_lib::round_taxes`): round up (5) and round down (6) scale by
   `str_pad('1', decimals, '0')`, i.e. 10^(decimals-1), so with 2 tax decimals they round to one decimal (1.03 →
   1.10, 1.02 → 1.00; with 1 decimal to whole pesos); half odd (4) rounds half up; half five (7) rounds the tax to a
   multiple of 5 pesos, so a 1.42 tax becomes 0.00. The takings (sum of the per line taxes) then disagree with the
   receipt (11.35 vs 11.28). `tax_rounding-0017..0028`, `tax_rounding-0030/0031`.
5. Per line rounding (`Rounding_mode::round_number`) does round up / round down in floating point:
   `ceil(100 * 0.07)` is 8, so an exact 0.07 tax becomes 0.08 and an exact 0.29 rounded down becomes 0.28.
   `tax_rounding-*-exact`.
6. Included taxes (type 0, and `tax_included` item taxes) ignore the rounding code per line: the line tax is kept
   at the bcmath scale (8.0358) and only the group total is rounded. Added taxes are rounded twice: per line to tax
   decimals with the rate's code, then the group total to currency decimals with the same code.
   `tax_rounding-*-three`, `base_excl-*`.
7. With base-system item taxes the rounding is always half up whatever is configured; the group total is rounded
   to tax decimals when `tax_included` is on but to currency decimals when it is off. `base_incl-*`, `base_excl-*`.
8. `tax_exclusive_subtotal` (register) equals the tax-inclusive amount on the shops' setup: it only removes taxes
   when `tax_included` is on. `ph_vat-*`.
9. bcmath runs at scale max(2, currency + tax decimals) and truncates instead of rounding: the VAT inside 75.00 is
   kept as 8.0358 (75 / 1.12 cut to 66.9642; the exact tax is 8.035714...); with 4 tax decimals amounts carry 6
   decimals (`"19.990000"`). `edge-0002`, `decimals-*`.

**Totals, display and stored values**

10. **Fixed in the reference app at fb1918e (still in upstream 3.4.2): totals are rounded half up to the currency.** Totals are never rounded to the currency: 1.25 × 12.34 = 15.425 is the sale total. The screen shows ₱15.42
    (ICU formats half to even), the takings show 15.43 (MySQL ROUND, half away from zero), and paying the 15.42
    shown leaves 0.005 due, which is not below the 0.005 threshold, so Complete is not offered. `quantity-0002`,
    `decimals-0008` (60.45 shown as 60.4 with one currency decimal, stored and listed as 60.50), `decimals-0001`.
11. Values typed with more decimals than the currency are used as typed: a 10.555% discount gives 79.50 on the
    receipt, but is stored as 10.56 and the takings recompute 79.49 (`discounts-0015`); a price of 0.125 × 10 gives
    1.25 on the receipt and is stored as 0.13 (takings 1.30, `edge-0004`); a payment of 157.449 is kept and stored
    as 157.45 (`payments-0010`; changed by the owner, 2026-12-11: refused, see below).
12. Editing a line re-posts the other fields as displayed: a 10.555 price becomes 10.56 when the quantity is later
    changed (`edge-0003`), and with quantity decimals 0 a quantity of 1.5 becomes 2 when the price is edited
    (`quantity-0009`, `quantity-0010`).
13. With the thousands separator switched off, typed values are cut at the comma: a price "1,234.50" becomes 1.00,
    a payment "2,000" becomes 2. `edge-0010`.

**Payments and change**

14. The register's "amount due" is Radiance's "Change": it is 0 while the sale is underpaid and only shows the
    change once overpaid, and the amount-tendered field defaults to 0.00, not to what is due. In return mode the
    refund owed shows as change before anything is paid. Every register page.
15. Cash rounding adds a Cash Adjustment payment with every Cash payment: paying 112.45 (rounded to 112) in two cash
    payments records -0.90, and the takings show 111.55. `cash_rounding-0029-half_up-two-cash`. A non-cash payment
    after a cash one ends cash mode but keeps the adjustment: the takings show 112.00 for 112.45 received
    (`cash_rounding-0026`, `-0028`). Adjustments are kept as floats (0.030000000000001) until stored.
16. The takings row adds the cash adjustment once per sale line (its SUM runs over the items × payments join):
    1257.87 + 2 × 2.13 = 1262.13 for a 1260.00 sale. `cash_rounding-0015..0017`, `cash_rounding-*-ph-vat`.
17. **Fixed in the reference app at fb1918e: points are earned on payments less change, without points spent (upstream fixed the change part in 3.3.8). The INT column stays.** Reward points are earned on the sum of all payments, so on the change handed back and on the points spent
    (400 tendered for 333.33 earns 40), and stored in an INT column (66.666 → 67, 1.234 → 1) while
    `sales_reward_points` keeps the float. `rewards-0001`, `-0002`, `-0003`, `-0008`.
18. **Fixed in the reference app at fb1918e (still in upstream 3.4.2): re-saving a suspended sale gives back what it took first.** Suspending a sale saves its payments, and saving deducts gift cards: a card used before suspending is charged
    at suspend and again at completion (its value goes to -50.00). `edge-0002-suspend-giftcard-twice`.
19. An unknown gift card number is refused as "cannot be used for this sale: invalid Customer" (the card lookup
    returns customer 0). `giftcards-0010-unknown`. On a return, the gift card is credited (`giftcards-0012`).
20. Outside sale and return mode Complete needs only a customer: an invoice completes unpaid as a completed sale
    (`edge-0014`), a quote keeps the payments taken (`edge-0013`), a work order takes a "Cash Deposit"
    (`edge-0016`).

**Discounts, kits, lines**

21. **Changed by the owner, 2026-12-11 (see below).** A fixed discount above the price makes the line negative (no limit), except in kits, where each component's
    fixed discount is capped at its price and the rest moves to the next component. `discounts-0012`,
    `sc_pwd-0010`, `kits-*`.
22. A customer's discount replaces the default sales discount even when it is 0.00 (`edge-0021`); choosing a
    customer applies its discount only to lines without one (`edge-0022`, `sc_pwd-0005`), and removing the customer
    leaves it on the lines (`edge-0025`).
23. **Owner, 2026-10-21: stays as is by default; Settings > Buwis "SC/PWD Sales VAT-exempt" (sc_pwd_vat_exempt, off) makes an SC/PWD sale VAT-free: each price loses its VAT (112.00 -> 100.00) before the 20% (`edge-0027..0031`).** SC / PWD (`discount_code`) is a plain customer discount: 20% off the VAT-inclusive price, VAT still computed on
    the rest; nothing is VAT-exempt unless the customer is marked not taxable. `sc_pwd-*`.
24. A zero-price line keeps its discount in the cart but the receipt and the saved row drop it. `edge-0007`,
    `discounts-0024`.
25. Kits priced "kit item only" without a kit item sell everything at 0.00 (`kits-0008`, `-0010`, `-0012`);
    "print the kit only" without a kit item prints an empty receipt, with a PHP warning from the sort
    (`kits-0006`, `-0012`, `-0018`).
26. Receipt order "group by type" (`line_sequence` 1) never sorts: its `array_multisort` call contains
    `SORT_ASC . $filtered_cart` (a string concatenation), raising a warning. `edge-0011`.
27. The same receipt can be returned twice (stock and money come back twice). `edge-0005`. A deleted item cannot
    be returned by scanning it (only through its receipt). `returns-0012`.
28. Selling more than the stock only warns; stock goes negative. `quantity-0005`, `zero_large-0006`.

**Documents**

29. `{CO}` counts the invoices already saved, so the first invoice is number 0. `documents-0005`.

**Receivings (Radiance changes)**

30. A receiving's line total and total use the selling price (SRP), not the cost: 5 packs of 12 at SRP 21.00 total
    1,260.00. Typing a new cost or SRP updates the item. The line discount is always stored as 0. `receivings-*`.

**Reprints (Radiance changes)**

31. **Owner, 2026-11-07 (#231; BIR: a receipt printed again must say what the sale was): a reprint is the sale as it
    was saved.** The reference app reprints by working the totals and each line's T out again with today's rates, today's
    in-price / on-top setting and the default tax code (not the customer's). So a reprint changed after a rate did, and
    in these recordings it showed VAT the sale never charged (`dest_multi-0022`, `-0023`: the customer's 0% code), the
    default 12% instead of the customer's 5% (`dest_multi-0024`), or a subtotal that did not add up with its own VAT
    line (`quantity-0004`: 25.71 + 3.09 for 28.79; `edge-0004`: 1.16 + 0.13 for 1.30). radiance-pos reprints from the
    stored `sales_taxes` and `sales_items_taxes` (`Register::load_sale_data()`, `saved_flags()`), and those five
    recordings' reprints were changed to it: the receipt at Complete for the first four; for `edge-0004`, whose price
    0.125 is saved as 0.13, its saved total 1.30 less its saved VAT 0.13. `tests/ReprintTaxesTest.php` changes a rate,
    switches in-price / on-top and deletes the rate after a sale: its reprint stays the same to the centavo.

## Changed by the owner (2026-12-11, Aikido: business logic bypass)

The owner decided four recorded behaviours are refused or capped in radiance-pos, whatever the reference app does
(`tests/RegisterEngineTest.php` checks each):

- **A non-cash payment is never more than what is due, and no payment is below zero while the shop is owed**
  (`Register::tender_in_range`, the exact amount due without cash rounding): only cash carries change, so a GCash
  overpayment is refused with `rpos_sales_tender_over` instead of failing the sale (#2) or being paid back in cash (#3).
  `payments-0005-gcash-over`, `payments-0016-cash-zero-gcash-over`, `zero_large-0009-max-price`: the payment is refused
  and Complete is not offered (`ui_blocked`), so no sale is saved.
- **A refund is typed below zero and is never more than what the buyer is owed** (cash: as cash-rounded),
  `rpos_sales_refund_over`.
- **A payment is never finer than the shop's money** (`rpos_sales_tender_decimals`): a payment typed with more
  decimals than the currency has is refused, so a whole-peso shop is never "covered" by 99.6 within half a peso (#11).
  `payments-0010-cash-decimals`: the payment is refused and Complete is not offered (`ui_blocked`).
- **No discount makes a line worth less than nothing** (`Cart::item_discount`): a line's discount amount is between 0
  and the line's total, as a kit's components already were (#21); a typed discount below zero or a percent above 100 is
  refused. `discounts-0012-line`, `discounts-0017-default`, `ph_vat-0029-cart`, `-0037`, `-0039`, `-0040`,
  `sc_pwd-0010-sc-fixed`.

Those eleven recordings were brought to radiance-pos's values with `GoldenReplay::record()` (the scenario played and every
value that differs written into its fixture, in the recorder's layout); every other recording is still the reference
app's.

Seen in the code, not exercised by a scenario: `Sale::check_work_order_number_exists` looks in `invoice_number`,
so duplicate work order numbers are never detected; `Tax::delete` deletes from a `tax_tax_rates` table that does
not exist; `Token_invoice_count` tests an undefined local `$value` (always empty), so a count handed to it (the
emailed invoice text) is ignored, and `Token_customer` returns that undefined variable for a walk-in customer.

## What is not captured

- Reports (the Rust report engine's inputs are the stored rows recorded here; the report queries themselves are
  not run). The sales list ("takings") row is recorded.
- Dinner tables, multi-pack names, temporary items, barcode price/weight formats, the sales edit form, email/PDF,
  and more than one stock location: they are off or unused at the shops and do not change amounts.
- Production differences outside the code: Hostinger's MySQL version and its ICU / PHP build may format or round
  edge cases differently from the local MariaDB 11.4 and ICU 67.1 used here.
