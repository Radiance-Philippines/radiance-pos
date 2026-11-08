-- radiance-pos migration 0043: the sync carries migration 0042's changes (radiance-pos-apps#6, P2.4; docs/SYNC.md section 6;
-- 0042: #249 the drawer's cash in and out from the register, #248 a shift's last sale). Additive: triggers only, no table
-- and no row changes; they log nothing until the shop's first device pairs (rpos_sync_self.enabled), so a shop without one
-- works exactly as before. Written by tools/sync-triggers.php (do not edit by hand):
--   rpos_cash_moves   a new table, synced and insert-only (core/Sync/Tables: a device writes only its own moves, a void
--                     of its own; the cashups or the sales grant): its three rpos_sync__ triggers
--     php tools/sync-triggers.php --tables=rpos_cash_moves --create
--   rpos_cash_shifts  its three triggers dropped and written again so they carry 0042's new column last_sale_id.
--                     Decided 2026-11-08: last_sale_id SYNCS. It is part of a shift's close, and a shift belongs to the
--                     device that opened it (DESIGN section 8), so it travels with that shift's row, as its other
--                     closing columns do
--     php tools/sync-triggers.php --tables=rpos_cash_shifts
-- 0041 and 0042 are never edited for this: a table or a column a later migration adds gets its triggers in that
-- migration or one after it.

CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_moves__i" AFTER INSERT ON "rpos_cash_moves"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_moves', 'I', json_array(NEW."move_id"),
json_object('move_id', NEW."move_id", 'cashup_id', NEW."cashup_id", 'direction', NEW."direction", 'amount', NEW."amount", 'reason', NEW."reason", 'note', NEW."note", 'person_id', NEW."person_id", 'created_at', NEW."created_at", 'voided_at', NEW."voided_at", 'voided_by', NEW."voided_by", 'void_reason', NEW."void_reason"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_moves__u" AFTER UPDATE ON "rpos_cash_moves"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."move_id" IS NOT NEW."move_id" OR OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."direction" IS NOT NEW."direction" OR OLD."amount" IS NOT NEW."amount" OR OLD."reason" IS NOT NEW."reason" OR OLD."note" IS NOT NEW."note" OR OLD."person_id" IS NOT NEW."person_id" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."voided_at" IS NOT NEW."voided_at" OR OLD."voided_by" IS NOT NEW."voided_by" OR OLD."void_reason" IS NOT NEW."void_reason")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_moves', 'U', json_array(OLD."move_id"),
json_object('move_id', NEW."move_id", 'cashup_id', NEW."cashup_id", 'direction', NEW."direction", 'amount', NEW."amount", 'reason', NEW."reason", 'note', NEW."note", 'person_id', NEW."person_id", 'created_at', NEW."created_at", 'voided_at', NEW."voided_at", 'voided_by', NEW."voided_by", 'void_reason', NEW."void_reason"),
rtrim(CASE WHEN OLD."move_id" IS NOT NEW."move_id" THEN 'move_id,' ELSE '' END || CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."direction" IS NOT NEW."direction" THEN 'direction,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END || CASE WHEN OLD."reason" IS NOT NEW."reason" THEN 'reason,' ELSE '' END || CASE WHEN OLD."note" IS NOT NEW."note" THEN 'note,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."voided_at" IS NOT NEW."voided_at" THEN 'voided_at,' ELSE '' END || CASE WHEN OLD."voided_by" IS NOT NEW."voided_by" THEN 'voided_by,' ELSE '' END || CASE WHEN OLD."void_reason" IS NOT NEW."void_reason" THEN 'void_reason,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_moves__d" AFTER DELETE ON "rpos_cash_moves"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_moves', 'D', json_array(OLD."move_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
DROP TRIGGER IF EXISTS "rpos_sync__rpos_cash_shifts__i";
DROP TRIGGER IF EXISTS "rpos_sync__rpos_cash_shifts__u";
DROP TRIGGER IF EXISTS "rpos_sync__rpos_cash_shifts__d";
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_shifts__i" AFTER INSERT ON "rpos_cash_shifts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_shifts', 'I', json_array(NEW."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'opened_at', NEW."opened_at", 'closed_at', NEW."closed_at", 'closed_by', NEW."closed_by", 'location_id', NEW."location_id", 'gcash_counted', NEW."gcash_counted", 'last_sale_id', NEW."last_sale_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_shifts__u" AFTER UPDATE ON "rpos_cash_shifts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."opened_at" IS NOT NEW."opened_at" OR OLD."closed_at" IS NOT NEW."closed_at" OR OLD."closed_by" IS NOT NEW."closed_by" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."gcash_counted" IS NOT NEW."gcash_counted" OR OLD."last_sale_id" IS NOT NEW."last_sale_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_shifts', 'U', json_array(OLD."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'opened_at', NEW."opened_at", 'closed_at', NEW."closed_at", 'closed_by', NEW."closed_by", 'location_id', NEW."location_id", 'gcash_counted', NEW."gcash_counted", 'last_sale_id', NEW."last_sale_id"),
rtrim(CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."opened_at" IS NOT NEW."opened_at" THEN 'opened_at,' ELSE '' END || CASE WHEN OLD."closed_at" IS NOT NEW."closed_at" THEN 'closed_at,' ELSE '' END || CASE WHEN OLD."closed_by" IS NOT NEW."closed_by" THEN 'closed_by,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."gcash_counted" IS NOT NEW."gcash_counted" THEN 'gcash_counted,' ELSE '' END || CASE WHEN OLD."last_sale_id" IS NOT NEW."last_sale_id" THEN 'last_sale_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_shifts__d" AFTER DELETE ON "rpos_cash_shifts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_shifts', 'D', json_array(OLD."cashup_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
