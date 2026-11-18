-- radiance-pos migration 0075: a table's order (#392, docs/KITCHEN.md section 6 "M2", task T5). Additive: one new table and
-- nothing read until a shop turns tables on, so a shop that doesn't use tables sees no change.
--   rpos_table_orders  one row per held sale that belongs to a table (the order is a HELD sale: sales.sale_status = SUSPENDED,
--                      no payment, tax, stock or receipt number until the Register completes it; BIR is unchanged):
--                        sale_id          the held sale (unique: a sale is one order)
--                        dinner_table_id  the table
--                        bill_no          1; 2 after a split (T8)
--                        opened_by        who opened it (the server of record), people.person_id
--                        opened_at        when
--                        channel          table (a waiter at the Register) or online (an online order, T11)
--                        reference        free text, an online order's own reference ('' for a table); blanked on staging
--                        state            open, bill_asked, closed (the sale was completed) or canceled
--                      one ACTIVE order (open or bill_asked) per (table, bill number): a second one on a busy table is
--                      refused by this index, and by Register::open_table before it comes to that
-- sales.dinner_table_id (it exists, is indexed, and the held list reads it) is written too, by SaveRows in the same
-- transaction (KITCHEN.md M2: "to confirm"; decided here: the extra table, as the design prefers).
-- Not synced: the design keeps orders as live shop state (section 6, "Sync to devices?"): no triggers; core/Sync/Tables::SKIP
-- says so (a device's push to it is refused as to any table that is not synced; core/Features::TABLES lists only synced tables, FeaturesTest).

CREATE TABLE IF NOT EXISTS "rpos_table_orders" (
    "order_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "sale_id" INTEGER NOT NULL,
    "dinner_table_id" INTEGER NOT NULL,
    "bill_no" INTEGER NOT NULL DEFAULT 1 CHECK ("bill_no" >= 1),
    "opened_by" INTEGER NOT NULL,
    "opened_at" TEXT NOT NULL,
    "channel" TEXT NOT NULL DEFAULT 'table' CHECK ("channel" IN ('table', 'online')),
    "reference" TEXT NOT NULL DEFAULT '',
    "state" TEXT NOT NULL DEFAULT 'open' CHECK ("state" IN ('open', 'bill_asked', 'closed', 'canceled'))
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_table_orders__sale" ON "rpos_table_orders" ("sale_id");
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_table_orders__active" ON "rpos_table_orders" ("dinner_table_id", "bill_no") WHERE "state" IN ('open', 'bill_asked');
CREATE INDEX IF NOT EXISTS "rpos_table_orders__state" ON "rpos_table_orders" ("state", "dinner_table_id");
