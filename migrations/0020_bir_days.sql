-- radiance-pos migration 0020: the BIR history kept per closed day (owner, 2026-10-25: "sge" to "Cache the BIR accumulated
-- grand total per closed day? Each X/Z-Reading and sales summary re-adds all history"; #118). The readings of a shop
-- without a BIR machine (and E-1) start from the whole history before their first day: the accumulated grand total and
-- the Z-counter (modules/reports/bir Bir_sales::accumulated). That was read again from every sale on every reading
-- (about 0.4 s on the biggest shop, more each day). Here each closed day's share is kept, per stock location, and added
-- up instead; the history is read again only for a day that changed.
-- Additive: new tables and triggers only, IF NOT EXISTS; nothing in any table is written or changed, OSPOS never reads
-- these, and tools/export-mysql.php leaves them out (it copies core/schema_map.php's tables only). Nothing is pruned:
-- a copy worked out from the sales, a few rows a day, kept for good and rebuilt from the sales whenever it is unsure.
-- Exact: every figure is the one the full-history SQL gives, to the centavo, per location too (Bir_days, Bir_sales::
-- day_figures; tests/BirDaysTest compares them on every day); today is never kept.

-- One closed day's share, per stock location (the location of the sale's first line, as Bir_sales counts it):
--   base       the sales' quantity x price, each sale rounded once (centavos)
--   added      the VAT added on top of prices, each sale rounded once (centavos)
--   exemption  the VAT exemption of the VAT-exempt sales (SC, PWD, Solo Parent; centavos)
--   z          1: a day with transactions at that location (a sale, a return, or a recorded void, on the day voided)
-- day is the sale's day (substr(sale_time, 1, 10)) for base, added and exemption, and the void's day for a void.
CREATE TABLE IF NOT EXISTS "rpos_bir_days" (
    "day" TEXT NOT NULL,
    "location" INTEGER NOT NULL,
    "base" INTEGER NOT NULL DEFAULT 0,
    "added" INTEGER NOT NULL DEFAULT 0,
    "exemption" INTEGER NOT NULL DEFAULT 0,
    "z" INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY ("day", "location")
) STRICT, WITHOUT ROWID;

-- How far the days are kept ("through": every day up to it is in rpos_bir_days, a day with nothing has no row) and with
-- what the exemptions were worked out ("inputs": a fingerprint of the settings, tax tables, items' tax and the customers'
-- codes that Sales_print::bir reads; another fingerprint and every day is worked out again)
CREATE TABLE IF NOT EXISTS "rpos_bir_meta" (
    "key" TEXT NOT NULL PRIMARY KEY,
    "value" TEXT NOT NULL
) STRICT, WITHOUT ROWID;

-- Days that changed since they were kept (a sale saved, voided or moved; its lines, taxes, buyer, coverage; a void):
-- worked out again by the next reading. n counts the changes, so a reading that read a day while a sale was being saved
-- keeps the mark (as rollup_dirty, migrations/0002, which the report engine's roll-ups clear for themselves).
CREATE TABLE IF NOT EXISTS "rpos_bir_dirty" (
    "day" TEXT NOT NULL PRIMARY KEY,
    "n" INTEGER NOT NULL DEFAULT 1
) STRICT, WITHOUT ROWID;

-- A sale: its old and new day, and the days of its voids (a void day counts only while the sale stays voided)
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_insert" AFTER INSERT ON "sales" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") VALUES (substr(NEW."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_update" AFTER UPDATE ON "sales" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") VALUES (substr(OLD."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rpos_bir_dirty" ("day", "n") VALUES (substr(NEW."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("voided_at", 1, 10), 1 FROM "rpos_voids" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_delete" AFTER DELETE ON "sales" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") VALUES (substr(OLD."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("voided_at", 1, 10), 1 FROM "rpos_voids" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;

-- A sale's lines, taxes, line taxes, special-discount buyer and coverage: the sale's day and its void days
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_items_insert" AFTER INSERT ON "sales_items" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("voided_at", 1, 10), 1 FROM "rpos_voids" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_items_update" AFTER UPDATE ON "sales_items" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" IN (OLD."sale_id", NEW."sale_id") ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("voided_at", 1, 10), 1 FROM "rpos_voids" WHERE "sale_id" IN (OLD."sale_id", NEW."sale_id") ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_items_delete" AFTER DELETE ON "sales_items" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("voided_at", 1, 10), 1 FROM "rpos_voids" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_taxes_insert" AFTER INSERT ON "sales_taxes" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_taxes_update" AFTER UPDATE ON "sales_taxes" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" IN (OLD."sale_id", NEW."sale_id") ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_taxes_delete" AFTER DELETE ON "sales_taxes" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_items_taxes_insert" AFTER INSERT ON "sales_items_taxes" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_items_taxes_update" AFTER UPDATE ON "sales_items_taxes" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" IN (OLD."sale_id", NEW."sale_id") ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sales_items_taxes_delete" AFTER DELETE ON "sales_items_taxes" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__discount_buyers_insert" AFTER INSERT ON "rpos_discount_buyers" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__discount_buyers_update" AFTER UPDATE ON "rpos_discount_buyers" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" IN (OLD."sale_id", NEW."sale_id") ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__discount_buyers_delete" AFTER DELETE ON "rpos_discount_buyers" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sale_coverage_insert" AFTER INSERT ON "rpos_sale_coverage" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sale_coverage_update" AFTER UPDATE ON "rpos_sale_coverage" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" IN (OLD."sale_id", NEW."sale_id") ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__sale_coverage_delete" AFTER DELETE ON "rpos_sale_coverage" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;

-- A void (never changed or removed, migrations/0014): its own day, the sale's day, and the sale's earlier voids' days (the
-- newest void of a sale is the one that counts)
CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__voids_insert" AFTER INSERT ON "rpos_voids" BEGIN
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("voided_at", 1, 10), 1 FROM "rpos_voids" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rpos_bir_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
