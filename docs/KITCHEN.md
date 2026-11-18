# Tables and kitchen: design (#392)

Status: **design for the owner's review. No code yet.** Owner, 2026-11-18: "i update ang format / structure / design
ng table tab", then "kitchen integration." The defaults below are the ones the issue lists (the end-to-end rule). The
owner may change any of them at review. Things not checked yet are marked **to confirm**.

## 0. Summary

1. The Configuration > Table (Mesa) tab becomes a real floor setup: **areas**, **tables** with seats and a shape, an
   order, and a grid preview.
2. The Register can **open a table**. A table's order is a **held sale** tied to `sales.dinner_table_id`. Items are
   added over time. Tables can be moved and merged. The bill is closed at the Register as a normal sale.
3. **Send to kitchen** sends the new lines to **stations** (Kitchen, Bar, ...), chosen from the item's category.
4. A **Kitchen screen** (browser or tablet) shows New / Preparing / Ready live over Radiance Flow WebSocket. A
   **kitchen ticket** prints on the station's ESC/POS printer with the #383 encoder.
5. `tables` and `kitchen` are **features per shop** (#326). A shop with tables off sees no change at all.
6. A kitchen ticket is **not a receipt**. It has no receipt number, no tax and no payment. It says so.

## 1. What exists today (read from the code)

| Thing | Where | State |
|---|---|---|
| Tables | `dinner_tables` (migrations/0001): `dinner_table_id`, `name`, `status`, `deleted` | name only; `status` is never used |
| Table setting | `dinner_table_enable` in app_config; `modules/config/views/table.php`, `table_rows.php`; `Config\Store::save_tables`; `Rules::tables` | a plain list of names (max 30 characters) and a switch |
| Sale to table | `sales.dinner_table_id` (FK, indexed) | always written `null` by `core/Pos/SaveRows.php` |
| Held sales | `sale_status` COMPLETED 0, SUSPENDED 1, CANCELED 2; `Sales::suspend`, `unsuspend`, `suspended`; #218: a plain hold is its cashier's, quotes and work orders are shared (`own_holds_only`, `may_resume`, `SHARED_HOLDS`) | the held list shows a table column when tables are on |
| Categories | `items.category` (text) | free text, no table of its own |
| Printing | `docs/PRINTERS.md`; `ts/rpos-escpos.ts` `encode(blocks, options)`; senders in `ts/rpos-printer.ts`; the printer choice is **this device's own** (`localStorage`) | receipts, void slip, readings, slips |
| Live | `core/Events`, `core/LivePublish` (publish on write to topic `pos.live`), `modules/live`, `ts/rpos-live.ts`; `LIVE_TRANSPORT=ws` is on at every shop | events are per person; a screen subscribes with a ticket from `live/ticket` |
| Features | `core/Features.php` (`MAY_BE_OFF`, `MODULES`, `PERMISSIONS`, `ROUTES`, `TABS`, `TABLES`); the admin writes `run/features/<slug>.json` | ten switchable features |
| Menu | `Grants::MENU_MAP` | maps a module to `home`, `office` or `both` |
| Webhooks | branch `shop-webhooks-phase1` (PR #385): an "Order" action makes a held sale from an online order | not on main yet |
| Staging | `tools/staging-sanitize.php` blanks free-text notes | needs the new notes |

"Print later": I found no feature of that name in the repo. **To confirm** what the owner means. In this design a
kitchen ticket that cannot print is **kept and shown as "not printed"**, and can be printed again (section 5.6).

## 2. The Table tab redesign

### 2.1 Structure

Two levels, both in one tab:

- **Area** (a section: "Main hall", "Terrace", "Bar"): name, order, active.
- **Table** (Mesa): name or number, area, **seats**, **shape** (round, square, long) for the grid, order inside the
  area, active.

Rules:

- Name up to 30 characters, as today (the column is varchar(30)). A name is unique in the shop.
- Seats: a whole number from 1 up. The upper limit is **to confirm**.
- A table with an open order **cannot be deleted**. It can be archived, as every list in POS v3 (archive by default).
- Old shops keep their table names. The migration puts every old table in one default area (section 6).

### 2.2 Screen layout

The tab keeps the Settings look (soft, rounded, a segmented pill for the two views). Order on screen:

1. **Switch row:** "Use tables" (`dinner_table_enable`), as today. Off = everything below is disabled, nothing deleted.
2. **Areas strip:** a chip for each area and a leading-icon **Add area** button.
3. **Two views of the same data**, a segmented pill: **List** and **Floor**.
   - **List:** a paginated table. Columns: Mesa, Area, Seats, Shape, Status (live), Order no. Row actions: Edit,
     Archive. Every table paginates (the shop's page-size setting). Search by name. An Archived tab. Selection and
     bulk actions (move to area, archive) follow the DataTable standard.
   - **Floor:** tiles on a grid, one block per area. A tile shows the name, the seats and a colour for the live
     status. In Settings it is a **preview and quick edit** (drag to reorder, tap to edit). It is **not** a drawn
     floor plan in v1: an ordered grid, no free positions.
4. **Add / edit a table:** a dialog on a laptop, a bottom sheet on a phone. It is short (name, area, seats, shape), so
   one step. **Add many** is a short step-by-step flow with Back and Next: "Make tables from number A, how many, in
   which area", then a review.
5. Every button has a leading icon. One Save button for the tab, as the other Settings tabs.

### 2.3 UI states

| State | What shows |
|---|---|
| Empty (tables on, none yet) | "No Mesa yet." with **Add area** and **Add many tables** buttons |
| Tables off | the switch and one line on what turning it on does; the rest disabled |
| Loading | skeleton rows and tiles |
| Slow | the skeleton stays and a line "Still loading." (the delay is **to confirm**, use the other screens' value) |
| No results | "No Mesa match your search." and **Clear search** (never "No Mesa yet" when a filter returned zero) |
| Error | a message with **Try again**; the form keeps what was typed |
| Offline | readable from the device copy; saving disabled with "Back online to save" (**to confirm** for the apps) |
| Permission | no Settings grant = the tab is not on the menu; a direct address answers 403 as every module |
| Expired session | the sign-in page, then back to the tab |
| Feature off by the admin | the shop's "not in this shop" page (#326) |

### 2.4 Words (English and Filipino)

Filipino uses the owner's terms: **Mesa** (table), **Kahera** (Register), **Branch**. "po" is never on buttons or
labels. Drafts, all **to confirm** in the Filipino pass (FILIPINO_BLUEPRINT, KWF vs POS v3): Area = "Bahagi" or
"Area"; Seats = "Upuan"; Send to kitchen = "Ipadala sa kusina"; Kitchen = "Kusina"; New / Preparing / Ready =
"Bago" / "Niluluto" / "Handa na"; Bump = "Tapos na". Language keys use `fil`.

## 3. Register with tables

### 3.1 Tables off: no change

With `tables` off (admin) or `dinner_table_enable` off (shop), the Register has no table button, no table column, no
extra step and no new grant. The code path is the same as today.

### 3.2 Opening a table

When tables are on, the Register's top bar gets a **Mesa** button (leading icon). It opens a picker (a bottom sheet
on a phone, a panel on a laptop) with the same **Floor** tiles and a list toggle. A tile shows the live status and,
for an occupied table, the server's name and the running total.

- Tap a **free** table: the Register starts a new order for it. The cart header shows "Mesa 5".
- Tap an **occupied** table: its held order is resumed into the cart (the same as Resume today).
- The cashier can still ring a plain sale with no table. Takeaway stays one tap.

### 3.3 The order is a held sale

An order is a `sales` row with `sale_status = SUSPENDED` and `dinner_table_id` set. A held sale has **no receipt
number and no tax figures** until it is completed at the Register (the BIR rule in the code; section 8). Rules:

- **One open order per table** (and per bill number after a split; section 6).
- Adding items over time = the cashier saves the hold again (`SaveRows::save` with the existing `sale_id`; it already
  re-saves a suspended sale). `SaveRows` writes `dinner_table_id` from the cart instead of `null`.
- A table order is **shared by the floor**, like quotes and work orders in #218: any cashier with the table grant may
  open it, add to it and close it, so a shift change or another waiter can serve it. The plain-hold rule (own holds
  only) stays for holds with no table. **Open question 1.**
- The order keeps `employee_id` = who opened it (the server of record). Each sent line keeps who added it (section 6).

### 3.4 Statuses

A table's status is **worked out from the order and the kitchen**, not typed by hand. `dinner_tables.status` becomes a
cache so the floor loads in one query.

| Status | Means | Set by |
|---|---|---|
| free | no open order | order closed or canceled |
| ordering | an open order, nothing sent yet, or lines added since the last send | opening, adding items |
| sent | at least one line sent to a station | Send to kitchen |
| served | every sent line is ready and the server marked it served | Kitchen bump, then Served |
| bill asked | someone tapped **Bill** | Register |

The issue lists free / ordering / served / bill asked. "sent" is added because the kitchen needs it; it is a display
value only (**to confirm** at review).

### 3.5 Move, merge, split, close

- **Move table:** change the order's `dinner_table_id` to a free table. Tickets already sent are **not reprinted**.
  A short "MOVED 5 -> 8" notice goes to the stations that have open tickets (on screen, and a short slip).
- **Merge tables:** two occupied tables become one order on the target table. Lines are joined and the source table
  becomes free. Both orders must be unpaid. Open tickets of the source table are re-labelled to the target.
- **Split the bill:** v1 splits **by line** into a second held sale on the same table (pick the lines, "Split to a new
  bill"). Split by seat or by equal share is later. **Open question 3.**
- **Close the bill:** the Register's normal checkout of the order. Payments, tax, receipt number and the official
  receipt come from the existing sale completion. When the last bill of a table completes, the table is free and the
  Kitchen screen drops its tickets.
- **Cancel an order:** a held sale is canceled at the Register (its own dialog today). With sent lines it needs the
  void permission (section 3.6) and sends VOID tickets (section 5.5).

### 3.6 Who may do what

| Action | Grant (new ones in bold) |
|---|---|
| Open, add to, send, move, merge, split, close a table's order | the Register's own (`sales`) plus **`tables_serve`** |
| Cancel an order with sent lines, or void a sent line | **`tables_void`** (or the existing `sales_delete`; **to confirm** which) |
| Edit areas and tables | the Settings grant (`config`), as every tab |
| See the Kitchen screen and bump | **`kitchen`** (a module grant) |
| Reprint a ticket, recall a bumped ticket | **`kitchen`** (a reprint is logged) |

When a shop turns tables on, `tables_serve` is given to whoever already holds `sales` (a one-time step, not a silent
change for anyone else). **To confirm** at build.

## 4. Kitchen: stations and routing

### 4.1 Stations

A **station** is a place that prepares items: Kitchen, Bar, Grill, Dessert. Settings > Kitchen (a new tab, shown only
when `kitchen` is on) holds:

- **Stations:** name, order, active, ticket copies (default 1).
- **Category routing:** a paginated table of the shop's categories (the distinct `items.category` values) with a
  station picker for each. A category with no station is **not sent anywhere** (a drink the cashier hands over, for
  example). Search, and a filter "unrouted".
- A **default station** for categories with no row. Off by default: unrouted = not sent. **To confirm.**
- A per-item override is out of v1 (the category is the routing key). Later if asked.

Categories are free text in `items.category`, so routing keys on the **category text** (NOCASE). A renamed category
shows as "unrouted" until mapped. The routing table lists the categories found in items, so this is visible.

### 4.2 Send to kitchen

A **Send to kitchen** button (leading icon) is in the table's cart. What is sent:

- **New lines since the last send** only. Each line is marked sent, with its send id.
- A quantity **increase** after a send is sent as a new "+" line. A **decrease** is a VOID/change (section 5.5). The
  whole order is never re-sent.
- The **table** (Mesa 5 and its area), the **server's** name, the order number (the held sale id, not a receipt
  number), the time, a **note** per line ("no onions") and a note for the order.
- Course and "rush" flags are **not in v1**.

One tap sends, with no confirm dialog. After a send the lines show a check mark and the time.

### 4.3 Online orders

The webhooks **Order** action (PR #385) already makes a held sale from an online order. The kitchen takes those too:

- Such an order has **no table**, a **channel** (`online`) and a reference (the order id). It shows on the Kitchen
  screen as "Online A-1001".
- Whether it is sent to the kitchen **automatically** or waits for a cashier to tap Send is a per-hook choice. The
  default is **waits** (a cashier sees it first). **Open question 4.**
- This needs the webhooks branch on main first. The task list shows it as a dependency (section 10).

## 5. Kitchen screen, ticket, offline

### 5.1 The Kitchen screen

- Address: `kitchen/<station>` (a module `kitchen`), one URL per station, plus `kitchen/all`.
- Works in any browser or tablet. Full screen, big touch targets, readable at a distance.
- **Sign-in or pairing**, two ways:
  1. a signed-in person with the `kitchen` grant (the normal way);
  2. a **kitchen device pairing**: a code made in Settings > Kitchen, typed once on the tablet, which then stays signed
     in as a limited "kitchen device" that can only open the Kitchen screen (the model of the time-clock PC and the
     web passes). **To confirm** against `core/WebPass` and `core/TimeClock` before building.
- **Columns:** New, Preparing, Ready. A card shows the table, the server, the time since sent (the **timer**; it turns
  amber, then red, at limits the shop sets; the defaults are **to confirm**) and the lines with their notes.
- **Actions:** **Start** (New to Preparing), **Bump** (to Ready), **Recall** (bring a bumped ticket back). A Ready card
  leaves after the server marks it served. Start, bump and recall are logged with who and when.
- **Sound is off by default** (the owner's rule: no surprise sounds). A shop may switch **New ticket sound** on in
  Settings > Kitchen, and the screen shows a clear mute toggle.
- **UI states:** empty ("No tickets. Waiting for orders."), loading, error with Try again, **offline** (a banner "Not
  live. Showing the last orders at 14:02", and the screen polls, section 5.3), slow, permission (no grant = the
  not-allowed page), expired session (sign-in, then back), feature off (the "not in this shop" page).
- **Pagination:** a column with many cards scrolls and shows a count. The ticket **history** (bumped today) is a
  paginated table.

### 5.2 Ticket lifecycle

```
sent -> new -> preparing -> ready -> served
                      \-> a VOID ticket (section 5.5)
```

Each step is a row change plus a Flow event (section 7). The Register sees `ready` and the server marks the table served.

### 5.3 Live

See section 7. If the WebSocket is down the Kitchen screen polls `kitchen/tickets?after=<id>` (the interval is
**to confirm**; the page already falls back to polling in `ts/rpos-live.ts`), and the Register shows the last known status.

### 5.4 The kitchen ticket (ESC/POS)

Printed with the #383 `encode(blocks, options)` and the same senders (WebUSB, Web Bluetooth LE, Web Serial). The
**byte contract does not change**: a kitchen ticket is made only of the existing block kinds (`L` lines, `R` rows).
So the Rust port (radiance-pos-apps#36) stays byte for byte.

**Which printer:** the printer choice is **this device's own** (never saved in the shop). So a kitchen ticket prints
on the **printer set on the device that runs that station's Kitchen screen** (the kitchen tablet or PC). The Register
prints it itself only when the Register device **is** that device (a small shop with one printer). Settings > Kitchen >
"Print tickets on this device for: [stations]" sets this for the device (kept on the device, like the printer choice).
A station with no printing device shows on screen only.

Layout (58 mm = 32 characters, 80 mm = 48 characters; bold and double size as the encoder allows):

```
================================
        KITCHEN ORDER           (double, centred)
   NOT AN OFFICIAL RECEIPT      (bold, centred)
================================
Mesa 5 - Main hall              (double)
Server: Ana        14:02
Order #1234    Station: Kitchen
--------------------------------
2 x Chicken adobo
    - no onions                 (note, indented)
1 x Pancit
--------------------------------
Sent 14:02  (new items)
```

Rules:

- The words **NOT AN OFFICIAL RECEIPT** are on every kitchen ticket, in English (not translated). No receipt or
  invoice number, no price, no tax, no payment.
- Item names only. A character outside CP437 prints as "?" (the encoder's rule). Filipino names with n-tilde are fine
  (CP437 has it). **To confirm** with a real ticket.
- Long names wrap by the encoder's rule.
- A **VOID** ticket has "VOID" and "NOT AN OFFICIAL RECEIPT" on top and the removed lines under "CANCEL".
- A reprint is marked "REPRINT" in the header and logged.
- A **Test ticket** button per station in Settings > Kitchen (as Test print does for receipts).
- New vectors in `tests/escpos` for a normal ticket, a VOID ticket and a REPRINT, at 58 and 80 mm. The apps use them too.

### 5.5 Void or change after send

- **Remove a sent line, or lower its quantity:** needs `tables_void`. The Register asks for a short **reason** (a
  short list like the void reasons in migrations/0014; reusing that list or a kitchen list is **to confirm**). The
  server writes a **void entry** and sends a **VOID ticket**. The Kitchen card shows the line struck through. The
  kitchen decides whether it was already made; the void is only the message.
- **Change the note of a sent line:** sent as a "CHANGE" line to the station.
- **Cancel the whole order after a send:** VOID tickets to every station that had lines.
- A void never changes money by itself. Money changes only when the sale completes or is canceled.
- Void entries are kept, never deleted: who, when, reason.

### 5.6 Offline and no double tickets

Every send has an **idempotent send id** (a ULID made on the device when the cashier taps Send). The server keeps
`send_id` unique. A repeat of the same send id (a retry after a lost reply) returns the first result and **makes no
second ticket**.

- **Register online, printer offline:** the ticket exists as "not printed". The Kitchen screen shows a "Not printed" tag
  and a **Print again** button. Nothing prints twice on its own.
- **Register offline (web):** saving a held sale needs the server today, so in v1 web, **Send** is disabled offline with
  "Back online to send" and the lines stay in the cart. **To confirm** against the offline rules of #183.
- **Register offline (apps):** the send is stored in the device queue with its send id and goes up on sync. Resend uses
  the same send id until the server confirms.
- **Order of events:** by `ticket_id`. The screen drops a repeated id.
- **Two printing devices for one station** would print twice. Rule: **one printing device per station**. Settings >
  Kitchen warns if two claim it. **To confirm** how the claim is stored, since the printer choice is per device and
  never in the shop.

## 6. Data model

All new and additive. Migration numbers are **next free, claimed in the fleet ledger** before work starts. Do not
guess a number: the numbering has gaps that may be other sessions' claims. Each migration has a test on an old shop
file (the `HooksMigrationTest` pattern).

**M1: areas and table fields**

- `rpos_table_areas`: `area_id`, `name`, `sort`, `deleted`.
- `dinner_tables` gains `area_id`, `seats`, `shape`, `sort`. Existing columns stay (the apps' schema map and the sync
  export know them: `core/schema_map.php`, `modules/radiance_sync/Sync_export.php`).
- `status` keeps its column and becomes the cached live status (section 3.4).
- A default area is made for every existing table.

**M2: table orders**

- `rpos_table_orders`: `sale_id`, `dinner_table_id`, `bill_no` (1, then 2 after a split), `opened_by`, `opened_at`,
  `channel` (`table`, `online`), `reference`, `state` (open, bill_asked, closed, canceled).
- Unique: one open order per `(dinner_table_id, bill_no)`.
- `sales.dinner_table_id` is **also** written (it exists, is indexed, and the held list reads it). `SaveRows` writes
  both in one transaction. The alternative is only `sales.dinner_table_id` plus a unique partial index. **To confirm** at
  build. This doc prefers the extra table, because bill number, channel and state do not belong in `sales`.

**M3: kitchen**

- `rpos_kitchen_stations`: `station_id`, `name`, `sort`, `copies`, `deleted`.
- `rpos_kitchen_routes`: `category` (NOCASE, unique), `station_id`.
- `rpos_kitchen_sends`: `send_id` (unique), `sale_id`, `dinner_table_id`, `sent_by`, `sent_at`, `note`.
- `rpos_kitchen_tickets`: `ticket_id`, `send_id`, `station_id`, `kind` (new, void, change, moved), `state`, `printed_at`,
  `bumped_by`, `bumped_at`, `recalled_at`, `reprints`.
- `rpos_kitchen_lines`: `ticket_id`, `sale_id`, `line`, `item_id`, `name` (as sent, so a later rename changes nothing),
  `qty`, `note`, `added_by`.
- `rpos_kitchen_voids`: `ticket_id`, `line`, `reason`, `by`, `at`. Never deleted.

**Sync to devices?** Tables, areas, stations and routes are **shop settings** and go to devices like other settings:
the sync export and `sync/pull` already carry `dinner_tables`; they gain the new fields, and `settings.editable` gains
the `kitchen` tab as `ewallets` does. Orders, sends and tickets are **live shop state** and are **not** copied into a
device's local database in v1. The apps send a Send through the sync **push** as an operation with its send id, and
read the Kitchen screen from the server. Whether an app holds its own copy of open orders offline is **to confirm**
with the apps' notes (radiance-pos-apps `docs/SYNC.md`, `DESIGN.md`). `Features::TABLES` lists the tables each feature
owns, so a push to a table of a feature that is off answers 403 `feature_off`. The new tables go there.

**Staging:** `tools/staging-sanitize.php` blanks the free-text kitchen fields: `rpos_kitchen_sends.note`,
`rpos_kitchen_lines.note`, `rpos_kitchen_voids.reason`, and an online order's `rpos_table_orders.reference`. The step is
skipped when a table is missing (the file's rule). `tests/StagingSanitizeTest.php` gets a case. Table, area and station
names are business names and stay.

## 7. Live: Flow events

Publish on write already sends a shop's `rpos_events` rows to Flow (topic `pos.live`, `core/LivePublish`). The kitchen
adds event types through `core/Events::emit`, so it uses the same path, the same per-shop channel and the same
offsets, with no new transport. A screen subscribes with the existing live ticket (`live/ticket`) and `ts/rpos-live.ts`.

Event types. The names are a **draft**, to confirm against `tests/LiveTypesTest`, which pins the types a stream sends.
A payload carries ids and the small fields a card needs, never prices.

| Event | When | Payload |
|---|---|---|
| `kitchen.ticket` | a send makes a ticket | `ticket_id`, `station_id`, `kind`, `table` (id, name, area), `server`, `sent_at`, `lines` (`name`, `qty`, `note`) |
| `kitchen.state` | start, bump, recall, serve | `ticket_id`, `state`, `by`, `at` |
| `kitchen.void` | a VOID or CHANGE | `ticket_id`, `lines`, `reason` |
| `table.status` | a table's status changes | `table_id`, `status`, `sale_id` |
| `table.moved` | move or merge | `from`, `to`, `sale_id` |

- **Per-shop channel:** one shop is one Flow topic space (its slug), as today. A Kitchen screen filters by `station_id`
  on the client. The server checks the `kitchen` grant when it gives out the live ticket. A pairing device should get a
  ticket for kitchen events only; **to confirm** that Flow's ticket can carry that limit.
- Events carry an offset (`rpos_events.event_id`), so a reconnect resumes with no loss and no repeat (Flow drops an
  offset at or below the last).
- **Fallback when WS is down:** the screen shows the "Not live" banner and polls `kitchen/tickets?after=<ticket_id>`, a
  cheap read on the shop's file. A shop on SSE uses the same path. `live-forward` stays the safety net. The tickets are
  in the database, so a lost event is never a lost order.
- Events are per person today (`core/Events`). Kitchen events are **per shop**: **to confirm** how `Events::emit`
  addresses "everyone with the kitchen grant", and whether `tools/live-prune.php` keeps them long enough.

## 8. BIR and printing rules

- A kitchen ticket is **not a receipt and not an invoice**. No receipt or invoice number, no tax, no VAT, no payment,
  no price. It says "NOT AN OFFICIAL RECEIPT". It never uses the receipt numbering, `invoice_number` or the BIR machine
  counter. It is not a sale and is not on an X or Z reading.
- A held table order has none of those either until it is completed at the Register. Completing it is the existing code
  path, and that is where the receipt number, tax and BIR figures come from.
- Money and reports are unchanged. Profit never deducts tax. No client ever gets a BIR penalty.
- A pre-payment "bill" print is **not in v1**. If asked later, it needs the same "NOT AN OFFICIAL RECEIPT" words and a
  check by whoever handles the shop's BIR papers (**to confirm**).
- No other product is named anywhere in the screens, tickets or words (`BrandNameTest`).

## 9. Features, grants, menu

- **Features:** add `tables` and `kitchen` to `Features::MAY_BE_OFF`. The admin switches them per shop (the admin's
  features page is radianceph#74). The doc recommends `kitchen` does **not** need `tables` (a food counter has no
  tables): with tables off, the kitchen takes counter orders and online orders only. **To confirm.**
- `Features::MODULES`: `kitchen` => `['kitchen']`. `PERMISSIONS`: `tables_serve`, `tables_void` => `tables`. `ROUTES`:
  the `kitchen` module and the table methods of `sales`. `TABS`: the Table tab => `tables`, a Kitchen tab => `kitchen`.
  `TABLES`: the new tables by feature. `HELP` and `TUTORIALS`: a page for each.
- **What an admin-off hides** (the #326 rule: nothing deleted, grants kept): the Mesa button, the Table and Kitchen
  tabs, the Kitchen screen and its addresses (403 "not in this shop"), and the device routes (403 `feature_off`).
  `docs/FEATURES-PER-SHOP.md` gets a row for each.
- **New grants:** `tables_serve`, `tables_void`, and a module `kitchen` (its own grant, as `giftcards` is).
- **Menu placement (`Grants::MENU_MAP`):** `'kitchen' => 'home'`. The Kitchen is an operational screen, so it goes on
  **Home**, not Office, and a kitchen-only person (grant `kitchen` only) lands on it. Settings > Kitchen is a tab inside
  Configuration (Office), full width, not a module. Tables need no menu entry: the Mesa button lives in the Register.
- **Defaults:** both features are **on for no existing shop** until the admin or the owner turns them on, so shops that
  do not use them see no change. A new shop starts with both off (**to confirm**).

## 10. Tasks

Each row is one worker's size. Web (POS v3) first, then the apps. Every row ends with a **proof on the demo line** (a
seeded demo shop, screenshots at laptop, tablet and phone sizes; the owner-ui-gate review for UI rows before "done").
Nothing goes to the paying shops without a dialog. Each task is a GitHub issue closed by its commit. No time estimates
are given: none were measured.

| # | Task | Acceptance tests | Depends on |
|---|---|---|---|
| T1 | Claim migration numbers in the fleet ledger. M1 (areas, table fields) with the default area | migration test on an old file: tables kept, default area, safe to run twice; sync export carries the new fields | none |
| T2 | Table tab list view: areas, seats, shape, paginated, search, archive, all UI states, EN and FIL keys | Config tests (area and table rules, duplicate name, 30 characters); a screenshot per state | T1 |
| T3 | Table tab Floor view, drag order, Add many (step by step) | order saved; Add many from A for N; no cut-off on a phone | T2 |
| T4 | Features `tables` and `kitchen` in `core/Features.php`, docs rows, grants `tables_serve` and `tables_void`, `MENU_MAP` | feature tests: off = 403, grant not held, menu hidden, `features.off` in pull | none |
| T5 | M2 table orders; `SaveRows` writes `dinner_table_id`; open, resume; one open order per table | save twice keeps one order; a second open is refused; with tables off every existing test passes unchanged | T1, T4 |
| T6 | Register Mesa picker (floor and list), table in the cart header, status cache, `table.status` event | one HTTP test per status; screenshots; a non-table shop's screenshot is identical | T5 |
| T7 | Move and merge tables | move to a free table only; merge joins lines and frees the source; tickets re-labelled; activity log row | T5 |
| T8 | Split the bill by line; close the bill (completion frees the table) | the parts add up to the whole; receipt number only at completion; BIR figures unchanged | T5 |
| T9 | M3 kitchen tables; Settings > Kitchen (stations, category routing, default station) | routing test; unrouted categories visible; paginated | T1, T4 |
| T10 | Send to kitchen: new lines since last send, notes, idempotent send id, VOID and CHANGE | the same send id twice = one ticket; a decrease makes a VOID; a reason is required; voids are kept | T5, T9 |
| T11 | Kitchen screen: columns, start, bump, recall, timers, sound off by default, paginated history, all UI states | transitions logged; sound off on a fresh shop; screenshots at tablet size | T10 |
| T12 | Flow events, the screen's subscription, fallback polling, per-shop channel | LiveTypesTest pins the types; a down WS still shows tickets by polling; no repeat after reconnect | T10, T11 |
| T13 | Kitchen ticket blocks, "NOT AN OFFICIAL RECEIPT", VOID and REPRINT, vectors at 58 and 80 mm, print on the station device, Test ticket | `npm run test:escpos` with the new vectors; a test that no ticket has a receipt number, tax or price | T10 |
| T14 | Kitchen device pairing (a code, kitchen-only sign-in) | a paired device opens only the Kitchen screen; a revoked one is refused | T11 |
| T15 | Webhooks Order into the kitchen (after PR #385 is on main): online channel, optional auto-send | an online order shows as "Online A-1001"; the wait or auto setting is honoured | T10, PR #385 |
| T16 | Staging sanitizer for kitchen notes and references | StagingSanitizeTest: notes blank, safe twice, missing table skipped | T9 |
| T17 | Demo seed (areas, tables, Kitchen and Bar routing in `tools/seed-demo.php`) and the end-to-end proof on demo: open, send, bump, move, merge, close | a scripted run and screenshots at the three sizes | T1 to T16 |
| T18 | Apps (radiance-pos-apps): schema map and sync for tables, areas, stations, routes; Mesa picker; Send with the device queue; Rust `encode` unchanged | the apps' vectors; an offline send goes up once; Windows first, then Android | T17 |
| T19 | Apps: Kitchen screen on Windows and Android, or the browser in kiosk mode (**to confirm**) | same as T11 on the device | T18 |

## 11. Open questions for the owner

At most four. Each is a choice with the recommended option first.

1. **Who may open a table's order?**
   (a) **Any cashier with the table grant, so another waiter or a shift change can take it (recommended).**
   (b) Only the cashier who opened it, like a plain hold today (#218).
2. **Where do kitchen tickets print?**
   (a) **On the kitchen tablet or PC's own printer for that station; the Register only when it is the same device
   (recommended, because the printer choice is per device).**
   (b) On the Register's printer for every station.
   (c) Screen only in v1, no printed ticket.
3. **Bill splitting in v1?**
   (a) **By line only: pick the lines for each bill (recommended).**
   (b) By line and by equal share.
   (c) Not in v1: one bill per table.
4. **Online orders in the kitchen (after the webhooks work is on main):**
   (a) **They wait on the Register for a cashier to tap Send (recommended).**
   (b) They go to the kitchen the moment they arrive.

Also marked **to confirm** in the text, not owner questions: what "Print later" means, the Filipino terms, the timer
colours and limits.
