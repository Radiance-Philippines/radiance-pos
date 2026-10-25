-- radiance-pos migration 0009: who a special-discount sale was given to (owner, 2026-10-25: "do all that" to "Record
-- each SC/PWD buyer's ID number, name and TIN per sale? Add NAAC and Solo Parent discount codes?"; #85). Additive: new
-- tables only, IF NOT EXISTS, nothing in the OSPOS tables changes. OSPOS never reads them, and tools/export-ospos.php
-- leaves them out (it copies only core/schema_map.php's tables), so a copy back to OSPOS is unchanged.
-- BIR asks for the buyer's name and ID number on the invoice and in the SC / PWD / NAAC / Solo Parent sales books (RMO
-- 24-2023 Annexes E-2 to E-5; RR 7-2024 Sec. 6(B)(18)); without them the discount is not allowed as a deduction.

-- One row per completed sale to an SC, PWD, NAAC or Solo Parent customer, written in the sale's own transaction
-- (core/Pos/SaveRows::discount_buyer); a suspended sale, a quote or a work order has none until it is completed. The
-- code is the customer's when the sale was made, so a later change of the customer's code does not move the sale to
-- another book. Corrected later (a typo) from Daily Sales' Update dialog, never removed.
--   id_number          as on the buyer's ID (SC ID / OSCA, PWD ID, PNSTM ID, Solo Parent ID (SPIC))
--   name, tin          the buyer as the cashier confirmed them (prefilled from the customer's name and Tax Id)
--   child_name, child_birth_date   Solo Parent only: the child the goods are for (Annex E-5; '' none, else Y-m-d)
CREATE TABLE IF NOT EXISTS "rpos_discount_buyers" (
    "sale_id" INTEGER NOT NULL PRIMARY KEY REFERENCES "sales" ("sale_id") ON DELETE CASCADE,
    "code" TEXT NOT NULL CHECK ("code" IN ('SC', 'PWD', 'NAAC', 'SP')),
    "id_number" TEXT NOT NULL CHECK ("id_number" <> ''),
    "name" TEXT NOT NULL,
    "tin" TEXT NOT NULL DEFAULT '',
    "child_name" TEXT NOT NULL DEFAULT '',
    "child_birth_date" TEXT NOT NULL DEFAULT '',
    "recorded_at" TEXT NOT NULL,                    -- the shop's own time, Y-m-d H:i:s
    "corrected_at" TEXT,                            -- the last correction from the Update dialog
    "corrected_by" INTEGER                          -- employees.person_id
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_discount_buyers__code" ON "rpos_discount_buyers" ("code", "sale_id");

-- The customer's last ID number, so the next sale's ID field starts with it (only for the same code: a PWD ID never
-- fills an SC sale). No foreign key: customers are never removed (deleting one only marks it deleted).
CREATE TABLE IF NOT EXISTS "rpos_discount_buyer_ids" (
    "person_id" INTEGER NOT NULL PRIMARY KEY,       -- customers.person_id
    "code" TEXT NOT NULL CHECK ("code" IN ('SC', 'PWD', 'NAAC', 'SP')),
    "id_number" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL
) STRICT;
