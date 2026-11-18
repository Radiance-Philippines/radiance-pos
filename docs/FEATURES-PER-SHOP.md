# Features per shop (#326)

The owner, 2026-11-12: "sa admin sana na aallow lang ang mga feature per shop". In the dialog he chose
**"Features per shop"**: in admin.radianceph.com each shop's features are switched on or off, and a feature that's off
is not in that shop's POS v3 or its apps. The admin's page is radianceph#74 (the PM's); the apps' side is
radiance-pos-apps#18. The code: `core/Features.php` (every map below is a constant there).

## The file

The admin writes `~/radiance-pos/run/features/<slug>.json`, atomically (`run/features/.<slug>.json.tmp`, then
`rename()`, mode 0644). POS v3 reads it once a request and never writes it.

```json
{"v": 1, "off": ["time_clock", "giftcards"], "by": "<staff>", "at": 1762905600}
```

- No file: every feature is on.
- A file that doesn't parse, or isn't a features file (no `"v"` of 1 or more, no `"off"` list): every feature is on,
  and an `error_log` line says so.
- Only the ids below that may be off count. An unknown id, or an id of the core, is ignored.

## The ids

| Group | May be off | Always on (never switchable) |
|---|---|---|
| selling | `ewallets`, `giftcards`, `invoices`, `tables`, `kitchen` | `register` |
| stock | `item_kits`, `supplier_orders` | `items` |
| money | `expenses` | `cashups`, `reports` |
| team | `time_clock`, `chat`, `notices` | `employees` |
| shop | `refer` | `config` |

## The rules

- **Admin-off wins.** The feature and its own Settings switch disappear for that shop (`rpos_time_clock`,
  `rpos_ewallets`, `invoice_enable` and `work_order_enable`). The shop's own value is kept, never rewritten, and
  matters only while the admin has the feature on (`AppConfig::get`, `TimeClock::on`, `Wallets::on` read it as off).
  Turning the feature back on brings back the shop's last choice.
- **Nothing is deleted or changed.** The feature's rows, its grants, its settings and its files stay as they are. A
  save of Settings or of an employee while it's off leaves them untouched. Turning it back on shows everything again.
- **Its addresses answer "not in this shop".** Whoever is signed in gets 403 before the module runs (modules/guard). A
  whole page shows the shop's layout with "Gift cards: not in this shop's POS v3.", that nothing was deleted, who
  turns it back on (Radiance, asked by the owner) and **Back to Home**. An HTMX request gets the same words as a toast,
  and AJAX or a POST gets `{"success": false, "error": "feature_off", "feature": "<id>", "message": "..."}`.
- **Its grants count as not held** (`Grants::has`, `Grants::has_module`) and leave Employees > Permissions. Whoever
  holds them keeps them; a save keeps them, and keeps Office for someone whose Office module is hidden.

## What each id hides when it's off

