-- radiance-pos migration 0007: orders to suppliers (owner, 2026-10-25: "can email suppliers for orders", "Order mode
-- in Receivings", "Start from Low stock", "just like store. pls use historical data in-order to help our clients
-- generate smart order no overstock no understock."; #77, #78). Additive and safe on a shop file that already has
-- data: new tables only, every statement IF NOT EXISTS, nothing in the OSPOS tables changes. OSPOS never reads these
-- tables, and tools/export-ospos.php leaves them out.
-- An order ("PO n") is what the shop asks one supplier to deliver to one stock location. Saving it changes no stock,
-- no cost, no SRP and writes no notice: only receiving it (the Receivings screen, filled from the order) does, exactly
-- as any receiving. Quantities are in thousandths and money in centavos, as in the OSPOS tables (0001's scales).

CREATE TABLE IF NOT EXISTS "rpos_orders" (
    "order_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "supplier_id" INTEGER NOT NULL,                 -- suppliers.person_id
    "location_id" INTEGER NOT NULL,                 -- stock_locations.location_id: where it is received
    "employee_id" INTEGER NOT NULL,                 -- who made it
    -- open: saved; sent: emailed to the supplier; partial: some of it received; received: all of it received;
    -- cancelled: not coming (what was received before stays received)
    "status" TEXT NOT NULL DEFAULT 'open' CHECK ("status" IN ('open', 'sent', 'partial', 'received', 'cancelled')),
    "comment" TEXT NOT NULL DEFAULT '',             -- the note to the supplier: printed and emailed
    "source" TEXT NOT NULL DEFAULT 'register' CHECK ("source" IN ('register', 'low_stock')),
    "created_at" TEXT NOT NULL,                     -- the shop's own time, Y-m-d H:i:s
    "updated_at" TEXT NOT NULL,
    "sent_at" TEXT,                                 -- the last email to the supplier
    "sent_to" TEXT,                                 -- the address it went to
    "sent_by" INTEGER,
    "sent_count" INTEGER NOT NULL DEFAULT 0,
    "received_at" TEXT,                             -- when the last of it came in
    "cancelled_at" TEXT,
    "cancelled_by" INTEGER
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_orders__status" ON "rpos_orders" ("status", "location_id");
CREATE INDEX IF NOT EXISTS "rpos_orders__supplier" ON "rpos_orders" ("supplier_id");

-- the order's lines, as a receiving's: packs of a pack size at a cost of one
CREATE TABLE IF NOT EXISTS "rpos_order_items" (
    "order_id" INTEGER NOT NULL REFERENCES "rpos_orders" ("order_id") ON DELETE CASCADE,
    "line" INTEGER NOT NULL,
    "item_id" INTEGER NOT NULL,                     -- items.item_id
    "quantity" INTEGER NOT NULL CHECK ("quantity" > 0),                       -- packs, x 1000
    "receiving_quantity" INTEGER NOT NULL DEFAULT 1000 CHECK ("receiving_quantity" > 0),  -- the pack size, x 1000
    "cost_price" INTEGER NOT NULL,                  -- the cost of one, x 100
    "basis" TEXT,                                   -- JSON: the sales-history figures of a line started from Low stock
    PRIMARY KEY ("order_id", "line")
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_order_items__item" ON "rpos_order_items" ("item_id");

-- what each receiving brought in for an order line (packs x pack size, x 1000); a line's received quantity is their
-- sum, so deleting a receiving (its stock goes back out) takes its rows away and the order's status follows
CREATE TABLE IF NOT EXISTS "rpos_order_received" (
    "order_id" INTEGER NOT NULL,
    "line" INTEGER NOT NULL,
    "receiving_id" INTEGER NOT NULL,                -- receivings.receiving_id, "RECV n"
    "quantity" INTEGER NOT NULL,
    PRIMARY KEY ("order_id", "line", "receiving_id"),
    FOREIGN KEY ("order_id", "line") REFERENCES "rpos_order_items" ("order_id", "line") ON DELETE CASCADE
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_order_received__receiving" ON "rpos_order_received" ("receiving_id");
