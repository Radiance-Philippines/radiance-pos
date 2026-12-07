# Free plan (2026-12-07)

The owner, 2026-12-07, dialog: **"payagan ang free tier na limited lang ang free"**. His answers: the free tier is limited
both in modules and in counts, and a free shop's receipts are not official receipts (BIR only on a paid plan, so no client
ever gets a BIR penalty). The code is `core/Plan.php`; tests are `tests/PlanTest.php` and `tests/PlanHttpTest.php`.

## The file

Whoever signs the shop up writes `~/radiance-pos/run/plans/<slug>.json` (atomically: a `.tmp`, then `rename()`); POS v3 reads
it once a request and never writes it.

```json
{"v": 1, "plan": "free", "at": 1765100000}
```

**No file is paid**: every shop that exists today is untouched. A file that doesn't parse, or any plan but `"free"`, is paid
too (a broken file never takes features from a paying shop; it leaves an `error_log` line).

## What free means

| Part | Free | Where |
|---|---|---|
| Modules | the core only: Kahera, Imbentaryo (items, stock, receivings without supplier orders), reports, cash counts, employees, settings. Every id of `Features::MAY_BE_OFF` is off (time clock, e-wallets, gift cards, item kits, invoices, chat, notices, expenses, supplier orders, refer), united with the admin's own file | `Features::off_list()` |
| Branches | 1 stock location (a new one, or an archived one restored, is refused) | `Store::save_locations`, `restore_location` |
| People who sign in | 2; Radiance support ("super") and the access keys' employees never count | `Employee_store::save` |
| Items | 300 not archived (a new item, a CSV import that would pass it, a restore) | `Item_store::save`, `import`, `restore` |
| Sales | 500 a month, calendar month in Asia/Manila; a sale voided afterwards still counts; returns, quotes, work orders and held sales don't | `Register::complete` |
| Apps | no pairing, push, pull or copy: `402 plan_free` with a plain message | `Sync::live()` |
| BIR | no BIR books, Z reading, BIR machines (403 "not in this shop"), no BIR badge, no BIR receipt template; the BIR books are not listed in Reports | `Plan::BIR_ROUTES`, `Bir_catalog::listing`, `Templates::bir_badge`, `Sales_receipt` |
| Receipts | every receipt (screen, print, email) carries "This is not an official receipt." (a Filipino page adds "Hindi ito opisyal na resibo." under it; receipts otherwise print in English, #404) | `views/receipt.php`, `views/email_message.php` |

At a limit only **new** things are refused, in the shop's language ("Free plan: up to 300 items. Talk to Radiance to move to
the full plan."); nothing existing is deleted or hidden. Moving to the paid plan means removing the file (or writing
`"plan": "paid"`): every limit, module and BIR page is back with all the shop's data.

## Home

A free shop's admin (the Settings grant) sees one slim line: "Free plan: Branches 1 of 1 · People 2 of 2 · Items 120 of 300 ·
Sales this month 37 of 500" and a "Move to the full plan" button (`mailto:hello@radianceph.com?subject=Full%20plan`).

## Not covered (yet)

- Item kits are off for a free shop, so their rows are not counted separately.
- The new-employee wizard says the limit only when the form is saved, not at its first step.
- Employees made by Radiance ID's pull at a Retired shop are not refused here.
