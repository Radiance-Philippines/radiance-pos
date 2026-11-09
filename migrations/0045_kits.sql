-- radiance-pos migration 0045: Kits v2 (#256; owner, 2026-11-08: option A of radiance-pos-apps docs/KITS-REDESIGN.md,
-- "a bundle of items, one price"). A kit is its items and one price rule, rung as its items' own lines grouped under
-- the kit, its discount shared across them in centavos and kept with the sale (core/Pos/Kit). Additive: three new
-- tables beside item_kits / item_kit_items (never altered) and the shop's switch, off. Nothing reads them until a shop's
-- kits_v2 is turned on, after the owner sees that shop's kits report (Item kits > Kits v2 report, tools/kits-report.php);
-- with it off a shop rings its kits exactly as before, and no sale of before is ever rewritten.
--   rpos_kits            one row a kit: its price rule (its items' prices with nothing, a percent or an amount off; or
--                        its own price), check_price (1: a price the conversion set, for a manager to confirm), what the
--                        conversion found (migrated, JSON) and its archive. A kit without a row is read through the same
--                        mapping (core/Pos/KitMap). ON DELETE CASCADE (the plan's change to §4.2): with the switch off
--                        today's Delete still deletes; with it on, Delete becomes Archive
--   rpos_sale_kits       what a sale rang as a kit, in the order rung: the kit, its name as sold (reprints print it), the
--                        kits x1000 (negative on a return), its items at their prices (list_amount), what it charged
--                        (amount, the sum of its lines) and the discount (list_amount - amount: the plan's change, so the
--                        Kits report never works it out again). Insert-only, written in the sale's own transaction
--   rpos_sale_kit_lines  which of the sale's lines (sales_items' key) belong to which kit
-- The sync (0041) carries the three tables: their triggers follow, written by tools/sync-triggers.php (do not edit them
-- by hand): php tools/sync-triggers.php --tables=rpos_kits,rpos_sale_kits,rpos_sale_kit_lines --create

CREATE TABLE IF NOT EXISTS "rpos_kits" (
    "item_kit_id" INTEGER NOT NULL PRIMARY KEY REFERENCES "item_kits" ("item_kit_id") ON DELETE CASCADE,
    "pricing" TEXT NOT NULL CHECK ("pricing" IN ('items', 'own')),
    "off_kind" TEXT NOT NULL DEFAULT 'none' CHECK ("off_kind" IN ('none', 'percent', 'amount')),
    "off_value" INTEGER NOT NULL DEFAULT 0 CHECK ("off_value" >= 0),   -- a percent x100 (5.00% = 500) or centavos a kit
    "own_price" INTEGER CHECK ("own_price" IS NULL OR "own_price" >= 0), -- centavos a kit, with pricing 'own'
    "archived_at" TEXT,
    "archived_by" INTEGER,
    "check_price" INTEGER NOT NULL DEFAULT 0 CHECK ("check_price" IN (0, 1)),
    "migrated" TEXT,
    "updated_at" TEXT NOT NULL,
    "updated_by" INTEGER
) STRICT;

