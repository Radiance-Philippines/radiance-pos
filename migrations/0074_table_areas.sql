-- radiance-pos migration 0074: areas and table fields for the Table (Mesa) tab and the kitchen (#392, docs/KITCHEN.md
-- section 6 "M1"; owner, 2026-11-18: "i update ang format / structure / design ng table tab"). Additive: one new table and
-- four new columns, nothing read yet, so a shop that doesn't use tables sees no change.
--   rpos_table_areas   an area is a section of the floor ("Main hall", "Terrace", "Bar"): name, order (sort), archived
--                      (deleted, as every list: archive by default). Settings > Table edits them (T2)
--   dinner_tables      keeps its columns (the apps' schema map and the Store export know them) and gains:
--                        area_id  the table's area (NULL until set; every old table gets the default area below)
--                        seats    a whole number; 0 = not set yet (an old table: its seats were never recorded, so none
--                                 is invented); the Table tab asks for 1 or more when a table is saved
--                        shape    round, square or long, for the Floor view's tile
--                        sort     the order inside the area (an old table keeps the order it was made in)
--                      status is unchanged and becomes the cached live status later (section 3.4)
--   the default area   one row, "Main hall", made when the shop has no area yet; every table without an area is put in it
-- The sync (0041) carries both: dinner_tables' three triggers are written again with the new columns and rpos_table_areas
-- gets its three, written by tools/sync-triggers.php (do not edit them by hand):
--   php tools/sync-triggers.php --tables=dinner_tables,rpos_table_areas
-- They come BEFORE the default area and the old tables' area_id and sort are written, so a shop with devices logs those
-- rows and its devices take the new fields on their next pull. The Radiance Store export keeps dinner_tables in the shape
-- Radiance Store's importer expects (modules/radiance_sync Sync_export::REDACTED_COLUMNS).

CREATE TABLE IF NOT EXISTS "rpos_table_areas" (
    "area_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "name" TEXT COLLATE NOCASE NOT NULL,
    "sort" INTEGER NOT NULL DEFAULT 0,
    "deleted" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_table_areas__name" ON "rpos_table_areas" ("name") WHERE "deleted" = 0;

ALTER TABLE "dinner_tables" ADD COLUMN "area_id" INTEGER DEFAULT NULL;
ALTER TABLE "dinner_tables" ADD COLUMN "seats" INTEGER NOT NULL DEFAULT 0 CHECK ("seats" >= 0);
ALTER TABLE "dinner_tables" ADD COLUMN "shape" TEXT NOT NULL DEFAULT 'square' CHECK ("shape" IN ('round', 'square', 'long'));
ALTER TABLE "dinner_tables" ADD COLUMN "sort" INTEGER NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS "dinner_tables__area_id" ON "dinner_tables" ("area_id", "sort");

DROP TRIGGER IF EXISTS "rpos_sync__dinner_tables__i";
DROP TRIGGER IF EXISTS "rpos_sync__dinner_tables__u";
DROP TRIGGER IF EXISTS "rpos_sync__dinner_tables__d";
CREATE TRIGGER IF NOT EXISTS "rpos_sync__dinner_tables__i" AFTER INSERT ON "dinner_tables"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'dinner_tables', 'I', json_array(NEW."dinner_table_id"),
json_object('dinner_table_id', NEW."dinner_table_id", 'name', NEW."name", 'status', NEW."status", 'deleted', NEW."deleted", 'area_id', NEW."area_id", 'seats', NEW."seats", 'shape', NEW."shape", 'sort', NEW."sort"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__dinner_tables__u" AFTER UPDATE ON "dinner_tables"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."dinner_table_id" IS NOT NEW."dinner_table_id" OR OLD."name" IS NOT NEW."name" OR OLD."status" IS NOT NEW."status" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."area_id" IS NOT NEW."area_id" OR OLD."seats" IS NOT NEW."seats" OR OLD."shape" IS NOT NEW."shape" OR OLD."sort" IS NOT NEW."sort")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'dinner_tables', 'U', json_array(OLD."dinner_table_id"),
json_object('dinner_table_id', NEW."dinner_table_id", 'name', NEW."name", 'status', NEW."status", 'deleted', NEW."deleted", 'area_id', NEW."area_id", 'seats', NEW."seats", 'shape', NEW."shape", 'sort', NEW."sort"),
rtrim(CASE WHEN OLD."dinner_table_id" IS NOT NEW."dinner_table_id" THEN 'dinner_table_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."status" IS NOT NEW."status" THEN 'status,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."area_id" IS NOT NEW."area_id" THEN 'area_id,' ELSE '' END || CASE WHEN OLD."seats" IS NOT NEW."seats" THEN 'seats,' ELSE '' END || CASE WHEN OLD."shape" IS NOT NEW."shape" THEN 'shape,' ELSE '' END || CASE WHEN OLD."sort" IS NOT NEW."sort" THEN 'sort,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__dinner_tables__d" AFTER DELETE ON "dinner_tables"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'dinner_tables', 'D', json_array(OLD."dinner_table_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
DROP TRIGGER IF EXISTS "rpos_sync__rpos_table_areas__i";
DROP TRIGGER IF EXISTS "rpos_sync__rpos_table_areas__u";
DROP TRIGGER IF EXISTS "rpos_sync__rpos_table_areas__d";
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_table_areas__i" AFTER INSERT ON "rpos_table_areas"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_table_areas', 'I', json_array(NEW."area_id"),
json_object('area_id', NEW."area_id", 'name', NEW."name", 'sort', NEW."sort", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_table_areas__u" AFTER UPDATE ON "rpos_table_areas"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."area_id" IS NOT NEW."area_id" OR OLD."name" IS NOT NEW."name" OR OLD."sort" IS NOT NEW."sort" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_table_areas', 'U', json_array(OLD."area_id"),
json_object('area_id', NEW."area_id", 'name', NEW."name", 'sort', NEW."sort", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."area_id" IS NOT NEW."area_id" THEN 'area_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."sort" IS NOT NEW."sort" THEN 'sort,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_table_areas__d" AFTER DELETE ON "rpos_table_areas"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_table_areas', 'D', json_array(OLD."area_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;

INSERT INTO "rpos_table_areas" ("name", "sort", "deleted")
SELECT 'Main hall', 0, 0
WHERE NOT EXISTS (SELECT 1 FROM "rpos_table_areas");

UPDATE "dinner_tables"
SET "area_id" = (SELECT MIN("area_id") FROM "rpos_table_areas" WHERE "deleted" = 0), "sort" = "dinner_table_id"
WHERE "area_id" IS NULL;

-- T4 (#392): the Kitchen screen's module and the table grants. Rows only, given to nobody here (the Permissions tab gives
-- them; a shop that turns tables on gives tables_serve to who holds the Register, a step of its own):
--   kitchen        a module (name and description in language/*/module_lang.php), shown on Home (core/Grants::MENU_MAP),
--                  with its own grant, as giftcards has
--   tables_serve   "Serve tables", a permission of the Sales module (as cashups_ewallet is Cash count's)
--   tables_void    "Void sent items", the same
-- A shop's devices take the three rows on their next pull (modules and permissions are synced, 0041).
INSERT INTO "modules" ("name_lang_key", "desc_lang_key", "sort", "module_id")
SELECT 'module_kitchen', 'module_kitchen_desc', 75, 'kitchen'
WHERE NOT EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'kitchen');

INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'kitchen', 'kitchen', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'kitchen')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'kitchen');

INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'tables_serve', 'sales', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'sales')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'tables_serve');

INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'tables_void', 'sales', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'sales')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'tables_void');
