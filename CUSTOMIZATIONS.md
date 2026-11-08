# Shop rules register

Every shop rule radiance-pos keeps, with an id: what it does, the data it touches, how to verify it, where it lives in
radiance-pos and its status. Compiled 2026-10-21 by reading code and history only; no page was rendered, no database was
opened.

## How to read it

- **radiance-pos:** paths in "radiance-pos target" are relative to the repository. A target that does not exist yet is a
  proposal.
- **Shop analysis:** `<snapshot folder>/20261021/analysis/hand-customised-diff.md` (8 hand-copied client folders) is
  folded in. It is cited as "hand-customised §n".
- **DB impact** names the MySQL table, column, `app_config` key or permission. radiance-pos keeps each shop in its own
  SQLite file (DECISIONS.md, 2026-10-21), so every item listed here must survive that copy.

### IDs and status

- IDs are `C-001`, `C-002` and so on. They never change meaning. A dropped item keeps its ID with status `dropped-by-owner`.
- Status values:
  - `pending`: not in radiance-pos yet.
  - `ported`: in radiance-pos and checked.
  - `dropped-by-owner`: the owner said not to port it. Record the owner's words in DECISIONS.md.
  - `not-needed`: no longer applies. Record why in DECISIONS.md.
- Where a row looks not needed, the target column says "likely not-needed". Only the owner can decide that.
- **Money and report rows:** any row that changes a money figure or a report figure needs the owner's decision before it is
  ported (keep as is, or fix). Those rows point to the open questions at the end (Q1, Q2, ...). Record the answers in
  DECISIONS.md.
- **Rows marked "bug"** describe behaviour that was wrong. Fix it in the port. Do not copy it.

### No shop rule (standard logic)

Sale saving, tax, barcode tokens, receiving reports, cash-ups, expenses, gift cards, item kits (apart from C-076),
messages (SMS) and the taxes screens carry no shop rule (hand-customised §4).

---

## 1. Cashier & sales

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-001 | Locale gets a "Cash / GCash" payment order. With it, the register offers only Cash and GCash. | app_config `payment_options_order`='cashgcash'; `sales_payments.payment_type` stores the text "GCash" | Settings → Locale → Payment options order = Cash / GCash. The register's payment list shows only Cash and GCash. | `modules/sales` | ported |
| C-002 | "Due" and "Check" are no longer offered at the register, whatever the order setting. Money: see Q1. | none. Old `sales_payments` rows with Due/Check stay. Receivings still offers Check and Due. | Try every payment order: none lists Due or Check. | `modules/sales` | ported |
| C-003 | The register totals read TOTAL AMOUNT, Payments Received and CHANGE AMOUNT (large, red). (Not Total, Payments Total and Amount Due.) | none | Open the register in English and in Taglish (SUMATOTAL). | `modules/sales` | ported |
| C-004 | The red figure stays 0.00 until the customer has paid more than the total, and the tender box starts at 0.00. Hand-customised §4.5 says this is on purpose: employees must type the amount received. "Payments cover the total" still uses the real amount. Money: see Q2. | none | Ring ₱100: CHANGE AMOUNT 0.00, tender box 0.00. Pay ₱150 cash: the figure reads -₱50.00. Complete appears once ₱100 is paid. Repeat with cash rounding on. | `modules/sales` | ported |
| C-005 | The cart's "Item #" column shows the internal item id, not the item number or barcode. A temporary item's editable number box is pre-filled with its id. (Not `item_number`.) See Q3. | none | Add an item that has a barcode. The column shows its id. | `modules/sales` | ported |
| C-006 | The customer panel puts the customer's discount code before the discount line ("SC Customer discount 20%"). | `customers.discount_code` | Pick an SC customer in the register. | `modules/sales` | ported |
| C-007 | Item search suggestions show a unit-price column as money. The 3.5.1 script makes the second column the unit price. | app_config `suggestions_first_column`='name', `suggestions_second_column`='unit_price' | Type part of an item name in the register. The suggestion shows the name, then the price formatted like ₱6.00. | `modules/sales` | ported |

