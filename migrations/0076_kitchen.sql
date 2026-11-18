-- radiance-pos migration 0076: kitchen stations, category routing and the ticket tables (#392, docs/KITCHEN.md section 6
-- "M3"; T9). Additive: only new tables, nothing reads the ticket tables yet (Send to kitchen is T10, the Kitchen screen T11),
-- so a shop that doesn't use the kitchen sees no change.
--   rpos_kitchen_stations  a station is a place that prepares items ("Kitchen", "Bar", "Grill"): name, order (sort), ticket
--                          copies (1 to 5, default 1), archived (deleted, as every list: archive by default)
--   rpos_kitchen_routes    one row a category: items.category (free text, NOCASE, unique) -> the station it goes to. A
--                          category with no row goes to the default station (app_config kitchen_default_station), or
--                          nowhere while none is set. route_id is the key the sync needs; the category is what is unique
--   rpos_kitchen_sends     one Send to kitchen: send_id (the idempotent id the apps make, unique), the held sale, the table,
--                          who, when, an order note
--   rpos_kitchen_tickets   one ticket a station a send: kind (new, void, change, moved), state, printing and bump marks
--   rpos_kitchen_lines     a ticket's lines, name as sent (a later rename of the item changes nothing)
--   rpos_kitchen_voids     why a sent line was voided: never deleted
-- Stations and routes are shop settings: the sync (0041) carries them (their triggers are written by
-- tools/sync-triggers.php, do not edit them by hand: php tools/sync-triggers.php --tables=rpos_kitchen_stations,rpos_kitchen_routes --create)
-- and a device takes them on its next pull. The sends, tickets, lines and voids are the shop's live state: not copied
-- into a device's file (core/Sync/Tables SKIP and COPY_EMPTY); an app's Send goes up as an operation (T10, T18).

CREATE TABLE IF NOT EXISTS "rpos_kitchen_stations" (
    "station_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "name" TEXT COLLATE NOCASE NOT NULL,
    "sort" INTEGER NOT NULL DEFAULT 0,
    "copies" INTEGER NOT NULL DEFAULT 1 CHECK ("copies" BETWEEN 1 AND 5),
    "deleted" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_kitchen_stations__name" ON "rpos_kitchen_stations" ("name") WHERE "deleted" = 0;

CREATE TABLE IF NOT EXISTS "rpos_kitchen_routes" (
    "route_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "category" TEXT COLLATE NOCASE NOT NULL,
    "station_id" INTEGER NOT NULL
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_kitchen_routes__category" ON "rpos_kitchen_routes" ("category");
CREATE INDEX IF NOT EXISTS "rpos_kitchen_routes__station_id" ON "rpos_kitchen_routes" ("station_id");

CREATE TABLE IF NOT EXISTS "rpos_kitchen_sends" (
    "send_row" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "send_id" TEXT NOT NULL,
    "sale_id" INTEGER NOT NULL,
    "dinner_table_id" INTEGER DEFAULT NULL,
    "sent_by" INTEGER NOT NULL DEFAULT 0,
    "sent_at" TEXT NOT NULL,
    "note" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_kitchen_sends__send_id" ON "rpos_kitchen_sends" ("send_id");
CREATE INDEX IF NOT EXISTS "rpos_kitchen_sends__sale_id" ON "rpos_kitchen_sends" ("sale_id");

CREATE TABLE IF NOT EXISTS "rpos_kitchen_tickets" (
    "ticket_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "send_id" TEXT NOT NULL,
    "station_id" INTEGER NOT NULL,
    "kind" TEXT NOT NULL DEFAULT 'new' CHECK ("kind" IN ('new', 'void', 'change', 'moved')),
    "state" TEXT NOT NULL DEFAULT 'new',
    "printed_at" TEXT DEFAULT NULL,
    "bumped_by" INTEGER DEFAULT NULL,
    "bumped_at" TEXT DEFAULT NULL,
    "recalled_at" TEXT DEFAULT NULL,
    "reprints" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_kitchen_tickets__station" ON "rpos_kitchen_tickets" ("station_id", "state");
CREATE INDEX IF NOT EXISTS "rpos_kitchen_tickets__send_id" ON "rpos_kitchen_tickets" ("send_id");

CREATE TABLE IF NOT EXISTS "rpos_kitchen_lines" (
    "ticket_id" INTEGER NOT NULL,
    "sale_id" INTEGER NOT NULL,
    "line" INTEGER NOT NULL,
    "item_id" INTEGER NOT NULL DEFAULT 0,
    "name" TEXT NOT NULL,
    "qty" REAL NOT NULL DEFAULT 1,
    "note" TEXT NOT NULL DEFAULT '',
    "added_by" INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY ("ticket_id", "line")
) STRICT, WITHOUT ROWID;
CREATE INDEX IF NOT EXISTS "rpos_kitchen_lines__sale" ON "rpos_kitchen_lines" ("sale_id", "line");

CREATE TABLE IF NOT EXISTS "rpos_kitchen_voids" (
    "ticket_id" INTEGER NOT NULL,
    "line" INTEGER NOT NULL,
    "reason" TEXT NOT NULL DEFAULT '',
    "by" INTEGER NOT NULL DEFAULT 0,
    "at" TEXT NOT NULL,
    PRIMARY KEY ("ticket_id", "line", "at")
) STRICT, WITHOUT ROWID;

-- the sync triggers of the two settings tables (generated):
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kitchen_stations__i" AFTER INSERT ON "rpos_kitchen_stations"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kitchen_stations', 'I', json_array(NEW."station_id"),
json_object('station_id', NEW."station_id", 'name', NEW."name", 'sort', NEW."sort", 'copies', NEW."copies", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kitchen_stations__u" AFTER UPDATE ON "rpos_kitchen_stations"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."station_id" IS NOT NEW."station_id" OR OLD."name" IS NOT NEW."name" OR OLD."sort" IS NOT NEW."sort" OR OLD."copies" IS NOT NEW."copies" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kitchen_stations', 'U', json_array(OLD."station_id"),
json_object('station_id', NEW."station_id", 'name', NEW."name", 'sort', NEW."sort", 'copies', NEW."copies", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."station_id" IS NOT NEW."station_id" THEN 'station_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."sort" IS NOT NEW."sort" THEN 'sort,' ELSE '' END || CASE WHEN OLD."copies" IS NOT NEW."copies" THEN 'copies,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kitchen_stations__d" AFTER DELETE ON "rpos_kitchen_stations"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kitchen_stations', 'D', json_array(OLD."station_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kitchen_routes__i" AFTER INSERT ON "rpos_kitchen_routes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kitchen_routes', 'I', json_array(NEW."route_id"),
json_object('route_id', NEW."route_id", 'category', NEW."category", 'station_id', NEW."station_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kitchen_routes__u" AFTER UPDATE ON "rpos_kitchen_routes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."route_id" IS NOT NEW."route_id" OR OLD."category" IS NOT NEW."category" OR OLD."station_id" IS NOT NEW."station_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kitchen_routes', 'U', json_array(OLD."route_id"),
json_object('route_id', NEW."route_id", 'category', NEW."category", 'station_id', NEW."station_id"),
rtrim(CASE WHEN OLD."route_id" IS NOT NEW."route_id" THEN 'route_id,' ELSE '' END || CASE WHEN OLD."category" IS NOT NEW."category" THEN 'category,' ELSE '' END || CASE WHEN OLD."station_id" IS NOT NEW."station_id" THEN 'station_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_kitchen_routes__d" AFTER DELETE ON "rpos_kitchen_routes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_kitchen_routes', 'D', json_array(OLD."route_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
