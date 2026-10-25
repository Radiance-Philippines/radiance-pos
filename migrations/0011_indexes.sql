-- radiance-pos migration 0011: indexes for the screens that read the most rows on a big shop (owner, 2026-10-25: "hire an
-- senior dba primarily focused on indexing and optimizing sqlite database / queries / tables", "pls optimize all tables
-- not just roll ups"). Additive only: new indexes, every one IF NOT EXISTS; no table, column, trigger or OSPOS index
-- changes, so tools/export-ospos.php copies back exactly as before. No ANALYZE: the shops have no sqlite_stat1 and keep
-- SQLite's default plans (statistics changed other plans for the worse, and PRAGMA optimize would write them).
-- Measured on a copy scaled to the biggest shop (161 MiB, 2 years, 133,080 sales, 318,680 stock moves, 11,473 items,
-- 3 locations), SQLite 3.53.4 as on the host: "warm" a query on an open connection, "cold" the file not in memory.
-- Building all five there: about 0.2 s of index sorting plus the commit's write of ~14 MB (0.4 to 1 s on this laptop's
-- disk); a cashier's sale waits that long at most (busy_timeout is 5 s).

-- Items list with a date range (Items_list's EXISTS on inventory: every item's moves in the range, count and page) and
-- the stock card (Items::count_details: an item's moves at a location, newest first): one seek per item instead of
-- reading each item's whole history. Items list "today": 225 -> 8 ms warm (cold 720 -> 44 ms), each of its 2 queries;
-- stock card of the busiest item: 23 -> 1.6 ms.
CREATE INDEX IF NOT EXISTS "inventory__trans_items_trans_date" ON "inventory" ("trans_items", "trans_date");

-- A cashier's own sales of a day (Home "Today", My Remittance: Home_remittance's lines and payments by employee_id and
-- sale_time): the day's sales of that cashier, not all of them since the shop opened. Cashier with 43,540 sales: 16.6 ->
-- 0.05 ms warm (cold 50 -> 6 ms), each of the 2 queries; the report engine's specific_employee reads by it too.
CREATE INDEX IF NOT EXISTS "sales__employee_id_sale_time" ON "sales" ("employee_id", "sale_time");

-- The top bar's Notice badge on every page and every live event (core/Badges: COUNT and MAX of a person's notices after
-- the one they saw) and the notice lists: from the index alone. Badge: 2.4 -> 0.3 ms warm; newest notice 1.8 -> 0.01 ms.
CREATE INDEX IF NOT EXISTS "notice_persons__person_id_notice_id" ON "notice_persons" ("person_id", "notice_id");

-- Home "Expiring" (Home_dashboard::expiring: receiving lines whose expiry date is in the window): the window's lines,
-- not every receiving line. 13 -> 3 ms warm, each of its 2 queries.
CREATE INDEX IF NOT EXISTS "receivings_items__expiration" ON "receivings_items" ("expiration");

-- The register's Suspended sales (Sales::suspended, sale_status = 1 written in the SQL): only the suspended sales are in
-- this partial index (a few rows), so the list never reads every sale. 5.8 -> 0.14 ms warm.
CREATE INDEX IF NOT EXISTS "sales__suspended" ON "sales" ("sale_id") WHERE "sale_status" = 1;
