-- radiance-pos migration 0031: receiving drafts and their approval, the DR's lines, and the supplier's item names
-- (#195, #196; owner 2026-11-01, JVM investigation: "the one who uploads a DR never approves it"; an Upload DR read
-- in the browser). Additive: three new tables (IF NOT EXISTS) and one new permission granted to the owner/admin.
--
-- A draft is a delivery as the supplier's DR shows it, before any stock moves:
--   status       'draft' (being typed / read), 'submitted' (waiting for an approver), 'approved' (the receiving was
--                made: receiving_id), 'rejected' (reason), 'historical' (a past DR loaded for the Investigation checks:
--                it never moves stock and is never approved)
--   location_id  the branch it is received into (stock_locations)
--   supplier_id  suppliers.person_id (0 = not picked)
--   dr_no        the DR / order number as printed; ref_key the same for matching (core/Papers::ref_key)
--   dr_date      the DR's date ('Y-m-d'); instruction the DR's instruction line ("PO 3 - SEPARATE"...)
--   total        the DR's total as printed, centavos (the last page's running total)
--   paper_id     the photographed DR kept in rpos_supplier_papers (0 = none)
--   created_* / updated_* / submitted_* / approved_* who and when (the shop's time); the approver is never the person
--                who created, last edited or submitted it
--   notified_at  when the owner was told it was still waiting 24 hours after its DR date ('' = not yet)
CREATE TABLE IF NOT EXISTS "rpos_receiving_drafts" (
    "draft_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "status" TEXT NOT NULL DEFAULT 'draft',
    "location_id" INTEGER NOT NULL DEFAULT 0,
    "supplier_id" INTEGER NOT NULL DEFAULT 0,
    "dr_no" TEXT NOT NULL DEFAULT '',
    "ref_key" TEXT NOT NULL DEFAULT '',
    "dr_date" TEXT NOT NULL DEFAULT '',
    "instruction" TEXT NOT NULL DEFAULT '',
    "total" INTEGER NOT NULL DEFAULT 0,
    "paper_id" INTEGER NOT NULL DEFAULT 0,
    "created_by" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL DEFAULT '',
    "updated_by" INTEGER NOT NULL DEFAULT 0,
    "updated_at" TEXT NOT NULL DEFAULT '',
    "submitted_by" INTEGER NOT NULL DEFAULT 0,
    "submitted_at" TEXT NOT NULL DEFAULT '',
    "approved_by" INTEGER NOT NULL DEFAULT 0,
    "approved_at" TEXT NOT NULL DEFAULT '',
    "receiving_id" INTEGER NOT NULL DEFAULT 0,
    "reason" TEXT NOT NULL DEFAULT '',
    "notified_at" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_receiving_drafts__status" ON "rpos_receiving_drafts" ("status", "dr_date");
CREATE INDEX IF NOT EXISTS "rpos_receiving_drafts__ref" ON "rpos_receiving_drafts" ("ref_key");

-- A draft's lines, in the DR's order. Quantities x1000, money in centavos (like receivings_items).
--   page, line     where it is on the DR; dr_text / dr_qty_text the description and quantity exactly as printed
--   dr_qty, dr_unit  the quantity in the DR's unit (a box of 12 is 1 unit when priced per box), the unit word
--   price, amount  the DR's price per DR unit and its amount; lot, expiry ('Y-m-d' or '') as printed
--   item_id        the shop's item (0 = not matched yet); pack_factor x1000 = the shop's units per DR unit
--   qty_here       DR units received into this branch; qty_other DR units for other branches (a number only: no
--                  transfer is made, the centralised requisitions come later)
--   cost           cost per shop unit, centavos (amount / shop units); flag the arithmetic self-check's note ('' = ok)
CREATE TABLE IF NOT EXISTS "rpos_receiving_draft_lines" (
    "line_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "draft_id" INTEGER NOT NULL,
    "page" INTEGER NOT NULL DEFAULT 1,
    "line" INTEGER NOT NULL DEFAULT 0,
    "dr_text" TEXT NOT NULL DEFAULT '',
    "dr_qty_text" TEXT NOT NULL DEFAULT '',
    "dr_qty" INTEGER NOT NULL DEFAULT 0,
    "dr_unit" TEXT NOT NULL DEFAULT '',
    "price" INTEGER NOT NULL DEFAULT 0,
    "amount" INTEGER NOT NULL DEFAULT 0,
    "lot" TEXT NOT NULL DEFAULT '',
    "expiry" TEXT NOT NULL DEFAULT '',
    "item_id" INTEGER NOT NULL DEFAULT 0,
    "pack_factor" INTEGER NOT NULL DEFAULT 1000,
    "qty_here" INTEGER NOT NULL DEFAULT 0,
    "qty_other" INTEGER NOT NULL DEFAULT 0,
    "cost" INTEGER NOT NULL DEFAULT 0,
    "flag" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_receiving_draft_lines__draft" ON "rpos_receiving_draft_lines" ("draft_id", "page", "line");
CREATE INDEX IF NOT EXISTS "rpos_receiving_draft_lines__item" ON "rpos_receiving_draft_lines" ("item_id");

-- The supplier's own wording for an item, learned on each approval (and seeded from checked matches):
--   supplier_id + dr_key (the DR's description normalised: upper case, single spaces) -> item_id, pack_factor x1000
--   uses / last_at how often and when it was last confirmed; added_by who confirmed it first
CREATE TABLE IF NOT EXISTS "rpos_supplier_item_aliases" (
    "alias_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "supplier_id" INTEGER NOT NULL DEFAULT 0,
    "dr_key" TEXT NOT NULL,
    "dr_text" TEXT NOT NULL DEFAULT '',
    "item_id" INTEGER NOT NULL,
    "pack_factor" INTEGER NOT NULL DEFAULT 1000,
    "uses" INTEGER NOT NULL DEFAULT 1,
    "last_at" TEXT NOT NULL DEFAULT '',
    "added_by" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_supplier_item_aliases__key" ON "rpos_supplier_item_aliases" ("supplier_id", "dr_key");

-- "Approve receivings": a permission of the receivings module, granted to every person who holds the shop's
-- configuration (owner / admin). Never granted to the receiver by default.
INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'receivings_approve', 'receivings', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'receivings')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'receivings_approve');

INSERT INTO "grants" ("permission_id", "person_id", "menu_group")
SELECT DISTINCT 'receivings_approve', g."person_id", '--'
FROM "grants" g
WHERE g."permission_id" = 'config'
  AND EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'receivings_approve')
  AND EXISTS (SELECT 1 FROM "employees" e WHERE e."person_id" = g."person_id")
  AND NOT EXISTS (SELECT 1 FROM "grants" x WHERE x."person_id" = g."person_id" AND x."permission_id" = 'receivings_approve');
