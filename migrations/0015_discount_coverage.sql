-- radiance-pos migration 0015: which goods the special discounts cover (owner, 2026-10-25: "make sure that clients will
-- never have a penalty on BIR."; #99). The SC / PWD / NAAC / Solo Parent discount (and the VAT exemption of SC, PWD and
-- Solo Parent) is given only on what the law covers: RA 9994 / RR 7-2010 (SC: medicines, vaccines, the listed medical
-- supplies), RA 10754 / RR 5-2017 (PWD at a drugstore: medicines), RA 10699 / RR 13-2020 (NAAC: medicines, vaccines,
-- prescribed vitamins; VAT kept), RA 11861 / RR 1-2023 (Solo Parent: the child's milk, supplements, diapers, prescribed
-- medicines and vaccines). A shop marks a whole category, and an item may differ from its category.
-- Additive: new tables only, IF NOT EXISTS; nothing in the OSPOS tables changes, OSPOS never reads these, and
-- tools/export-mysql.php leaves them out (it copies only core/schema_map.php's tables), so a copy back to OSPOS is
-- unchanged. Nothing is written here: with no row every category and every item stays covered by every code, which is
-- how every sale was rung before #99, so no shop's money changes until a manager unmarks something (Items > Categories,
-- the item form). core/Pos/Coverage says how a mark is read.

-- A category's mark per code (no row: covered). The category is the items' own text (items.category, OSPOS's free text),
-- without trailing spaces; compared without case, as the items' column is.
CREATE TABLE IF NOT EXISTS "rpos_category_coverage" (
    "category" TEXT COLLATE NOCASE NOT NULL,
    "code" TEXT NOT NULL CHECK ("code" IN ('SC', 'PWD', 'NAAC', 'SP')),
    "covered" INTEGER NOT NULL CHECK ("covered" IN (0, 1)),
    "updated_at" TEXT NOT NULL,                      -- the shop's own time, Y-m-d H:i:s
    "updated_by" INTEGER NOT NULL DEFAULT 0,         -- employees.person_id
    PRIMARY KEY ("category", "code")
) STRICT;

-- An item's own mark per code, over its category's (no row: the item follows its category). No foreign key: items are
-- never removed (deleting one only marks it deleted).
CREATE TABLE IF NOT EXISTS "rpos_item_coverage" (
    "item_id" INTEGER NOT NULL,                      -- items.item_id
    "code" TEXT NOT NULL CHECK ("code" IN ('SC', 'PWD', 'NAAC', 'SP')),
    "covered" INTEGER NOT NULL CHECK ("covered" IN (0, 1)),
    "updated_at" TEXT NOT NULL,
    "updated_by" INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY ("item_id", "code")
) STRICT;

-- How a saved special-discount sale's items were rung, written in the sale's own transaction (core/Pos/SaveRows) and only
-- for a sale with at least one item its code did not cover: a sale without rows had every line covered (every sale
-- before #99, and every sale since whose items are all covered). The receipts, a return by receipt, a resumed sale and
-- the BIR books read it, so a mark changed later does not change a sale already rung.
--   covered      the code's discount was given on the item
--   vat_exempt   the item was sold without its VAT (SC, PWD, Solo Parent, with Settings > Tax's exemption on)
CREATE TABLE IF NOT EXISTS "rpos_sale_coverage" (
    "sale_id" INTEGER NOT NULL REFERENCES "sales" ("sale_id") ON DELETE CASCADE,
    "item_id" INTEGER NOT NULL,
    "code" TEXT NOT NULL CHECK ("code" IN ('SC', 'PWD', 'NAAC', 'SP')),
    "covered" INTEGER NOT NULL CHECK ("covered" IN (0, 1)),
    "vat_exempt" INTEGER NOT NULL CHECK ("vat_exempt" IN (0, 1)),
    PRIMARY KEY ("sale_id", "item_id")
) STRICT;

-- A BIR machine's invoice (rpos_machine_sales, migration 0010) whose special-discount sale had items the code did not
-- cover: the part of its discounts on those items, net of the VAT inside them, and that VAT, in centavos. E-1 counts it
-- as an ordinary discount ([13] Others, [19]) instead of the code's own column. No row: 0 (every invoice before #99).
CREATE TABLE IF NOT EXISTS "rpos_machine_discounts" (
    "entry_id" INTEGER NOT NULL PRIMARY KEY REFERENCES "rpos_machine_sales" ("entry_id"),
    "odisc_ex" INTEGER NOT NULL DEFAULT 0,
    "odisc_vat" INTEGER NOT NULL DEFAULT 0
) STRICT;
