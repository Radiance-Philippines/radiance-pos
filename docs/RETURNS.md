# Returns name their receipt and their reason (#350)

Owner, 2026-11-15 dialog: **"Cashiers keep Return + alert"**. Cashiers keep Return with no new permission, and Return is
not tied to Void. Every return names its original receipt and its reason, is checked against that receipt, logged, and
told to the owner's phone as a void is. The web register does this since #350 (`core/Pos/Returns.php`,
migrations/0054). This page is also the contract the Windows and Android apps mirror (radiance-pos-apps).

## What is a return
- A sale rung in **Return mode** (`sales.sale_type` 4), or
- a **minus line** (`quantity_purchased` < 0) in a sale or an invoice (`sale_type` 0 or 1). A quote or a work order is no
  sale yet and pays nothing out.

## The two fields
| Field | Sent as (web) | Rule |
|---|---|---|
| Original receipt | `return_receipt` | Required. The POS number of the sale being returned: the receipt's barcode scanned ("POS 40658", any case, the space optional), or typed ("POS 40658" or "40658"); with invoices on, its invoice number too. A receipt scanned in Return mode fills it. At most 64 characters. |
| Reason | `return_reason`, `return_text` | Required. One of `wrong_item`, `defective` (defective or expired), `changed_mind`, `exchange`, `other`. `return_text` is one line, at most 255 characters, required for `other`, optional words for the others. |

## The checks (the server's, inside the sale's write lock)
1. Both fields given (else: nothing saved, the cart stays, the register says what is missing).
2. The receipt exists, and is a **completed** sale: not voided (`sale_status` 2), not on hold, a quote or a work order
   (`sale_status` 1), not a return itself (`sale_type` 4). Old imported receipts count: they are `sales` rows too.
3. Each returned item (a line below zero) is on the receipt (one of its lines above zero).
4. Per item, the quantity returned is at most what the receipt sold less what came back against it before: the
   completed returns linked to it in `rpos_sale_returns.return_of`, or a BIR machine's return document naming it
   (`rpos_machine_sales.ref_sale_id`, kind `return`). A return voided since gives its quantity back.

The words for each refusal are `language/*/rpos_return_lang.php` (`rpos_return_*`, English and Filipino).

## What is kept
`rpos_sale_returns` (migrations/0054), one row per return, written in the return's own transaction; final (the file
refuses UPDATE and DELETE):

| Column | |
|---|---|
| `sale_id` | the return (`sales.sale_id`), primary key |
| `return_of` | the original sale (`sales.sale_id`); NULL only for a device's return that named none |
| `reason_code` | one of the five codes; NULL only for a device's return that sent none |
| `reason_text` | the words ('' none) |
| `source` | `register` (the web register) or `device` (a paired app) |
| `device_id` | the device that pushed it (`rpos_devices.device_id`), NULL from the register |
| `created_by`, `created_at` | who rang it, when (the shop's time, `Y-m-d H:i:s`) |

Beside it, in the same transaction:
- the activity log's **`sale.returned`** row, its summary "POS 40662 · 1 line · Cash -35.00 · return of POS 40658 ·
  exchange: words", its after-JSON `return_of` and `reason {code, text}`;
- the owner's **phone alert** (core/Push, as `Sales_edit::void_alert`): to the people with Reports, not the one who rang
  it. Title "Return · ₱35.00", body "POS 40662 for POS 40658, by Jeana Catambay · Exchange for another item: words"
  (`rpos_push_return_*`, in each person's language). Kind `sale_voided` (admin.radianceph.com's `PushSender::KINDS` has
  no `sale_returned` yet), tag `sale_returned-<sale_id>`, path `sales/receipt/<sale_id>`.

The return's receipt (every template) prints "Return for POS 40658" and the reason as the VOID slip prints its own: the
label "Reason", then the reason with its words ("Exchange for another item: words"). Its Daily Sales dialog shows the
same in two rows, "Original receipt" and "Reason".

On the register the two fields add nothing else to the cashier's flow: no button. A scan's Enter (or a typed one) in the
receipt box checks them against the receipt at once (`sales/check_return`) and says so in the box; Complete checks them
again on the server. A refusal is said once, in the box beside the fields.

## Devices: what the server does today
The apps don't send these fields yet, and **a push is never refused for them** (a refusal holds every later entry on
the device). After a push batch is applied (`core/Sync/Push::run`), each completed return it brought, by its `sales`
row or its `sales_items` rows, that has no `rpos_sale_returns` row is kept with `return_of` NULL, `reason_code` NULL,
`source` `device`, its `device_id`; logged as `sale.returned` "POS n · no reason or receipt (from a device) · device d";
and the owner is alerted ("POS n, by Carla Cruz · No reason or receipt (from a device)"). A batch sent again adds
nothing.

## Devices: the contract to mirror
- Ask for the same two fields beside Complete in Return mode and when a minus line is in the cart, with the same five
  reason codes and the same checks, against the device's own copy (offline: the receipt may be one the device hasn't
  pulled yet; then say so and let the cashier finish, the server notes it as above).
- `rpos_sale_returns` is the server's alone for now (`core/Sync/Tables::SKIP`): **don't write it into the sync log
  yet**, a push of it is refused as a table the device may not write. When the apps are ready, a server release makes
  it synced: a migration with its three `rpos_sync__rpos_sale_returns__*` triggers (`tools/sync-triggers.php
  --tables=rpos_sale_returns --create`), the table in `SHAPE_SINCE` (that migration), `INSERT_ONLY`, `SALES_FAMILY` and
  `WRITE_MODULES` (`sales`). Then the app writes the row (its `sale_id` in the device's block, `source` `device`,
  `device_id` its own) in the same batch as the return's `sales` row, and the server checks it as it checks the
  register's, keeping (never refusing) a return whose receipt doesn't match, with the mismatch logged for the owner.
- Until then the server's note above stands, so the owner still sees every device return.

## Tests
`tests/SalesReturnsHttpTest.php` (the register, as a cashier without Void), `tests/SyncHttpTest.php` (a device's pushed
return), `tests/VoidLanguageTest.php` (the words: same keys, same order, used, Filipino).
