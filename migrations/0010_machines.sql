-- radiance-pos migration 0010: the shop's BIR machines and their counters (owner, 2026-10-25: "do all that" to "Build
-- per-machine invoice numbers, persistent counters and a Z that closes the day?"; #86). Additive and safe on a shop file
-- that already has data: new tables only, every statement IF NOT EXISTS, nothing in the OSPOS tables changes. OSPOS
-- never reads these tables, and tools/export-mysql.php leaves them out (it copies core/schema_map.php's tables only).
-- A machine is one registered terminal (one MIN, one PTU). A shop without a machine works exactly as before: its
-- sales take no machine number and the BIR forms are worked out from the sales history (modules/reports/bir).
-- Money is in centavos, as in the OSPOS tables (0001's scales). Times are the shop's own, Y-m-d H:i:s.

CREATE TABLE IF NOT EXISTS "rpos_machines" (
    "machine_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "name" TEXT NOT NULL,                           -- what the shop calls it ("Counter 1"): the register shows it
    "location_id" INTEGER,                          -- stock_locations.location_id: the branch it stands in
    "min" TEXT NOT NULL DEFAULT '',                 -- the Machine Identification Number BIR issued
    "serial_no" TEXT NOT NULL DEFAULT '',           -- the machine's serial number (or the software licence number)
    "ptu_no" TEXT NOT NULL DEFAULT '',              -- the Permit to Use of this machine
    "ptu_date" TEXT NOT NULL DEFAULT '',            -- the PTU's date issued, Y-m-d
    -- the persistent counters, only ever moved forward inside a sale's or a Z's transaction (BEGIN IMMEDIATE)
    "last_invoice" INTEGER NOT NULL DEFAULT 0,      -- the last invoice number issued
    "last_return" INTEGER NOT NULL DEFAULT 0,       -- the last return number (its own series, RMO 24-2023 Annex F)
    "last_void" INTEGER NOT NULL DEFAULT 0,         -- the last void number (its own series too)
    "grand_total" INTEGER NOT NULL DEFAULT 0 CHECK ("grand_total" >= 0 AND "grand_total" < 1000000000000),
    "reset_count" INTEGER NOT NULL DEFAULT 0,       -- how many times the grand total passed 9,999,999,999.99
    "z_count" INTEGER NOT NULL DEFAULT 0,           -- the last Z-Reading closed
    -- the one device that uses it ("Use on this device"): its cookie carries this token, so setting another device
    -- ends the first one's
    "device_token" TEXT,
    "device_set_at" TEXT,
    "device_set_by" INTEGER,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    "deleted" INTEGER NOT NULL DEFAULT 0,           -- removed: kept with its counters, numbers and readings
    "deleted_at" TEXT,
    "deleted_by" INTEGER
) STRICT;

-- the number each completed sale took on the machine it was rung on, with what it was when it was issued: a sale
-- edited or re-saved later keeps its number and is not added to the grand total again
CREATE TABLE IF NOT EXISTS "rpos_machine_sales" (
    "entry_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "machine_id" INTEGER NOT NULL REFERENCES "rpos_machines" ("machine_id"),
    "sale_id" INTEGER NOT NULL,                     -- sales.sale_id ("POS n")
    "kind" TEXT NOT NULL CHECK ("kind" IN ('sale', 'return')),
    "number" INTEGER NOT NULL,                      -- the invoice number, or the return number
    "ref_sale_id" INTEGER,                          -- a return rung from a receipt: the sale it returns
    "employee_id" INTEGER NOT NULL,                 -- who rang it
    "numbered_at" TEXT NOT NULL,
    "added" INTEGER NOT NULL,                       -- what went into the grand total (a return: 0)
    "grand_total" INTEGER NOT NULL,                 -- the machine's grand total after it
    "reset_count" INTEGER NOT NULL,                 -- and its reset counter
    -- the sale's BIR figures when it was issued (modules/reports/bir/Bir_sales), in centavos
    "gross" INTEGER NOT NULL,
    "vat" INTEGER NOT NULL,
    "disc_vat" INTEGER NOT NULL,
    "exempt_vat" INTEGER NOT NULL,
    "disc_ex" INTEGER NOT NULL,
    "vatable" INTEGER NOT NULL,
    "exempt" INTEGER NOT NULL,
    "zero" INTEGER NOT NULL,
    "amount" INTEGER NOT NULL,                      -- what the customer owed (before cash rounding)
    "net" INTEGER NOT NULL,
    "code" TEXT NOT NULL DEFAULT '',                -- the customer's SC / PWD code then
    UNIQUE ("machine_id", "kind", "number")
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_machine_sales__sale" ON "rpos_machine_sales" ("sale_id");
CREATE INDEX IF NOT EXISTS "rpos_machine_sales__time" ON "rpos_machine_sales" ("machine_id", "numbered_at");

-- every cancel / delete of a sale (SaveRows::delete_sale, the work order and quote discards): when, who, and, for a
-- sale that had a machine invoice number, the machine and the void number (the void document's own series)
CREATE TABLE IF NOT EXISTS "rpos_voids" (
    "void_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "sale_id" INTEGER NOT NULL,
    "was_status" INTEGER NOT NULL,                  -- the sale's status before: 0 completed, 1 suspended
    "voided_at" TEXT NOT NULL,
    "voided_by" INTEGER NOT NULL,
    "machine_id" INTEGER REFERENCES "rpos_machines" ("machine_id"),
    "entry_id" INTEGER REFERENCES "rpos_machine_sales" ("entry_id"),
    "number" INTEGER,
    UNIQUE ("machine_id", "number")
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_voids__sale" ON "rpos_voids" ("sale_id");
CREATE INDEX IF NOT EXISTS "rpos_voids__time" ON "rpos_voids" ("voided_at");

-- the Z-Readings closed on each machine, kept as they were printed: a reprint reads this row, never the sales again
CREATE TABLE IF NOT EXISTS "rpos_z_readings" (
    "z_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "machine_id" INTEGER NOT NULL REFERENCES "rpos_machines" ("machine_id"),
    "z_counter" INTEGER NOT NULL,
    "from_time" TEXT NOT NULL,                      -- the previous Z's close (or the machine's first sale)
    "to_time" TEXT NOT NULL,                        -- this close
    "beg_invoice" INTEGER,                          -- null: no invoice in it
    "end_invoice" INTEGER NOT NULL,                 -- the machine's last invoice number at the close
    "beg_return" INTEGER,
    "end_return" INTEGER NOT NULL,
    "beg_void" INTEGER,
    "end_void" INTEGER NOT NULL,
    "end_void_id" INTEGER NOT NULL,                 -- the last rpos_voids row it holds
    "beg_total" INTEGER NOT NULL,
    "beg_reset" INTEGER NOT NULL,
    "end_total" INTEGER NOT NULL,
    "end_reset" INTEGER NOT NULL,
    "closed_by" INTEGER NOT NULL,
    "closed_at" TEXT NOT NULL,
    "printed_at" TEXT,                              -- its first print: every later one says REPRINT (Annex F)
    "figures" TEXT NOT NULL,                        -- JSON: the reading as printed (its header and lines)
    UNIQUE ("machine_id", "z_counter")
) STRICT;