## 2. Receipts

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-008 | The Radiance default receipt layout (2023):<br>• "Cashier: <name>" and "POS <id>" at the top<br>• each item name on its own row, then price, qty and amount (headers Item / Price / Qty / Amount)<br>• no item attributes<br>• "TOTAL: <n> Items", where n is the number of cart lines, not units<br>• each payment as "<type> Payment" with a minus amount<br>• always "CHANGE", never "Amount Due"<br>• no second subtotal row<br>• the sale id is not printed under the barcode | app_config `receipt_template`='receipt_default' | Print a sale of 2 lines, one discounted. Compare it with a print from before the move. | `modules/sales` receipt_default / receipt_short | ported |
| C-009 | A percent-discounted line prints "<SC or PWD> Discount" (the customer's code) instead of "<n>% Discount included". The percentage is not printed. Since 2026-10-20 (#17) the receipt shown right after Complete also has the code. | `customers.discount_code` | Sell to an SC customer. The line shows "SC Discount" both after Complete and on a reprint. | `modules/sales` | ported |
| C-010 | **Bug.** Right after Complete the receipt number is "POS 123". A reprint sets "#123", which prints as "POS #123". The reprint's barcode encodes "#123", and the register's receipt lookup needs "POS n". See Q4. | none | Reprint a sale, then scan its barcode in return mode. The sale is not found. | `modules/sales` (always "POS 123", Q4) | ported |
| C-011 | BIR receipt template:<br>• header: VAT Reg. TIN, MIN, SN<br>• VAT Sales, Non-VAT, Zero-Rated, Total Sales, Total VAT (12%), Total Amount, Total Discount and VAT Exemption, worked out in the view at a fixed 12% of the pre-discount subtotal; VAT Exemption is always 0<br>• "SALES #<id>", which prints "#POS 123"<br>• "THIS IS YOUR OFFICIAL RECEIPT"<br>• blanks for customer, address, TIN, SC ID and signature<br>• a POS provider block: name, address, TIN, BIR accreditation, issued/until, PTU no.<br>• "valid for five (5) years" | app_config `receipt_template`='receipt_bir', plus the keys in C-012 | Set the template to BIR and print a sale with a 10% discount. Check each VAT line with a calculator. See Q5. | `modules/sales` receipt_bir (VAT from the sale's tax rows, Q5) | ported |
| C-012 | BIR fields on the Tax settings tab. They save, but their labels are missing from the language files: the log shows "config_provider_tin (TBD)". | app_config `provider_name`, `provider_address`, `provider_tin`, `provider_accreditation`, `provider_issue_date`, `provider_expire_date`, `provider_ptu_no`, `business_tin`, `business_min`, `business_sn` | Settings → Tax: fill each field, then print a BIR receipt. | `modules/config` (tax tab, labels in config_lang) | ported |
| C-013 | Two tablet receipt templates, "Tablet (Short) - Lenovo M9" and "Tablet (Long)". Each tax group prints "VATable sales: <pre-discount subtotal − tax>". | app_config `receipt_template`='receipt_tablet_short' or 'receipt_tablet_long' | Choose each template and print a taxed sale. | `modules/sales` receipt_tablet_short / _long | ported |
| C-014 | Receivings receipt: the line price is the SRP (retail). Lines with quantity 0 or less are not printed, so a return, or the source side of a requisition, prints no lines. The total still counts them. See Q6. | none | Do a receivings Return of 2 units. The receipt has no item lines but has a total. | `modules/receivings` | ported |

## 3. Receivings

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-015 | Each line has Cost (label "Wholesale") and SRP ("Retail") instead of one Price plus a Discount. Both start at the item's current cost and retail price. Line totals and the receiving total are SRP × qty × pack. Money: see Q7. | `receivings_items.item_cost_price` = typed cost, `item_unit_price` = typed SRP | Receive 2 × pack 10 of an item with cost 5 and SRP 7. Total ₱140. Check the `receivings_items` row. | `modules/receivings` + core/Pos Receiving | ported |
| C-016 | Saving a receiving overwrites the item's cost price and retail price with the typed values when either differs. There is no weighted average: the "calculate average price" setting is still shown but is ignored. Money: see Q7. | `items.cost_price`, `items.unit_price`; app_config `receiving_calculate_average_price` (ignored) | Receive with SRP changed from 7 to 8. The item's retail price becomes 8. | core/Pos Receiving (no average cost) | ported |
| C-017 | Permission `receivings_change_price` decides what the Cost and SRP columns do:<br>• with this grant, plus Items, and not in requisition mode: the boxes can be edited<br>• with this grant but without Items, or in requisition mode: the prices show read-only<br>• without this grant: the columns are hidden and the current prices are posted as hidden fields<br>**Security:** the server never checks the grant (C-111). | `permissions` ('receivings_change_price','receivings',NULL); `grants` with menu_group '--' | Sign in without the grant: no Cost or SRP columns. A hand-made POST with cost/srp still changes the prices. | `modules/receivings` (server-side grant check) | ported |
| C-018 | There is no line discount on receivings. The Discount column is gone and every line is saved with discount 0. `default_receivings_discount` still lowers the cart total shown before saving. Money: see Q7. | `receivings_items.discount` = 0; app_config `default_receivings_discount`, `default_receivings_discount_type` | Set a 10% default receivings discount. The cart total is 10% below the saved receiving. | `modules/receivings` | ported |
| C-019 | Six group A shops (buntys-makati, elkasa, jcl, main, rpm-trece, urbancure-lipa) run older code, `8fdd8b5`:<br>• each line has one Price (starts at the retail price) and a ₱/% Discount, and the discount is saved<br>• cost becomes a weighted average when `receiving_calculate_average_price`=1<br>• the retail price never changes<br>• "Item #" shows the barcode<br>See Q8. | `receivings_items.discount` holds real values; app_config `receiving_calculate_average_price` | Run the read-only checks in hand-customised §5.5, e.g. `SELECT COUNT(*) FROM receivings_items WHERE discount <> 0`. | `modules/receivings` | ported |
| C-020 | The ship-pack choice (x1, or x the item's receiving quantity) multiplies the stock received. **Bug (display):** the on-screen line total uses `intval()`, so fractional quantities show wrong. The saved values are right. | `receivings_items.receiving_quantity` | Receive 1.5 × pack 10. The screen shows 10 × SRP; the saved stock rises by 15. | `modules/receivings` | ported |
| C-021 | An expiry date per line. The date box appears only for items marked "has serial number". It is read in the shop's date format and saved as a date. Nothing else reads it: no report, no alert. See Q9. | `receivings_items.expiration` DATE NULL. Every receiving fails if the column is missing (hand-customised §7 risk 1). | Receive a serialized item with an expiry date. Its `receivings_items` row holds the date. | `modules/receivings` | ported |
| C-022 | **Bug** since `7936662`: two functions call `add_item()` with every argument after the serial number shifted by one place:<br>• the receivings reprint (`receivings/receipt/<id>`), which is also the link in "RECV n" notices<br>• "return a whole receiving" (RECV n)<br>Effects:<br>• the pack becomes the receiving id and the expiry gets the pack, so the receipt shows "x <receiving id>" and a total many times too big<br>• lines for deleted items are dropped<br>• since `20b6dbf`, the reprint also uses the item's current cost and SRP, not the saved ones | none (display and cart only) | Open `receivings/receipt/57` for a pack-1 line. It shows "x 57". | `modules/receivings` | ported |
| C-023 | Requisition (move stock between locations) is the standard flow. Cost and SRP can never be edited in this mode, and its receipt prints only the destination line (C-014). | none | Move 5 units from location A to B, then check both stock counts and the receipt. | `modules/receivings` | ported |

## 4. Items & inventory

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-024 | The items list gains a Profit column (retail − cost, sortable) and loses the Company/Supplier column and the attribute columns. | none | The items list shows Profit and sorts by it. | `modules/items` (Items_list: Tubo column, sortable) | ported |
| C-025 | Changing an item's retail price in the item form posts an "ITEM <NAME> SRP UPDATE" notice (old → new price) to every employee with stock-location access. The notice is written before the item save runs. | `notices`, `notice_persons` | Change an item's price. Each cashier's Notice board shows it. | `modules/items` (Item_store: SRP notice in the save transaction) | ported |
| C-026 | Stock changes from the item form and from the Inventory (count) dialog post "ITEM <NAME> INVENTORY UPDATE" (current, change, new total, comment) to that location's employees. | `notices`, `notice_persons` | Add 5 units through Inventory. The notice reads 10, then +5, then 15. | `modules/items` (Item_store: inventory notice, form and count dialog) | ported |
| C-027 | The 2024 reformat turned SQL OR into double-pipe OR inside query strings. This matters for SQLite, where a double pipe joins strings: ported verbatim, these queries silently change meaning. | none | grep the port's SQL for a double pipe. | `modules/attributes` (OR, not ||) | ported |

## 5. Customers

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-028 | SC/PWD discount code on the customer form: "(PWD) - Person with Disabilities" or "(SC) - Senior Citizen".<br>• choosing one sets the discount to 20.00; choosing blank sets 0.00<br>• the discount box is read-only, so no other discount can be typed<br>• the discount type (percent or fixed) can still be changed<br>See Q10. | `customers.discount_code` varchar(10) | Edit a customer and choose SC: the discount reads 20.00 and is locked. Save and reopen. | `modules/customers` (Customer_rules; percent per Q10) | ported |
| C-029 | The customer CSV import has no discount-code column. The template `import_customers.csv` now ships with the core, and System Info checks its permissions (`d909607`). | none | Import a CSV row. Its `discount_code` stays empty. | `modules/customers` | ported |
| C-030 | `Person::get_search_suggestions` holds code that Radiance uncommented. It filters on `people.deleted`, a column the people table does not have. Only the base `persons/suggest` route calls it. | none | none | likely not-needed (dead code) | pending |

## 6. Employees & permissions

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-031 | Only person 1 (the super user) can open or save person 1. Anyone else gets "You do not have permission to view this employee." (plain text) or a JSON refusal. | none | Sign in as admin and open person 1 in Employees. | `modules/employees` (person 1 only: super, `core/Support`, #124) | ported |
| C-032 | Person 1 cannot be deleted, singly or in bulk. The constant `SUPER_USER_ID`=1 exists, but the code uses a literal 1. | none | Bulk-delete a selection that includes person 1. It is refused. | `modules/employees` | ported |
| C-033 | Only person 1 can save stock locations (add, rename, delete). Anyone else gets "Configuration save failed". | `stock_locations` | As admin, add a location in Settings → Stock. It is refused. | `modules/config` (Store::save_locations, person 1 only) | ported |
| C-034 | Only person 1 sees the application status and login notice fields (C-051). The fields are hidden for everyone else, which causes bug C-052. | app_config `application_status`, `application_notice` | Open Settings → General as person 1, then as admin. | `modules/config` (Rules::general, person 1 only) | ported |
| C-035 | Modules and permissions Radiance added:<br>• module `notices` (sort 99, Office menu)<br>• permissions `notices`, `receivings_change_price` and `reports_dashboards`<br>• `reports_remittances` has a language label but no permission row<br>The seed scripts grant these to persons 1 and 2. A group B shop may lack the 3.4.3 rows (hand-customised §5.2). | rows in `modules`, `permissions`, `grants` | Run `SELECT * FROM permissions WHERE permission_id IN ('notices','receivings_change_price','reports_dashboards')` on each shop. | `core/Grants.php` + the data copy | pending |
| C-036 | How notices pick who is "at" a location:<br>• someone with a sales or items stock permission for that location<br>• for "all locations" (-1), anyone with such a permission for any location<br>• staff with no stock permission get no location notices | `grants`, `permissions.location_id`, `stock_locations` | Create a location notice and list its `notice_persons` rows. | `modules/notices` recipients | ported |
| C-037 | New installs get user "super" (person 1) and "admin" (person 2, "Company Admin") with every grant, Taxes in the Office menu, and Home in both menus. | `employees`, `people`, `grants` | Install from `database/master.sql`. | `tools/new-shop.php`: `deploy/new-shop-seed.sql` is the starting install (master.sql + 3.4.3 + 3.5.1), carried as it is (#59) | ported |

## 7. Reports & dashboards

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-038 | "My Dashboard" (`reports/summary_dashboards`, in the Detailed list) shows, per branch and for completed sales:<br>• Total Base Price (Σ cost × qty)<br>• Total Sale Price (Σ qty × price − percent discount)<br>• Profit<br>• a total line<br>It is left out of the graphical and summary lists. In 2024 the total line was changed to subtract discounts and the SQL was parameterised. See Q11. | permission `reports_dashboards`; reads `sales`, `sales_items`, `stock_locations`. The SQL hard-coded the table prefix. | Run it for one day and compare with Summary Sales. | `modules/reports` My Dashboard | ported |
| C-039 | **Bug.** "My Employee Remittance" (`reports_remittances`) is linked in the Detailed list, but no `summary_remittances` method exists, so the link ends in a 404. No permission row is seeded, and the label is defined twice. See Q12. | `grants` `reports_remittances` (only where a shop added it) | Grant `reports_remittances` and click the link. | none yet | pending |
| C-040 | "Item ratings" report (Inventory list). Per item:<br>• units sold per location in the last 7 days<br>• "Last 7 Days Purchased" and "Last 30 Days Purchased"<br>• Rating = 7-day ÷ 30-day × 100<br>Sorted by 7-day sales. It ignores its location and item-count inputs and has no totals. See Q13. | permission `reports_inventory`; the SQL hard-coded the table prefix | Sell an item today and 10 days ago, then run the report. | `modules/reports` | ported |
| C-041 | Inventory Summary: the low-sell quantity column and its total are removed. The totals are now Total quantity, Total inventory value (cost), Total retail value and Total Forecasted Profit (retail − cost). See Q14. | none (`items.qty_per_pack` is no longer read here) | Run Inventory Summary. Forecast = retail − cost. | `modules/reports` Inventory summary | ported |
| C-042 | Summary reports when prices exclude tax (`tax_included`=0): Total = Σ sale price − tax + cash adjustment (not plus the tax). This is unmarked older code. See Q15. | none | On a shop with `tax_included`=0 and 12% tax, one ₱100 sale shows Total ₱88 (not ₱112). | Rust engine | pending |
| C-043 | Detailed Sales: profit per sale and per line is Total − Cost. Total includes tax when tax is added on top (not the model's profit, which excludes tax). See Q15. | none | Compare Detailed Sales profit with Summary Sales profit for the same day on a taxed shop. | Rust engine | pending |
| C-044 | Reports open straight away for today. The inputs sit on the report page, and changing one reruns it. Defaults:<br>• type: completed sales<br>• location: all<br>• entity: the first employee, customer or supplier<br>Old input-page URLs still work. #33. | none | Click Summary Sales. Today's report appears at once. | `modules/reports` | ported |
| C-045 | Report date columns sort as dates, newest first. Sorting happens in the browser. #49. | none | Detailed Sales lists the newest sale first and sorts by date. | `modules/reports` | ported |

## 8. Notices / messages / remittance

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-046 | Notices module (Office menu): a list with search, and create or edit notices. Categories: EMPLOYEE, MEMO, SYSTEM, UPDATE, WARNING. Who gets a notice:<br>• EMPLOYEE: the chosen employees (`stock_location` -2, listed as "Target Employees")<br>• SYSTEM, or "All" (-1): every employee<br>• a location: that location's staff (C-036)<br>Delete removes the rows for good. Notice HTML is stored and shown raw (C-112). | table `notices` (13 columns: category ENUM, title, message, stock_location, author_id, acknowledgeable, isAcknowledged, acknowledgement_type ENUM('NONE','RECEIVING'), acknowledged_by, acknowledged_at, created_at, updated_at); `notice_persons` (UNIQUE notice_id + person_id) | Create a MEMO for one location. Only that location's staff see it. | `modules/notices` | ported |
| C-047 | The Notice board (the top-bar "Notice" button) shows the signed-in employee's own notices, newest first. It can search and filter by category, and receiving notices get an Acknowledge button. Own notices only (C-102). | `notice_persons`, `notices` | Open Notice. Filter by Update. | `modules/home` notice board | ported |
| C-048 | Saving a receiving posts:<br>• one "RECV n INVENTORY UPDATES" notice per location (acknowledgeable, type RECEIVING), listing each item and the quantity received<br>• one "RECV n SRP UPDATES" notice to all locations when any SRP changed<br>The title links to the receivings reprint (bug C-022). | `notices`, `notice_persons` | Receive 2 items at branch A with one SRP change: two notices. | `modules/receivings` (notices in the receiving transaction) | ported |
| C-049 | Acknowledging a receiving notice adds "Acknowledged by: First, Last" to the receiving's comment and to the notice message, and sets isAcknowledged, acknowledged_by and acknowledged_at. | `receivings.comment`; `notices.isAcknowledged`, `acknowledged_by`, `acknowledged_at`, `message` | Acknowledge a notice, then open the receiving in Detailed Receivings. | `modules/home` acknowledge | ported |
| C-050 | "My Remittance" (top bar) shows the signed-in employee's figures for today:<br>• total sales per branch: Σ qty × price − percent discount, from item lines, no tax<br>• today's sales list: amount due, tendered and change per payment row, each with a receipt reprint link<br>Own figures only (C-102). See Q16. | reads `sales`, `sales_items`, `sales_payments`, `people`, `stock_locations` | Ring 2 sales, open My Remittance, and compare with Daily Sales. | `modules/notices` | ported |

## 9. Settings

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-051 | Subscription kill switch:<br>• when `application_status` is not 1, only the username "super" can sign in<br>• everyone else sees "Please pay your subscription to continue using POS!" (hard-coded English)<br>• when the status is 0, the sign-in page shows `application_notice` as HTML<br>• the status is checked before the password<br>• the 2025 hard-coded "domain about to expire, pay by GCash" notice was replaced by this field<br>See Q17. | app_config `application_status`, `application_notice` | Set the status to 0. Admin is refused with the message; super signs in. | `core/Auth` + `modules/login` (message translated); since #124 "super" signs in only with its pass from the admin (modules/sso), never with a password | ported |
| C-052 | **Bug.** Anyone other than person 1 who saves Settings → General switches the shop off. The status field is not posted for them, so `application_status` is saved as false and `application_notice` as empty. After that only "super" can sign in. | app_config `application_status`, `application_notice` | On a copy: as admin, save General, sign out, try to sign in as admin. | `modules/config` (Rules::general) | ported |
| C-053 | Order integration tab (Settings → System → Order), 2023:<br>• fields: client or server type, PM URL, API key<br>• "Enable Integration" buttons call `<url>/approve-client` or `/approve-server`, then `set-config`<br>• no other code reads these keys<br>See Q18. | app_config `order_type`, `order_client_api_key`, `order_server_api_key`, `order_client_pm_url`, `order_server_pm_url` | Open Settings → System → Order. | none: the owner, 2026-10-23: "depcreated delete it" (#78) | not-needed |
| C-054 | The time always shows AM/PM. Locale offers only `h:i:s a` and `h:i:s A`, and saving forces `h:i:s A` if anything else arrives. Of the 23 databases only jvmpharmacy used 24-hour time; it was changed outside the repo (backup `<backup folder>/timeformat-jvmpharmacy-20261021.txt`). | app_config `timeformat` | Settings → Locale has no 24-hour choice. | `core/AppConfig.php` + `modules/config` | pending |
| C-055 | The timezone list includes Asia/Manila. New installs still seed Asia/Hong_Kong. | app_config `timezone` | Settings → Locale → Timezone lists Manila. | `modules/config` | pending |
| C-056 | An unticked checkbox saves as an empty value instead of NULL, so the Locale tab saves again under strict SQL. #41. | `app_config.value` | Untick "date or time filter" and save Locale. | `modules/config` (Rules::locale) | ported |
| C-057 | **Bug** (read from the code, not run). Since `f303b0c`, on a Taglish shop the Locale tab's language list preselects a value no option has ("tl-PH:english"), so the browser shows English. Saving the tab then switches the shop to English. | app_config `language_code`, `language` | On a Taglish copy, open Settings → Locale and look at Language. | `modules/config` (locale tab preselect) | ported |
| C-058 | Saving the Information tab without choosing a new logo clears `company_logo` (an else branch Radiance added, without a Remove-logo request). See Q19. | app_config `company_logo` | Upload a logo, edit the address, save. The logo is gone. | `modules/config` (Logo: kept unless replaced or removed) | ported |
| C-059 | The product name and version come from app_config ("Radiance POS", 3.4.3 or 3.5.1), not config.php: in the page title, footer, System Info and licence title. The top bar shows the company logo when one is set. | app_config `application_name`, `application_version` | Change `application_name`. The title and footer follow it. | `modules/templates` | pending |
| C-060 | Philippine defaults for new installs:<br>• PHP / ₱, `number_locale` en_PH<br>• Code128 barcodes, barcode when empty<br>• cash rounding code 1, receipt font 16<br>• description and serial number hidden on receipts<br>• floating-label sign-in, `tax_included` 0<br>See also C-037 for users. | app_config seed rows | Install from master.sql. | `tools/new-shop.php`: `deploy/new-shop-seed.sql` is the starting install (master.sql + 3.4.3 + 3.5.1), carried as it is (#59) | ported |

## 10. Multi-tenant & hosting

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-061 | Settings come from `.env` (phpdotenv): `MYSQL_*`, `ENCRYPTION_KEY`, the environment, `LOG_THRESHOLD`, `LOG_DB_ENABLED` and the Radiance flags. `database.php` reads `$_ENV` with no fallbacks. Old copies with no `.env` need one written by hand, reusing the old encryption key (hand-customised §6). | none | Remove a key from `.env`; the app refuses to boot. | `core/Env.php` + `config/config.php` | ported |
| C-062 | Tenant mode: one shared core, many client folders. A 3-line stub `index.php` names the tenant and its folder. Each client has its own `.env`, logs and sessions outside the web root, and its own uploads. A bad stub answers 503. | none | Two clients on one core show their own data and logs. | `public/boot.php` (`RPOS_TENANT`, `RPOS_TENANT_DIR`), `deploy/tenant.sh` | ported |
| C-063 | Login and CSRF cookies are named and scoped per client folder (a session cookie per slug, path `/<slug>/`), so two shops open in one browser no longer sign each other out. Everyone signs in again once. | none | Open two shops in one browser and use both. | `public/boot.php:24-27` (`rpos_<slug>`, path `/<slug>/`) | ported |
| C-064 | `DB_PERSISTENT=true`: one MySQL connection per PHP worker, and sessions in files under the tenant folder. `tenant.sh convert` sets it. | the `sessions` table stops being used | Two requests on one worker share one connection. | likely not-needed: radiance-pos chose SQLite (DECISIONS.md 2026-10-21); sessions are already files in `public/boot.php` | pending |
| C-065 | The MySQL connection runs in strict mode, with `encrypt` and `compress` on. Strict mode turns silently-cut values into errors; for example an item description over 30 characters breaks a receiving. `encrypt => true` does nothing in the mysqli driver. | `receivings_items.description` varchar(30) and other short columns | Run hand-customised §5.5's long-description count. | every module refuses text longer than its MySQL column, never cuts; tools/export-mysql.php refuses it too | ported |
| C-066 | Deployment:<br>• GitHub Actions builds the core to a `deploy` branch, which Hostinger Git-deploys<br>• `activate.sh` switches the release, curls every client's `/login`, rolls back on failure and keeps 3 releases<br>• clients lose `/public/` from their address and old addresses redirect<br>• the core folder carries a deny-all `.htaccess` | none | Push to `release`. `pos.radianceph.com/demo/build.txt` shows the new sha. | `deploy/activate.sh`, `deploy/tenant.sh`, `.github/workflows/deploy.yml` | ported |
| C-067 | Canary line: demo gets a release first (`core/canary`). `tenant.sh channel <folder> current or canary`; `activate.sh <release> canary`. | none | `tenant.sh list` shows each client's channel. | `deploy/activate.sh <release> [current|canary]` (migrates and checks only that line's shops, keeps both lines' releases), `deploy/tenant.sh channel` / `list` | ported |
| C-068 | System Info checks the right folders against rules that fit this host:<br>• logs: not group-writable, no access for others<br>• uploads and item_pics: 755<br>• the customer CSV: no access for others<br>Each failure says which permission to set. | none | Settings → System Info shows all green on a converted client. | `modules/config` System Info (the shop folders) | ported |
| C-069 | The framework's migrations are switched off. Sign-in no longer runs them, and `load_config` no longer logs everyone out when the database is behind. Schema changes come only from `database/*.sql` (C-070). | `migrations` (unused) | none | likely not-needed: radiance-pos has its own migrations | pending |
| C-070 | The schema the shop rules need on top of the standard tables:<br>• `customers.discount_code`<br>• `receivings_items.expiration`<br>• tables `notices` and `notice_persons`<br>• rows for module `notices` and permissions `notices`, `receivings_change_price`, `reports_dashboards`<br>• app_config `application_*`<br>• `radiance_nonces` (the bridge creates it)<br>**Do not run** `database/3.4.3.sql` verbatim. It resets person 1's password, overwrites person 1's phone and email, writes reCAPTCHA keys and grants to person 2 (hand-customised §5.4). | as listed | Run hand-customised §5.5 on each shop before copying. | the MySQL-to-SQLite copy | pending |
| C-071 | Logging:<br>• the log level comes from `.env`<br>• logs go to the tenant's `logs/`<br>• the query log is written only when `LOG_DB_ENABLED` is exactly 'true' (the string 'false' used to switch it on, #18)<br>• group A servers were hand-set to log errors only | none | With `LOG_DB_ENABLED=false`, no Query-log file appears. | `public/boot.php` (php-errors.log); no query log yet | pending |
| C-072 | The web server sends a CSP header. `connect-src` allows `https://store.radianceph.com` for the move form. `script-src` still allows `messenger.radianceph.com` for the Mibew chat, whose code is commented out everywhere (hand-customised §2). | none | `curl -I` a client page. | `deploy/tenant.htaccess` (has no CSP today) | pending |

## 11. End-of-life & Radiance Store bridge

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-073 | End-of-life phases, in Manila dates:<br>• notice: until 2026-11-30<br>• read-only: from 2026-12-01<br>• retired: after 2026-12-31<br>Exceptions:<br>• a stay-paid flag keeps a shop writable<br>• a paid-until date spares paid-ahead shops (JVM, LR and Alphaton until 2027-06-30)<br>• a fake today for testing<br>See Q20. | none (env vars only) | Set the fake today to 2026-12-02: the shop goes read-only. | radiance-pos has no read-only phase or EOL banner (DECISIONS Q20) | not-needed |
| C-074 | The read-only guard, from December 1:<br>• refuses every request that is not GET/HEAD with a 403 (JSON or a page)<br>• open: sign-in, the bridge, and a person's own language switch<br>• the cashier screen (`sales/index`) and receivings send the user to Past sales and Reports<br>• Receivings leaves the menu<br>• POST look-ups are refused too (cash-up totals, notice acknowledge) | none | With the date faked, try to complete a sale. | radiance-pos has no read-only phase or EOL banner (DECISIONS Q20) | not-needed |
| C-075 | End-of-life banner and dialog:<br>• days left and a timeline<br>• the cost of staying: ₱1,999 a month or ₱19,990 a year, against Store Basic 299, Pro 599, Maximum 999 and Ultra 1,399<br>• a "Move my shop" form sent as JSON to store.radianceph.com's migration requests (prefilled company, email and name; honeypot field "website")<br>• prepaid wording for paid-ahead shops<br>• a close button hides it on this device for the rest of the day (localStorage `radiance-eol-closed`); never printed; in Taglish | none | Open any page: the banner shows. Close it; it stays closed until tomorrow. | radiance-pos has no read-only phase or EOL banner (DECISIONS Q20) | not-needed |
| C-076 | Linked mode (`RADIANCE_LINKED=true`), while Radiance Store manages the catalogue:<br>• every receivings action is refused (403 with "Receivings are now done in Radiance Store.")<br>• item save, delete, bulk update, stock edit, CSV import and image removal are refused, and item-kit save and delete<br>• Receivings leaves the menu<br>• a banner says selling continues here | none | Set the flag. Item save is refused; sales still work. | `modules/guard` linked mode + `modules/templates` | ported |
| C-077 | Radiance Store bridge (`radiance_sync`), a signed, read-only export. Access:<br>• off unless `RADIANCE_SYNC_ENABLED=true` and a `RADIANCE_SYNC_SECRET` of 32+ characters<br>• HTTPS only; optional IP allow-list compared as packed addresses<br>• headers: timestamp (±300 s), a single-use nonce and HMAC-SHA256 of method, URI, timestamp, nonce and body hash<br>Endpoints: `manifest`, and `table` (CSV pages of up to 20,000 rows, cut on whole key groups).<br>Data rules:<br>• reads run in a READ ONLY transaction; 38 tables are whitelisted<br>• password hashes and app_config secrets are never sent<br>• the database connection is retried before a 503 | creates `radiance_nonces` (nonce PK, seen_at) on demand; needs the CREATE privilege | Store's importer pulls a demo shop; a replayed nonce gets 401. | `modules/radiance_sync` (the same signed protocol Radiance Store's importer reads) | ported |
| C-078 | Sign-in news:<br>• the latest 3 posts from `https://radianceph.com/news.json`<br>• fetched by the server at most every 10 minutes with If-Modified-Since (2 s timeout), cached per tenant<br>• only radianceph.com links are kept<br>• a built-in retirement post shows when the feed is empty or unreachable | none | Publish a post. It shows on the sign-in page within 10 minutes. | `core/News.php` + `modules/login/views/signin.php` | ported |

## 12. Look & UX

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-079 | One Radiance look for every client. The theme picker and the toast-position settings are gone. | app_config `theme`, `notify_*` rows remain but are ignored | Settings → General has no Theme. | one look in `modules/templates` | ported |
| C-080 | Radiance CSS:<br>• a Tailwind layer with the `tw-` prefix and no preflight; Radiance base CSS (tokens, slate and sky, Source Sans 3) replaces Bootstrap's CSS<br>• squircle corners; glyphicons drawn as Lucide icons<br>• every screen at full width | none | Compare screens side by side. | `public/css/radiance-base.css`, `tailwind.css`, `widgets.css` (vendored from `d5ae905`) | ported |
| C-081 | Bootstrap's JavaScript is replaced by `radiance-ui.js` (modal, dropdown, collapse, tab), built into one bundle. | none | none | HTMX + `public/js/rpos.js` (a new dialog pattern is still needed) | pending |
| C-082 | Light top bar with pill buttons:<br>• clock, dark-mode switch, Profile (the person's name), My Remittance, Notice, Logout (POST) and the shop name<br>• on phones: shop and clock on one line, the buttons on the next, 44 px targets | none | Open any screen on desktop and on a phone. | `modules/home` My Remittance + top bar | ported |
| C-083 | Module menu as icon tiles, with the current module highlighted. On phones a hamburger opens a 4-column icon grid. The home and office pages are tile grids. | none | Open the menu on a phone. | `modules/templates/views/radiance.php`, `modules/home/views/home.php` (no Office page yet) | ported |
| C-084 | Sharp SVG module icons, with the PNG as fallback. | none | Menu icons stay crisp when zoomed. | `core/helpers.php:44` (`rpos_module_icon`); since #115 (owner, 2026-10-25) a squircle tile per module with a Lucide line icon drawn inline (`core/ModuleIcons.php`, `public/css/rpos-module-icons.css`), crisp at any zoom with nothing to load; the old SVGs stay in `public/images/menubar/svg/`, unused | ported |
| C-085 | The Sinag brand and official name, "Radiance Innovation Centers in the Philippines". The R mark shows on sign-in. A shop's own logo replaces the brand. | app_config `company_logo` | Sign in with and without a company logo. | `modules/login/views/signin.php:86-101`, `modules/templates/views/footer.php:33` | ported |
| C-086 | Aurora footer: drifting blobs and two flowing waves, still when reduced motion is on, deep navy in dark mode; sticky at the bottom; a brand link to radianceph.com. | none | Look at the footer in light and dark mode. | `modules/templates/views/footer.php` | ported |
| C-087 | Dark mode: a sun/moon switch beside the clock, chosen per device before the page paints. Receipts stay white. | none (localStorage `radiance-mode`) | Switch it on and reload. It stays dark. | `modules/templates/views/theme_boot.php`, `public/js/rpos.js:38-43` | ported |
| C-088 | Sign-in page:<br>• one portrait card with floating labels<br>• the news beside it as plain text on desktop<br>• no hard lines, a blurred background<br>• a filled username never covers its label | none | Open `/login` on desktop and on a phone. | `modules/login/views/signin.php` | ported |
| C-089 | Floating labels in every form: the label sits inside its field. Repeating settings rows sit on one line with + and −, and an added row is reset. | none | Open any record form. | sign-in only so far; the forms are pending | pending |
| C-090 | Record dialogs slide in from the right (560 px, wide 860 px, full width on phones). Confirm boxes stay centred. | none | Open an item. | `modules/table` dialog + `public/js/rpos-dialog.js` | ported |
| C-091 | Toasts always appear at the top centre. | none | Save any record. | `public/js/rpos-dialog.js` toasts (top centre) | ported |
| C-092 | Phone card lists:<br>• each table row becomes a card, with the name column as its headline<br>• untitled columns become 44 px action buttons<br>• selection actions and New/Import share a 2-column grid<br>• reports keep their tables | none | Open Items on a phone. | `modules/table` phone cards (headline + every shown column as label/value) | ported |
| C-093 | Report layout:<br>• the inputs sit as chips left of the columns/download toolbar, with no card<br>• totals are plain figures under the table<br>• the chart or table scrolls inside the window and the totals stay visible<br>• Daily Sales totals sit on the page | none | Run a long report on a laptop. | `modules/sales` Daily Sales | ported |
| C-094 | After Complete, the on-screen receipt "comes out of a printer" (1.5 s). Not shown when reduced motion is on, and not printed. | none | Complete a sale. | `modules/sales` receipt view | ported |
| C-095 | Cashier layout:<br>• a phone layer for the register<br>• New customer and Shortcuts sit side by side at full width on desktop, one per row on phones<br>• the 2024 burger menu came first | none | Open the register on desktop and on a phone. | `modules/sales` views | ported |
| C-116 | Sinag, the Radiance mascot (#220):<br>• radianceph's picture in layers, with its toast faces (success, info, warning, danger)<br>• it moves: the rays turn, the hands sway, it blinks, the footer's eyes follow the mouse. It is still on sign-in, for reduced motion and off screen<br>• it wears the season's costume on its own, by radianceph's calendar in Manila time, with faces made for the costume. Quiet days (Holy Week, Undas, Eid) are plain<br>• the tutorials, their videos and the certificate show the plain Sinag<br>• the browser tab shows the R mark | none (a shop's `.env` `SINAG_SEASON=off` keeps it plain) | Look at the footer, a toast and the tab icon. On a local copy (`ENV=local`), open a page with `?sinag_date=2026-10-31`. | `modules/templates/views/sinag.php`, `core/SinagSeason.php`, `config/sinag-seasons.json` and `public/images/sinag/` (exported from radianceph by `tools/sinag/export.mjs`), `public/css/rpos-sinag.css`, `rpos-sinag-motion.css` | ported |
| C-117 | Pages without a whole reload, and Sinag while they load (#222):<br>• a click on another page of the shop swaps only the page part; the header, the footer, the slide-over and the toasts stay. Back and Forward too, the register included<br>• anything else is a whole page load as before: a receipt, slip, print, export, file or sign-out address, an answer from another session or release, a page whose scripts are not ready (`READY` in `public/js/rpos-boost.js`)<br>• once a sign-in, Sinag rises with the product's name while Home loads, then the page opens from the centre (a click opens it at once)<br>• a small still-faced Sinag under the header at the right after 200 ms of a page or panel loading; it never blocks anything<br>• with reduced motion: no start, no View Transition, the loader still | none | Sign in: the start shows once. Open Register, Items, Back: the header does not flash, the cart keeps one line per add. Slow a page (DevTools, Slow 3G): Sinag shows at the right after 200 ms. | `public/js/rpos-boost.js`, `public/css/rpos-boost.css`, `modules/templates/views/radiance.php` (`#rpos-page`, the start, the loader), `modules/templates/Templates.php`, `modules/login/Login.php`; page scripts start through `window.rposPage` | ported |
| C-118 | Tutorials remember each person (#224):<br>• a card says Watched, or Resume at m:ss<br>• the video picks up where that person stopped (from 5 s), with Start over<br>• at its end, Next: the next tutorial in the person's list plays in 5 s unless Cancel; the last one says so | `rpos_tutorial_progress` (person_id, tutorial, seconds, updated_at; migration 0040) | Play a tutorial past 0:05, close it: its card says Resume at that time, and it opens there. Let one end: Next counts 5, 4… and plays the next. | `core/Tutorials.php` (`progress`, `save_progress`, `next`), `modules/tutorials/` (`progress` endpoint, `show.php`, `page.php`), `public/css/rpos-tutorials.css` | ported |
| C-119 | Add employee step by step (#253; owner: "add employee gawen na syang step by step wizard", "edit stays the same"):<br>• Information, Sign-in, Job and branch, one step per permission group, Review, with a rail of the steps and Back / Next<br>• Next checks the step with Save's own rules (`employees/check`, nothing stored) and stays on the step with the problem; a permission problem counts once the last permission step is left<br>• Review lists what will be saved, each part with Change<br>• Editing an employee keeps the three tabs | none | Employees > Add employee: Next with no name stays on Information; a taken username stays on Sign-in; Review shows the job, branch and switches; Save adds the employee. Open that employee: the tabs as before. | `modules/employees/Employees.php` (`check`, `checked`, `wizard_steps`, `error_step`), `modules/employees/views/form.php`, `public/js/rpos-people.js`, `public/js/rpos-dialog.js` (`rpos-dialog-action`, `rposDialogFooter`), `public/css/rpos-forms.css` | ported |

## 13. Language

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-096 | The Taglish pack (tl-PH): 26 files and 1,654 keys, the same key set as en-US. It uses the owner's terms: Sumatotal, Tauhan, Kahera, Kategorya, Imbentaryo, Lokasyon, Transaksyon, Binibilang, Kabuuang puhunan, Tubo. The 17 payment-type labels stay English on purpose. "Item" stays "item" (`039cac8`). A checker script and glossary come with it. | none | `php scripts/i18n-check.php` reports OK. | `language/tl-PH/` | ported |
| C-097 | Radiance wording in en-US:<br>• new files `radiance_lang.php` (33 keys), `eol_lang.php` (78) and `notices_lang.php` (18)<br>• new keys `customers_discount_code`, `sales_gcash`, `reports_dashboards*`, `reports_total_forecast`, `sales_total_amount`, `sales_payments_received`, `sales_change_amount`, `config_application_*`, `config_receipt_bir` and `config_receipt_tablet_*`<br>• changed values: "Point of Sale" / "POS", "Sign in to continue to POS", "Let's Go", receivings_cost "Wholesale", receivings_srp "Retail", sales_discount "Discount", "My Dashboard" | none | Check `language/en-US` for these keys. | `language/en-US/` (in Radiance's own words since #184) | ported |
| C-098 | Only English (United States) and Tagalog (Philippines) are offered, and a missing language falls back to English. The framework's own messages stay English under Tagalog. | app_config `language_code`, `language` | Set a shop to an unknown code. Pages show English. | `core/Lang.php` (`Lang::use` falls back to en-US) | ported |
| C-099 | Each employee has a language; blank means follow the shop.<br>• the employee form shows the employee's own setting<br>• the Profile dialog (top bar) has a quick English/Taglish switch (`home/language`), which stores blank when the shop's own language is picked<br>• all 23 client databases were set to tl-PH shop language with no personal choices (data only; backup `<backup folder>/lang-20261021-134310.json`) | `employees.language_code`, `employees.language` | Switch to English in Profile. Only you see English. | `modules/guard` + `modules/home` Profile (employee language) | ported |
| C-100 | Printouts follow the signed-in person's language. In Taglish, `sales_total` prints "Sumatotal" on the short, tablet and email receipts, on invoices and quotes, and on the receivings receipt. The default and BIR receipts keep hard-coded English. | none | Print a short receipt as a Taglish user. | `modules/sales` printouts | ported |
| C-101 | Hard-coded English still left, so it does not follow the language:<br>• the subscription message (C-051)<br>• "Cashier:", "TOTAL:", "Payment" and "CHANGE" on the default receipt<br>• all of the BIR receipt<br>• the Item ratings column headers and the "Profit" items header<br>• the link and end-of-life refusal messages<br>• the Employees refusal messages<br>• "All" and "Target Employees" in the notices list | none | Use the app in Taglish and note the English strings. | each module as it is ported (done: receipts, employees refusals; BIR legal wording stays English per Q21) | pending |

## 14. Security fixes already made

| ID | What it does | DB impact | How to verify | radiance-pos target | Status |
|---|---|---|---|---|---|
| C-102 | An employee can open only their own change-password form, My Remittance and Notice board. A different person id gets `employees_mismatch_error`. Before 2024-10-21 anyone could open anyone's remittance. | none | Request `home/remittance/<someone else's id>`. It is refused. | `modules/home` (own account only) | ported |
| C-103 | The super user's record is protected from other employees (C-031, C-032, C-033). | none | see those rows | `modules/people` | ported |
| C-104 | The dashboard and remittance SQL take bound parameters. Before, dates and employee ids were concatenated into the SQL (injectable in the group A shops). | none | none | bound parameters everywhere | ported |
| C-105 | The login notice is HTML-escaped when saved. The sign-in page decodes it again, so it still renders as HTML. Only person 1 can set it. | app_config `application_notice` | Save a notice containing `<b>`. | `modules/login/views/signin.php:88` already shows it as text (strip_tags, then escaped) | pending |
| C-106 | Per-client cookies (C-063), `.env` and logs outside the web root (folders 700, `.env` 600), a deny-all core folder, and System Info permission checks (C-068). | none | Try to fetch a client's `/.env` and `/_core/`. | the core and the tenant folders live outside `public_html` (`deploy/tenant.sh:10-31`, README); `deploy/tenant.htaccess` denies dot-files | ported |
| C-107 | Bridge hardening: the signature is checked before any database work, the nonce is recorded after the database is up, a failed boot always answers 5xx, and the IP allow-list is compared as packed addresses (C-077). | `radiance_nonces` | Send an unsigned request. It gets 401 before any database query. | `modules/radiance_sync` | ported |
| C-108 | Sign-in no longer runs the framework's migrations, which any visitor could trigger before (C-069). | none | none | likely not-needed | pending |
| C-109 | The global XSS filter is on, so `xss_clean()` cleans what views output. | none | none | escape on output (`rpos_e`) | pending |
| C-110 | The query log is no longer always on (#18, C-071). | none | none | none | pending |
| C-111 | **Was open before the move:** the server accepted posted cost and SRP from anyone who can receive (C-017). | `items.cost_price`, `unit_price` | A POST without the grant changes prices. | `modules/receivings` (cost hidden and ignored without the grant) | ported |
| C-112 | **Still open:** notice titles and messages are stored and shown as raw HTML to every recipient. Anyone with the Notices grant can inject script. Automatic notices rely on `<b>` and links. | `notices.title`, `notices.message` | Create a notice with a script tag on a copy. | `modules/receivings` notices escaped | ported |
| C-113 | **Still open:**<br>• the same hard-coded encryption key is used by all 8 hand-copied shops and sits in git history (`13e3d42` and older)<br>• the shipped `.env.example` carries an `ENCRYPTION_KEY` value<br>• SMTP, SMS and Mailchimp secrets are encrypted with that key | app_config `smtp_pass`, `msg_pwd`, `mailchimp_api_key`, `mailchimp_list_id` | Check whether any shop's key equals the committed one. | the copy must decrypt with the old key, then re-key | pending |
| C-114 | **Still open:** `database/3.4.3.sql` contains a password hash for person 1, Radiance's phone and email, and reCAPTCHA keys (C-070). | `employees`, `people`, `app_config` | Read the file before any use. | never run it; take only the DDL | pending |
| C-115 | **Still open:** the kill-switch bypass (C-051) depends on the username "super", not on person 1. Renaming that account removes the bypass. Any account named "super" gets it. | `employees.username` | Rename person 1 and turn the switch off. | `core/Auth.php` + `core/Support` (#124): no username gets past the switch with a password; Radiance support gets in only with its pass from the admin (modules/sso) | ported |

---

## Open questions for the owner

Money and report rows must not be ported until these are answered. Record each answer in DECISIONS.md.

1. **Due and Check payments (C-002).** The register no longer offers them. Do any shops still need "Due" (unpaid) sales or
   cheques? Hand-customised §5.5 has a count query per shop.
2. **CHANGE AMOUNT shows 0 and the tender box starts empty (C-004).** Keep that? Also, with cash rounding on, the cash
   figure compares against the unrounded total. Check a rounded sale.
3. **Item # in the sales and receiving carts (C-005, C-019).** Show the internal id (release) or the barcode (group A shops)?
4. **Reprinted receipt number (C-010).** A reprint prints "POS #123", and its barcode cannot be scanned for a return. Fix it
   to "POS 123" like the first print?
5. **BIR receipt (C-011).** The view works out VAT at a fixed 12% of the pre-discount subtotal. VAT Exemption is always 0,
   even for SC/PWD. "Total Sales" equals "VAT Sales". "SALES #" prints "#POS 123". Is this template in use, and which VAT
   rules should it follow?
6. **Receivings receipt (C-014).** It hides lines with quantity 0 or less, so returns and requisitions print no lines. Is
   that wanted?
7. **Receiving prices (C-015, C-016, C-018).**
   - Should receiving overwrite the item's cost and retail price, or average the cost?
   - Should line discounts come back?
   - The default receivings discount lowers the cart total but is saved as 0. Which is right?
8. **Group A shops (C-019).** Six shops still run older code: line discount, weighted-average cost, retail price never
   changed. Which behaviour do they get?
9. **Expiry dates (C-021).** They can be entered only for items marked "has serial number", and nothing reads them. Should
   every item have one? Is a report or alert wanted?
10. **SC/PWD (C-028).** The code only sets a 20% customer discount. A "Fixed" discount type turns it into ₱20. There is no
    VAT exemption. The discount box is locked for other customers. Confirm the rule.
11. **My Dashboard (C-038).** It treats every line discount as a percent, ignores tax, and counts sales up to midnight of
    the day after the end date. Keep these figures, or match Summary Sales?
12. **"My Employee Remittance" report (C-039).** The link leads to a 404. Drop it or build it?
13. **Item ratings (C-040).**
    - The 7-day and 30-day windows stop at midnight today, so today's sales are left out.
    - The 30-day count includes sales of any status.
    - Deleted items are listed.
    - The location and item-count inputs do nothing.
    Keep as-is or fix?
14. **Inventory Summary (C-041).** Low-sell quantity is gone and "Total Forecasted Profit" was added. Confirm.
15. **Tax in reports (C-042, C-043).**
    - When prices exclude tax, summary reports subtract the tax from the total (instead of adding it).
    - Detailed Sales profit includes the tax.
    These change report figures for any shop with `tax_included`=0. Keep, or add the tax?
16. **My Remittance (C-050).** The per-branch amount comes from item lines (percent discounts only, no tax). The sales list
    comes from payment rows (one row per payment). Should the two agree with Daily Sales?
17. **Kill switch (C-051, C-115).** Key it to person 1 or to the username "super"? Should the message and notice follow the
    language?
18. **Order integration (C-053).** Is the client/server "order" link still used anywhere? If not, drop it.
19. **Logo cleared on save (C-058).** Was that intended?
20. **End of life inside radiance-pos (C-073 to C-075).** radiance-pos is the paid "stay" option.
    - Should it show the end-of-life banner at all?
    - Should it ever go read-only?
    - What should the banner say for a staying shop?
    - Linked mode and the bridge: needed in radiance-pos?
21. **Hard-coded English (C-101).** Translate all of it, including receipt words like "CHANGE" and the BIR wording?
22. **Over-long values in the copy (C-065).** MySQL columns such as `receivings_items.description` (30 characters) were cut
    silently. Should the SQLite copy keep the full text, or cut it the same way?

## What this register does not cover

- No page was rendered and no database was read. Per-shop facts (Due or Check in use, receiving discounts, the
  average-price setting, whether group B has the notices tables) come from hand-customised §5.5 queries that have not been run.
- Who wrote each pre-2024 change is known only from the marker comments; the history before `20b6dbf` is not available
  locally (the shop copies are shallow clones).
- The 2026 Tailwind view conversions were not read line by line. Their commits say markup only, and the logic files were
  read in full.
- GitHub issues #17 to #53 were not opened; only the commit messages that cite them were read.
- Server-only edits outside the 8 analysed folders were not checked (Hostinger copies with their own custom code).