CREATE TABLE IF NOT EXISTS "rpos_sale_kits" (
    "sale_id" INTEGER NOT NULL,
    "kit_no" INTEGER NOT NULL,
    "item_kit_id" INTEGER NOT NULL,
    "name" TEXT NOT NULL,
    "quantity" INTEGER NOT NULL,
    "list_amount" INTEGER NOT NULL,
    "amount" INTEGER NOT NULL,
    "discount" INTEGER NOT NULL,
    PRIMARY KEY ("sale_id", "kit_no")
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_sale_kits__kit" ON "rpos_sale_kits" ("item_kit_id");

CREATE TABLE IF NOT EXISTS "rpos_sale_kit_lines" (
    "sale_id" INTEGER NOT NULL,
    "item_id" INTEGER NOT NULL,
    "line" INTEGER NOT NULL,
    "kit_no" INTEGER NOT NULL,
    PRIMARY KEY ("sale_id", "item_id", "line")
) STRICT;

INSERT INTO "app_config" ("key", "value")
SELECT 'kits_v2', '0'
WHERE NOT EXISTS (SELECT 1 FROM "app_config" WHERE "key" = 'kits_v2');

CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kits__i" AFTER INSERT ON "rpos_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kits', 'I', json_array(NEW."item_kit_id"),
json_object('item_kit_id', NEW."item_kit_id", 'pricing', NEW."pricing", 'off_kind', NEW."off_kind", 'off_value', NEW."off_value", 'own_price', NEW."own_price", 'archived_at', NEW."archived_at", 'archived_by', NEW."archived_by", 'check_price', NEW."check_price", 'migrated', NEW."migrated", 'updated_at', NEW."updated_at", 'updated_by', NEW."updated_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kits__u" AFTER UPDATE ON "rpos_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."item_kit_id" IS NOT NEW."item_kit_id" OR OLD."pricing" IS NOT NEW."pricing" OR OLD."off_kind" IS NOT NEW."off_kind" OR OLD."off_value" IS NOT NEW."off_value" OR OLD."own_price" IS NOT NEW."own_price" OR OLD."archived_at" IS NOT NEW."archived_at" OR OLD."archived_by" IS NOT NEW."archived_by" OR OLD."check_price" IS NOT NEW."check_price" OR OLD."migrated" IS NOT NEW."migrated" OR OLD."updated_at" IS NOT NEW."updated_at" OR OLD."updated_by" IS NOT NEW."updated_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kits', 'U', json_array(OLD."item_kit_id"),
json_object('item_kit_id', NEW."item_kit_id", 'pricing', NEW."pricing", 'off_kind', NEW."off_kind", 'off_value', NEW."off_value", 'own_price', NEW."own_price", 'archived_at', NEW."archived_at", 'archived_by', NEW."archived_by", 'check_price', NEW."check_price", 'migrated', NEW."migrated", 'updated_at', NEW."updated_at", 'updated_by', NEW."updated_by"),
rtrim(CASE WHEN OLD."item_kit_id" IS NOT NEW."item_kit_id" THEN 'item_kit_id,' ELSE '' END || CASE WHEN OLD."pricing" IS NOT NEW."pricing" THEN 'pricing,' ELSE '' END || CASE WHEN OLD."off_kind" IS NOT NEW."off_kind" THEN 'off_kind,' ELSE '' END || CASE WHEN OLD."off_value" IS NOT NEW."off_value" THEN 'off_value,' ELSE '' END || CASE WHEN OLD."own_price" IS NOT NEW."own_price" THEN 'own_price,' ELSE '' END || CASE WHEN OLD."archived_at" IS NOT NEW."archived_at" THEN 'archived_at,' ELSE '' END || CASE WHEN OLD."archived_by" IS NOT NEW."archived_by" THEN 'archived_by,' ELSE '' END || CASE WHEN OLD."check_price" IS NOT NEW."check_price" THEN 'check_price,' ELSE '' END || CASE WHEN OLD."migrated" IS NOT NEW."migrated" THEN 'migrated,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END || CASE WHEN OLD."updated_by" IS NOT NEW."updated_by" THEN 'updated_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kits__d" AFTER DELETE ON "rpos_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kits', 'D', json_array(OLD."item_kit_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_kits__i" AFTER INSERT ON "rpos_sale_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_kits', 'I', json_array(NEW."sale_id", NEW."kit_no"),
json_object('sale_id', NEW."sale_id", 'kit_no', NEW."kit_no", 'item_kit_id', NEW."item_kit_id", 'name', NEW."name", 'quantity', NEW."quantity", 'list_amount', NEW."list_amount", 'amount', NEW."amount", 'discount', NEW."discount"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_kits__u" AFTER UPDATE ON "rpos_sale_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sale_id" IS NOT NEW."sale_id" OR OLD."kit_no" IS NOT NEW."kit_no" OR OLD."item_kit_id" IS NOT NEW."item_kit_id" OR OLD."name" IS NOT NEW."name" OR OLD."quantity" IS NOT NEW."quantity" OR OLD."list_amount" IS NOT NEW."list_amount" OR OLD."amount" IS NOT NEW."amount" OR OLD."discount" IS NOT NEW."discount")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_kits', 'U', json_array(OLD."sale_id", OLD."kit_no"),
json_object('sale_id', NEW."sale_id", 'kit_no', NEW."kit_no", 'item_kit_id', NEW."item_kit_id", 'name', NEW."name", 'quantity', NEW."quantity", 'list_amount', NEW."list_amount", 'amount', NEW."amount", 'discount', NEW."discount"),
rtrim(CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."kit_no" IS NOT NEW."kit_no" THEN 'kit_no,' ELSE '' END || CASE WHEN OLD."item_kit_id" IS NOT NEW."item_kit_id" THEN 'item_kit_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."quantity" IS NOT NEW."quantity" THEN 'quantity,' ELSE '' END || CASE WHEN OLD."list_amount" IS NOT NEW."list_amount" THEN 'list_amount,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END || CASE WHEN OLD."discount" IS NOT NEW."discount" THEN 'discount,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_kits__d" AFTER DELETE ON "rpos_sale_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_kits', 'D', json_array(OLD."sale_id", OLD."kit_no"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_kit_lines__i" AFTER INSERT ON "rpos_sale_kit_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_kit_lines', 'I', json_array(NEW."sale_id", NEW."item_id", NEW."line"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'line', NEW."line", 'kit_no', NEW."kit_no"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_kit_lines__u" AFTER UPDATE ON "rpos_sale_kit_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sale_id" IS NOT NEW."sale_id" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."line" IS NOT NEW."line" OR OLD."kit_no" IS NOT NEW."kit_no")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_kit_lines', 'U', json_array(OLD."sale_id", OLD."item_id", OLD."line"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'line', NEW."line", 'kit_no', NEW."kit_no"),
rtrim(CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."line" IS NOT NEW."line" THEN 'line,' ELSE '' END || CASE WHEN OLD."kit_no" IS NOT NEW."kit_no" THEN 'kit_no,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_kit_lines__d" AFTER DELETE ON "rpos_sale_kit_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_kit_lines', 'D', json_array(OLD."sale_id", OLD."item_id", OLD."line"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
