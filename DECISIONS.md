# Decisions

The owner's answers that shape radiance-pos. Any money or report rule that differs from OSPOS on purpose is
added here with the owner's answer before it ships.

| Date | Decision | Owner's words / source |
|---|---|---|
| 2026-10-21 | radiance-pos is OSPOS rewritten on **Trongate v2 + HTMX + Tailwind**, new repo, same business logic, same look and feel. (The database was MySQL; replaced by SQLite, below.) | "REWRITE EVERYTHING … NEW VERSION FOR TRONGATE V2", "NON NEGO NEW REPO", "SAME BUSINESS LOGIC", "SAME LOOK AND FEEL" |
| 2026-10-21 | It is the **"stay" option** (₱1,999/mo); every other shop still moves to Radiance Store in January 2027; the dates stay. | plan question |
| 2026-10-21 | ~~It runs on each shop's existing OSPOS database, no data migration.~~ **Replaced by SQLite (below):** each shop's OSPOS data is copied into its own SQLite file when it moves. The OSPOS database itself is never changed; fixes apply going forward. | plan question; replaced by the owner's "lets go with sqlite." |
| 2026-10-21 | **Everything OSPOS does**, every module, report and Radiance customisation. | plan question |
| 2026-10-21 | Security and data-integrity bugs are fixed outright; every money or report difference goes to the owner first. | plan question |
| 2026-10-21 | **PHP 8.5** (Hostinger). | "pls do php 8.5" |
| 2026-10-21 | **No `ospos_` in the code**: tables are written `{sales}`. With SQLite (below) a shop's own file has no prefix at all; its data persists because it is copied over and checked. | "pls remove ospos_ prefixes on table names", "i cannot decide as long as data persists. non nego." |
| 2026-10-21 | The **report engine is written in Rust**, called from PHP (exec / shell_exec; the owner enables them and symlink in hPanel). | "add to queue report engine will be written in rust i will enable symlink, shell_exec and exec on hpanel" |
| 2026-10-21 | Staging is **stay.radianceph.com** (its own Hostinger website, PHP 8.5). | plan question |
| 2026-10-21 | Interactivity with **HTMX** (not Trongate MX). | plan |
| 2026-10-21 | **SQLite, one file per shop** (`~/radiance-pos/tenants/<slug>/pos.sqlite`, outside the website), in WAL mode, instead of Hostinger's MySQL. Settings on every connection: `journal_mode = WAL`, `synchronous = FULL`, `busy_timeout = 5000`, `foreign_keys = ON`, `wal_autocheckpoint = 1000`. | "pls assess if sqlite (filespeed?) vs mysql", "WAL mode", "lets go with sqlite." + the owner's PRAGMA list |
| 2026-10-24 | **Live notices and staff chat** over server-sent events (#27). A new notice, its acknowledgement and a chat message show at once, without reloading. The Notice and Chat buttons count what is new. Chat is between two employees, or in a branch's channel: everyone holding a sales or items permission on that stock location. It is plain text, and who may read or write is checked on the server every time. One stream per browser, 25 s at a time. At most 12 streams are open for the whole Hostinger account until the posv3 website's own PHP worker limit is measured (the account has 200 entry processes in all). Past that, a browser polls every 15 s. Settings > General can turn it off per shop. Events are kept 7 days. | "plan SSE for internal messaging next week release", scope "Notice Board live + staff chat", "you may start with the messaging" |
| 2026-10-24 | **Chat pictures and files: known safe types only**, checked by name AND content. Pictures (JPG, PNG, WebP) are written again on the server: no metadata such as phone GPS, at most 1920 px, with a preview. Also PDF, Excel XLSX and Word DOCX (real, macro-free), and CSV/TXT. Zip and every other archive, programs, html/svg, macro-enabled and old .xls/.doc files are refused. Limits: 10 MB per file, 5 per message. Files are kept outside the website and shown only to the people of the conversation. | "allow images / files. except zip. only known safe files for pos operations" |
| 2026-10-24 | **Chat retention: 6 months** by default (Settings > General, 1 to 24). Older messages, with their files and mentions, are deleted nightly; nothing else of the shop is touched. | "add retention on the messaging ... 6 months retention?" |
| 2026-10-24 | **Chat mentions** of an item, a sale or a receiving: type # in the chat. The writer can find only what they may open. The card keeps its label from when it was sent, and opens in a new tab only for people with access. | "allow mentions", "mention of items / sales /receivcing." |
| 2026-10-24 | **The Messages (SMS texting) module is removed**: Chat replaces it. It never sent anything (RadOSPOS's Sms_lib has both gateways commented out). Its menu icon, the people lists' SMS button and the Settings Message tab are gone, and its address answers 404. The shops' OSPOS rows stay, so a copy back to OSPOS is unchanged. | "pls delete the mga mensahe ayun na nga yung chat eh", "remove the texting module." |
| 2026-10-24 | **Stock changes only through Receiving or Update Inventory**, never the item form. The form shows each location's quantity read-only and says where to change it. The server ignores any posted quantity, and a new item starts at 0 everywhere (OSPOS let the form set quantities). Update Inventory has − / + on the amount and shows the new total before saving. | "pls remove quantity updates on edit items", "quantity can only be updated on recieving or on the dedicated update stock modal", "update stock modal must have + and - buttons as well" |
| 2026-10-24 | **The notice board shows inventory, SRP and receiving notices as cards** (#61). Each line is one card: the item as it is now (name, number, price, stock, like the chat's card; it opens the item for people with Items), then before → change → after, the SRP's old and new price, what was received and where. A comment shows only when one was typed. A receiving with more than five lines shows the rest behind Show all. Read from the stored text when the board is shown, nothing changed (all 960 such notices on pgt read; anything else is shown as before). Old receiving titles linked to the retired OSPOS; the board links to this shop's own receipt instead. | owner: "can we display the inventory updates much beatifully", "add the product preview / link. just like in the chat" |
| 2026-10-24 | **New shops are made from the admin** (admin.radianceph.com → POS v3 → New shop, #59). OSPOS's own install rows (master.sql + 3.4.3 + 3.5.1, as OSPOS's "Add a new client"), every migration, Tagalog, 10 rows a page, live updates on, its own encryption key; without the install's 2024 "Update Version 3.4.3" notice (owner, 2026-10-25: "leave it out on new shops.", #63). super keeps OSPOS's install password; the shop's admin gets the password typed in the admin (only its bcrypt hash leaves the admin). | owner: "i should be able to setup a new pos v3 instance easily via the admin/radianceph.com" |
| 2026-10-24 | **Share in chat** (#62): a Share button on every item (a column in Items, also on the phone cards), on a sale's receipt and documents, and on a receiving's receipt. It opens a picker of the person's branches, their direct conversations and everyone else, with a search and an optional message, and posts the chat's own card (the same one as a # mention, the same rules: only what the person may open; the receiver opens it only with their own access). Internal chat only: nothing leaves the shop. | owner: "add share button to entities -> share in internal chat only." |
| 2026-10-25 | **Orders to suppliers** (#77). Receivings gets an **Order** mode: the same screen (supplier, items, quantity in packs, cost shown with the cost grant), and **Save order** keeps it as "PO n" for the stock location. Saving changes **no stock, cost, SRP, inventory row or notice**. The orders list (Receivings → Supplier orders) has search and the statuses **open, sent, partly received, received, cancelled**. Each order has a page that prints. Only an open order can be changed (Change puts it back in Order mode). Open, sent and partly received orders can be received or cancelled; cancelling a partly received order cancels only the rest. **Receive** fills the normal Receive screen with what is still to come, all editable, and Finish receives exactly as any receiving. It also notes on the order what came, and the status follows. Deleting that receiving takes it off the order again. Linked mode refuses the orders as it refuses Receivings. **Radiance Store has no supplier orders** (store-loco, store-react and store / fila read: no PO table, statuses, numbering or email), so the flow, states and fields are radiance-pos's own. "PO n" follows "RECV n". | "can email suppliers for orders", "Order mode in Receivings (Recommended)" |
| 2026-10-25 | **The order is emailed to the supplier's email** in the customer email's design and sender (Settings > Email, the logo's brand colour, #79), with **Preview email** as on the sales receipt. Each email is recorded on the order: when, to which address, by whom and how many times; an open order becomes sent. The email lists each item, its quantity, the cost of one, the line amounts and the total. Because it shows costs, Email and Preview are offered only with `receivings_change_price`, the same grant as the Receivings screen's Cost column (C-111). A supplier without an email, or a shop whose email is not set up, is said plainly on the order's page, with a link to add the email or open Settings. **For the owner:** should someone without the cost grant be able to email an order, without its prices? | "but make it not for email receipt. can email suppliers for orders." |
| 2026-10-25 | **Start from low stock: the suggested quantity** (#78) is Radiance Store's "hybrid" ordering rule (store-react and store `app/Support/Inventory/InventoryOrderingService.php`), with two changes. First, the owner's two settings (Settings > General: **lead time, default 7 days**, Store's `ordering_lead_time_days`; **days of cover, default 14**, store-loco's `REVIEW_DAYS`) take the place of Store's safety-stock percent. Second, **what is already on order is taken off**: store-loco's comment says it does this, but its code does not. The rule: a day's sales = units sold at the location over the last **30, 60 or 90 days** (30 is Store's), counting completed sales less returns; needed = a day's sales × (lead time + cover); target = the larger of needed and the reorder level; order = target − in stock − on order, **never below 0**, rounded up to whole packs of the item's pack size, as Store rounds. Stock below 0 counts as 0, so an item that does not sell is not ordered just to fix a count. Every line says why in plain words ("sold 42 in 30 days, 29.4 needed for 7 + 14 days, 9 in stock, 0 on order → order 21"). The figures are kept with the order line, so the reason reads the same later, in either language. Lines are grouped by **the item's supplier, else the supplier it was last received from**, else "No supplier yet" with a supplier to choose. One supplier can also be chosen for everything. Create makes one order per supplier. Lead time and cover can be changed for one run on the screen. **For the owner:** an item exactly at its reorder level with no sales gets 0 (Store's rule): should ordering lift it above the level? Should packs round up as Store does, or should a part pack be allowed? | "Start from Low stock", "just like store. pls use historical data in-order to help our clients generate smart order no overstock no understock." |
| 2026-10-25 | **BIR forms in Reports** (#74): a BIR card on the Reports page with the BIR Sales Summary Report (RMO 24-2023 Annex E-1), the Senior Citizen and PWD sales books (E-2, E-3; NAAC and Solo Parent say what is not recorded), the X-Reading per cashier and the Z-Reading per day (D-1, D-2), the 2550Q and 2551Q worksheets, BIR Form 2307 for suppliers (the shop as payor) and the annual inventory list (RMC 8-2023 Annex A). Each has a screen, a print view (A4, BIR's layout and header lines) and a CSV in BIR's column order. A form needs the grant of what it reads: reports_sales (sales forms), reports_receivings (2307; the 2550Q's purchases), reports_inventory (inventory list). Worked out from the saved sales and receivings every time; nothing stored, no money figure or report changed, no change to the receipt, VAT, selling or day close. New data, additive: migrations/0006 (rpos_bir_suppliers) with its fields on the supplier form, and the bir_* settings in Configuration > Tax. How each figure is worked out: "BIR forms" below. | owner: "add BIR Forms" -> "POS books BIR asks for", "Tax return worksheets", "2307 for suppliers", "Everything that may help" |
| 2026-10-25 | **SC/PWD sales are VAT-exempt by default** (#83). Settings > Tax "SC/PWD Sales VAT-exempt" is switched on in every shop that never saved it (migrations/0008), and every new shop starts with it on; a shop that saved it keeps its choice, and anyone with Settings can still turn it off. Going forward only: a saved sale keeps the taxes it was rung with. It changes a price only where VAT is charged and the customer is marked SC or PWD (on 2026-10-25: jvmpharmacy, kxp, lmt, pgt): P112.00 VAT-inclusive -> P100.00 without the VAT -> less 20% = **P80.00** (was P89.60). BIR's rule for a VAT-registered seller (RA 9994, RA 10754). | "do all that" to "Make the exemption the default?" |
| 2026-10-25 | **The BIR receipt is an invoice** (#84): "THIS SERVES AS YOUR INVOICE" and "INVOICE #POS 123" replace "THIS IS YOUR OFFICIAL RECEIPT" and "SALES #" (RR 7-2024, the EOPT Act: the invoice is the one document of a sale since April 27, 2024); the VAT block uses RR 7-2024's words: **VATable Sales**, **VAT-Exempt Sales**, Zero-Rated Sales, **VAT Amount (12%)**; "THIS RECEIPT SHALL BE VALID FOR FIVE (5) YEARS FROM THE DATE OF THE PERMIT TO USE" is gone (RR 6-2022); the TIN line says **NON-VAT Reg. TIN** for a shop set as non-VAT (Settings > Tax, BIR forms). No shop prints the BIR receipt on 2026-10-25 (21 use the default receipt, 2 a tablet one, 1 the short one): it is ready for the shop that picks it. | "do all that" to "Change the receipt wording now?" |
| 2026-10-25 | **Less: Withholding Tax** (#84; RR 6-2026, in force since October 16, 2026: an invoice shows the creditable withholding tax as its own item). A buyer that withholds (a company paying with a 2307) is a new payment type, **Withholding Tax**, offered at the register only with a customer on a sale or an invoice, more than 0 and at most what is still due. The sale's total, VAT and every sales figure stay as they are: the withheld part is paid by the buyer's 2307 instead of cash, so it is not in the drawer and the cash-up leaves it out (the payments report lists it by name). Every receipt prints it as "Less: Withholding Tax" (BIR's words in both languages, not "Withholding Tax Payment"); the BIR receipt and the A4 invoice always have the line, 0.00 when the buyer withheld nothing, and the BIR receipt then shows the Total Amount Due. RMC 112-2026 gives a POS not yet under e-invoicing until March 31, 2027 to add the field (till then the seller stamps it); the lines follow RMC 77-2024's sample layout ("Less: Withholding Tax", "TOTAL AMOUNT DUE"). Kept per sale: the amount and the buyer (the sale's customer); the buyer's ATC and rate are not asked (amount / base gives the rate). | "do all that" to "BIR requires a Less: Withholding Tax line" |
| 2026-10-25 | **BIR machines** (#86). Settings > Tax lists the shop's machines under the BIR forms settings, one per terminal BIR registered: name, stock location, MIN, serial no., PTU no. and its date. **Use on this device** makes that browser the machine (a signed cookie, one device per machine). Each completed sale, invoice or completed work order rung there takes the machine's **next invoice number** (000000123, printed on every receipt and the A4 invoice) and adds its gross to the machine's **grand total**, in the same save; an edit or a re-save keeps the number. Returns and voids have **their own number series** and name the invoice. **Every cancel or delete is recorded** (when, who), and the BIR forms count it on the day it was voided. On the Z-Reading, **Close the day** (per machine, with the Cash count grant) keeps the reading as it prints; it reprints with REPRINT, and sales after it belong to the next Z. A machine's E-1 and X-Reading read its own counters. The BIR receipt prints the machine's MIN, SN and PTU in place of the shop's. **A shop without a machine works exactly as before.** Which BIR accreditation category a hosted POS falls under is for BIR or a CPA to say: radiance-pos claims none. How it is worked out: "BIR forms" below. | owner: "do all that" (to "Build per-machine invoice numbers, persistent counters and a Z that closes the day?") |
| 2026-10-25 | **The special-discount buyer is kept with the sale; NAAC and Solo Parent codes** (#85). The customer's discount code offers SC, PWD, **NAAC** (National Athletes and Coaches, 20%) and **SP** (Solo Parent, 10%); each puts its own percent in the read-only discount box, as SC/PWD's 20% always did (core/Pos/DiscountBuyer). At the register such a customer shows the buyer's **ID number** (named as BIR's invoice names it: SC ID No., PWD ID No., PNSTM ID No., Solo Parent ID No.), **name** and **TIN** under the customer, prefilled from the customer (the ID from their last completed sale with the same code; a Solo Parent also gets the child's name and birth date, Annex E-5). **A sale or invoice is refused without the ID number** ("the discount is given only on seeing the ID"; BIR disallows the discount without it). The completed sale keeps code, ID, name and TIN in its own transaction (migrations/0009: new tables only, the OSPOS tables untouched, nothing copied back to OSPOS). Quotes, work orders and suspended sales keep nothing until completed. **Returns are never refused for a missing ID** (a return gives a discount back): a return by receipt carries the sale's buyer, so the book's return line names the same person under the sale's code; any other return keeps one only when an ID is typed. Every receipt and the A4 invoice print "SC ID No.: 12345" under the customer; the BIR receipt fills its Customer, TIN and ID blanks. Daily Sales' Update dialog corrects a typo (stamped with who and when), never removes the record. The BIR books, E-1, the Z-Reading and the 2551Q read the record, else (a sale from before) the customer's code today, with no ID. Old sales are not rewritten. **For the owner:** (1) NAAC is **not VAT-exempt** (RR 13-2020: "Purchases by national athletes and coaches are not VAT-exempt"), so the VAT-exemption setting covers SC, PWD and Solo Parent, not NAAC; (2) RR 13-2020's own NAAC formula takes 20% off the VAT-exclusive price and adds the full price's VAT back (₱1,120 → ₱920), while the register takes a plain 20% off the shelf price (₱896, VAT inside): which should NAAC sales use? (3) Medal of Valor: RR 7-2024 asks for a MOV ID on the invoice, but RMO 24-2023 has no MOV book and its discount was not researched: add it? (4) should a Solo Parent sale also be refused without the child's name? | "do all that" to "Record each SC/PWD buyer's ID number, name and TIN per sale? Add NAAC and Solo Parent discount codes?" |
| 2026-10-25 | **Settings > Tax is the shop's BIR registration** (#89), in BIR's terms, in sections: Your business with BIR (registered name, the trade name from Information, TIN + branch code with the line BIR documents print, Tax Id, RDO, ZIP, VAT registration, taxpayer class, top withholding agent), VAT and SC/PWD (how tax is charged now, read from Taxes and the items; for a VAT-registered shop "prices include 12% VAT" and the SC/PWD exemption, for a non-VAT shop the plain rule that no VAT may be charged), the POS machine and its permit (MIN, serial, PTU no. and date, terminal), the POS provider, Books and returns (signatory, inventory method, income tax option), then OSPOS's generic tax engine under Advanced, unchanged in behaviour. Every field says what it is and where to find it, every list what each choice does, in both languages. At the top, what is wrong and what to change; some of it refuses a save ("BIR setup checks" below). No setting key was renamed, removed or changed by a migration: the page shows and checks the same settings. The inventory method says what the POS does: one cost per item, the latest receiving's, so the list's values are closest to FIFO. | "from generic pos. iupdate at gaweng specific pos. para sa pilipinas. para sa BIR.", "paraan ng pag kuwenta ng stock?? ano to? ped emo ba lagyan ng info icon at para saan ano ginagawa ng bawat isang option.", "make sure that clients will never have a penalty on BIR. please make sure the setup are correct." |
| 2026-10-25 | **Settings > Wika at rehiyon is the Philippine shop's** (#90): the language (only the ones radiance-pos speaks: one list, core/Lang::SUPPORTED, for this tab, Profile and the employee form; a language is one line there plus its folder), peso and rounding (how amounts look, cash decimals and cash rounding with examples), date and time (Asia/Manila first, each format shown with today, AM/PM only), the payments the register offers (the stored keys kept; Cash / GCash offers no cards), then OSPOS's number locale (en_PH and its wiki link), currency symbol and code, tax and quantity decimals and country codes under Advanced. A list never shows another choice for a setting it lacks ("Not set" instead, refused until chosen), so a save changes nothing unseen. Warnings: a clock that is not UTC+8, a currency other than PHP. The third language the owner mentioned is not added: only English and Taglish have their files. | "wika at rehiyon is outdated. we only support 3 languages right now." |
| 2026-10-25 | **A new shop's setup comes first** (#91): its admin (the "config" grant) is sent to it on every page they open (not Settings or Taxes, which it links to) until they finish or choose Skip setup (rpos_setup_done = done / skipped); Later leaves it for this sign-in only, for anyone, so "super" can always look around. Steps: Your shop (Information's name, logo, address, phone, e-mail), BIR registration (may be left for later: the warnings stay in Settings > Tax), VAT and SC/PWD, Receipt (template and its bottom message), Cash drawer (the opening cash before selling, #94's two settings: rpos_cash_open_required, rpos_cash_open_default in centavos), Stock location, Language. Each step is Settings' own sections and saves through Settings' rules and checks. **A shop is fresh** while it has never had a sale (any sales row: completed, suspended, quote, canceled) and never a receiving, and its setup is not marked done: a shop that sells is never sent to it. **Off everywhere** unless the shop's own setting rpos_setup_wizard is '1': no migration and no new shop (tools/new-shop.php) writes it, Radiance turns it on for the "test" shop by hand. The new shop's admin may rename its first stock location in the setup (otherwise person 1's alone, register C-033) only while the shop is fresh. **For the owner:** keep that exception? | "fresh install setup wizard dapat muna ang lalabas.", "for the setup wizard you are only allowed to deploy on test isntance", "we should make the opening cash before operating." |
| 2026-10-25 | **The setup check of a running shop** (#95): the same steps (without the stock location), opened from a bar at the top of every page for the shop's admin and from Settings, filled with the shop's settings, the problems first, each with the step that fixes it: the BIR setup checks (#89), the OSPOS placeholders "Company Name" / "Company Address" as the shop's name or address, a receipt message that calls a slip that is not the BIR receipt an invoice, SC/PWD customers saved with a fixed peso discount instead of 20 percent (listed, never changed), the opening cash not counted. It never blocks selling; finishing records rpos_setup_checked_at and the bar goes. The same switch (rpos_setup_wizard = '1') as #91. | "add in wizard setup. but we need a way to reconcile", "old shops", "reconcile setup wizard for old shops???" |
| 2026-10-25 | **Everyone sees only their own sales, unless given "See the whole shop's sales"** (#96). A new permission (reports_sales_all, under Employees > Permissions > Reports, after Transactions, with a plain-words line under it) opens the whole shop's sales; without it a person sees only the sales they rang up (sales.employee_id): on Home their own day and their own last 7 days (no Shop sales today, Shop sales last 7 days or Best sellers), in Daily Sales their own rows, totals and payments (the employee fixed to them, said in the toolbar), in Reports only "My sales" (their own employee report) of the sales reports, in the BIR forms only their own X-Reading, on a co-worker's card no sales today (their own card keeps theirs). A report or form of the shop's sales opened by its address is refused (403, saying why); nothing else changes (receivings, inventory, expenses, the register, returns by receipt). **Who keeps the shop-wide view:** migrations/0012 gives it to every employee who has Reports > Transactions (reports_sales) and manages the shop (a Settings or Employees permission), so nothing changes for the managers; a new shop's admin and super get it the same way; super (person 1) always sees everything. Everyone else, including cashiers holding Transactions from OSPOS (jvmpharmacy's four), sees only their own from this release on; the owner gives it back per person. Grants are only added. How each report is handled: the section below. | Of jvmpharmacy's cashiers' Home in Shop views: "I DONT THINK THIS 3 PEOPLE ARE SUPPOSED TO SEE this DASH??? ... WHY DO THEY HAVE THE PERMISSION TO SEE THIS???", then "they should only be able to see their own sales at all times." |
| 2026-10-25 | **Who is online in the chat** (#105). A green dot on a person's circle while they have a POS page open in front of them (a tab in view in the last 2 minutes), and words where there is room: **Online**; **Active 5 min ago** / **Active 3 hr ago** earlier today (minutes for the first hour, also past midnight); **Last seen yesterday** / **Last seen 10/22/2026** before that; nothing for someone never seen. Shown in the direct-message list, the new-message picker (now a list under "Choose a person…" with each person's circle, found by typing a name), the "@" list, a direct conversation's head (in place of "Direct message"), a branch channel's head ("6 people · 3 online", the person looking counted) and the person card; it follows without a reload (every 30 s while the chat is open). Who may see whom is the chat's own rule (every other employee who is not deleted); a deleted employee has none; **Radiance's "super" is never shown as online**, to anyone (its presence is not even recorded). Off with the shop's live updates (Settings > General). Kept in `rpos_presence` (migration 0017, additive, one row per person): the browser tells the shop about once a minute while a POS tab is in view (one beat for all of a person's tabs in that browser; a hidden tab, a locked phone or a closed laptop sends nothing), and the shop's file is written **at most once a minute per person**. A beat never waits for a sale, never makes one wait longer than one small write, and never keeps a sign-in alive. How it is carried, what it costs, and why not the live hub: the section "Who is online (#105)" at the end. **For the owner:** should someone be able to appear offline? | "add online / active presence" (a screenshot of jvmpharmacy's chat) |

## Who sees the shop's sales (#96): each surface
Owner, 2026-10-25: "they should only be able to see their own sales at all times." core/Grants::shop_sales (super, or
the reports_sales_all grant) decides; Report_catalog::sales_scope / may_open and Bir_catalog::may_open say per report.
- **Why a permission of Reports, not Sales.** Everyone the migration gives it to already holds a Reports grant, so it
  opens no module for anyone (core/Grants::has_module reads permissions.module_id: a Sales one would have opened the
  register for a manager without Sales); and its name starts with reports_, so OSPOS's own LIKE 'sales%' check never
  reads it as Sales either if a shop is copied back. OSPOS has no wording for it, so OSPOS's Reports page lists nothing.
- **Summary and graphical reports of sales** (Transactions, categories, customers, suppliers, items, employees, taxes,
  sales taxes, discounts, payments) and **My Dashboard: not listed, refused.** The engine adds them up over every
  cashier; a summary by customer, category or tax of one cashier's sales is not the report the shop reads, and limiting
  them would mean an employee filter in the engine and its roll-ups for figures nobody asked for. Expenses stays.
- **Detailed Transactions: replaced by "My sales"**, the specific employee report fixed to the person (its list holds
  only them; another employee in the address is refused, and a report snapshot of someone else's sales is not read).
  It is OSPOS's own report: each sale with its lines, the totals and the Update link, as Transactions shows them (no
  Sold by column: it is theirs; no item attribute columns); it opens with Transactions' grant or the Employees report's. **Specific customer, discount and supplier: not listed, refused** (the shop's sales to
  that customer / with that discount / of that supplier's items).
- **Receivings, inventory (Item ratings counts units sold: the ordering's view), expenses: unchanged.**
- **BIR forms:** the X-Reading is per cashier (RMO 24-2023 Annex D-1), so it stays, with their own tape only (screen
  and print); the sales summary (E-1), the sales books, the Z-Reading, the 2550Q and 2551Q need the permission, and so
  does closing a machine's Z-Reading (the shop's day). 2307 and the inventory list keep their own grants.
- **Home:** today (theirs), their own week as the same wave (each day "My sales today"'s figure, Home_remittance), the
  rest as before; Shop sales today, Shop sales last 7 days and Best sellers need the permission (a panel's address
  answers 404 without it). The admin's Shop views (tools/shop-views.php) follow, with shop_sales per person.
- **Daily Sales:** the list, its totals, the payments summary, the export, the Update dialog and Delete / Restore are
  their own sales; another's sale by its address answers "There is no sale with that number." (404).
- **Kept, for the owner to rule:** a sale's receipt and invoice still open by number for anyone with Sales (reprints,
  the chat's sale cards, returns by receipt "POS 123" at the register: operations); a customer's Total Spent and Stats
  (the customer's record); the cash-up's figures (the drawer of the period, OSPOS's shop-wide count); the stock card's
  sale lines (inventory).

## BIR setup checks (#89): which refuse a save and which only warn
Owner, 2026-10-25: "make sure that clients will never have a penalty on BIR. please make sure the setup are correct."
modules/config/lib/Checks.php. A **refusal** is for a value that this save would itself print wrongly on a BIR document
and that the person saving can fix on the same page; it refuses only a save that posts that field, so the shop's other
tabs and steps keep saving. A **warning** is for what the page cannot fix (the items' taxes are in Taxes and Items),
what the shop may not have at hand yet (the setup lets BIR be set later), or what is lawful in some cases. Every
problem, refusal or warning, stays listed at the top of Settings > Tax (and of the setup check) until it is fixed.
Nothing is changed for the shop: no setting, no rate, no customer.
- Refused: **a TIN not in BIR's form** (9 digits, then a branch code of 3 or 5; "-" or spaces between): the BIR receipt
  and every BIR form print it as typed (RR 7-2024 Sec. 6(B)(2): "VAT Reg TIN 123-456-789-00000"); the provider's and the
  signatory's TIN too. An empty TIN is missing (a warning), never refused.
- Refused: **the TIN's own branch code differs from Branch code**: the receipt would print one branch (the TIN as typed)
  and the forms another (Bir_shop takes Branch code).
- Refused: **the BIR receipt in use, or being chosen, without the TIN, MIN, serial no., PTU no. or VAT registration, or
  with a TIN typed without its branch code**: every invoice would lack what RR 7-2024 Sec. 6(B) items 2 and 20 require
  (MIN and serial at the top, PTU at the bottom), and receipt_bir.php says "VAT Reg. TIN" while the registration is not
  set. Refused on Settings > Receipt (choosing it), on the Tax tab (emptying them while it is in use) and in the setup.
  No shop uses the BIR receipt on 2026-10-25, so no shop is held up by it.
- Refused: **non-VAT with Tax 1 / Tax 2 giving every new item a rate** (the items' own taxes): the same tab sets both, and
  a non-VAT seller may not charge VAT (NIRC Sec. 113(D)). Refused when the rate is posted (the Tax tab); listed elsewhere.
- Warned, in stronger words while the sales charge 12% VAT: **VAT registration not set** (if the shop is non-VAT, every
  receipt showing VAT costs that VAT plus a 50% surcharge, Sec. 113(D)). Not refused: Form 2303 may not be at hand, and
  the setup lets it be set later; refused only while the BIR receipt is in use (above).
- Warned: **non-VAT while the items or the tax code charge VAT**, naming each rate to set to 0 (Taxes > Tax Rates, or
  Items' Tax 1). Not refused: refusing the true registration would leave it unset, and the BIR receipt would then say
  VAT REG TIN, which is worse; the fix is in Taxes, not on this page.
- Warned: **VAT-registered without any 12% VAT, a rate other than 12%, every item charged VAT** (medicines the law exempts
  from VAT, NIRC Sec. 109: for diabetes, high cholesterol, hypertension, cancer, mental illness, tuberculosis and kidney
  disease, on the FDA's list), **SC/PWD sales still charging VAT** at a VAT-registered shop (RA 9994, RA 10754; the owner
  kept the switch, #83).
- Warned: TIN or branch code missing; Tax Id (the standard receipts) not the shop's TIN; OSPOS's placeholders
  "Company Name" / "Company Address" as the shop's name or address; a receipt message that calls a slip that is not the
  BIR receipt an invoice (RR 7-2024: only a registered invoice is one); the provider's accreditation past its valid-until
  date (RMC 72-2025: the PTU stays valid, Radiance renews); top withholding agent without Withholding since (Form 2307
  needs it); the inventory method not set while Calc avg. Price is ticked (the list then prints Weighted Average, but
  the POS keeps each item's latest cost, CUSTOMIZATIONS C-016) or set to a method other than FIFO (the list's values are
  latest costs, closest to FIFO).
- Warned, Language and region: a time zone that is not UTC+8 (Asia/Hong_Kong, the shops' setting, is the same clock: no
  warning), a currency other than PHP.
| 2026-10-25 | **The opening cash before selling, and reconciling the drawer at close** (#94). Two settings in Settings > General > Cash count (and in the new-shop setup wizard, the same block): **Ask for the opening cash before selling** (`rpos_cash_open_required`) and the **default opening cash** (`rpos_cash_open_default`, centavos). **Off by default**: no migration turns it on, and a shop with it off sells exactly as before. On: a cashier with no cash count open (opened by them, not closed) sees "Open the cash count first" in place of the sale, with the opening cash (Panimulang cash) filled in from the default; Open writes the cash-up the Cash count screen writes for a new one (OSPOS's own `cash_up` row, never two at once) and the register comes back. It never takes a sale away or traps the cashier: a sale already started is finished first, Return mode and the receipt reprint stay open (both on the card, with Daily Sales), a scan that comes meanwhile is added once the count is open, "super" is never stopped, and opening needs only the sales grant. A count left open from an earlier day is said on the register, not blocking (a night shift goes past midnight). **At close** the Cash count form shows, under Closed Cash (now the cash counted, empty until counted, not prefilled with the expected figure as OSPOS did): what the drawer should hold, line by line (opening + cash sales - cash refunds + In/Out Cash - cash expenses, OSPOS's own close arithmetic, the BIR readings' too), SHORT / OVER in colour and words, the shift's other payments by type (cards, GCash, gift cards, Withholding Tax, Due), and an optional count by denomination (P1000 ... P0.25) whose sum becomes Closed Cash (kept in `rpos_cash_counts`, migrations/0009, additive). Closing needs the cash counted, and a drawer short or over needs a remark (Description). Each count has a slip to print (80 mm or A4) with the figures, the count and who opened and closed it; the list marks each count Open, SHORT, OVER or BALANCED. `cash_up` keeps OSPOS's columns, so the X / Z readings read it as before. **For the owner:** the expected drawer is OSPOS's: the whole shop's cash sales, over whole days unless the shop uses date-and-time (Settings), so a second cashier or shift on the same day (or a sale after closing) counts in every count of that day; should each count take only its cashier's sales between its open and close times? | "we should make the opening cash before operating.", "add in wizard setup. but we need a way to reconcile" |

## BIR forms (#74): how the figures are worked out (INTERPRETATION, for the owner and the shop's accountant to confirm)
BIR's own samples do not add up (the research spec, 1.3 / 1.4), so radiance-pos defines the arithmetic here; each point
is one place in modules/reports/bir to change if the owner, an accountant or the BIR TWG says otherwise.
- **What counts.** POS and invoice sales and returns, as the cash-up and the payments report count them. Suspended
  sales, quotes and work orders are not sales. A sale belongs to the stock location of its first line.
- **SI/OR numbers** (updated by #86). On a BIR machine (Settings > Tax > Machines, "Use on this device"): each completed
  sale, invoice or completed work order takes the machine's next invoice number (RMO 24-2023 Annex F: a running
  number of at least six digits padded with zero; printed with nine, 000000123, as "Invoice No." on every receipt and
  the A4 invoice), in the same transaction as the sale (BEGIN IMMEDIATE, and the file refuses a number twice: two
  cashiers never share one). An edit (the Update dialog) or a re-save keeps the number. A sale canceled, restored and
  completed again (OSPOS's Restore) is issued anew: a new number, added to the grand total again. A shop without a
  machine, a device that is none, and every sale before the shop's first machine: the receipt's own "POS 123", one
  series for the whole shop, as before; the number of a voided one stays its own.
- **Returns** (#86, from RMO 24-2023 Annex F: "Void, cancel, refund and return documents must be with Serial No. ...
  different from the SN series of SI/OR" and "reflect the reference number of the SI/OR being adjusted"). A return
  rung on a machine takes the machine's next RETURN number, its own series, and names the invoice it returns when it
  was rung from a receipt ("POS 123" in return mode: "Return No. 000000004 · Invoice No. 000000120"; rung item by item
  it names none). It adds nothing to the grand total and takes nothing from it: the grand total is the gross sales
  (Z: "Present Accumulated Sales = Previous + Sales for the Day", Sales for the Day = Gross), and a return is a
  deduction ("Less Return", E-1 [14]) of the Z and the day it was rung in.
- **Voids** (#86). Every cancel or delete of a sale is recorded (rpos_voids): when, who (the person who canceled it;
  the register's cancel still moves its stock as employee 0, as OSPOS), its status before, and, for a sale with a
  machine invoice number, the machine and the machine's next VOID number (its own series, naming the invoice). A void
  takes nothing off the grand total. The forms count a recorded void of a completed sale on the day it was voided
  (INTERPRETATION): the sale stays a sale of the day it was rung (it was issued), and on the void's day its net goes
  into Voids [15], its VAT into Other VAT adjustments [21], and its VATable / exempt / zero-rated sales come off that
  day's, so the sale and its void add up to nothing; its payments are in neither day; the X-Reading shows the void
  under who voided it; the SC/PWD books leave it out. A canceled sale without that record (canceled before #86, or a
  suspended sale or quote discarded) is a VOID of the day it was rung, as before. A restored sale's void no longer
  counts in the worked-out forms; a machine's void number and its closed Z stay as they were.
- **Each sale** (centavos, Bir_sales): its VAT block is the BIR receipt's (Sales_print::bir: VATable, VAT-exempt,
  zero-rated, VAT from the sale's tax rows; tested sale by sale). Gross = the shelf value VAT included (quantity x
  price before discounts, plus the VAT an SC/PWD/Solo Parent exemption took off, plus VAT added on top where prices
  exclude it). Every discount is reported net of the VAT inside it, and that VAT goes to the matching "Adjustment on VAT"
  column (SC [17], PWD [18], others [19] = Z's "REG.Disc. TRANS"; NAAC and Solo Parent go to [19], E-1 has no column of
  their own), so gross - discounts - VAT = VATable + exempt + zero-rated. Whose sale it was (SC, PWD, NAAC, Solo
  Parent): the buyer record the sale keeps (#85), else, for a sale from before, the customer's code today.
- **E-1 columns**: [8] VAT Amount = VAT before adjustments (charged + inside discounts + removed by exemptions + on
  voids); [14] Returns and [15] Voids net of their VAT, their VAT in [20] and [21]; 22 = 17+18+19+20+21, **23 = 8 - 22**
  (BIR prints "8-19"), 24 = 6-16-8. [23] VAT Payable is then exactly the VAT the standing receipts charged less the
  VAT returned. NAAC and Solo Parent discounts have their own columns (net of the VAT inside them, as SC and PWD) and
  count in [16] Total Deductions, and on the Z-Reading's DISCOUNT SUMMARY and Less Discount (#85). Sales on manual
  invoices are not recorded ("—"); BIR defines neither Sales Overrun/Overflow nor Total Income ("—"). Only days with
  sales, voids or returns have a row.
- **Grand total, reset counter, Z-counter** (the readings and E-1; updated by #86). On a machine they are the
  machine's own, kept in the shop's file and only ever moved forward inside a sale's or a Z's transaction: the grand
  total grows by each invoice's gross when it is numbered (the gross Bir_sales works out, from the saved rows, in the
  same transaction), and the figures each invoice was issued with are kept with its number, so a sale edited later or
  a customer's SC/PWD code changed later does not change the machine's readings. Past 9,999,999,999.99 (12 digits, 2
  of them decimals) the grand total starts again from 0 and the reset counter steps. A new machine starts at 0. The
  Z-counter steps with each Z closed, never with a reprint. Without a machine (and for the days before the shop's first
  machine invoice) they are worked out from the history, as before: accumulated sales = the running total of Gross
  from the first sale in the file (so before the shop's move to radiance-pos only if its OSPOS history was copied);
  the reset counter = how many times that total passed 9,999,999,999.99 (0 for every shop); the Z-counter = the day's
  number among the days with sales or recorded voids. An edited or deleted past sale changes those, which a real
  machine counter would not: printed on every worked-out reading.
- **Z-Reading**: Net Amount = Gross - discounts - returns - voids - VAT adjustments = what the customers owed (it equals
  Payments Received before cash rounding). **Close the day** (#86, per machine; the Z-Reading's grant reports_sales and
  the cash-up's "cashups": closing the BIR reading is the BIR side of the day close OSPOS gives to whoever counts the
  drawer): the reading since the machine's last Z, from its counters (Z-counter = the machine's + 1; from the previous
  Z's close, or the machine's first sale, to now; beginning / ending invoice, return and void numbers and grand totals
  from the stored counters), stored exactly as it prints (rpos_z_readings, the lines as JSON) in one BEGIN IMMEDIATE
  transaction. A closed Z prints from that stored copy forever: its first print is its own, every later one says
  REPRINT with when (Annex F). Its range is by numbers, not times, so sales and voids after the close belong to the
  next Z, and later edits change nothing in it. A machine's closed Zs are listed on its Z page to see and reprint. A
  shop without a machine keeps the Z-Reading per day, worked out, as before. INTERPRETATION, for the owner: Annex F
  says no sale of the same business date may follow its Z (24-hour shops excepted); radiance-pos lets the register sell
  on and puts those sales in the next Z. **X-Reading**: one per cashier per day (the sales they rang), per machine
  when the shop has machines (that machine's numbers that day). The drawer lines come from the day's cash-ups (the
  cashier's own on an X); SHORT/OVER = the saved drawer count - what the cash-up's own arithmetic expects (opening +
  in/out + cash payments - cash expenses; cards; checks); without a cash-up "—". Cash-ups are shop-wide, so a reading
  for one stock location, or for one of several machines, shows no drawer (a shop with one machine shows its drawer).
  The readings list every payment type on its own line by its name (a new one, such as "Withholding Tax", too).
- **E-1 per machine** (#86; BIR's E-1 is per MIN): with a machine chosen, each day's row comes from the machine's
  documents numbered or voided that day, each with the figures it was issued with, the grand total and reset counter
  after the day's last invoice, and the Z-counter of the Z the day's last document belongs to. Days before the shop's
  first machine invoice are worked out for the whole shop (remark "worked out, whole shop"). "Whole shop" is still
  offered, worked out from every sale as before (it holds sales rung on a device that is no machine).
- **This device** (#86): "Use on this device" sets a cookie for this shop only (its own name and path), HttpOnly, for
  400 days (the most a browser keeps one) and renewed each time the register opens, signed with HMAC-SHA256 under a key
  derived from the shop's ENCRYPTION_KEY (its .env; the System tab's passwords use the same secret) and carrying the
  machine's own device token, so it cannot be made, changed into another machine's, or kept by a device after another
  was set. A shop whose .env has no ENCRYPTION_KEY cannot set a device (Settings says so). The register shows the
  machine's name; on a device that is none, in a shop with machines, whoever holds the config grant sees a notice.
- **Special sales books** (#85): a sale is in the book of the code its buyer record keeps (SC, PWD, NAAC, Solo Parent),
  with the name, ID number and TIN the cashier confirmed; a sale from before the records is in the book of the
  customer's code today, with no ID number ("—") and the customer's name and Tax Id. Voids are left out; a return is
  listed with a remark (a return by receipt under the sale's own buyer). SC, PWD and Solo Parent books: a sale with no
  tax rows was VAT-exempt ([6] = the VAT removed, [7] = [5] - [6], [9] = [7] - [8]); one with VAT charged (the exemption
  setting off) shows the VAT inside its price, 0.00 exempt and a remark. Discount 5% / 20% by the line's own percent
  (SC/PWD), one Discount column (NAAC, Solo Parent); a line not at the code's percent (20%, Solo Parent 10%) is
  remarked. NAAC (Annex E-4, BIR's own numbering without [6] or [7]): the sale keeps its VAT, so [5] Gross
  Sales/Receipts = the shelf value with its VAT, [8] Sales Discount = the discount as rung, [9] Net Sales = [5] - [8] =
  what the buyer paid. Solo Parent (Annex E-5): BIR's template has no VAT columns, so VAT Amount and VAT Exempt Sales are
  radiance-pos's own, unnumbered, as in E-2; the child's name and birth date are the sale's, Age of child in whole years
  on the sale's day.
- **2550Q**: 31A = the quarter's VATable sales after discounts and returns; 31B = 12% of 31A as the form computes it
  (the receipts' own VAT is shown beside it). Purchases come from receivings at COST (packs x pack size x cost, less
  discounts): from a VAT-registered supplier (Suppliers' BIR fields) the cost is taken as VAT-inclusive, each receiving
  split 100/112 into 44A and 12/112 into 44B; a non-VAT supplier's go to 48A; no supplier or no VAT registration set:
  listed as not classified, left out. Item 53 is a suggestion (the exempt share of sales x all input tax). Lines the POS
  cannot know are marked "Type it in eBIRForms" and count as 0 in the calculated lines.
- **2551Q**: Taxable Amount = what the customers owed after every discount on the receipt (SC, PWD and Solo Parent
  discounts come off; an NAAC sale's discount is added back: "shall be included for purposes of computing the three
  percent (3%) Percentage Tax", RR 13-2020)
  less returns; the rate by the sale's date: 1% from July 1, 2020 to June 30, 2023, 3% otherwise (ATC PT010).
- **2307**: per supplier per quarter from receivings on or after "Withholding since" (Configuration > Tax). The income
  payment is the receiving's cost net of VAT for a VAT-registered supplier, the whole cost otherwise (RR 2-98 not read);
  the tax per code = (the quarter's payments x the code's rate), rounded once. WI/WC850 (1/2%) only from October 10,
  2025 (RR 24-2025); earlier receivings of such a supplier are at WI/WC158 (1%). "Regular supplier" = 6 or more
  receivings this year up to the quarter's end or last year, or one of P10,000 or more: shown, not used to leave anyone
  out. A TIN typed with a 3-digit branch code is padded to the 5 digits BIR uses now ("000" -> "00000").
- **Inventory list**: the stock as of the day = today's stock less every ledger movement after it; unit price = the
  item's cost price today (no cost per day is kept); TOTAL COST = UNIT PRICE x QUANTITY; every location code O (owned:
  no consignment is recorded); the valuation method from Configuration > Tax, else "Weighted Average" when the shop
  averages received costs (Settings > General); kits, services and "no stock" items left out; negative stock listed and
  counted on the page.
- **Wording**: BIR's labels (column titles, form items, the readings' lines) stay in English in both languages, as the
  BIR receipt's legal wording (Q21); everything around them follows the language.

## Money behaviour (owner, 2026-10-21: "fix all that if necessary")
The golden master (tests/golden, 390 recorded OSPOS sales) found OSPOS money bugs. Most are upstream bugs: the
latest upstream release (3.4.2) still has 1, 3 and 4. They were fixed in RadOSPOS fb1918e, and radiance-pos does
the same; the fixtures are recorded from fb1918e:
1. Gift cards / reward points are charged, and cash is rounded, on the real total: VAT already inside the price
   is not added again.
2. An overpayment with no Cash line saves (the change row has cash_adjustment 0).
3. The sale total is rounded half up to the currency, as the sales list and reports show it.
4. A suspended sale charges its gift card / points once, and earns its points once.
5. Points are earned on what was paid (payments less change, without points spent).

**SC/PWD:** by default it is a plain 20% customer discount, with VAT still charged as today (the owner: "just
let them be just charge still the clients will be mad... make it a checkbox a user can enable"). The shop
setting `sc_pwd_vat_exempt` (Settings > Buwis, off) makes an SC/PWD sale VAT-exempt the BIR way: each price
loses the VAT inside it, then the 20% comes off (112.00 -> 100.00 -> 80.00). A return by receipt keeps the
VAT-free price. SC/PWD is Radiance's own feature; upstream OSPOS has none. (#85) The same setting exempts Solo
Parent sales (10%); NAAC sales (20%) always keep their VAT (RR 13-2020).

## Provisional answers to the register's open questions (CUSTOMIZATIONS.md)
The owner said "proceed until finished" (2026-10-21) while these were still open. The build follows the
recommended answer below until the owner says otherwise; each change is one place to revisit.
- Q1 Due / Check: not offered at the register (as RadOSPOS today).
- Q2 CHANGE AMOUNT 0 and an empty tender box until paid: kept (Radiance's register).
- Q3 Item # in the carts: the barcode (item_number), falling back to the id.
- Q4 Reprint number: "POS 123", scannable for a return (fix).
- Q5 BIR receipt: VAT from the sale's real tax rows, VAT-exempt sales (SC/PWD setting) shown as exempt.
- Q6 Receivings receipt: returns and requisitions print their lines (fix).
- Q7 Receiving prices: overwrite cost and retail as RadOSPOS release does; the default receivings discount is
  saved as applied (fix).
- Q8 Group A shops: the release behaviour (above).
- Q9 Expiry dates: kept on any item that has one; no new report yet.
- Q10 SC/PWD: 20% percent discount (never a fixed ₱20), with the optional VAT exemption (see Money behaviour).
- Q11 My Dashboard, Q16 My Remittance: the same figures as Summary / Daily Sales.
- Q12 "My Employee Remittance" report link: dropped.
- Q13 Item ratings: today included, completed sales only, deleted items left out (fix).
- Q14 Inventory Summary: as RadOSPOS today (Total Forecasted Profit, no low-sell quantity).
- Report tables (owner, 2026-10-22): slim one-line rows, and the Comments column hidden by default (still in the column chooser), as RadOSPOS 8496173. The radiance-pos report screens follow it.
- Q15 Tax in reports with tax_included = 0: upstream's figures (tax added to the total). **Profit: OWNER DECIDED 2026-10-22: profit = total − cost in every report, the tax is never deducted** ("WHY ARE YOU DEDUCTING TAX ON THE PROFIT??? AGAIN TAX IS JUST SUGGESTIVE"; RadOSPOS 4fa2c5f, live on every client): detailed/specific reports total − cost, summary reports sold-for (after discounts, with cash rounding) − cost.
- Q17 Kill switch: the username "super"; the message follows the language.
- Q18 Order integration: dropped. **Owner, 2026-10-23: "depcreated delete it"** (removed from RadOSPOS too, #78).
- Q19 Logo on save: kept unless removed with its button (fix).
- Q20 End of life in radiance-pos: no banner, never read-only; linked mode and the Store bridge stay for a
  staying shop that later moves.
- Q21 Hard-coded English: translated, except the BIR receipt's legal wording.
- Q22 Over-long values: the copy keeps the full text.

## SQLite: what it means for the build (measured on the Hostinger account, 2026-10-21)
The host fits: local ext4 disk (file locking is safe), PHP 8.5 has pdo_sqlite with SQLite 3.53.4.

| Same POS workload | Hostinger MySQL | SQLite (WAL) |
|---|---|---|
| open a connection | 1.34 ms | 0.06 ms |
| one item lookup | 0.05 ms | 0.006 ms |
| save one sale (5 lines + stock, own commit) | 0.74 ms | 0.14 ms (`synchronous = NORMAL`); 1.2 ms with the owner's `FULL` |
| daily totals / top items report, 200k lines | 175 / 247 ms | 91 / 405 ms |

Rules that follow:
- **Every write that a cashier waits on takes the lock first** (`BEGIN IMMEDIATE`), so it never fails half-way on a lock upgrade.
- **Bulk writes commit in small batches and pause between them** (about 200 rows, then about 20 ms). Imports, bulk edits, the Store sync and the OSPOS copy all follow this. Measured: an import done as one transaction, or in batches with no pause, held a cashier's sale for 4.2–4.8 s, close to `busy_timeout = 5000`, after which the sale would fail. With the pause the slowest sale took 60 ms. Reports kept running normally (about 100 ms) during writes, because WAL lets readers and the writer work at the same time.
- **Money is stored as whole centavos (INTEGER)**, and quantities as thousandths, matching OSPOS's DECIMAL(15,2) and (15,3). SQLite has no exact decimal type: its REAL is binary floating point (ROUND(2.675, 2) gives 2.67, where MySQL DECIMAL gives 2.68), so totals could not match OSPOS to the centavo otherwise. Arithmetic is done in PHP on integers, and formatting happens only for display.
- **Moving a shop = copying its OSPOS data** (MySQL to SQLite, in batches). The copy is rehearsed on a database copy first and checked: record counts, then every sale's stored totals. The old folder then becomes read-only. **Going back** uses the reverse export (SQLite to the OSPOS tables), part of the same kit, so sales made after the move are not lost.
- **Rows whose parent is gone are carried as they are** ("i cannot decide as long as data persists. non nego."). OSPOS's MySQL let them in; a read-only scan on 2026-10-21 found them in 6 of the 23 client databases (amaris: 1,846 stock movements and 1,835 stock rows of deleted items; hss: 3,210 stock movements, 3 grants of missing permissions; lr: 2 employees without a person row, 2 notice recipients, 49 attribute links; dscript: 2 grants; reign: 3 items of a deleted supplier). The copy keeps them byte for byte and proves `PRAGMA foreign_key_check` finds exactly those rows. SQLite then checks keys on every new write, so no new one can appear; reports join to the parent, so they stay out of reports exactly as in OSPOS.
- **Backups:** Hostinger's file backup can copy the file mid-write. Each shop therefore gets a nightly consistent snapshot (`VACUUM INTO` a dated file, the last 14 kept: `deploy/snapshot-all.sh`, Hostinger cron 18:00 UTC = 02:00 Manila) plus an off-box copy: `tools/pull-snapshots.sh` run from a machine outside Hostinger copies each shop's newest snapshot, checks its size and `PRAGMA integrity_check`, and keeps 30 per shop.
- The Rust report engine reads the shop's file directly.
- The forked `modules/db/Db.php` changes accordingly: the settings above on each connection, no persistent connections (opening costs 0.06 ms), `PRAGMA table_info` instead of `SHOW COLUMNS`, and `BEGIN IMMEDIATE` instead of `SELECT … FOR UPDATE`.

- **Date range calendars** (2026-10-23): every date range field opens RadOSPOS's daterangepicker again (presets, Apply /
  Cancel, start and end boxes over two calendars, 2010-01-01 to today, time selects for a shop reporting by date and
  time). One difference on purpose: OSPOS lists "Su" twice in the calendar's day names (daterangepicker.php passes eight),
  which draws an empty eighth column; radiance-pos draws the seven days.

## Fixed on purpose (security / data integrity, going forward)
- reCAPTCHA is checked **before** the password (OSPOS signed the person in first; a failed reCAPTCHA still left a session).
- A new session id on signing in (`session_regenerate_id`); per-shop cookie name and path; HttpOnly, SameSite=Lax, Secure on https.
- CSRF on every write, checked before any handler runs (modules/guard).
- An unknown username takes as long as a wrong password (no way to probe which usernames exist).
- **Items** (modules/items, 2026-10-22):
  - Deleting an item puts EVERY location's stock ledger back to zero (positive and negative), matching the quantities it zeroes; OSPOS reset only the first location with positive stock, so the other ledgers no longer matched the stock.
  - Bulk Edit writes only the form's own columns (OSPOS let any posted field into the UPDATE, `deleted` included) and no longer loses bulk tax changes.
  - Bulk Edit on a destination-tax shop shows the Tax 1 / Tax 2 rows as OSPOS but the save ignores them (OSPOS wrote `items_taxes` there only for a percent of exactly 0 or 1, a loop bug, and writing them would change totals when prices include tax). **Owner, 2026-10-23: keep it so.**
  - CSV import writes the stock DIFFERENCE to the ledger (OSPOS wrote the new total as if it were a movement), accepts an item's own barcode on update, does not stop at an empty location column, and accepts text and checkbox attributes (OSPOS refused those rows).
  - A barcode already used by another item is refused on the server too; a kit edited by someone without the kit grant stays a kit; a receiving quantity of 0 becomes 1; an amount with more decimals than the column holds is refused, never rounded.
  - Pictures get a sanitized unique file name; "Remove image" takes effect on Save (OSPOS removed it with a plain link, a GET).
- **Settings** (modules/config, 2026-10-22):
  - A new stock location is granted only to the employees who already hold that module (items, sales, receivings); a renamed location keeps exactly who had access. OSPOS granted a new or renamed location to EVERY employee, which quietly opened Items, Sales and Receivings to everyone. A name that would collide with an existing permission (e.g. "delete" → `sales_delete`) is refused; only person 1 saves locations (C-033).
  - A field the page disabled keeps its stored value (OSPOS saved it empty: on the pgt copy `default_tax_1_rate`, `invoice_type` and `line_sequence` had already been wiped); an unticked box saves '0' or '', never NULL; text is stored exactly as typed, up to OSPOS's 500 characters (a longer value is refused, OSPOS cut it).
  - The SMTP and SMS passwords are never sent to the page; a blank field keeps the saved one (OSPOS printed the encrypted value, so every save encrypted it again).
  - A bad logo blocks the whole save (OSPOS saved the text and reported the upload error afterwards).
- **Cashier** (modules/sales, 2026-10-22):
  - Only a SUSPENDED sale can be resumed. RadOSPOS resumed any sale id, so resuming a completed sale and completing it again took its stock twice.
  - Complete is accepted only when the register on screen offered it: a line edit arriving with the Complete click could otherwise save a sale whose payments the edit had just cleared.
  - A posted price is ignored without the items + sales_change_price grants (the server checks, not only the page).
  - The invoice / quote / work-order counters ({CO} {SCO} {YCO} {QCO}) are counted in SQL, not by reading every sale.
- **Customers, suppliers, employees** (modules/customers, suppliers, employees, people; 2026-10-22):
  - Customers: the server keeps the discount to the stored value or the SC/PWD code's 20% (OSPOS saved any posted discount); an SC/PWD discount is always PERCENT (Q10), so an SC customer stored as Fixed (pgt customer 7) becomes Percent when next saved; the creation date and "added by" come from the stored row, never the post; a package or tax code the form did not show keeps its value (OSPOS saved NULL over it); an id that is not a customer creates a new one.
  - Customer CSV import: a bad gender, discount or discount type fails the line (MySQL stored 0, so a blank gender became F); a duplicate email fails even with a new account number; Windows-1252 cells are decoded (ñ survives); MailChimp gets the last name as the last name (OSPOS sent it as the status).
  - Suppliers: a duplicate account number gets a message (OSPOS failed on the unique key); required fields and the email format are checked on the server.
  - Employees: nobody can grant a permission they do not hold (taking one away stays allowed); only person 1 changes the username or password of an employee holding permissions the editor lacks (a reset could otherwise take over a stronger account); only person 1 opens or saves person 1, and neither person 1 nor yourself can be deleted (C-031, C-032); permissions the form does not list keep their grants; locations whose name has a space or dot keep their grants (PHP renamed OSPOS's field and lost them); a password over 72 bytes is refused (bcrypt would cut it); the username is trimmed.
  - Over-long values are refused everywhere, never cut.
- **Daily Sales and the sale Update dialog** (modules/sales, 2026-10-22):
  - Changing, deleting or restoring a sale needs `reports_sales` (+ `sales_delete` for delete/restore), checked on the server; RadOSPOS let anyone with the Sales module change any sale.
  - A payment is changed only if it belongs to the sale being edited (RadOSPOS updated any posted payment id); saving never deletes a payment (RadOSPOS deleted every 0.00 payment, which is the change row of a GCash sale, so saving just a comment moved 95.00 in the day's payment summary); a payment keeps its type when the dialog no longer offers it (old Due/Check/Debit Card payments became Cash); the new payment's amount is read as an amount.
  - The invoice number is kept when invoices are off (RadOSPOS saved NULL over it) and is checked unique; a date that does not parse is refused; the customer and employee must exist; a sale whose customer changes takes its reward points with it; the whole save is one transaction.
  - Restore takes only a canceled sale (RadOSPOS turned any sale suspended, so a completed sale could be completed again and take its stock twice); a "Deleted" filter makes Restore reachable from the screen.
  - Discarding a quote / work order is a POST; mail headers cannot be extended (line breaks dropped from subject and sender, an address containing one refused).
  - KEPT as OSPOS, for the owner to decide: a deleted sale keeps its gift card payment charged and its reward points earned/used; "GCash" as a refund type changes nothing (OSPOS treats only refund types containing "Cash" as cash).
- **Taxes, item kits, attributes** (2026-10-22):
  - Tax codes are saved by id (RadOSPOS keyed them by text, so a rename soft-deleted the old code and orphaned its rates); a tax code, category or jurisdiction in use (by a rate, a live item or customer, or the shop default) is not removed (RadOSPOS removed it and the item's next save dropped its tax category, so its VAT); a rate is saved exactly as typed or refused (RadOSPOS saved "abc", "1,2" or > 10^14 as 0 and rounded extra decimals); a second rate for the same code, category and jurisdiction is refused (both would be charged). The last two refusals are new: owner to confirm.
  - Kits: a kit and its items save in one transaction; quantities keep their decimals (RadOSPOS showed 1.5 as "2" and saved that); adding an item already in the kit adds 1 to its quantity; a kit item can be cleared; the form reads only the kit's own items.
  - Attributes: removing a dropdown value removes only that dropdown's choice and the items' links to it (RadOSPOS deleted the shared value row, cascading into other attributes and past sales/receivings); a type conversion happens only if every item value converts; a crafted post cannot change a locked type; DROPDOWN to TEXT stays refused as in RadOSPOS (owner to decide whether to allow it).
- **Gift cards, expenses, expense categories, cash-ups** (2026-10-22):
  - Gift cards: a number already used (deleted cards and other letter case included) gets a message; the random retry returns the free number (RadOSPOS's retry returned the taken one); a saved card cannot lose its number; series numbers are checked on the server; emptying the Customer box unlinks the card; only an existing customer can be linked.
  - Expenses: the date is read strictly; a payment type, category, supplier or employee the dropdown no longer offers stays on the expense (RadOSPOS switched it to the first option); posted ids must exist; a blank tax saves as 0.00 (strict SQL failed the save); the supplier name is escaped in the page's script.
  - Expense categories: a name already used gets a message. Cash-ups: Total is recomputed on the server from the saved amounts (RadOSPOS saved whatever the read-only field posted); dates read strictly; employees must exist.
  - Amounts are exact everywhere: more than 2 decimals or "12abc" is refused (RadOSPOS read "12abc" as 12 and rounded extra decimals).
  - Module grants match the permission's own module (core/Grants::has_module): the "expenses_categories" grant alone no longer opens Expenses (a name-prefix match did), and the "expenses" grant alone opens Expenses (RadOSPOS refused it). A grant of a permission that no longer exists counts for nothing.
  - KEPT as OSPOS, for the owner to decide: an expense paid by GCash is subtracted from the cash-up's Closed Cash (RadOSPOS matches any type containing "Cash") while GCash sales do not count as cash; 0.00 gift cards, expenses and cash-ups can be saved.
  - Cash-up closing figures equal RadOSPOS's own SQL + arithmetic on every day with sales of pgt (736) and rpm-trece (990), in date and date-time mode.
- **Receivings** (modules/receivings, 2026-10-22):
  - Posted cost/SRP are ignored without `receivings_change_price` + Items, or in a requisition, and cost is not sent to the page for people who may not see it (C-111); only offered modes and the person's own locations are taken (RadOSPOS took any destination); edit / save / delete need `reports_receivings` (RadOSPOS let anyone with Receivings change or delete any receiving); delete always puts the stock back (RadOSPOS's `/delete/<id>/0` skipped it).
  - Notices are written inside the receiving's transaction (RadOSPOS posted them even when the receiving failed), names escaped (C-112); a reprint uses the saved prices and no longer empties the receiving in progress (C-022); quantities show all their decimals (RadOSPOS showed 1.5 as "2" and the next edit received 2); a stale or repeated Finish redraws instead of saving twice; over-long description/serial/reference are refused (RadOSPOS failed the whole receiving in strict mode); the edit dialog refuses a bad date and unknown supplier/employee.
  - For the owner: a requisition keeps the pack shown on the line (RadOSPOS reapplied the item's pack and moved more than the screen showed); the default receivings discount is saved as applied in the cart (Q7; RadOSPOS saved 0); a reprint lists lines newest-first like the first print (RadOSPOS's reprint followed item id by accident).
  - Saved rows equal RadOSPOS's on every compared scenario (plain receive with cost/SRP change, pack + serial + expiry, return, receive without the price grant, average cost on, return of a whole receiving, edit, delete).
- **Top bar, Profile, notices, My Remittance, messages** (2026-10-22):
  - Profile: the password change works on the signed-in account only, rules on the server (8..72 bytes, repeat, new differs), as RadOSPOS 8281262; the employee's own language applies on every page and right after sign-in (C-099); another person's id in profile / notice / remittance addresses is refused.
  - Notices: the form's rules run on the server (category, required fields, current employees only, a location the author holds, no cutting of long text); editing an EMPLOYEE notice keeps its recipients (RadOSPOS emptied them when the form opened); saving sets exactly the new recipients; the employee picker lists every current employee (RadOSPOS: the first 5 by last name, deleted ones included); acknowledging is for a recipient, once, the receiving taken from the notice's own title, notice + receiving in one transaction; titles print as safe HTML (C-112); sorting by location works.
  - My Remittance's two tables no longer share `id="table"`; the SMS dialog's digits-only phone rule is checked on the server.
  - KEPT as OSPOS, for the owner to decide: acknowledging needs the Notices grant (a cashier sees the button but is refused); My Remittance's figures are RadOSPOS's own (item lines only, no tax, every discount taken as a percent: pgt sale 1088's ₱0.18 fixed discount comes off as 0.18%), not Q16's "same as Summary / Daily Sales"; **SMS: RadOSPOS's Sms_lib sends nothing (both gateways are commented out) yet says "successfully sent"**; radiance-pos does the same, with `RPOS_SMS_CAPTURE=<folder>` writing what would go out.
  - Compared with RadOSPOS: 9 notice-board views (122 cards) identical; safe HTML byte-identical on all 1,934 stored titles/messages + 18 crafted; My Remittance equal on all 390 employee-days of pgt (390 branch rows, 3,328 payment rows).
- **Barcodes** (modules/barcodes, 2026-10-22): Code 128 with an odd number of digits encodes the exact digits (RadOSPOS put a 0 in front, so item 123 scanned as "0123" and the register did not find it); "1.5", "-12", " 12" use code set A/B (RadOSPOS drew digit pairs that read back as garbage); a character a set lacks switches sets (RadOSPOS drew a space); a character no set holds prints a message in that one label (RadOSPOS stopped the whole page); a too-narrow width widens the picture; generate-if-empty never writes a number another item already has; the sheet is a POST with CSRF (RadOSPOS wrote numbers on a GET); licences are shown whole. Sheets are pixel-identical to RadOSPOS's on the compared settings.
- **Radiance integrations** (2026-10-22): the Store bridge (radiance_sync) gives byte-identical JSON/CSV to RadOSPOS at Store's page size (38/38 tables), sends no cookie and keeps no session (RadOSPOS's sess_destroy signed out any browser calling it), runs query_only after the nonce, and orders rows inside a key group by the rest of the primary key; linked mode refuses what RadOSPOS refuses (C-076); no read-only phase or EOL banner in radiance-pos (Q20). For the owner: the sign-in "pay your subscription" notice shows only for application_status exactly '0' (RadOSPOS also for '' or any non-number), and a shop with no application_status row counts as paid (RadOSPOS blocked everyone but super).
- **Reports (rpos-report, 2026-10-23)**: the Rust engine reproduces RadOSPOS 17ace1a's figures exactly (0 differences on 1,133 pgt runs, 1,257 hss runs and the 2-year hss runs; 1.4 M + 5.4 M + 3.9 M displayed figures), including the owner's profit rule and the After tax line; the same bytes at 1, 2 and 3 threads and with or without roll-ups (checked after edits on dirty days too). Where OSPOS fails (154 hss runs: "table sales_items_taxes_temp is full" on long ranges; the payments chart for one location: SQL error) the engine answers. OSPOS figures that look wrong, reproduced as they are, **for the owner to decide**: Summary discounts (percent) ignores quantity (hss 2025 20% row ₱6,792.20 vs ~₱67,566 of 20% × qty × price; 9,461 of 9,756 percent lines have qty > 1); the customers / suppliers / items / categories / employees summary TOTALS include lines their rows leave out (no customer, no supplier, ...); Specific customer's "Cash" filter also keeps GCash sales (LIKE '%Cash%'); Summary items shows the item's current price, not the price sold at; Item ratings miss items sold in the last 30 days but not the last 7, list never-sold and deleted items, leave today out and count canceled/suspended sales; Summary taxes with a fixed discount mixes q×(p−d) and q×p−d; the dashboard treats every discount as a percent and counts sales at exactly midnight after the end date; the page rounds half even where the database rounds half up (492,211.745 → ₱492,211.74). Full list: reports/README.md.
- **Report speed** (hss, throttled laptop): 2-year Summary sales OSPOS 62 s (fails at MariaDB's default heap) → rpos-report 3.3-5.0 s live, 84 ms rolled up; 2-year Detailed sales OSPOS 2,615 s / 1.6 GB → 10.9-12.1 s. Roll-ups: nightly `deploy/rollup-all.sh`; first build of hss's 3 years 87-119 s, a quiet night 0.05 s.
- **Report screens** (modules/reports, 2026-10-23; report CSVs lost their BOM the same day, owner: match OSPOS): every RadOSPOS report, drawn from rpos-report; on pgt 35 of 47 pages identical cell for cell, the other 12 differ only in the order of rows with EQUAL sort keys (engine id order vs MariaDB's, which itself changes between runs), payment order inside one multi-payment cell, "Showing 0 to 0" on empty reports, and the date field showing the URL's real end date. Exports saved as tableExport.<type> and byte-identical with RadOSPOS's tableExport output (JSON, XML, TXT, SQL, MS-Excel, CSV), except: no empty edit column, an empty detailed report has no row (RadOSPOS writes a row of empty cells, its message dropped with the detail column); PDF = a print view the browser saves. For the owner: Sales Taxes and Expenses reports need their own listed grants (reports_sales_taxes, reports_expenses_categories; RadOSPOS opened them with reports_taxes / reports_categories); figure columns RadOSPOS sorted as TEXT ("₱3.00" after "₱177,365.11": payments, discounts, dashboard, rating %, quantities ≥ 1,000) sort by value; report edit links only with reports_sales; column choices remembered per employee. The engine's answer is cached per person for 2 h in tenants/<slug>/cache/reports so paging and sorting a 2-year report is quick (hss 2-year detailed sales 7.5 s first, ~1 s per click).
- **Display rounds half to even** (core/Money::format, format_quantity), as OSPOS's ICU formatting does (8.5 with no quantity decimals shows "8"); arithmetic stays half up.

## Shop modes from the admin (owner, 2026-10-25: "allow maintenance / ban / pay balance modes")
admin.radianceph.com (POS v3) writes `run/modes/<slug>.json`; radiance-pos reads it on every request (core/ShopMode).
The rulings, asked and answered on 2026-10-25:
- **Maintenance: "Full stop, Radiance gets in".** Every page answers "We'll be right back" (503), those signed in too:
  their next page shows it and their session is kept, so they go on where they were when it ends. Only the "super"
  account signs in (the page's "Radiance sign-in" button opens the form at `login?radiance=1`).
- **Ban: "Closed, data kept".** Every page says the account is closed (403), those signed in are signed out, only
  "super" signs in. Nothing of the shop is touched (its file, uploads, backups); lifting the ban opens it as it was.
- **Pay balance: "Banner, then lock on a due date", with "number 1 + mop and qr".** A bar on every page and on the
  sign-in page: the amount, the due date, and How to pay (the ways the admin wrote and the payment QR). Everyone keeps
  working until the due date; INTERPRETATION: the lock starts the day after the due date (the due date itself is still
  a day to pay), in the shop's time zone. Then new sign-ins are refused as OSPOS's subscription switch does ("Please
  pay your subscription to continue using POS!"), "super" still signs in, and people already signed in keep working
  (the switch's own rule, C-051).
- INTERPRETATION: the Radiance Store bridge (radiance_sync) is Radiance's own and stays open in every mode, as it does
  under the subscription switch.
- The old switch (app_config application_status) is unchanged and still works on its own.

## Who is online (#105): how it is carried, and what it costs
- **The heartbeat (chosen).** public/js/rpos-presence.js sends POST chat/presence every 65 s while a POS tab is in view,
  once per browser for all its tabs (the time of the last beat is kept in localStorage), and every 30 s while the chat
  is open (that one also brings back who is online, for the dots and words). modules/chat/lib/Chat_presence::touch reads
  the person's row first (a WAL read takes no lock) and writes only a row a minute old: at most one write per person per
  60 s, never for "super", a deleted employee or someone who is not an employee. The request lets the session go at once
  without saving it (the sign-in's 2-hour idle time is not reset by a beat), waits at most 200 ms for the file (a file
  busy saving a sale skips this beat; the next one writes) and never fails a page.
- **Measured** (this laptop: PHP's built-in server, a synthetic shop file on ext4 with the owner's PRAGMAs): a beat inside
  the minute costs 0.1 ms of database time; a beat that writes 13.7 ms (p99 20.5 ms), nearly all of it the commit's fsync
  (synchronous = FULL); over HTTP 5.4 ms a beat, 5.1 ms asking who is online. A cashier's sale waiting for the write
  lock: 0.03 ms without beats; 0.23 ms mean, 3.2 ms p99, 8.3 ms max with beats 50 times a second (about 3,000 people's
  worth; a shop has a handful).
- **The account's load.** Each browser with a POS tab in view: about one request a minute (two more while its chat is
  open). 150 such browsers across the shops: about 2.5 requests a second of ~5 ms, roughly 1% of one PHP worker against
  the account's 200 entry processes. A shop with 5 people online: 5 writes a minute, its file's write lock held about
  70 ms a minute (0.1% of the time).
- **The live hub could carry it (not chosen now).** The hub (live-hub/server.mjs) knows which people of a shop hold a live
  line, so presence could cost posv3 no request at all, and tools/live-forward.php could write a shop's online people in
  one write a minute per shop instead of one per person. Not now: the line is held by one tab per browser and stays 60 s
  after the tab is hidden, and a phone that drops off the network leaves a half-open line the hub notices only when a
  write to it fails, minutes later, so "Online" would linger; the hub runs on the VPS and cannot write the shop's file,
  so the forwarder would have to open every shop's file for writing (it is read-only by design); the rules ("super",
  deleted employees, who may see whom) would be repeated in Node; shops on posv3's own line (the hub unreachable) need
  the PHP beat anyway; and it needs a hub release on the VPS. The cost measured above is small; if posv3's request count
  ever matters, the hub can take the beat over (the screens then send nothing, the forwarder writes each shop's online
  people once a minute).
- **For the owner:** a beat that writes waits on one fsync because of synchronous = FULL (the owner's setting). For this
  table alone, the beat's own connection could use synchronous = NORMAL (WAL: the file stays consistent; only the last
  beats could be lost in a power cut), making that write about 0.1 ms. Allowed?