| Feature | Menus, Home, Office | Addresses (403, "not in this shop") | Employees > Permissions (hidden, kept) | Settings | Help, tutorials | Top bar, counts, live | Elsewhere | Devices |
|---|---|---|---|---|---|---|---|---|
| `time_clock` Time clock | Office's Time clock tile | `timesheet/*`, `clock/*` signed in (signed out, the time-clock PC keeps its off page, which looks again every minute; `clock/qr` 403 `clock_off`), `config/save_clock`, `config/spot`, `config/save_spot` | none of its own (the timesheet is the Employees grant's) | the Time clock tab (the switch and each branch's spot); the Stock tab's Open Time clock line | Help: time-clock; tutorial: time-clock | the Time clock button and its QR card; the sign-in page's QR | the Profile's My phone says no time clock | `sync/office/timesheet` and `punches/*` 403 `feature_off`; Kasama `api/v1/clock`, `punch`, `clock_spot` 403 `feature_off`, `me.can.time_clock` false |
| `ewallets` E-wallets | Cash count's E-wallet bar; the register's Cash-in / Cash-out button; a wallet's payment type | `cashups/ewallet`, `ewallet_void`, `ewallet_move`, `ewallet_slip`; `config/save_ewallets`, `wallet`, `save_wallet`, `wallet_fees`, `save_wallet_fees`, `archive_wallet` | Cash-in and cash-out (`cashups_ewallet`) | the E-wallets tab | none | none | Reports' e-wallet lines | `settings.editable` without `ewallets`; `sync/office/settings` tab `ewallets` 403; a push to `rpos_wallets`, `rpos_wallet_entries`, `rpos_wallet_counts` 403 |
| `giftcards` Gift cards | the menu's Gift Cards, Home's tile | `giftcards/*`, `sales/giftcard_search` | Gift cards (`giftcards`) | General: Gift card numbers | Help: gift-card; tutorial: giftcard | none | the register offers no Gift Card payment (and takes none) | a push to `giftcards` 403 |
| `item_kits` Item kits | the menu's Item Kits, Home's tile | `item_kits/*`, `barcodes/item_kits` | Item kits (`item_kits`) | none | tutorial: item-kits | none | the register: no kit in the search, no Kits tab in the tiles, "KIT 12" not found; Receiving: no kit in the search | a push to `item_kits`, `item_kit_items`, `rpos_kits` 403 |
| `invoices` Quotes and invoices | none | `config/save_invoice` | none | the Invoice tab (invoices, quotes, work orders) | Help: quote; tutorials: quote-invoice, settings-invoice | none | the register's modes are Sale and Return only (no Quote, Work order, Invoice), no invoice-number search; Reports' quote, invoice and work-order filters. A past sale's invoice still opens and prints | `settings.editable` without `invoice`; `sync/office/settings` tab `invoice` 403 |
| `chat` Chat | none | `chat/*` but `chat/person` (the co-worker's card on a name) | none | General: chat retention | Help: chat, tell-everyone; tutorial: chat | the Chat button and its count; chat live events; the online heartbeat | Share in chat (Items, a sale's receipt, document and locked sale, a receiving's receipt); the person card's Message; the notice form's chat link | none (no device route) |
| `notices` Notices | Office's Notices tile; Home's notices panel | `notices/*`, `home/notice`, `home/notice_list` | Notices (`notices`) | General: Update notices kept | Help: acknowledge; tutorials: acknowledge, notices | the Notice button and its count; notice live events | notices are still written (a stock change, a phone to approve) and show when it's back | Kasama `api/v1/today` unread notices 0 |
| `expenses` Expenses | the menu's Expenses, Office's Expense types; Home's setup lines about expenses | `expenses/*`, `expenses_categories/*` | Expenses, Expense types, Reports > Expenses (`reports_expenses_categories`) | none | Help: expenses, recurring; tutorial: expenses | none | Reports: the Expenses report and "After expenses" | a push to `expenses`, `expense_categories`, `rpos_expense_schedules`, `rpos_expense_schedule_done` 403 |
| `supplier_orders` Supplier orders | Receiving's Order mode, Start from low stock and Supplier orders; Home's low stock Start an order | `orders/*`, `receivings/save_order`, `from_order`, `edit_order`, `unlink_order` | none (part of Receivings) | General: lead time and days of cover | Help: what-to-order, short-delivery; tutorials: supplier-order, receive-order | none | a cart left in Order mode is a receiving; a receiving filled from an order is a plain one, the order untouched | a push to `rpos_orders`, `rpos_order_items`, `rpos_order_received` 403 |
| `refer` Refer & earn | Home's Refer & earn card; the Profile's link | `refer/*` | none | none | Help: refer | none | the Referrer badges (Employees, the person card, the Profile) | `sync/office/refer`, `refer/gcash` 403 `feature_off` |
| `tables` Tables (#392) | none (the Mesa button in the Register comes with T6) | `config/save_tables` (the table methods of `sales` join it with T5) | Serve tables (`tables_serve`), Void sent items (`tables_void`): also offered only while the shop's own Table switch is on | the Table tab (`dinner_table_enable` reads as off) | none yet | none | the held list's table column; a shop with tables off sees none of it | `settings.editable` without `table`; a push to `dinner_tables`, `rpos_table_areas` 403 |
| `kitchen` Kitchen (#392) | the menu's Kitchen, on Home (`Grants::MENU_MAP`) | `kitchen/*`, `config/kitchen_routes`, `station`, `save_station`, `archive_station`, `move_station`, `save_route`, `save_kitchen` | Kitchen screen (`kitchen`) | the Kitchen tab of Settings (stations, where each category goes, the default station): gone while it is off | none yet | none yet | the kitchen takes counter and online orders too: it does not need `tables` | `rpos_kitchen_stations`, `rpos_kitchen_routes` (migration 0076): a push to one answers 403 `feature_off`; the sends, tickets, lines and voids are the server's, never pushed |

The Certified Radiance trainings follow the tutorials: a tutorial that's hidden is not asked to be watched
(core/Certification reads `Tutorials::for_person`). The exams' questions are unchanged.

## Devices

`GET sync/pull` gains an added field, the features that are off, in the order above:

```json
{"ok": true, "ops": [], "cursor": 0, "more": false, "device": {"platform_unlock": false},
 "settings": {"editable": ["info", "general", "locale", "barcode", "receipt", "reward", "table"]},
 "features": {"off": ["time_clock", "ewallets", "invoices"]}}
```

`settings.editable` drops a tab whose feature is off (`clock`, `ewallets`, `invoice`). Kasama's `GET api/v1/me` carries
the same `features.off`.

A device route of a feature that's off, and a push with a change of one of its tables, answer 403 in the shop's
language (a push also says the entry, as linked mode's 423 does; nothing of the batch is applied):

```json
{"ok": false, "error": "feature_off", "message": "Time clock: not in this shop's POS v3. If the shop needs it, ask the owner to tell Radiance.", "feature": "time_clock"}
{"ok": false, "error": "feature_off", "message": "Gift cards: not in this shop's POS v3. If the shop needs it, ask the owner to tell Radiance.", "feature": "giftcards", "seq": 42}
```

The app hides what the web hides from `features.off`, and reads the shop's own switches (`rpos_time_clock`,
`rpos_ewallets`, `invoice_enable`, `work_order_enable` in `app_config`) as off while their feature is off.

## Tests

`tests/FeaturesTest.php` (the file, the maps, the grants, the menus, Settings, Help and the tutorials, the words) and
`tests/FeaturesHttpTest.php` (a shop served by `php -S`: each feature off on the web and on a paired device, the other
shop unchanged, a bad file, the core ids, and the shop's own switches back when it's on again).
