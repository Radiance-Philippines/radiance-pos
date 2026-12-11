-- radiance-pos migration 0041: the sync with the Radiance POS apps (radiance-pos-apps#6, P2.4 and P2.5; owner, 2026-11-08,
-- dialog "Oo, simulan na sa demo"; radiance-pos-apps docs/SYNC.md). Additive: new tables, a view and triggers, IF NOT
-- EXISTS; nothing is logged until the shop's first PC is paired (rpos_sync_self.enabled), so a shop without a paired PC
-- works exactly as before. core/Sync, modules/sync, modules/devices.
--   rpos_sync_self        this file in the sync: its node (0 the server, d on device d) and whether its changes are logged
--   rpos_sync_ctx         one row only while a batch from elsewhere is applied, inside its transaction: whose it is, and
--                         its entry's sequence and clock, which the triggers write instead of this file's own
--   rpos_sync_log         every change of a synced table (core/Sync/Tables), one entry per row: seq (a device's push
--                         sequence, the server's pull cursor), origin, origin_seq, hlc (the hybrid clock), tbl, op
--                         (I / U / D), pk (the key as a JSON array), data (the new row as a JSON object), cols (an update's
--                         changed columns), delta (a balance's change), at (UTC)
--   rpos_sync_stamp       the view the triggers read who and when from
--   rpos_sync_ids         the last id the server gave each table while its sync is on (core/Sync/Ids): an id used once
--                         is never given again, as AUTOINCREMENT promised before a device's rows were in the table
--   rpos_devices          a paired PC or phone: its key (EC P-256, made in its TPM or key store, never leaving it), where
--                         its key lives, the unlock key that lets a person's first online sign-in open the device's copy,
--                         who paired it, its last contact, push and pull, the last entry applied and its hash (exactly
--                         once, the hash chain), its last problem, revoked
--   rpos_device_links     a one-time pairing code an owner or admin makes in Office > Devices: kept hashed, 10 minutes, once
--   rpos_device_sigs      the signatures seen in the last few minutes, so one is never accepted twice
--   rpos_device_copies    each device's copy of the shop (the first download, P2.5): its latest; the ones before are
--                         moved to the shop's backups/device-copies/, never deleted
--   rpos_device_copy_makes when each copy was begun: a device makes at most one in 10 minutes, a shop ten in an hour
--   rpos_device_people    a person's token on a device, minted at their online sign-in (kept hashed, 30 days): a
--                         device's changes and its pulls carry a person who signed in on it, checked against their grants
--   rpos_sync_marks       the sync's own times (when the log was last pruned)
--   rpos_sync_conflicts   a change that lost to a later one of the same field (DESIGN section 8: both kept, the owner told)
--   rpos_sync_sale_checks each synced sale worked out again by the server's own engine: ok, or what differs (the sale
--                         itself is never changed)
CREATE TABLE IF NOT EXISTS "rpos_sync_self" (
    "id" INTEGER PRIMARY KEY CHECK ("id" = 1),
    "node" INTEGER NOT NULL DEFAULT 0,
    "enabled" INTEGER NOT NULL DEFAULT 0
) STRICT;
INSERT OR IGNORE INTO "rpos_sync_self" ("id", "node", "enabled") VALUES (1, 0, 0);
CREATE TABLE IF NOT EXISTS "rpos_sync_ctx" (
    "id" INTEGER PRIMARY KEY CHECK ("id" = 1),
    "origin" INTEGER NOT NULL,
    "origin_seq" INTEGER,
    "hlc" INTEGER NOT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_sync_log" (
    "seq" INTEGER PRIMARY KEY AUTOINCREMENT,
    "origin" INTEGER NOT NULL,
    "origin_seq" INTEGER,
    "hlc" INTEGER NOT NULL,
    "tbl" TEXT NOT NULL,
    "op" TEXT NOT NULL,
    "pk" TEXT NOT NULL,
    "data" TEXT,
    "cols" TEXT,
    "delta" TEXT,
    "at" TEXT NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_sync_log__hlc" ON "rpos_sync_log" ("hlc");
CREATE INDEX IF NOT EXISTS "rpos_sync_log__row" ON "rpos_sync_log" ("tbl", "pk", "seq");
CREATE INDEX IF NOT EXISTS "rpos_sync_log__origin" ON "rpos_sync_log" ("origin", "seq");
CREATE VIEW IF NOT EXISTS "rpos_sync_stamp" AS SELECT
    coalesce((SELECT "origin" FROM "rpos_sync_ctx" WHERE "id" = 1), (SELECT "node" FROM "rpos_sync_self" WHERE "id" = 1), 0) AS "origin",
    (SELECT "origin_seq" FROM "rpos_sync_ctx" WHERE "id" = 1) AS "origin_seq",
    coalesce((SELECT "hlc" FROM "rpos_sync_ctx" WHERE "id" = 1),
        max(CAST((julianday('now') - 2440587.5) * 86400000 AS INTEGER) * 1000, coalesce((SELECT max("hlc") FROM "rpos_sync_log"), 0) + 1)) AS "hlc";
CREATE TABLE IF NOT EXISTS "rpos_sync_ids" (
    "tbl" TEXT PRIMARY KEY,
    "last" INTEGER NOT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_devices" (
    "device_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "name" TEXT NOT NULL DEFAULT '',
    "platform" TEXT NOT NULL DEFAULT '',
    "app_version" TEXT NOT NULL DEFAULT '',
    "public_key" TEXT NOT NULL,
    "key_store" TEXT NOT NULL DEFAULT '',
    "unlock_key" TEXT NOT NULL,
    "schema" INTEGER NOT NULL DEFAULT 0,
    "paired_at" TEXT NOT NULL,
    "paired_by" INTEGER NOT NULL DEFAULT 0,
    "last_seen_at" TEXT DEFAULT NULL,
    "last_push_at" TEXT DEFAULT NULL,
    "last_pull_at" TEXT DEFAULT NULL,
    "applied_seq" INTEGER NOT NULL DEFAULT 0,
    "applied_hash" TEXT NOT NULL DEFAULT '0000000000000000000000000000000000000000000000000000000000000000',
    "cursor" INTEGER NOT NULL DEFAULT 0,
    "last_error" TEXT NOT NULL DEFAULT '',
    "last_error_at" TEXT DEFAULT NULL,
    "signin_fails" INTEGER NOT NULL DEFAULT 0,
    "signin_fail_at" INTEGER NOT NULL DEFAULT 0,
    "revoked_at" TEXT DEFAULT NULL,
    "revoked_by" INTEGER DEFAULT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_device_links" (
    "code_hash" TEXT PRIMARY KEY,
    "made_by" INTEGER NOT NULL DEFAULT 0,
    "made_at" TEXT NOT NULL,
    "expires_at" TEXT NOT NULL,
    "used_at" TEXT DEFAULT NULL,
    "used_by_device" INTEGER DEFAULT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_device_sigs" (
    "sig_hash" TEXT PRIMARY KEY,
    "device_id" INTEGER NOT NULL,
    "at" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_device_sigs__at" ON "rpos_device_sigs" ("at");
CREATE TABLE IF NOT EXISTS "rpos_device_copies" (
    "copy_id" TEXT PRIMARY KEY,
    "device_id" INTEGER NOT NULL,
    "made_at" TEXT NOT NULL,
    "file" TEXT NOT NULL,
    "bytes" INTEGER NOT NULL,
    "sha256" TEXT NOT NULL,
    "cursor" INTEGER NOT NULL,
    "schema" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_device_copies__device" ON "rpos_device_copies" ("device_id");
CREATE TABLE IF NOT EXISTS "rpos_sync_conflicts" (
    "conflict_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "tbl" TEXT NOT NULL,
    "pk" TEXT NOT NULL,
    "col" TEXT NOT NULL,
    "kept_hlc" INTEGER NOT NULL,
    "kept_origin" INTEGER NOT NULL,
    "lost_hlc" INTEGER NOT NULL,
    "lost_origin" INTEGER NOT NULL,
    "lost_value" TEXT,
    "at" TEXT NOT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_sync_sale_checks" (
    "sale_id" INTEGER PRIMARY KEY,
    "device_id" INTEGER NOT NULL,
    "checked_at" TEXT NOT NULL,
    "status" TEXT NOT NULL,
    "detail" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_sync_sale_checks__device" ON "rpos_sync_sale_checks" ("device_id", "status");
CREATE TABLE IF NOT EXISTS "rpos_device_copy_makes" (
    "device_id" INTEGER NOT NULL,
    "at" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_device_copy_makes__at" ON "rpos_device_copy_makes" ("at");
CREATE TABLE IF NOT EXISTS "rpos_device_people" (
    "device_id" INTEGER NOT NULL,
    "person_id" INTEGER NOT NULL,
    "token_hash" TEXT NOT NULL,
    "issued_at" INTEGER NOT NULL,
    "expires_at" INTEGER NOT NULL,
    "revoked_at" INTEGER,
    PRIMARY KEY ("device_id", "person_id")
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_sync_marks" (
    "name" TEXT PRIMARY KEY,
    "at" INTEGER NOT NULL
) STRICT;
-- Office > Devices (modules/devices) is Office's own tile, for whoever holds the Employees grant (as Office > Phones):
-- no module row, permission or grant is added.

-- ---- the triggers, written by tools/sync-triggers.php from the schema (do not edit by hand) ----
CREATE TRIGGER IF NOT EXISTS "rpos_sync__app_config__i" AFTER INSERT ON "app_config"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND NEW."key" NOT IN ('smtp_pass', 'smtp_user', 'mailchimp_api_key', 'mailchimp_list_id', 'msg_pwd', 'msg_uid', 'turnstile_secret_key', 'order_client_api_key', 'order_server_api_key', 'encryption_key')
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'app_config', 'I', json_array(NEW."key"),
json_object('key', NEW."key", 'value', NEW."value"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__app_config__u" AFTER UPDATE ON "app_config"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND OLD."key" NOT IN ('smtp_pass', 'smtp_user', 'mailchimp_api_key', 'mailchimp_list_id', 'msg_pwd', 'msg_uid', 'turnstile_secret_key', 'order_client_api_key', 'order_server_api_key', 'encryption_key') AND NEW."key" NOT IN ('smtp_pass', 'smtp_user', 'mailchimp_api_key', 'mailchimp_list_id', 'msg_pwd', 'msg_uid', 'turnstile_secret_key', 'order_client_api_key', 'order_server_api_key', 'encryption_key') AND (OLD."key" IS NOT NEW."key" OR OLD."value" IS NOT NEW."value")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'app_config', 'U', json_array(OLD."key"),
json_object('key', NEW."key", 'value', NEW."value"),
rtrim(CASE WHEN OLD."key" IS NOT NEW."key" THEN 'key,' ELSE '' END || CASE WHEN OLD."value" IS NOT NEW."value" THEN 'value,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__app_config__d" AFTER DELETE ON "app_config"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND OLD."key" NOT IN ('smtp_pass', 'smtp_user', 'mailchimp_api_key', 'mailchimp_list_id', 'msg_pwd', 'msg_uid', 'turnstile_secret_key', 'order_client_api_key', 'order_server_api_key', 'encryption_key')
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'app_config', 'D', json_array(OLD."key"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_definitions__i" AFTER INSERT ON "attribute_definitions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_definitions', 'I', json_array(NEW."definition_id"),
json_object('definition_id', NEW."definition_id", 'definition_name', NEW."definition_name", 'definition_type', NEW."definition_type", 'definition_unit', NEW."definition_unit", 'definition_flags', NEW."definition_flags", 'definition_fk', NEW."definition_fk", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_definitions__u" AFTER UPDATE ON "attribute_definitions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."definition_id" IS NOT NEW."definition_id" OR OLD."definition_name" IS NOT NEW."definition_name" OR OLD."definition_type" IS NOT NEW."definition_type" OR OLD."definition_unit" IS NOT NEW."definition_unit" OR OLD."definition_flags" IS NOT NEW."definition_flags" OR OLD."definition_fk" IS NOT NEW."definition_fk" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_definitions', 'U', json_array(OLD."definition_id"),
json_object('definition_id', NEW."definition_id", 'definition_name', NEW."definition_name", 'definition_type', NEW."definition_type", 'definition_unit', NEW."definition_unit", 'definition_flags', NEW."definition_flags", 'definition_fk', NEW."definition_fk", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."definition_id" IS NOT NEW."definition_id" THEN 'definition_id,' ELSE '' END || CASE WHEN OLD."definition_name" IS NOT NEW."definition_name" THEN 'definition_name,' ELSE '' END || CASE WHEN OLD."definition_type" IS NOT NEW."definition_type" THEN 'definition_type,' ELSE '' END || CASE WHEN OLD."definition_unit" IS NOT NEW."definition_unit" THEN 'definition_unit,' ELSE '' END || CASE WHEN OLD."definition_flags" IS NOT NEW."definition_flags" THEN 'definition_flags,' ELSE '' END || CASE WHEN OLD."definition_fk" IS NOT NEW."definition_fk" THEN 'definition_fk,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_definitions__d" AFTER DELETE ON "attribute_definitions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_definitions', 'D', json_array(OLD."definition_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_links__i" AFTER INSERT ON "attribute_links"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_links', 'I', json_array(NEW."attribute_id", NEW."definition_id", NEW."item_id", NEW."sale_id", NEW."receiving_id"),
json_object('attribute_id', NEW."attribute_id", 'definition_id', NEW."definition_id", 'item_id', NEW."item_id", 'sale_id', NEW."sale_id", 'receiving_id', NEW."receiving_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_links__u" AFTER UPDATE ON "attribute_links"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."attribute_id" IS NOT NEW."attribute_id" OR OLD."definition_id" IS NOT NEW."definition_id" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."receiving_id" IS NOT NEW."receiving_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_links', 'U', json_array(OLD."attribute_id", OLD."definition_id", OLD."item_id", OLD."sale_id", OLD."receiving_id"),
json_object('attribute_id', NEW."attribute_id", 'definition_id', NEW."definition_id", 'item_id', NEW."item_id", 'sale_id', NEW."sale_id", 'receiving_id', NEW."receiving_id"),
rtrim(CASE WHEN OLD."attribute_id" IS NOT NEW."attribute_id" THEN 'attribute_id,' ELSE '' END || CASE WHEN OLD."definition_id" IS NOT NEW."definition_id" THEN 'definition_id,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."receiving_id" IS NOT NEW."receiving_id" THEN 'receiving_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_links__d" AFTER DELETE ON "attribute_links"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_links', 'D', json_array(OLD."attribute_id", OLD."definition_id", OLD."item_id", OLD."sale_id", OLD."receiving_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_values__i" AFTER INSERT ON "attribute_values"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_values', 'I', json_array(NEW."attribute_id"),
json_object('attribute_id', NEW."attribute_id", 'attribute_value', NEW."attribute_value", 'attribute_date', NEW."attribute_date", 'attribute_decimal', NEW."attribute_decimal"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_values__u" AFTER UPDATE ON "attribute_values"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."attribute_id" IS NOT NEW."attribute_id" OR OLD."attribute_value" IS NOT NEW."attribute_value" OR OLD."attribute_date" IS NOT NEW."attribute_date" OR OLD."attribute_decimal" IS NOT NEW."attribute_decimal")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_values', 'U', json_array(OLD."attribute_id"),
json_object('attribute_id', NEW."attribute_id", 'attribute_value', NEW."attribute_value", 'attribute_date', NEW."attribute_date", 'attribute_decimal', NEW."attribute_decimal"),
rtrim(CASE WHEN OLD."attribute_id" IS NOT NEW."attribute_id" THEN 'attribute_id,' ELSE '' END || CASE WHEN OLD."attribute_value" IS NOT NEW."attribute_value" THEN 'attribute_value,' ELSE '' END || CASE WHEN OLD."attribute_date" IS NOT NEW."attribute_date" THEN 'attribute_date,' ELSE '' END || CASE WHEN OLD."attribute_decimal" IS NOT NEW."attribute_decimal" THEN 'attribute_decimal,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__attribute_values__d" AFTER DELETE ON "attribute_values"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'attribute_values', 'D', json_array(OLD."attribute_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__cash_up__i" AFTER INSERT ON "cash_up"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'cash_up', 'I', json_array(NEW."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'open_date', NEW."open_date", 'close_date', NEW."close_date", 'open_amount_cash', NEW."open_amount_cash", 'transfer_amount_cash', NEW."transfer_amount_cash", 'note', NEW."note", 'closed_amount_cash', NEW."closed_amount_cash", 'closed_amount_card', NEW."closed_amount_card", 'closed_amount_check', NEW."closed_amount_check", 'closed_amount_total', NEW."closed_amount_total", 'description', NEW."description", 'open_employee_id', NEW."open_employee_id", 'close_employee_id', NEW."close_employee_id", 'deleted', NEW."deleted", 'closed_amount_due', NEW."closed_amount_due"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__cash_up__u" AFTER UPDATE ON "cash_up"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."open_date" IS NOT NEW."open_date" OR OLD."close_date" IS NOT NEW."close_date" OR OLD."open_amount_cash" IS NOT NEW."open_amount_cash" OR OLD."transfer_amount_cash" IS NOT NEW."transfer_amount_cash" OR OLD."note" IS NOT NEW."note" OR OLD."closed_amount_cash" IS NOT NEW."closed_amount_cash" OR OLD."closed_amount_card" IS NOT NEW."closed_amount_card" OR OLD."closed_amount_check" IS NOT NEW."closed_amount_check" OR OLD."closed_amount_total" IS NOT NEW."closed_amount_total" OR OLD."description" IS NOT NEW."description" OR OLD."open_employee_id" IS NOT NEW."open_employee_id" OR OLD."close_employee_id" IS NOT NEW."close_employee_id" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."closed_amount_due" IS NOT NEW."closed_amount_due")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'cash_up', 'U', json_array(OLD."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'open_date', NEW."open_date", 'close_date', NEW."close_date", 'open_amount_cash', NEW."open_amount_cash", 'transfer_amount_cash', NEW."transfer_amount_cash", 'note', NEW."note", 'closed_amount_cash', NEW."closed_amount_cash", 'closed_amount_card', NEW."closed_amount_card", 'closed_amount_check', NEW."closed_amount_check", 'closed_amount_total', NEW."closed_amount_total", 'description', NEW."description", 'open_employee_id', NEW."open_employee_id", 'close_employee_id', NEW."close_employee_id", 'deleted', NEW."deleted", 'closed_amount_due', NEW."closed_amount_due"),
rtrim(CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."open_date" IS NOT NEW."open_date" THEN 'open_date,' ELSE '' END || CASE WHEN OLD."close_date" IS NOT NEW."close_date" THEN 'close_date,' ELSE '' END || CASE WHEN OLD."open_amount_cash" IS NOT NEW."open_amount_cash" THEN 'open_amount_cash,' ELSE '' END || CASE WHEN OLD."transfer_amount_cash" IS NOT NEW."transfer_amount_cash" THEN 'transfer_amount_cash,' ELSE '' END || CASE WHEN OLD."note" IS NOT NEW."note" THEN 'note,' ELSE '' END || CASE WHEN OLD."closed_amount_cash" IS NOT NEW."closed_amount_cash" THEN 'closed_amount_cash,' ELSE '' END || CASE WHEN OLD."closed_amount_card" IS NOT NEW."closed_amount_card" THEN 'closed_amount_card,' ELSE '' END || CASE WHEN OLD."closed_amount_check" IS NOT NEW."closed_amount_check" THEN 'closed_amount_check,' ELSE '' END || CASE WHEN OLD."closed_amount_total" IS NOT NEW."closed_amount_total" THEN 'closed_amount_total,' ELSE '' END || CASE WHEN OLD."description" IS NOT NEW."description" THEN 'description,' ELSE '' END || CASE WHEN OLD."open_employee_id" IS NOT NEW."open_employee_id" THEN 'open_employee_id,' ELSE '' END || CASE WHEN OLD."close_employee_id" IS NOT NEW."close_employee_id" THEN 'close_employee_id,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."closed_amount_due" IS NOT NEW."closed_amount_due" THEN 'closed_amount_due,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__cash_up__d" AFTER DELETE ON "cash_up"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'cash_up', 'D', json_array(OLD."cashup_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers__i" AFTER INSERT ON "customers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers', 'I', json_array(NEW."person_id"),
json_object('person_id', NEW."person_id", 'company_name', NEW."company_name", 'account_number', NEW."account_number", 'taxable', NEW."taxable", 'tax_id', NEW."tax_id", 'sales_tax_code_id', NEW."sales_tax_code_id", 'discount', NEW."discount", 'discount_type', NEW."discount_type", 'discount_code', NEW."discount_code", 'package_id', NEW."package_id", 'points', NEW."points", 'deleted', NEW."deleted", 'date', NEW."date", 'employee_id', NEW."employee_id", 'consent', NEW."consent"),
NULL, json_object('points', NEW."points"), strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers__u" AFTER UPDATE ON "customers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."person_id" IS NOT NEW."person_id" OR OLD."company_name" IS NOT NEW."company_name" OR OLD."account_number" IS NOT NEW."account_number" OR OLD."taxable" IS NOT NEW."taxable" OR OLD."tax_id" IS NOT NEW."tax_id" OR OLD."sales_tax_code_id" IS NOT NEW."sales_tax_code_id" OR OLD."discount" IS NOT NEW."discount" OR OLD."discount_type" IS NOT NEW."discount_type" OR OLD."discount_code" IS NOT NEW."discount_code" OR OLD."package_id" IS NOT NEW."package_id" OR OLD."points" IS NOT NEW."points" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."date" IS NOT NEW."date" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."consent" IS NOT NEW."consent")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers', 'U', json_array(OLD."person_id"),
json_object('person_id', NEW."person_id", 'company_name', NEW."company_name", 'account_number', NEW."account_number", 'taxable', NEW."taxable", 'tax_id', NEW."tax_id", 'sales_tax_code_id', NEW."sales_tax_code_id", 'discount', NEW."discount", 'discount_type', NEW."discount_type", 'discount_code', NEW."discount_code", 'package_id', NEW."package_id", 'points', NEW."points", 'deleted', NEW."deleted", 'date', NEW."date", 'employee_id', NEW."employee_id", 'consent', NEW."consent"),
rtrim(CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."company_name" IS NOT NEW."company_name" THEN 'company_name,' ELSE '' END || CASE WHEN OLD."account_number" IS NOT NEW."account_number" THEN 'account_number,' ELSE '' END || CASE WHEN OLD."taxable" IS NOT NEW."taxable" THEN 'taxable,' ELSE '' END || CASE WHEN OLD."tax_id" IS NOT NEW."tax_id" THEN 'tax_id,' ELSE '' END || CASE WHEN OLD."sales_tax_code_id" IS NOT NEW."sales_tax_code_id" THEN 'sales_tax_code_id,' ELSE '' END || CASE WHEN OLD."discount" IS NOT NEW."discount" THEN 'discount,' ELSE '' END || CASE WHEN OLD."discount_type" IS NOT NEW."discount_type" THEN 'discount_type,' ELSE '' END || CASE WHEN OLD."discount_code" IS NOT NEW."discount_code" THEN 'discount_code,' ELSE '' END || CASE WHEN OLD."package_id" IS NOT NEW."package_id" THEN 'package_id,' ELSE '' END || CASE WHEN OLD."points" IS NOT NEW."points" THEN 'points,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."date" IS NOT NEW."date" THEN 'date,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."consent" IS NOT NEW."consent" THEN 'consent,' ELSE '' END, ','),
CASE WHEN OLD."points" IS NOT NEW."points" THEN json_object('points', NEW."points" - OLD."points") END, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers__d" AFTER DELETE ON "customers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers', 'D', json_array(OLD."person_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers_packages__i" AFTER INSERT ON "customers_packages"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers_packages', 'I', json_array(NEW."package_id"),
json_object('package_id', NEW."package_id", 'package_name', NEW."package_name", 'points_percent', NEW."points_percent", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers_packages__u" AFTER UPDATE ON "customers_packages"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."package_id" IS NOT NEW."package_id" OR OLD."package_name" IS NOT NEW."package_name" OR OLD."points_percent" IS NOT NEW."points_percent" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers_packages', 'U', json_array(OLD."package_id"),
json_object('package_id', NEW."package_id", 'package_name', NEW."package_name", 'points_percent', NEW."points_percent", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."package_id" IS NOT NEW."package_id" THEN 'package_id,' ELSE '' END || CASE WHEN OLD."package_name" IS NOT NEW."package_name" THEN 'package_name,' ELSE '' END || CASE WHEN OLD."points_percent" IS NOT NEW."points_percent" THEN 'points_percent,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers_packages__d" AFTER DELETE ON "customers_packages"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers_packages', 'D', json_array(OLD."package_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers_points__i" AFTER INSERT ON "customers_points"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers_points', 'I', json_array(NEW."id"),
json_object('id', NEW."id", 'person_id', NEW."person_id", 'package_id', NEW."package_id", 'sale_id', NEW."sale_id", 'points_earned', NEW."points_earned"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers_points__u" AFTER UPDATE ON "customers_points"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."id" IS NOT NEW."id" OR OLD."person_id" IS NOT NEW."person_id" OR OLD."package_id" IS NOT NEW."package_id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."points_earned" IS NOT NEW."points_earned")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers_points', 'U', json_array(OLD."id"),
json_object('id', NEW."id", 'person_id', NEW."person_id", 'package_id', NEW."package_id", 'sale_id', NEW."sale_id", 'points_earned', NEW."points_earned"),
rtrim(CASE WHEN OLD."id" IS NOT NEW."id" THEN 'id,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."package_id" IS NOT NEW."package_id" THEN 'package_id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."points_earned" IS NOT NEW."points_earned" THEN 'points_earned,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__customers_points__d" AFTER DELETE ON "customers_points"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'customers_points', 'D', json_array(OLD."id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__dinner_tables__i" AFTER INSERT ON "dinner_tables"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'dinner_tables', 'I', json_array(NEW."dinner_table_id"),
json_object('dinner_table_id', NEW."dinner_table_id", 'name', NEW."name", 'status', NEW."status", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__dinner_tables__u" AFTER UPDATE ON "dinner_tables"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."dinner_table_id" IS NOT NEW."dinner_table_id" OR OLD."name" IS NOT NEW."name" OR OLD."status" IS NOT NEW."status" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'dinner_tables', 'U', json_array(OLD."dinner_table_id"),
json_object('dinner_table_id', NEW."dinner_table_id", 'name', NEW."name", 'status', NEW."status", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."dinner_table_id" IS NOT NEW."dinner_table_id" THEN 'dinner_table_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."status" IS NOT NEW."status" THEN 'status,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__dinner_tables__d" AFTER DELETE ON "dinner_tables"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'dinner_tables', 'D', json_array(OLD."dinner_table_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__employees__i" AFTER INSERT ON "employees"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'employees', 'I', json_array(NEW."person_id"),
json_object('username', NEW."username", 'person_id', NEW."person_id", 'deleted', NEW."deleted", 'language', NEW."language", 'language_code', NEW."language_code", 'register_view', NEW."register_view"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__employees__u" AFTER UPDATE ON "employees"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."username" IS NOT NEW."username" OR OLD."person_id" IS NOT NEW."person_id" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."language" IS NOT NEW."language" OR OLD."language_code" IS NOT NEW."language_code" OR OLD."register_view" IS NOT NEW."register_view")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'employees', 'U', json_array(OLD."person_id"),
json_object('username', NEW."username", 'person_id', NEW."person_id", 'deleted', NEW."deleted", 'language', NEW."language", 'language_code', NEW."language_code", 'register_view', NEW."register_view"),
rtrim(CASE WHEN OLD."username" IS NOT NEW."username" THEN 'username,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."language" IS NOT NEW."language" THEN 'language,' ELSE '' END || CASE WHEN OLD."language_code" IS NOT NEW."language_code" THEN 'language_code,' ELSE '' END || CASE WHEN OLD."register_view" IS NOT NEW."register_view" THEN 'register_view,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__employees__d" AFTER DELETE ON "employees"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'employees', 'D', json_array(OLD."person_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__expense_categories__i" AFTER INSERT ON "expense_categories"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'expense_categories', 'I', json_array(NEW."expense_category_id"),
json_object('expense_category_id', NEW."expense_category_id", 'category_name', NEW."category_name", 'category_description', NEW."category_description", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__expense_categories__u" AFTER UPDATE ON "expense_categories"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."expense_category_id" IS NOT NEW."expense_category_id" OR OLD."category_name" IS NOT NEW."category_name" OR OLD."category_description" IS NOT NEW."category_description" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'expense_categories', 'U', json_array(OLD."expense_category_id"),
json_object('expense_category_id', NEW."expense_category_id", 'category_name', NEW."category_name", 'category_description', NEW."category_description", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."expense_category_id" IS NOT NEW."expense_category_id" THEN 'expense_category_id,' ELSE '' END || CASE WHEN OLD."category_name" IS NOT NEW."category_name" THEN 'category_name,' ELSE '' END || CASE WHEN OLD."category_description" IS NOT NEW."category_description" THEN 'category_description,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__expense_categories__d" AFTER DELETE ON "expense_categories"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'expense_categories', 'D', json_array(OLD."expense_category_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__expenses__i" AFTER INSERT ON "expenses"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'expenses', 'I', json_array(NEW."expense_id"),
json_object('expense_id', NEW."expense_id", 'date', NEW."date", 'amount', NEW."amount", 'payment_type', NEW."payment_type", 'expense_category_id', NEW."expense_category_id", 'description', NEW."description", 'employee_id', NEW."employee_id", 'deleted', NEW."deleted", 'supplier_tax_code', NEW."supplier_tax_code", 'tax_amount', NEW."tax_amount", 'supplier_id', NEW."supplier_id", 'location_id', NEW."location_id", 'wallet_id', NEW."wallet_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__expenses__u" AFTER UPDATE ON "expenses"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."expense_id" IS NOT NEW."expense_id" OR OLD."date" IS NOT NEW."date" OR OLD."amount" IS NOT NEW."amount" OR OLD."payment_type" IS NOT NEW."payment_type" OR OLD."expense_category_id" IS NOT NEW."expense_category_id" OR OLD."description" IS NOT NEW."description" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."supplier_tax_code" IS NOT NEW."supplier_tax_code" OR OLD."tax_amount" IS NOT NEW."tax_amount" OR OLD."supplier_id" IS NOT NEW."supplier_id" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."wallet_id" IS NOT NEW."wallet_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'expenses', 'U', json_array(OLD."expense_id"),
json_object('expense_id', NEW."expense_id", 'date', NEW."date", 'amount', NEW."amount", 'payment_type', NEW."payment_type", 'expense_category_id', NEW."expense_category_id", 'description', NEW."description", 'employee_id', NEW."employee_id", 'deleted', NEW."deleted", 'supplier_tax_code', NEW."supplier_tax_code", 'tax_amount', NEW."tax_amount", 'supplier_id', NEW."supplier_id", 'location_id', NEW."location_id", 'wallet_id', NEW."wallet_id"),
rtrim(CASE WHEN OLD."expense_id" IS NOT NEW."expense_id" THEN 'expense_id,' ELSE '' END || CASE WHEN OLD."date" IS NOT NEW."date" THEN 'date,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END || CASE WHEN OLD."payment_type" IS NOT NEW."payment_type" THEN 'payment_type,' ELSE '' END || CASE WHEN OLD."expense_category_id" IS NOT NEW."expense_category_id" THEN 'expense_category_id,' ELSE '' END || CASE WHEN OLD."description" IS NOT NEW."description" THEN 'description,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."supplier_tax_code" IS NOT NEW."supplier_tax_code" THEN 'supplier_tax_code,' ELSE '' END || CASE WHEN OLD."tax_amount" IS NOT NEW."tax_amount" THEN 'tax_amount,' ELSE '' END || CASE WHEN OLD."supplier_id" IS NOT NEW."supplier_id" THEN 'supplier_id,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."wallet_id" IS NOT NEW."wallet_id" THEN 'wallet_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__expenses__d" AFTER DELETE ON "expenses"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'expenses', 'D', json_array(OLD."expense_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__giftcards__i" AFTER INSERT ON "giftcards"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'giftcards', 'I', json_array(NEW."giftcard_id"),
json_object('record_time', NEW."record_time", 'giftcard_id', NEW."giftcard_id", 'giftcard_number', NEW."giftcard_number", 'value', NEW."value", 'deleted', NEW."deleted", 'person_id', NEW."person_id"),
NULL, json_object('value', NEW."value"), strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__giftcards__u" AFTER UPDATE ON "giftcards"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."record_time" IS NOT NEW."record_time" OR OLD."giftcard_id" IS NOT NEW."giftcard_id" OR OLD."giftcard_number" IS NOT NEW."giftcard_number" OR OLD."value" IS NOT NEW."value" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."person_id" IS NOT NEW."person_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'giftcards', 'U', json_array(OLD."giftcard_id"),
json_object('record_time', NEW."record_time", 'giftcard_id', NEW."giftcard_id", 'giftcard_number', NEW."giftcard_number", 'value', NEW."value", 'deleted', NEW."deleted", 'person_id', NEW."person_id"),
rtrim(CASE WHEN OLD."record_time" IS NOT NEW."record_time" THEN 'record_time,' ELSE '' END || CASE WHEN OLD."giftcard_id" IS NOT NEW."giftcard_id" THEN 'giftcard_id,' ELSE '' END || CASE WHEN OLD."giftcard_number" IS NOT NEW."giftcard_number" THEN 'giftcard_number,' ELSE '' END || CASE WHEN OLD."value" IS NOT NEW."value" THEN 'value,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END, ','),
CASE WHEN OLD."value" IS NOT NEW."value" THEN json_object('value', NEW."value" - OLD."value") END, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__giftcards__d" AFTER DELETE ON "giftcards"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'giftcards', 'D', json_array(OLD."giftcard_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__grants__i" AFTER INSERT ON "grants"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'grants', 'I', json_array(NEW."permission_id", NEW."person_id"),
json_object('permission_id', NEW."permission_id", 'person_id', NEW."person_id", 'menu_group', NEW."menu_group"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__grants__u" AFTER UPDATE ON "grants"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."permission_id" IS NOT NEW."permission_id" OR OLD."person_id" IS NOT NEW."person_id" OR OLD."menu_group" IS NOT NEW."menu_group")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'grants', 'U', json_array(OLD."permission_id", OLD."person_id"),
json_object('permission_id', NEW."permission_id", 'person_id', NEW."person_id", 'menu_group', NEW."menu_group"),
rtrim(CASE WHEN OLD."permission_id" IS NOT NEW."permission_id" THEN 'permission_id,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."menu_group" IS NOT NEW."menu_group" THEN 'menu_group,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__grants__d" AFTER DELETE ON "grants"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'grants', 'D', json_array(OLD."permission_id", OLD."person_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__inventory__i" AFTER INSERT ON "inventory"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'inventory', 'I', json_array(NEW."trans_id"),
json_object('trans_id', NEW."trans_id", 'trans_items', NEW."trans_items", 'trans_user', NEW."trans_user", 'trans_date', NEW."trans_date", 'trans_comment', NEW."trans_comment", 'trans_location', NEW."trans_location", 'trans_inventory', NEW."trans_inventory"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__inventory__u" AFTER UPDATE ON "inventory"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."trans_id" IS NOT NEW."trans_id" OR OLD."trans_items" IS NOT NEW."trans_items" OR OLD."trans_user" IS NOT NEW."trans_user" OR OLD."trans_date" IS NOT NEW."trans_date" OR OLD."trans_comment" IS NOT NEW."trans_comment" OR OLD."trans_location" IS NOT NEW."trans_location" OR OLD."trans_inventory" IS NOT NEW."trans_inventory")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'inventory', 'U', json_array(OLD."trans_id"),
json_object('trans_id', NEW."trans_id", 'trans_items', NEW."trans_items", 'trans_user', NEW."trans_user", 'trans_date', NEW."trans_date", 'trans_comment', NEW."trans_comment", 'trans_location', NEW."trans_location", 'trans_inventory', NEW."trans_inventory"),
rtrim(CASE WHEN OLD."trans_id" IS NOT NEW."trans_id" THEN 'trans_id,' ELSE '' END || CASE WHEN OLD."trans_items" IS NOT NEW."trans_items" THEN 'trans_items,' ELSE '' END || CASE WHEN OLD."trans_user" IS NOT NEW."trans_user" THEN 'trans_user,' ELSE '' END || CASE WHEN OLD."trans_date" IS NOT NEW."trans_date" THEN 'trans_date,' ELSE '' END || CASE WHEN OLD."trans_comment" IS NOT NEW."trans_comment" THEN 'trans_comment,' ELSE '' END || CASE WHEN OLD."trans_location" IS NOT NEW."trans_location" THEN 'trans_location,' ELSE '' END || CASE WHEN OLD."trans_inventory" IS NOT NEW."trans_inventory" THEN 'trans_inventory,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__inventory__d" AFTER DELETE ON "inventory"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'inventory', 'D', json_array(OLD."trans_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_kit_items__i" AFTER INSERT ON "item_kit_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_kit_items', 'I', json_array(NEW."item_kit_id", NEW."item_id", NEW."quantity"),
json_object('item_kit_id', NEW."item_kit_id", 'item_id', NEW."item_id", 'quantity', NEW."quantity", 'kit_sequence', NEW."kit_sequence"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_kit_items__u" AFTER UPDATE ON "item_kit_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."item_kit_id" IS NOT NEW."item_kit_id" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."quantity" IS NOT NEW."quantity" OR OLD."kit_sequence" IS NOT NEW."kit_sequence")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_kit_items', 'U', json_array(OLD."item_kit_id", OLD."item_id", OLD."quantity"),
json_object('item_kit_id', NEW."item_kit_id", 'item_id', NEW."item_id", 'quantity', NEW."quantity", 'kit_sequence', NEW."kit_sequence"),
rtrim(CASE WHEN OLD."item_kit_id" IS NOT NEW."item_kit_id" THEN 'item_kit_id,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."quantity" IS NOT NEW."quantity" THEN 'quantity,' ELSE '' END || CASE WHEN OLD."kit_sequence" IS NOT NEW."kit_sequence" THEN 'kit_sequence,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_kit_items__d" AFTER DELETE ON "item_kit_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_kit_items', 'D', json_array(OLD."item_kit_id", OLD."item_id", OLD."quantity"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_kits__i" AFTER INSERT ON "item_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_kits', 'I', json_array(NEW."item_kit_id"),
json_object('item_kit_id', NEW."item_kit_id", 'item_kit_number', NEW."item_kit_number", 'name', NEW."name", 'item_id', NEW."item_id", 'kit_discount', NEW."kit_discount", 'kit_discount_type', NEW."kit_discount_type", 'price_option', NEW."price_option", 'print_option', NEW."print_option", 'description', NEW."description"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_kits__u" AFTER UPDATE ON "item_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."item_kit_id" IS NOT NEW."item_kit_id" OR OLD."item_kit_number" IS NOT NEW."item_kit_number" OR OLD."name" IS NOT NEW."name" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."kit_discount" IS NOT NEW."kit_discount" OR OLD."kit_discount_type" IS NOT NEW."kit_discount_type" OR OLD."price_option" IS NOT NEW."price_option" OR OLD."print_option" IS NOT NEW."print_option" OR OLD."description" IS NOT NEW."description")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_kits', 'U', json_array(OLD."item_kit_id"),
json_object('item_kit_id', NEW."item_kit_id", 'item_kit_number', NEW."item_kit_number", 'name', NEW."name", 'item_id', NEW."item_id", 'kit_discount', NEW."kit_discount", 'kit_discount_type', NEW."kit_discount_type", 'price_option', NEW."price_option", 'print_option', NEW."print_option", 'description', NEW."description"),
rtrim(CASE WHEN OLD."item_kit_id" IS NOT NEW."item_kit_id" THEN 'item_kit_id,' ELSE '' END || CASE WHEN OLD."item_kit_number" IS NOT NEW."item_kit_number" THEN 'item_kit_number,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."kit_discount" IS NOT NEW."kit_discount" THEN 'kit_discount,' ELSE '' END || CASE WHEN OLD."kit_discount_type" IS NOT NEW."kit_discount_type" THEN 'kit_discount_type,' ELSE '' END || CASE WHEN OLD."price_option" IS NOT NEW."price_option" THEN 'price_option,' ELSE '' END || CASE WHEN OLD."print_option" IS NOT NEW."print_option" THEN 'print_option,' ELSE '' END || CASE WHEN OLD."description" IS NOT NEW."description" THEN 'description,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_kits__d" AFTER DELETE ON "item_kits"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_kits', 'D', json_array(OLD."item_kit_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_quantities__i" AFTER INSERT ON "item_quantities"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_quantities', 'I', json_array(NEW."item_id", NEW."location_id"),
json_object('item_id', NEW."item_id", 'location_id', NEW."location_id", 'quantity', NEW."quantity"),
NULL, json_object('quantity', NEW."quantity"), strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_quantities__u" AFTER UPDATE ON "item_quantities"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."item_id" IS NOT NEW."item_id" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."quantity" IS NOT NEW."quantity")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_quantities', 'U', json_array(OLD."item_id", OLD."location_id"),
json_object('item_id', NEW."item_id", 'location_id', NEW."location_id", 'quantity', NEW."quantity"),
rtrim(CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."quantity" IS NOT NEW."quantity" THEN 'quantity,' ELSE '' END, ','),
CASE WHEN OLD."quantity" IS NOT NEW."quantity" THEN json_object('quantity', NEW."quantity" - OLD."quantity") END, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__item_quantities__d" AFTER DELETE ON "item_quantities"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'item_quantities', 'D', json_array(OLD."item_id", OLD."location_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__items__i" AFTER INSERT ON "items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'items', 'I', json_array(NEW."item_id"),
json_object('name', NEW."name", 'category', NEW."category", 'supplier_id', NEW."supplier_id", 'item_number', NEW."item_number", 'description', NEW."description", 'cost_price', NEW."cost_price", 'unit_price', NEW."unit_price", 'reorder_level', NEW."reorder_level", 'receiving_quantity', NEW."receiving_quantity", 'item_id', NEW."item_id", 'pic_filename', NEW."pic_filename", 'allow_alt_description', NEW."allow_alt_description", 'is_serialized', NEW."is_serialized", 'stock_type', NEW."stock_type", 'item_type', NEW."item_type", 'deleted', NEW."deleted", 'tax_category_id', NEW."tax_category_id", 'qty_per_pack', NEW."qty_per_pack", 'pack_name', NEW."pack_name", 'low_sell_item_id', NEW."low_sell_item_id", 'hsn_code', NEW."hsn_code"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__items__u" AFTER UPDATE ON "items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."name" IS NOT NEW."name" OR OLD."category" IS NOT NEW."category" OR OLD."supplier_id" IS NOT NEW."supplier_id" OR OLD."item_number" IS NOT NEW."item_number" OR OLD."description" IS NOT NEW."description" OR OLD."cost_price" IS NOT NEW."cost_price" OR OLD."unit_price" IS NOT NEW."unit_price" OR OLD."reorder_level" IS NOT NEW."reorder_level" OR OLD."receiving_quantity" IS NOT NEW."receiving_quantity" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."pic_filename" IS NOT NEW."pic_filename" OR OLD."allow_alt_description" IS NOT NEW."allow_alt_description" OR OLD."is_serialized" IS NOT NEW."is_serialized" OR OLD."stock_type" IS NOT NEW."stock_type" OR OLD."item_type" IS NOT NEW."item_type" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."tax_category_id" IS NOT NEW."tax_category_id" OR OLD."qty_per_pack" IS NOT NEW."qty_per_pack" OR OLD."pack_name" IS NOT NEW."pack_name" OR OLD."low_sell_item_id" IS NOT NEW."low_sell_item_id" OR OLD."hsn_code" IS NOT NEW."hsn_code")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'items', 'U', json_array(OLD."item_id"),
json_object('name', NEW."name", 'category', NEW."category", 'supplier_id', NEW."supplier_id", 'item_number', NEW."item_number", 'description', NEW."description", 'cost_price', NEW."cost_price", 'unit_price', NEW."unit_price", 'reorder_level', NEW."reorder_level", 'receiving_quantity', NEW."receiving_quantity", 'item_id', NEW."item_id", 'pic_filename', NEW."pic_filename", 'allow_alt_description', NEW."allow_alt_description", 'is_serialized', NEW."is_serialized", 'stock_type', NEW."stock_type", 'item_type', NEW."item_type", 'deleted', NEW."deleted", 'tax_category_id', NEW."tax_category_id", 'qty_per_pack', NEW."qty_per_pack", 'pack_name', NEW."pack_name", 'low_sell_item_id', NEW."low_sell_item_id", 'hsn_code', NEW."hsn_code"),
rtrim(CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."category" IS NOT NEW."category" THEN 'category,' ELSE '' END || CASE WHEN OLD."supplier_id" IS NOT NEW."supplier_id" THEN 'supplier_id,' ELSE '' END || CASE WHEN OLD."item_number" IS NOT NEW."item_number" THEN 'item_number,' ELSE '' END || CASE WHEN OLD."description" IS NOT NEW."description" THEN 'description,' ELSE '' END || CASE WHEN OLD."cost_price" IS NOT NEW."cost_price" THEN 'cost_price,' ELSE '' END || CASE WHEN OLD."unit_price" IS NOT NEW."unit_price" THEN 'unit_price,' ELSE '' END || CASE WHEN OLD."reorder_level" IS NOT NEW."reorder_level" THEN 'reorder_level,' ELSE '' END || CASE WHEN OLD."receiving_quantity" IS NOT NEW."receiving_quantity" THEN 'receiving_quantity,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."pic_filename" IS NOT NEW."pic_filename" THEN 'pic_filename,' ELSE '' END || CASE WHEN OLD."allow_alt_description" IS NOT NEW."allow_alt_description" THEN 'allow_alt_description,' ELSE '' END || CASE WHEN OLD."is_serialized" IS NOT NEW."is_serialized" THEN 'is_serialized,' ELSE '' END || CASE WHEN OLD."stock_type" IS NOT NEW."stock_type" THEN 'stock_type,' ELSE '' END || CASE WHEN OLD."item_type" IS NOT NEW."item_type" THEN 'item_type,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."tax_category_id" IS NOT NEW."tax_category_id" THEN 'tax_category_id,' ELSE '' END || CASE WHEN OLD."qty_per_pack" IS NOT NEW."qty_per_pack" THEN 'qty_per_pack,' ELSE '' END || CASE WHEN OLD."pack_name" IS NOT NEW."pack_name" THEN 'pack_name,' ELSE '' END || CASE WHEN OLD."low_sell_item_id" IS NOT NEW."low_sell_item_id" THEN 'low_sell_item_id,' ELSE '' END || CASE WHEN OLD."hsn_code" IS NOT NEW."hsn_code" THEN 'hsn_code,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__items__d" AFTER DELETE ON "items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'items', 'D', json_array(OLD."item_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__items_taxes__i" AFTER INSERT ON "items_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'items_taxes', 'I', json_array(NEW."item_id", NEW."name", NEW."percent"),
json_object('item_id', NEW."item_id", 'name', NEW."name", 'percent', NEW."percent"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__items_taxes__u" AFTER UPDATE ON "items_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."item_id" IS NOT NEW."item_id" OR OLD."name" IS NOT NEW."name" OR OLD."percent" IS NOT NEW."percent")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'items_taxes', 'U', json_array(OLD."item_id", OLD."name", OLD."percent"),
json_object('item_id', NEW."item_id", 'name', NEW."name", 'percent', NEW."percent"),
rtrim(CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."percent" IS NOT NEW."percent" THEN 'percent,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__items_taxes__d" AFTER DELETE ON "items_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'items_taxes', 'D', json_array(OLD."item_id", OLD."name", OLD."percent"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__modules__i" AFTER INSERT ON "modules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'modules', 'I', json_array(NEW."module_id"),
json_object('name_lang_key', NEW."name_lang_key", 'desc_lang_key', NEW."desc_lang_key", 'sort', NEW."sort", 'module_id', NEW."module_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__modules__u" AFTER UPDATE ON "modules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."name_lang_key" IS NOT NEW."name_lang_key" OR OLD."desc_lang_key" IS NOT NEW."desc_lang_key" OR OLD."sort" IS NOT NEW."sort" OR OLD."module_id" IS NOT NEW."module_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'modules', 'U', json_array(OLD."module_id"),
json_object('name_lang_key', NEW."name_lang_key", 'desc_lang_key', NEW."desc_lang_key", 'sort', NEW."sort", 'module_id', NEW."module_id"),
rtrim(CASE WHEN OLD."name_lang_key" IS NOT NEW."name_lang_key" THEN 'name_lang_key,' ELSE '' END || CASE WHEN OLD."desc_lang_key" IS NOT NEW."desc_lang_key" THEN 'desc_lang_key,' ELSE '' END || CASE WHEN OLD."sort" IS NOT NEW."sort" THEN 'sort,' ELSE '' END || CASE WHEN OLD."module_id" IS NOT NEW."module_id" THEN 'module_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__modules__d" AFTER DELETE ON "modules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'modules', 'D', json_array(OLD."module_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__notice_persons__i" AFTER INSERT ON "notice_persons"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'notice_persons', 'I', json_array(NEW."id"),
json_object('id', NEW."id", 'notice_id', NEW."notice_id", 'person_id', NEW."person_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__notice_persons__u" AFTER UPDATE ON "notice_persons"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."id" IS NOT NEW."id" OR OLD."notice_id" IS NOT NEW."notice_id" OR OLD."person_id" IS NOT NEW."person_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'notice_persons', 'U', json_array(OLD."id"),
json_object('id', NEW."id", 'notice_id', NEW."notice_id", 'person_id', NEW."person_id"),
rtrim(CASE WHEN OLD."id" IS NOT NEW."id" THEN 'id,' ELSE '' END || CASE WHEN OLD."notice_id" IS NOT NEW."notice_id" THEN 'notice_id,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__notice_persons__d" AFTER DELETE ON "notice_persons"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'notice_persons', 'D', json_array(OLD."id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__notices__i" AFTER INSERT ON "notices"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'notices', 'I', json_array(NEW."notice_id"),
json_object('notice_id', NEW."notice_id", 'category', NEW."category", 'title', NEW."title", 'message', NEW."message", 'stock_location', NEW."stock_location", 'author_id', NEW."author_id", 'acknowledgeable', NEW."acknowledgeable", 'isAcknowledged', NEW."isAcknowledged", 'acknowledgement_type', NEW."acknowledgement_type", 'acknowledged_by', NEW."acknowledged_by", 'acknowledged_at', NEW."acknowledged_at", 'created_at', NEW."created_at", 'updated_at', NEW."updated_at", 'target_route', NEW."target_route", 'target_id', NEW."target_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__notices__u" AFTER UPDATE ON "notices"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."notice_id" IS NOT NEW."notice_id" OR OLD."category" IS NOT NEW."category" OR OLD."title" IS NOT NEW."title" OR OLD."message" IS NOT NEW."message" OR OLD."stock_location" IS NOT NEW."stock_location" OR OLD."author_id" IS NOT NEW."author_id" OR OLD."acknowledgeable" IS NOT NEW."acknowledgeable" OR OLD."isAcknowledged" IS NOT NEW."isAcknowledged" OR OLD."acknowledgement_type" IS NOT NEW."acknowledgement_type" OR OLD."acknowledged_by" IS NOT NEW."acknowledged_by" OR OLD."acknowledged_at" IS NOT NEW."acknowledged_at" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."updated_at" IS NOT NEW."updated_at" OR OLD."target_route" IS NOT NEW."target_route" OR OLD."target_id" IS NOT NEW."target_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'notices', 'U', json_array(OLD."notice_id"),
json_object('notice_id', NEW."notice_id", 'category', NEW."category", 'title', NEW."title", 'message', NEW."message", 'stock_location', NEW."stock_location", 'author_id', NEW."author_id", 'acknowledgeable', NEW."acknowledgeable", 'isAcknowledged', NEW."isAcknowledged", 'acknowledgement_type', NEW."acknowledgement_type", 'acknowledged_by', NEW."acknowledged_by", 'acknowledged_at', NEW."acknowledged_at", 'created_at', NEW."created_at", 'updated_at', NEW."updated_at", 'target_route', NEW."target_route", 'target_id', NEW."target_id"),
rtrim(CASE WHEN OLD."notice_id" IS NOT NEW."notice_id" THEN 'notice_id,' ELSE '' END || CASE WHEN OLD."category" IS NOT NEW."category" THEN 'category,' ELSE '' END || CASE WHEN OLD."title" IS NOT NEW."title" THEN 'title,' ELSE '' END || CASE WHEN OLD."message" IS NOT NEW."message" THEN 'message,' ELSE '' END || CASE WHEN OLD."stock_location" IS NOT NEW."stock_location" THEN 'stock_location,' ELSE '' END || CASE WHEN OLD."author_id" IS NOT NEW."author_id" THEN 'author_id,' ELSE '' END || CASE WHEN OLD."acknowledgeable" IS NOT NEW."acknowledgeable" THEN 'acknowledgeable,' ELSE '' END || CASE WHEN OLD."isAcknowledged" IS NOT NEW."isAcknowledged" THEN 'isAcknowledged,' ELSE '' END || CASE WHEN OLD."acknowledgement_type" IS NOT NEW."acknowledgement_type" THEN 'acknowledgement_type,' ELSE '' END || CASE WHEN OLD."acknowledged_by" IS NOT NEW."acknowledged_by" THEN 'acknowledged_by,' ELSE '' END || CASE WHEN OLD."acknowledged_at" IS NOT NEW."acknowledged_at" THEN 'acknowledged_at,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END || CASE WHEN OLD."target_route" IS NOT NEW."target_route" THEN 'target_route,' ELSE '' END || CASE WHEN OLD."target_id" IS NOT NEW."target_id" THEN 'target_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__notices__d" AFTER DELETE ON "notices"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'notices', 'D', json_array(OLD."notice_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__people__i" AFTER INSERT ON "people"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'people', 'I', json_array(NEW."person_id"),
json_object('first_name', NEW."first_name", 'last_name', NEW."last_name", 'gender', NEW."gender", 'phone_number', NEW."phone_number", 'email', NEW."email", 'address_1', NEW."address_1", 'address_2', NEW."address_2", 'city', NEW."city", 'state', NEW."state", 'zip', NEW."zip", 'country', NEW."country", 'comments', NEW."comments", 'person_id', NEW."person_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__people__u" AFTER UPDATE ON "people"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."first_name" IS NOT NEW."first_name" OR OLD."last_name" IS NOT NEW."last_name" OR OLD."gender" IS NOT NEW."gender" OR OLD."phone_number" IS NOT NEW."phone_number" OR OLD."email" IS NOT NEW."email" OR OLD."address_1" IS NOT NEW."address_1" OR OLD."address_2" IS NOT NEW."address_2" OR OLD."city" IS NOT NEW."city" OR OLD."state" IS NOT NEW."state" OR OLD."zip" IS NOT NEW."zip" OR OLD."country" IS NOT NEW."country" OR OLD."comments" IS NOT NEW."comments" OR OLD."person_id" IS NOT NEW."person_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'people', 'U', json_array(OLD."person_id"),
json_object('first_name', NEW."first_name", 'last_name', NEW."last_name", 'gender', NEW."gender", 'phone_number', NEW."phone_number", 'email', NEW."email", 'address_1', NEW."address_1", 'address_2', NEW."address_2", 'city', NEW."city", 'state', NEW."state", 'zip', NEW."zip", 'country', NEW."country", 'comments', NEW."comments", 'person_id', NEW."person_id"),
rtrim(CASE WHEN OLD."first_name" IS NOT NEW."first_name" THEN 'first_name,' ELSE '' END || CASE WHEN OLD."last_name" IS NOT NEW."last_name" THEN 'last_name,' ELSE '' END || CASE WHEN OLD."gender" IS NOT NEW."gender" THEN 'gender,' ELSE '' END || CASE WHEN OLD."phone_number" IS NOT NEW."phone_number" THEN 'phone_number,' ELSE '' END || CASE WHEN OLD."email" IS NOT NEW."email" THEN 'email,' ELSE '' END || CASE WHEN OLD."address_1" IS NOT NEW."address_1" THEN 'address_1,' ELSE '' END || CASE WHEN OLD."address_2" IS NOT NEW."address_2" THEN 'address_2,' ELSE '' END || CASE WHEN OLD."city" IS NOT NEW."city" THEN 'city,' ELSE '' END || CASE WHEN OLD."state" IS NOT NEW."state" THEN 'state,' ELSE '' END || CASE WHEN OLD."zip" IS NOT NEW."zip" THEN 'zip,' ELSE '' END || CASE WHEN OLD."country" IS NOT NEW."country" THEN 'country,' ELSE '' END || CASE WHEN OLD."comments" IS NOT NEW."comments" THEN 'comments,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__people__d" AFTER DELETE ON "people"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'people', 'D', json_array(OLD."person_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__permissions__i" AFTER INSERT ON "permissions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'permissions', 'I', json_array(NEW."permission_id"),
json_object('permission_id', NEW."permission_id", 'module_id', NEW."module_id", 'location_id', NEW."location_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__permissions__u" AFTER UPDATE ON "permissions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."permission_id" IS NOT NEW."permission_id" OR OLD."module_id" IS NOT NEW."module_id" OR OLD."location_id" IS NOT NEW."location_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'permissions', 'U', json_array(OLD."permission_id"),
json_object('permission_id', NEW."permission_id", 'module_id', NEW."module_id", 'location_id', NEW."location_id"),
rtrim(CASE WHEN OLD."permission_id" IS NOT NEW."permission_id" THEN 'permission_id,' ELSE '' END || CASE WHEN OLD."module_id" IS NOT NEW."module_id" THEN 'module_id,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__permissions__d" AFTER DELETE ON "permissions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'permissions', 'D', json_array(OLD."permission_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__receivings__i" AFTER INSERT ON "receivings"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'receivings', 'I', json_array(NEW."receiving_id"),
json_object('receiving_time', NEW."receiving_time", 'supplier_id', NEW."supplier_id", 'employee_id', NEW."employee_id", 'comment', NEW."comment", 'receiving_id', NEW."receiving_id", 'payment_type', NEW."payment_type", 'reference', NEW."reference"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__receivings__u" AFTER UPDATE ON "receivings"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."receiving_time" IS NOT NEW."receiving_time" OR OLD."supplier_id" IS NOT NEW."supplier_id" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."comment" IS NOT NEW."comment" OR OLD."receiving_id" IS NOT NEW."receiving_id" OR OLD."payment_type" IS NOT NEW."payment_type" OR OLD."reference" IS NOT NEW."reference")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'receivings', 'U', json_array(OLD."receiving_id"),
json_object('receiving_time', NEW."receiving_time", 'supplier_id', NEW."supplier_id", 'employee_id', NEW."employee_id", 'comment', NEW."comment", 'receiving_id', NEW."receiving_id", 'payment_type', NEW."payment_type", 'reference', NEW."reference"),
rtrim(CASE WHEN OLD."receiving_time" IS NOT NEW."receiving_time" THEN 'receiving_time,' ELSE '' END || CASE WHEN OLD."supplier_id" IS NOT NEW."supplier_id" THEN 'supplier_id,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."comment" IS NOT NEW."comment" THEN 'comment,' ELSE '' END || CASE WHEN OLD."receiving_id" IS NOT NEW."receiving_id" THEN 'receiving_id,' ELSE '' END || CASE WHEN OLD."payment_type" IS NOT NEW."payment_type" THEN 'payment_type,' ELSE '' END || CASE WHEN OLD."reference" IS NOT NEW."reference" THEN 'reference,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__receivings__d" AFTER DELETE ON "receivings"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'receivings', 'D', json_array(OLD."receiving_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__receivings_items__i" AFTER INSERT ON "receivings_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'receivings_items', 'I', json_array(NEW."receiving_id", NEW."item_id", NEW."line"),
json_object('receiving_id', NEW."receiving_id", 'item_id', NEW."item_id", 'description', NEW."description", 'serialnumber', NEW."serialnumber", 'expiration', NEW."expiration", 'line', NEW."line", 'quantity_purchased', NEW."quantity_purchased", 'item_cost_price', NEW."item_cost_price", 'item_unit_price', NEW."item_unit_price", 'discount', NEW."discount", 'discount_type', NEW."discount_type", 'item_location', NEW."item_location", 'receiving_quantity', NEW."receiving_quantity"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__receivings_items__u" AFTER UPDATE ON "receivings_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."receiving_id" IS NOT NEW."receiving_id" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."description" IS NOT NEW."description" OR OLD."serialnumber" IS NOT NEW."serialnumber" OR OLD."expiration" IS NOT NEW."expiration" OR OLD."line" IS NOT NEW."line" OR OLD."quantity_purchased" IS NOT NEW."quantity_purchased" OR OLD."item_cost_price" IS NOT NEW."item_cost_price" OR OLD."item_unit_price" IS NOT NEW."item_unit_price" OR OLD."discount" IS NOT NEW."discount" OR OLD."discount_type" IS NOT NEW."discount_type" OR OLD."item_location" IS NOT NEW."item_location" OR OLD."receiving_quantity" IS NOT NEW."receiving_quantity")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'receivings_items', 'U', json_array(OLD."receiving_id", OLD."item_id", OLD."line"),
json_object('receiving_id', NEW."receiving_id", 'item_id', NEW."item_id", 'description', NEW."description", 'serialnumber', NEW."serialnumber", 'expiration', NEW."expiration", 'line', NEW."line", 'quantity_purchased', NEW."quantity_purchased", 'item_cost_price', NEW."item_cost_price", 'item_unit_price', NEW."item_unit_price", 'discount', NEW."discount", 'discount_type', NEW."discount_type", 'item_location', NEW."item_location", 'receiving_quantity', NEW."receiving_quantity"),
rtrim(CASE WHEN OLD."receiving_id" IS NOT NEW."receiving_id" THEN 'receiving_id,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."description" IS NOT NEW."description" THEN 'description,' ELSE '' END || CASE WHEN OLD."serialnumber" IS NOT NEW."serialnumber" THEN 'serialnumber,' ELSE '' END || CASE WHEN OLD."expiration" IS NOT NEW."expiration" THEN 'expiration,' ELSE '' END || CASE WHEN OLD."line" IS NOT NEW."line" THEN 'line,' ELSE '' END || CASE WHEN OLD."quantity_purchased" IS NOT NEW."quantity_purchased" THEN 'quantity_purchased,' ELSE '' END || CASE WHEN OLD."item_cost_price" IS NOT NEW."item_cost_price" THEN 'item_cost_price,' ELSE '' END || CASE WHEN OLD."item_unit_price" IS NOT NEW."item_unit_price" THEN 'item_unit_price,' ELSE '' END || CASE WHEN OLD."discount" IS NOT NEW."discount" THEN 'discount,' ELSE '' END || CASE WHEN OLD."discount_type" IS NOT NEW."discount_type" THEN 'discount_type,' ELSE '' END || CASE WHEN OLD."item_location" IS NOT NEW."item_location" THEN 'item_location,' ELSE '' END || CASE WHEN OLD."receiving_quantity" IS NOT NEW."receiving_quantity" THEN 'receiving_quantity,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__receivings_items__d" AFTER DELETE ON "receivings_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'receivings_items', 'D', json_array(OLD."receiving_id", OLD."item_id", OLD."line"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_activity__i" AFTER INSERT ON "rpos_activity"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_activity', 'I', json_array(NEW."activity_id"),
json_object('activity_id', NEW."activity_id", 'at', NEW."at", 'person_id', NEW."person_id", 'action', NEW."action", 'what_table', NEW."what_table", 'what_id', NEW."what_id", 'summary', NEW."summary", 'before_json', NEW."before_json", 'after_json', NEW."after_json", 'ip', NEW."ip", 'device', NEW."device", 'machine_id', NEW."machine_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_activity__u" AFTER UPDATE ON "rpos_activity"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."activity_id" IS NOT NEW."activity_id" OR OLD."at" IS NOT NEW."at" OR OLD."person_id" IS NOT NEW."person_id" OR OLD."action" IS NOT NEW."action" OR OLD."what_table" IS NOT NEW."what_table" OR OLD."what_id" IS NOT NEW."what_id" OR OLD."summary" IS NOT NEW."summary" OR OLD."before_json" IS NOT NEW."before_json" OR OLD."after_json" IS NOT NEW."after_json" OR OLD."ip" IS NOT NEW."ip" OR OLD."device" IS NOT NEW."device" OR OLD."machine_id" IS NOT NEW."machine_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_activity', 'U', json_array(OLD."activity_id"),
json_object('activity_id', NEW."activity_id", 'at', NEW."at", 'person_id', NEW."person_id", 'action', NEW."action", 'what_table', NEW."what_table", 'what_id', NEW."what_id", 'summary', NEW."summary", 'before_json', NEW."before_json", 'after_json', NEW."after_json", 'ip', NEW."ip", 'device', NEW."device", 'machine_id', NEW."machine_id"),
rtrim(CASE WHEN OLD."activity_id" IS NOT NEW."activity_id" THEN 'activity_id,' ELSE '' END || CASE WHEN OLD."at" IS NOT NEW."at" THEN 'at,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."action" IS NOT NEW."action" THEN 'action,' ELSE '' END || CASE WHEN OLD."what_table" IS NOT NEW."what_table" THEN 'what_table,' ELSE '' END || CASE WHEN OLD."what_id" IS NOT NEW."what_id" THEN 'what_id,' ELSE '' END || CASE WHEN OLD."summary" IS NOT NEW."summary" THEN 'summary,' ELSE '' END || CASE WHEN OLD."before_json" IS NOT NEW."before_json" THEN 'before_json,' ELSE '' END || CASE WHEN OLD."after_json" IS NOT NEW."after_json" THEN 'after_json,' ELSE '' END || CASE WHEN OLD."ip" IS NOT NEW."ip" THEN 'ip,' ELSE '' END || CASE WHEN OLD."device" IS NOT NEW."device" THEN 'device,' ELSE '' END || CASE WHEN OLD."machine_id" IS NOT NEW."machine_id" THEN 'machine_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_activity__d" AFTER DELETE ON "rpos_activity"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_activity', 'D', json_array(OLD."activity_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_bir_suppliers__i" AFTER INSERT ON "rpos_bir_suppliers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_bir_suppliers', 'I', json_array(NEW."person_id"),
json_object('person_id', NEW."person_id", 'payee_type', NEW."payee_type", 'vat_status', NEW."vat_status", 'atc', NEW."atc", 'registered_name', NEW."registered_name", 'registered_address', NEW."registered_address", 'zip', NEW."zip"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_bir_suppliers__u" AFTER UPDATE ON "rpos_bir_suppliers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."person_id" IS NOT NEW."person_id" OR OLD."payee_type" IS NOT NEW."payee_type" OR OLD."vat_status" IS NOT NEW."vat_status" OR OLD."atc" IS NOT NEW."atc" OR OLD."registered_name" IS NOT NEW."registered_name" OR OLD."registered_address" IS NOT NEW."registered_address" OR OLD."zip" IS NOT NEW."zip")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_bir_suppliers', 'U', json_array(OLD."person_id"),
json_object('person_id', NEW."person_id", 'payee_type', NEW."payee_type", 'vat_status', NEW."vat_status", 'atc', NEW."atc", 'registered_name', NEW."registered_name", 'registered_address', NEW."registered_address", 'zip', NEW."zip"),
rtrim(CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."payee_type" IS NOT NEW."payee_type" THEN 'payee_type,' ELSE '' END || CASE WHEN OLD."vat_status" IS NOT NEW."vat_status" THEN 'vat_status,' ELSE '' END || CASE WHEN OLD."atc" IS NOT NEW."atc" THEN 'atc,' ELSE '' END || CASE WHEN OLD."registered_name" IS NOT NEW."registered_name" THEN 'registered_name,' ELSE '' END || CASE WHEN OLD."registered_address" IS NOT NEW."registered_address" THEN 'registered_address,' ELSE '' END || CASE WHEN OLD."zip" IS NOT NEW."zip" THEN 'zip,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_bir_suppliers__d" AFTER DELETE ON "rpos_bir_suppliers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_bir_suppliers', 'D', json_array(OLD."person_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_counts__i" AFTER INSERT ON "rpos_cash_counts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_counts', 'I', json_array(NEW."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'denominations', NEW."denominations", 'counted', NEW."counted", 'employee_id', NEW."employee_id", 'counted_at', NEW."counted_at"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_counts__u" AFTER UPDATE ON "rpos_cash_counts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."denominations" IS NOT NEW."denominations" OR OLD."counted" IS NOT NEW."counted" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."counted_at" IS NOT NEW."counted_at")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_counts', 'U', json_array(OLD."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'denominations', NEW."denominations", 'counted', NEW."counted", 'employee_id', NEW."employee_id", 'counted_at', NEW."counted_at"),
rtrim(CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."denominations" IS NOT NEW."denominations" THEN 'denominations,' ELSE '' END || CASE WHEN OLD."counted" IS NOT NEW."counted" THEN 'counted,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."counted_at" IS NOT NEW."counted_at" THEN 'counted_at,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_counts__d" AFTER DELETE ON "rpos_cash_counts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_counts', 'D', json_array(OLD."cashup_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_rules__i" AFTER INSERT ON "rpos_cash_rules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_rules', 'I', json_array(NEW."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'expense_rule', NEW."expense_rule", 'set_at', NEW."set_at"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_rules__u" AFTER UPDATE ON "rpos_cash_rules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."expense_rule" IS NOT NEW."expense_rule" OR OLD."set_at" IS NOT NEW."set_at")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_rules', 'U', json_array(OLD."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'expense_rule', NEW."expense_rule", 'set_at', NEW."set_at"),
rtrim(CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."expense_rule" IS NOT NEW."expense_rule" THEN 'expense_rule,' ELSE '' END || CASE WHEN OLD."set_at" IS NOT NEW."set_at" THEN 'set_at,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_rules__d" AFTER DELETE ON "rpos_cash_rules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_rules', 'D', json_array(OLD."cashup_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_shifts__i" AFTER INSERT ON "rpos_cash_shifts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_shifts', 'I', json_array(NEW."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'opened_at', NEW."opened_at", 'closed_at', NEW."closed_at", 'closed_by', NEW."closed_by", 'location_id', NEW."location_id", 'gcash_counted', NEW."gcash_counted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_shifts__u" AFTER UPDATE ON "rpos_cash_shifts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."opened_at" IS NOT NEW."opened_at" OR OLD."closed_at" IS NOT NEW."closed_at" OR OLD."closed_by" IS NOT NEW."closed_by" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."gcash_counted" IS NOT NEW."gcash_counted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_shifts', 'U', json_array(OLD."cashup_id"),
json_object('cashup_id', NEW."cashup_id", 'opened_at', NEW."opened_at", 'closed_at', NEW."closed_at", 'closed_by', NEW."closed_by", 'location_id', NEW."location_id", 'gcash_counted', NEW."gcash_counted"),
rtrim(CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."opened_at" IS NOT NEW."opened_at" THEN 'opened_at,' ELSE '' END || CASE WHEN OLD."closed_at" IS NOT NEW."closed_at" THEN 'closed_at,' ELSE '' END || CASE WHEN OLD."closed_by" IS NOT NEW."closed_by" THEN 'closed_by,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."gcash_counted" IS NOT NEW."gcash_counted" THEN 'gcash_counted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_cash_shifts__d" AFTER DELETE ON "rpos_cash_shifts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_cash_shifts', 'D', json_array(OLD."cashup_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_category_coverage__i" AFTER INSERT ON "rpos_category_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_category_coverage', 'I', json_array(NEW."category", NEW."code"),
json_object('category', NEW."category", 'code', NEW."code", 'covered', NEW."covered", 'updated_at', NEW."updated_at", 'updated_by', NEW."updated_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_category_coverage__u" AFTER UPDATE ON "rpos_category_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."category" IS NOT NEW."category" OR OLD."code" IS NOT NEW."code" OR OLD."covered" IS NOT NEW."covered" OR OLD."updated_at" IS NOT NEW."updated_at" OR OLD."updated_by" IS NOT NEW."updated_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_category_coverage', 'U', json_array(OLD."category", OLD."code"),
json_object('category', NEW."category", 'code', NEW."code", 'covered', NEW."covered", 'updated_at', NEW."updated_at", 'updated_by', NEW."updated_by"),
rtrim(CASE WHEN OLD."category" IS NOT NEW."category" THEN 'category,' ELSE '' END || CASE WHEN OLD."code" IS NOT NEW."code" THEN 'code,' ELSE '' END || CASE WHEN OLD."covered" IS NOT NEW."covered" THEN 'covered,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END || CASE WHEN OLD."updated_by" IS NOT NEW."updated_by" THEN 'updated_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_category_coverage__d" AFTER DELETE ON "rpos_category_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_category_coverage', 'D', json_array(OLD."category", OLD."code"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_discount_buyer_ids__i" AFTER INSERT ON "rpos_discount_buyer_ids"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_discount_buyer_ids', 'I', json_array(NEW."person_id"),
json_object('person_id', NEW."person_id", 'code', NEW."code", 'id_number', NEW."id_number", 'updated_at', NEW."updated_at"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_discount_buyer_ids__u" AFTER UPDATE ON "rpos_discount_buyer_ids"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."person_id" IS NOT NEW."person_id" OR OLD."code" IS NOT NEW."code" OR OLD."id_number" IS NOT NEW."id_number" OR OLD."updated_at" IS NOT NEW."updated_at")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_discount_buyer_ids', 'U', json_array(OLD."person_id"),
json_object('person_id', NEW."person_id", 'code', NEW."code", 'id_number', NEW."id_number", 'updated_at', NEW."updated_at"),
rtrim(CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."code" IS NOT NEW."code" THEN 'code,' ELSE '' END || CASE WHEN OLD."id_number" IS NOT NEW."id_number" THEN 'id_number,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_discount_buyer_ids__d" AFTER DELETE ON "rpos_discount_buyer_ids"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_discount_buyer_ids', 'D', json_array(OLD."person_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_discount_buyers__i" AFTER INSERT ON "rpos_discount_buyers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_discount_buyers', 'I', json_array(NEW."sale_id"),
json_object('sale_id', NEW."sale_id", 'code', NEW."code", 'id_number', NEW."id_number", 'name', NEW."name", 'tin', NEW."tin", 'child_name', NEW."child_name", 'child_birth_date', NEW."child_birth_date", 'recorded_at', NEW."recorded_at", 'corrected_at', NEW."corrected_at", 'corrected_by', NEW."corrected_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_discount_buyers__u" AFTER UPDATE ON "rpos_discount_buyers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sale_id" IS NOT NEW."sale_id" OR OLD."code" IS NOT NEW."code" OR OLD."id_number" IS NOT NEW."id_number" OR OLD."name" IS NOT NEW."name" OR OLD."tin" IS NOT NEW."tin" OR OLD."child_name" IS NOT NEW."child_name" OR OLD."child_birth_date" IS NOT NEW."child_birth_date" OR OLD."recorded_at" IS NOT NEW."recorded_at" OR OLD."corrected_at" IS NOT NEW."corrected_at" OR OLD."corrected_by" IS NOT NEW."corrected_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_discount_buyers', 'U', json_array(OLD."sale_id"),
json_object('sale_id', NEW."sale_id", 'code', NEW."code", 'id_number', NEW."id_number", 'name', NEW."name", 'tin', NEW."tin", 'child_name', NEW."child_name", 'child_birth_date', NEW."child_birth_date", 'recorded_at', NEW."recorded_at", 'corrected_at', NEW."corrected_at", 'corrected_by', NEW."corrected_by"),
rtrim(CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."code" IS NOT NEW."code" THEN 'code,' ELSE '' END || CASE WHEN OLD."id_number" IS NOT NEW."id_number" THEN 'id_number,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."tin" IS NOT NEW."tin" THEN 'tin,' ELSE '' END || CASE WHEN OLD."child_name" IS NOT NEW."child_name" THEN 'child_name,' ELSE '' END || CASE WHEN OLD."child_birth_date" IS NOT NEW."child_birth_date" THEN 'child_birth_date,' ELSE '' END || CASE WHEN OLD."recorded_at" IS NOT NEW."recorded_at" THEN 'recorded_at,' ELSE '' END || CASE WHEN OLD."corrected_at" IS NOT NEW."corrected_at" THEN 'corrected_at,' ELSE '' END || CASE WHEN OLD."corrected_by" IS NOT NEW."corrected_by" THEN 'corrected_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_discount_buyers__d" AFTER DELETE ON "rpos_discount_buyers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_discount_buyers', 'D', json_array(OLD."sale_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_expense_schedule_done__i" AFTER INSERT ON "rpos_expense_schedule_done"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_expense_schedule_done', 'I', json_array(NEW."schedule_id", NEW."due_date"),
json_object('schedule_id', NEW."schedule_id", 'due_date', NEW."due_date", 'expense_id', NEW."expense_id", 'done_by', NEW."done_by", 'done_at', NEW."done_at"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_expense_schedule_done__u" AFTER UPDATE ON "rpos_expense_schedule_done"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."schedule_id" IS NOT NEW."schedule_id" OR OLD."due_date" IS NOT NEW."due_date" OR OLD."expense_id" IS NOT NEW."expense_id" OR OLD."done_by" IS NOT NEW."done_by" OR OLD."done_at" IS NOT NEW."done_at")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_expense_schedule_done', 'U', json_array(OLD."schedule_id", OLD."due_date"),
json_object('schedule_id', NEW."schedule_id", 'due_date', NEW."due_date", 'expense_id', NEW."expense_id", 'done_by', NEW."done_by", 'done_at', NEW."done_at"),
rtrim(CASE WHEN OLD."schedule_id" IS NOT NEW."schedule_id" THEN 'schedule_id,' ELSE '' END || CASE WHEN OLD."due_date" IS NOT NEW."due_date" THEN 'due_date,' ELSE '' END || CASE WHEN OLD."expense_id" IS NOT NEW."expense_id" THEN 'expense_id,' ELSE '' END || CASE WHEN OLD."done_by" IS NOT NEW."done_by" THEN 'done_by,' ELSE '' END || CASE WHEN OLD."done_at" IS NOT NEW."done_at" THEN 'done_at,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_expense_schedule_done__d" AFTER DELETE ON "rpos_expense_schedule_done"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_expense_schedule_done', 'D', json_array(OLD."schedule_id", OLD."due_date"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_expense_schedules__i" AFTER INSERT ON "rpos_expense_schedules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_expense_schedules', 'I', json_array(NEW."schedule_id"),
json_object('schedule_id', NEW."schedule_id", 'expense_category_id', NEW."expense_category_id", 'description', NEW."description", 'amount', NEW."amount", 'payment_type', NEW."payment_type", 'days', NEW."days", 'starts', NEW."starts", 'active', NEW."active", 'created_by', NEW."created_by", 'created_at', NEW."created_at", 'location_id', NEW."location_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_expense_schedules__u" AFTER UPDATE ON "rpos_expense_schedules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."schedule_id" IS NOT NEW."schedule_id" OR OLD."expense_category_id" IS NOT NEW."expense_category_id" OR OLD."description" IS NOT NEW."description" OR OLD."amount" IS NOT NEW."amount" OR OLD."payment_type" IS NOT NEW."payment_type" OR OLD."days" IS NOT NEW."days" OR OLD."starts" IS NOT NEW."starts" OR OLD."active" IS NOT NEW."active" OR OLD."created_by" IS NOT NEW."created_by" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."location_id" IS NOT NEW."location_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_expense_schedules', 'U', json_array(OLD."schedule_id"),
json_object('schedule_id', NEW."schedule_id", 'expense_category_id', NEW."expense_category_id", 'description', NEW."description", 'amount', NEW."amount", 'payment_type', NEW."payment_type", 'days', NEW."days", 'starts', NEW."starts", 'active', NEW."active", 'created_by', NEW."created_by", 'created_at', NEW."created_at", 'location_id', NEW."location_id"),
rtrim(CASE WHEN OLD."schedule_id" IS NOT NEW."schedule_id" THEN 'schedule_id,' ELSE '' END || CASE WHEN OLD."expense_category_id" IS NOT NEW."expense_category_id" THEN 'expense_category_id,' ELSE '' END || CASE WHEN OLD."description" IS NOT NEW."description" THEN 'description,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END || CASE WHEN OLD."payment_type" IS NOT NEW."payment_type" THEN 'payment_type,' ELSE '' END || CASE WHEN OLD."days" IS NOT NEW."days" THEN 'days,' ELSE '' END || CASE WHEN OLD."starts" IS NOT NEW."starts" THEN 'starts,' ELSE '' END || CASE WHEN OLD."active" IS NOT NEW."active" THEN 'active,' ELSE '' END || CASE WHEN OLD."created_by" IS NOT NEW."created_by" THEN 'created_by,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_expense_schedules__d" AFTER DELETE ON "rpos_expense_schedules"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_expense_schedules', 'D', json_array(OLD."schedule_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_item_coverage__i" AFTER INSERT ON "rpos_item_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_item_coverage', 'I', json_array(NEW."item_id", NEW."code"),
json_object('item_id', NEW."item_id", 'code', NEW."code", 'covered', NEW."covered", 'updated_at', NEW."updated_at", 'updated_by', NEW."updated_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_item_coverage__u" AFTER UPDATE ON "rpos_item_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."item_id" IS NOT NEW."item_id" OR OLD."code" IS NOT NEW."code" OR OLD."covered" IS NOT NEW."covered" OR OLD."updated_at" IS NOT NEW."updated_at" OR OLD."updated_by" IS NOT NEW."updated_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_item_coverage', 'U', json_array(OLD."item_id", OLD."code"),
json_object('item_id', NEW."item_id", 'code', NEW."code", 'covered', NEW."covered", 'updated_at', NEW."updated_at", 'updated_by', NEW."updated_by"),
rtrim(CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."code" IS NOT NEW."code" THEN 'code,' ELSE '' END || CASE WHEN OLD."covered" IS NOT NEW."covered" THEN 'covered,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END || CASE WHEN OLD."updated_by" IS NOT NEW."updated_by" THEN 'updated_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_item_coverage__d" AFTER DELETE ON "rpos_item_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_item_coverage', 'D', json_array(OLD."item_id", OLD."code"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machine_discounts__i" AFTER INSERT ON "rpos_machine_discounts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machine_discounts', 'I', json_array(NEW."entry_id"),
json_object('entry_id', NEW."entry_id", 'odisc_ex', NEW."odisc_ex", 'odisc_vat', NEW."odisc_vat"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machine_discounts__u" AFTER UPDATE ON "rpos_machine_discounts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."entry_id" IS NOT NEW."entry_id" OR OLD."odisc_ex" IS NOT NEW."odisc_ex" OR OLD."odisc_vat" IS NOT NEW."odisc_vat")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machine_discounts', 'U', json_array(OLD."entry_id"),
json_object('entry_id', NEW."entry_id", 'odisc_ex', NEW."odisc_ex", 'odisc_vat', NEW."odisc_vat"),
rtrim(CASE WHEN OLD."entry_id" IS NOT NEW."entry_id" THEN 'entry_id,' ELSE '' END || CASE WHEN OLD."odisc_ex" IS NOT NEW."odisc_ex" THEN 'odisc_ex,' ELSE '' END || CASE WHEN OLD."odisc_vat" IS NOT NEW."odisc_vat" THEN 'odisc_vat,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machine_discounts__d" AFTER DELETE ON "rpos_machine_discounts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machine_discounts', 'D', json_array(OLD."entry_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machine_sales__i" AFTER INSERT ON "rpos_machine_sales"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machine_sales', 'I', json_array(NEW."entry_id"),
json_object('entry_id', NEW."entry_id", 'machine_id', NEW."machine_id", 'sale_id', NEW."sale_id", 'kind', NEW."kind", 'number', NEW."number", 'ref_sale_id', NEW."ref_sale_id", 'employee_id', NEW."employee_id", 'numbered_at', NEW."numbered_at", 'added', NEW."added", 'grand_total', NEW."grand_total", 'reset_count', NEW."reset_count", 'gross', NEW."gross", 'vat', NEW."vat", 'disc_vat', NEW."disc_vat", 'exempt_vat', NEW."exempt_vat", 'disc_ex', NEW."disc_ex", 'vatable', NEW."vatable", 'exempt', NEW."exempt", 'zero', NEW."zero", 'amount', NEW."amount", 'net', NEW."net", 'code', NEW."code"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machine_sales__u" AFTER UPDATE ON "rpos_machine_sales"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."entry_id" IS NOT NEW."entry_id" OR OLD."machine_id" IS NOT NEW."machine_id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."kind" IS NOT NEW."kind" OR OLD."number" IS NOT NEW."number" OR OLD."ref_sale_id" IS NOT NEW."ref_sale_id" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."numbered_at" IS NOT NEW."numbered_at" OR OLD."added" IS NOT NEW."added" OR OLD."grand_total" IS NOT NEW."grand_total" OR OLD."reset_count" IS NOT NEW."reset_count" OR OLD."gross" IS NOT NEW."gross" OR OLD."vat" IS NOT NEW."vat" OR OLD."disc_vat" IS NOT NEW."disc_vat" OR OLD."exempt_vat" IS NOT NEW."exempt_vat" OR OLD."disc_ex" IS NOT NEW."disc_ex" OR OLD."vatable" IS NOT NEW."vatable" OR OLD."exempt" IS NOT NEW."exempt" OR OLD."zero" IS NOT NEW."zero" OR OLD."amount" IS NOT NEW."amount" OR OLD."net" IS NOT NEW."net" OR OLD."code" IS NOT NEW."code")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machine_sales', 'U', json_array(OLD."entry_id"),
json_object('entry_id', NEW."entry_id", 'machine_id', NEW."machine_id", 'sale_id', NEW."sale_id", 'kind', NEW."kind", 'number', NEW."number", 'ref_sale_id', NEW."ref_sale_id", 'employee_id', NEW."employee_id", 'numbered_at', NEW."numbered_at", 'added', NEW."added", 'grand_total', NEW."grand_total", 'reset_count', NEW."reset_count", 'gross', NEW."gross", 'vat', NEW."vat", 'disc_vat', NEW."disc_vat", 'exempt_vat', NEW."exempt_vat", 'disc_ex', NEW."disc_ex", 'vatable', NEW."vatable", 'exempt', NEW."exempt", 'zero', NEW."zero", 'amount', NEW."amount", 'net', NEW."net", 'code', NEW."code"),
rtrim(CASE WHEN OLD."entry_id" IS NOT NEW."entry_id" THEN 'entry_id,' ELSE '' END || CASE WHEN OLD."machine_id" IS NOT NEW."machine_id" THEN 'machine_id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."kind" IS NOT NEW."kind" THEN 'kind,' ELSE '' END || CASE WHEN OLD."number" IS NOT NEW."number" THEN 'number,' ELSE '' END || CASE WHEN OLD."ref_sale_id" IS NOT NEW."ref_sale_id" THEN 'ref_sale_id,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."numbered_at" IS NOT NEW."numbered_at" THEN 'numbered_at,' ELSE '' END || CASE WHEN OLD."added" IS NOT NEW."added" THEN 'added,' ELSE '' END || CASE WHEN OLD."grand_total" IS NOT NEW."grand_total" THEN 'grand_total,' ELSE '' END || CASE WHEN OLD."reset_count" IS NOT NEW."reset_count" THEN 'reset_count,' ELSE '' END || CASE WHEN OLD."gross" IS NOT NEW."gross" THEN 'gross,' ELSE '' END || CASE WHEN OLD."vat" IS NOT NEW."vat" THEN 'vat,' ELSE '' END || CASE WHEN OLD."disc_vat" IS NOT NEW."disc_vat" THEN 'disc_vat,' ELSE '' END || CASE WHEN OLD."exempt_vat" IS NOT NEW."exempt_vat" THEN 'exempt_vat,' ELSE '' END || CASE WHEN OLD."disc_ex" IS NOT NEW."disc_ex" THEN 'disc_ex,' ELSE '' END || CASE WHEN OLD."vatable" IS NOT NEW."vatable" THEN 'vatable,' ELSE '' END || CASE WHEN OLD."exempt" IS NOT NEW."exempt" THEN 'exempt,' ELSE '' END || CASE WHEN OLD."zero" IS NOT NEW."zero" THEN 'zero,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END || CASE WHEN OLD."net" IS NOT NEW."net" THEN 'net,' ELSE '' END || CASE WHEN OLD."code" IS NOT NEW."code" THEN 'code,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machine_sales__d" AFTER DELETE ON "rpos_machine_sales"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machine_sales', 'D', json_array(OLD."entry_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machines__i" AFTER INSERT ON "rpos_machines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machines', 'I', json_array(NEW."machine_id"),
json_object('machine_id', NEW."machine_id", 'name', NEW."name", 'location_id', NEW."location_id", 'min', NEW."min", 'serial_no', NEW."serial_no", 'ptu_no', NEW."ptu_no", 'ptu_date', NEW."ptu_date", 'last_invoice', NEW."last_invoice", 'last_return', NEW."last_return", 'last_void', NEW."last_void", 'grand_total', NEW."grand_total", 'reset_count', NEW."reset_count", 'z_count', NEW."z_count", 'device_set_at', NEW."device_set_at", 'device_set_by', NEW."device_set_by", 'created_at', NEW."created_at", 'updated_at', NEW."updated_at", 'deleted', NEW."deleted", 'deleted_at', NEW."deleted_at", 'deleted_by', NEW."deleted_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machines__u" AFTER UPDATE ON "rpos_machines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."machine_id" IS NOT NEW."machine_id" OR OLD."name" IS NOT NEW."name" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."min" IS NOT NEW."min" OR OLD."serial_no" IS NOT NEW."serial_no" OR OLD."ptu_no" IS NOT NEW."ptu_no" OR OLD."ptu_date" IS NOT NEW."ptu_date" OR OLD."last_invoice" IS NOT NEW."last_invoice" OR OLD."last_return" IS NOT NEW."last_return" OR OLD."last_void" IS NOT NEW."last_void" OR OLD."grand_total" IS NOT NEW."grand_total" OR OLD."reset_count" IS NOT NEW."reset_count" OR OLD."z_count" IS NOT NEW."z_count" OR OLD."device_set_at" IS NOT NEW."device_set_at" OR OLD."device_set_by" IS NOT NEW."device_set_by" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."updated_at" IS NOT NEW."updated_at" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."deleted_at" IS NOT NEW."deleted_at" OR OLD."deleted_by" IS NOT NEW."deleted_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machines', 'U', json_array(OLD."machine_id"),
json_object('machine_id', NEW."machine_id", 'name', NEW."name", 'location_id', NEW."location_id", 'min', NEW."min", 'serial_no', NEW."serial_no", 'ptu_no', NEW."ptu_no", 'ptu_date', NEW."ptu_date", 'last_invoice', NEW."last_invoice", 'last_return', NEW."last_return", 'last_void', NEW."last_void", 'grand_total', NEW."grand_total", 'reset_count', NEW."reset_count", 'z_count', NEW."z_count", 'device_set_at', NEW."device_set_at", 'device_set_by', NEW."device_set_by", 'created_at', NEW."created_at", 'updated_at', NEW."updated_at", 'deleted', NEW."deleted", 'deleted_at', NEW."deleted_at", 'deleted_by', NEW."deleted_by"),
rtrim(CASE WHEN OLD."machine_id" IS NOT NEW."machine_id" THEN 'machine_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."min" IS NOT NEW."min" THEN 'min,' ELSE '' END || CASE WHEN OLD."serial_no" IS NOT NEW."serial_no" THEN 'serial_no,' ELSE '' END || CASE WHEN OLD."ptu_no" IS NOT NEW."ptu_no" THEN 'ptu_no,' ELSE '' END || CASE WHEN OLD."ptu_date" IS NOT NEW."ptu_date" THEN 'ptu_date,' ELSE '' END || CASE WHEN OLD."last_invoice" IS NOT NEW."last_invoice" THEN 'last_invoice,' ELSE '' END || CASE WHEN OLD."last_return" IS NOT NEW."last_return" THEN 'last_return,' ELSE '' END || CASE WHEN OLD."last_void" IS NOT NEW."last_void" THEN 'last_void,' ELSE '' END || CASE WHEN OLD."grand_total" IS NOT NEW."grand_total" THEN 'grand_total,' ELSE '' END || CASE WHEN OLD."reset_count" IS NOT NEW."reset_count" THEN 'reset_count,' ELSE '' END || CASE WHEN OLD."z_count" IS NOT NEW."z_count" THEN 'z_count,' ELSE '' END || CASE WHEN OLD."device_set_at" IS NOT NEW."device_set_at" THEN 'device_set_at,' ELSE '' END || CASE WHEN OLD."device_set_by" IS NOT NEW."device_set_by" THEN 'device_set_by,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."deleted_at" IS NOT NEW."deleted_at" THEN 'deleted_at,' ELSE '' END || CASE WHEN OLD."deleted_by" IS NOT NEW."deleted_by" THEN 'deleted_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_machines__d" AFTER DELETE ON "rpos_machines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_machines', 'D', json_array(OLD."machine_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_order_items__i" AFTER INSERT ON "rpos_order_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_order_items', 'I', json_array(NEW."order_id", NEW."line"),
json_object('order_id', NEW."order_id", 'line', NEW."line", 'item_id', NEW."item_id", 'quantity', NEW."quantity", 'receiving_quantity', NEW."receiving_quantity", 'cost_price', NEW."cost_price", 'basis', NEW."basis"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_order_items__u" AFTER UPDATE ON "rpos_order_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."order_id" IS NOT NEW."order_id" OR OLD."line" IS NOT NEW."line" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."quantity" IS NOT NEW."quantity" OR OLD."receiving_quantity" IS NOT NEW."receiving_quantity" OR OLD."cost_price" IS NOT NEW."cost_price" OR OLD."basis" IS NOT NEW."basis")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_order_items', 'U', json_array(OLD."order_id", OLD."line"),
json_object('order_id', NEW."order_id", 'line', NEW."line", 'item_id', NEW."item_id", 'quantity', NEW."quantity", 'receiving_quantity', NEW."receiving_quantity", 'cost_price', NEW."cost_price", 'basis', NEW."basis"),
rtrim(CASE WHEN OLD."order_id" IS NOT NEW."order_id" THEN 'order_id,' ELSE '' END || CASE WHEN OLD."line" IS NOT NEW."line" THEN 'line,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."quantity" IS NOT NEW."quantity" THEN 'quantity,' ELSE '' END || CASE WHEN OLD."receiving_quantity" IS NOT NEW."receiving_quantity" THEN 'receiving_quantity,' ELSE '' END || CASE WHEN OLD."cost_price" IS NOT NEW."cost_price" THEN 'cost_price,' ELSE '' END || CASE WHEN OLD."basis" IS NOT NEW."basis" THEN 'basis,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_order_items__d" AFTER DELETE ON "rpos_order_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_order_items', 'D', json_array(OLD."order_id", OLD."line"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_order_received__i" AFTER INSERT ON "rpos_order_received"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_order_received', 'I', json_array(NEW."order_id", NEW."line", NEW."receiving_id"),
json_object('order_id', NEW."order_id", 'line', NEW."line", 'receiving_id', NEW."receiving_id", 'quantity', NEW."quantity"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_order_received__u" AFTER UPDATE ON "rpos_order_received"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."order_id" IS NOT NEW."order_id" OR OLD."line" IS NOT NEW."line" OR OLD."receiving_id" IS NOT NEW."receiving_id" OR OLD."quantity" IS NOT NEW."quantity")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_order_received', 'U', json_array(OLD."order_id", OLD."line", OLD."receiving_id"),
json_object('order_id', NEW."order_id", 'line', NEW."line", 'receiving_id', NEW."receiving_id", 'quantity', NEW."quantity"),
rtrim(CASE WHEN OLD."order_id" IS NOT NEW."order_id" THEN 'order_id,' ELSE '' END || CASE WHEN OLD."line" IS NOT NEW."line" THEN 'line,' ELSE '' END || CASE WHEN OLD."receiving_id" IS NOT NEW."receiving_id" THEN 'receiving_id,' ELSE '' END || CASE WHEN OLD."quantity" IS NOT NEW."quantity" THEN 'quantity,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_order_received__d" AFTER DELETE ON "rpos_order_received"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_order_received', 'D', json_array(OLD."order_id", OLD."line", OLD."receiving_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_orders__i" AFTER INSERT ON "rpos_orders"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_orders', 'I', json_array(NEW."order_id"),
json_object('order_id', NEW."order_id", 'supplier_id', NEW."supplier_id", 'location_id', NEW."location_id", 'employee_id', NEW."employee_id", 'status', NEW."status", 'comment', NEW."comment", 'source', NEW."source", 'created_at', NEW."created_at", 'updated_at', NEW."updated_at", 'sent_at', NEW."sent_at", 'sent_to', NEW."sent_to", 'sent_by', NEW."sent_by", 'sent_count', NEW."sent_count", 'received_at', NEW."received_at", 'cancelled_at', NEW."cancelled_at", 'cancelled_by', NEW."cancelled_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_orders__u" AFTER UPDATE ON "rpos_orders"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."order_id" IS NOT NEW."order_id" OR OLD."supplier_id" IS NOT NEW."supplier_id" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."status" IS NOT NEW."status" OR OLD."comment" IS NOT NEW."comment" OR OLD."source" IS NOT NEW."source" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."updated_at" IS NOT NEW."updated_at" OR OLD."sent_at" IS NOT NEW."sent_at" OR OLD."sent_to" IS NOT NEW."sent_to" OR OLD."sent_by" IS NOT NEW."sent_by" OR OLD."sent_count" IS NOT NEW."sent_count" OR OLD."received_at" IS NOT NEW."received_at" OR OLD."cancelled_at" IS NOT NEW."cancelled_at" OR OLD."cancelled_by" IS NOT NEW."cancelled_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_orders', 'U', json_array(OLD."order_id"),
json_object('order_id', NEW."order_id", 'supplier_id', NEW."supplier_id", 'location_id', NEW."location_id", 'employee_id', NEW."employee_id", 'status', NEW."status", 'comment', NEW."comment", 'source', NEW."source", 'created_at', NEW."created_at", 'updated_at', NEW."updated_at", 'sent_at', NEW."sent_at", 'sent_to', NEW."sent_to", 'sent_by', NEW."sent_by", 'sent_count', NEW."sent_count", 'received_at', NEW."received_at", 'cancelled_at', NEW."cancelled_at", 'cancelled_by', NEW."cancelled_by"),
rtrim(CASE WHEN OLD."order_id" IS NOT NEW."order_id" THEN 'order_id,' ELSE '' END || CASE WHEN OLD."supplier_id" IS NOT NEW."supplier_id" THEN 'supplier_id,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."status" IS NOT NEW."status" THEN 'status,' ELSE '' END || CASE WHEN OLD."comment" IS NOT NEW."comment" THEN 'comment,' ELSE '' END || CASE WHEN OLD."source" IS NOT NEW."source" THEN 'source,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END || CASE WHEN OLD."sent_at" IS NOT NEW."sent_at" THEN 'sent_at,' ELSE '' END || CASE WHEN OLD."sent_to" IS NOT NEW."sent_to" THEN 'sent_to,' ELSE '' END || CASE WHEN OLD."sent_by" IS NOT NEW."sent_by" THEN 'sent_by,' ELSE '' END || CASE WHEN OLD."sent_count" IS NOT NEW."sent_count" THEN 'sent_count,' ELSE '' END || CASE WHEN OLD."received_at" IS NOT NEW."received_at" THEN 'received_at,' ELSE '' END || CASE WHEN OLD."cancelled_at" IS NOT NEW."cancelled_at" THEN 'cancelled_at,' ELSE '' END || CASE WHEN OLD."cancelled_by" IS NOT NEW."cancelled_by" THEN 'cancelled_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_orders__d" AFTER DELETE ON "rpos_orders"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_orders', 'D', json_array(OLD."order_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_dr_links__i" AFTER INSERT ON "rpos_receiving_dr_links"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_dr_links', 'I', json_array(NEW."link_id"),
json_object('link_id', NEW."link_id", 'receiving_id', NEW."receiving_id", 'draft_id', NEW."draft_id", 'how', NEW."how", 'linked_by', NEW."linked_by", 'linked_at', NEW."linked_at"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_dr_links__u" AFTER UPDATE ON "rpos_receiving_dr_links"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."link_id" IS NOT NEW."link_id" OR OLD."receiving_id" IS NOT NEW."receiving_id" OR OLD."draft_id" IS NOT NEW."draft_id" OR OLD."how" IS NOT NEW."how" OR OLD."linked_by" IS NOT NEW."linked_by" OR OLD."linked_at" IS NOT NEW."linked_at")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_dr_links', 'U', json_array(OLD."link_id"),
json_object('link_id', NEW."link_id", 'receiving_id', NEW."receiving_id", 'draft_id', NEW."draft_id", 'how', NEW."how", 'linked_by', NEW."linked_by", 'linked_at', NEW."linked_at"),
rtrim(CASE WHEN OLD."link_id" IS NOT NEW."link_id" THEN 'link_id,' ELSE '' END || CASE WHEN OLD."receiving_id" IS NOT NEW."receiving_id" THEN 'receiving_id,' ELSE '' END || CASE WHEN OLD."draft_id" IS NOT NEW."draft_id" THEN 'draft_id,' ELSE '' END || CASE WHEN OLD."how" IS NOT NEW."how" THEN 'how,' ELSE '' END || CASE WHEN OLD."linked_by" IS NOT NEW."linked_by" THEN 'linked_by,' ELSE '' END || CASE WHEN OLD."linked_at" IS NOT NEW."linked_at" THEN 'linked_at,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_dr_links__d" AFTER DELETE ON "rpos_receiving_dr_links"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_dr_links', 'D', json_array(OLD."link_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_draft_lines__i" AFTER INSERT ON "rpos_receiving_draft_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_draft_lines', 'I', json_array(NEW."line_id"),
json_object('line_id', NEW."line_id", 'draft_id', NEW."draft_id", 'page', NEW."page", 'line', NEW."line", 'dr_text', NEW."dr_text", 'dr_qty_text', NEW."dr_qty_text", 'dr_qty', NEW."dr_qty", 'dr_unit', NEW."dr_unit", 'price', NEW."price", 'amount', NEW."amount", 'lot', NEW."lot", 'expiry', NEW."expiry", 'item_id', NEW."item_id", 'pack_factor', NEW."pack_factor", 'qty_here', NEW."qty_here", 'qty_other', NEW."qty_other", 'cost', NEW."cost", 'flag', NEW."flag", 'section', NEW."section", 'matched', NEW."matched"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_draft_lines__u" AFTER UPDATE ON "rpos_receiving_draft_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."line_id" IS NOT NEW."line_id" OR OLD."draft_id" IS NOT NEW."draft_id" OR OLD."page" IS NOT NEW."page" OR OLD."line" IS NOT NEW."line" OR OLD."dr_text" IS NOT NEW."dr_text" OR OLD."dr_qty_text" IS NOT NEW."dr_qty_text" OR OLD."dr_qty" IS NOT NEW."dr_qty" OR OLD."dr_unit" IS NOT NEW."dr_unit" OR OLD."price" IS NOT NEW."price" OR OLD."amount" IS NOT NEW."amount" OR OLD."lot" IS NOT NEW."lot" OR OLD."expiry" IS NOT NEW."expiry" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."pack_factor" IS NOT NEW."pack_factor" OR OLD."qty_here" IS NOT NEW."qty_here" OR OLD."qty_other" IS NOT NEW."qty_other" OR OLD."cost" IS NOT NEW."cost" OR OLD."flag" IS NOT NEW."flag" OR OLD."section" IS NOT NEW."section" OR OLD."matched" IS NOT NEW."matched")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_draft_lines', 'U', json_array(OLD."line_id"),
json_object('line_id', NEW."line_id", 'draft_id', NEW."draft_id", 'page', NEW."page", 'line', NEW."line", 'dr_text', NEW."dr_text", 'dr_qty_text', NEW."dr_qty_text", 'dr_qty', NEW."dr_qty", 'dr_unit', NEW."dr_unit", 'price', NEW."price", 'amount', NEW."amount", 'lot', NEW."lot", 'expiry', NEW."expiry", 'item_id', NEW."item_id", 'pack_factor', NEW."pack_factor", 'qty_here', NEW."qty_here", 'qty_other', NEW."qty_other", 'cost', NEW."cost", 'flag', NEW."flag", 'section', NEW."section", 'matched', NEW."matched"),
rtrim(CASE WHEN OLD."line_id" IS NOT NEW."line_id" THEN 'line_id,' ELSE '' END || CASE WHEN OLD."draft_id" IS NOT NEW."draft_id" THEN 'draft_id,' ELSE '' END || CASE WHEN OLD."page" IS NOT NEW."page" THEN 'page,' ELSE '' END || CASE WHEN OLD."line" IS NOT NEW."line" THEN 'line,' ELSE '' END || CASE WHEN OLD."dr_text" IS NOT NEW."dr_text" THEN 'dr_text,' ELSE '' END || CASE WHEN OLD."dr_qty_text" IS NOT NEW."dr_qty_text" THEN 'dr_qty_text,' ELSE '' END || CASE WHEN OLD."dr_qty" IS NOT NEW."dr_qty" THEN 'dr_qty,' ELSE '' END || CASE WHEN OLD."dr_unit" IS NOT NEW."dr_unit" THEN 'dr_unit,' ELSE '' END || CASE WHEN OLD."price" IS NOT NEW."price" THEN 'price,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END || CASE WHEN OLD."lot" IS NOT NEW."lot" THEN 'lot,' ELSE '' END || CASE WHEN OLD."expiry" IS NOT NEW."expiry" THEN 'expiry,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."pack_factor" IS NOT NEW."pack_factor" THEN 'pack_factor,' ELSE '' END || CASE WHEN OLD."qty_here" IS NOT NEW."qty_here" THEN 'qty_here,' ELSE '' END || CASE WHEN OLD."qty_other" IS NOT NEW."qty_other" THEN 'qty_other,' ELSE '' END || CASE WHEN OLD."cost" IS NOT NEW."cost" THEN 'cost,' ELSE '' END || CASE WHEN OLD."flag" IS NOT NEW."flag" THEN 'flag,' ELSE '' END || CASE WHEN OLD."section" IS NOT NEW."section" THEN 'section,' ELSE '' END || CASE WHEN OLD."matched" IS NOT NEW."matched" THEN 'matched,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_draft_lines__d" AFTER DELETE ON "rpos_receiving_draft_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_draft_lines', 'D', json_array(OLD."line_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_draft_pages__i" AFTER INSERT ON "rpos_receiving_draft_pages"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_draft_pages', 'I', json_array(NEW."page_id"),
json_object('page_id', NEW."page_id", 'draft_id', NEW."draft_id", 'page', NEW."page", 'file', NEW."file", 'file_name', NEW."file_name", 'file_type', NEW."file_type", 'file_size', NEW."file_size", 'page_total', NEW."page_total", 'running_total', NEW."running_total", 'ocr_text', NEW."ocr_text", 'added_by', NEW."added_by", 'added_at', NEW."added_at", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_draft_pages__u" AFTER UPDATE ON "rpos_receiving_draft_pages"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."page_id" IS NOT NEW."page_id" OR OLD."draft_id" IS NOT NEW."draft_id" OR OLD."page" IS NOT NEW."page" OR OLD."file" IS NOT NEW."file" OR OLD."file_name" IS NOT NEW."file_name" OR OLD."file_type" IS NOT NEW."file_type" OR OLD."file_size" IS NOT NEW."file_size" OR OLD."page_total" IS NOT NEW."page_total" OR OLD."running_total" IS NOT NEW."running_total" OR OLD."ocr_text" IS NOT NEW."ocr_text" OR OLD."added_by" IS NOT NEW."added_by" OR OLD."added_at" IS NOT NEW."added_at" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_draft_pages', 'U', json_array(OLD."page_id"),
json_object('page_id', NEW."page_id", 'draft_id', NEW."draft_id", 'page', NEW."page", 'file', NEW."file", 'file_name', NEW."file_name", 'file_type', NEW."file_type", 'file_size', NEW."file_size", 'page_total', NEW."page_total", 'running_total', NEW."running_total", 'ocr_text', NEW."ocr_text", 'added_by', NEW."added_by", 'added_at', NEW."added_at", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."page_id" IS NOT NEW."page_id" THEN 'page_id,' ELSE '' END || CASE WHEN OLD."draft_id" IS NOT NEW."draft_id" THEN 'draft_id,' ELSE '' END || CASE WHEN OLD."page" IS NOT NEW."page" THEN 'page,' ELSE '' END || CASE WHEN OLD."file" IS NOT NEW."file" THEN 'file,' ELSE '' END || CASE WHEN OLD."file_name" IS NOT NEW."file_name" THEN 'file_name,' ELSE '' END || CASE WHEN OLD."file_type" IS NOT NEW."file_type" THEN 'file_type,' ELSE '' END || CASE WHEN OLD."file_size" IS NOT NEW."file_size" THEN 'file_size,' ELSE '' END || CASE WHEN OLD."page_total" IS NOT NEW."page_total" THEN 'page_total,' ELSE '' END || CASE WHEN OLD."running_total" IS NOT NEW."running_total" THEN 'running_total,' ELSE '' END || CASE WHEN OLD."ocr_text" IS NOT NEW."ocr_text" THEN 'ocr_text,' ELSE '' END || CASE WHEN OLD."added_by" IS NOT NEW."added_by" THEN 'added_by,' ELSE '' END || CASE WHEN OLD."added_at" IS NOT NEW."added_at" THEN 'added_at,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_draft_pages__d" AFTER DELETE ON "rpos_receiving_draft_pages"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_draft_pages', 'D', json_array(OLD."page_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_drafts__i" AFTER INSERT ON "rpos_receiving_drafts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_drafts', 'I', json_array(NEW."draft_id"),
json_object('draft_id', NEW."draft_id", 'status', NEW."status", 'location_id', NEW."location_id", 'supplier_id', NEW."supplier_id", 'dr_no', NEW."dr_no", 'ref_key', NEW."ref_key", 'dr_date', NEW."dr_date", 'instruction', NEW."instruction", 'total', NEW."total", 'paper_id', NEW."paper_id", 'created_by', NEW."created_by", 'created_at', NEW."created_at", 'updated_by', NEW."updated_by", 'updated_at', NEW."updated_at", 'submitted_by', NEW."submitted_by", 'submitted_at', NEW."submitted_at", 'approved_by', NEW."approved_by", 'approved_at', NEW."approved_at", 'receiving_id', NEW."receiving_id", 'reason', NEW."reason", 'notified_at', NEW."notified_at", 'attach_to', NEW."attach_to"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_drafts__u" AFTER UPDATE ON "rpos_receiving_drafts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."draft_id" IS NOT NEW."draft_id" OR OLD."status" IS NOT NEW."status" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."supplier_id" IS NOT NEW."supplier_id" OR OLD."dr_no" IS NOT NEW."dr_no" OR OLD."ref_key" IS NOT NEW."ref_key" OR OLD."dr_date" IS NOT NEW."dr_date" OR OLD."instruction" IS NOT NEW."instruction" OR OLD."total" IS NOT NEW."total" OR OLD."paper_id" IS NOT NEW."paper_id" OR OLD."created_by" IS NOT NEW."created_by" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."updated_by" IS NOT NEW."updated_by" OR OLD."updated_at" IS NOT NEW."updated_at" OR OLD."submitted_by" IS NOT NEW."submitted_by" OR OLD."submitted_at" IS NOT NEW."submitted_at" OR OLD."approved_by" IS NOT NEW."approved_by" OR OLD."approved_at" IS NOT NEW."approved_at" OR OLD."receiving_id" IS NOT NEW."receiving_id" OR OLD."reason" IS NOT NEW."reason" OR OLD."notified_at" IS NOT NEW."notified_at" OR OLD."attach_to" IS NOT NEW."attach_to")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_drafts', 'U', json_array(OLD."draft_id"),
json_object('draft_id', NEW."draft_id", 'status', NEW."status", 'location_id', NEW."location_id", 'supplier_id', NEW."supplier_id", 'dr_no', NEW."dr_no", 'ref_key', NEW."ref_key", 'dr_date', NEW."dr_date", 'instruction', NEW."instruction", 'total', NEW."total", 'paper_id', NEW."paper_id", 'created_by', NEW."created_by", 'created_at', NEW."created_at", 'updated_by', NEW."updated_by", 'updated_at', NEW."updated_at", 'submitted_by', NEW."submitted_by", 'submitted_at', NEW."submitted_at", 'approved_by', NEW."approved_by", 'approved_at', NEW."approved_at", 'receiving_id', NEW."receiving_id", 'reason', NEW."reason", 'notified_at', NEW."notified_at", 'attach_to', NEW."attach_to"),
rtrim(CASE WHEN OLD."draft_id" IS NOT NEW."draft_id" THEN 'draft_id,' ELSE '' END || CASE WHEN OLD."status" IS NOT NEW."status" THEN 'status,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."supplier_id" IS NOT NEW."supplier_id" THEN 'supplier_id,' ELSE '' END || CASE WHEN OLD."dr_no" IS NOT NEW."dr_no" THEN 'dr_no,' ELSE '' END || CASE WHEN OLD."ref_key" IS NOT NEW."ref_key" THEN 'ref_key,' ELSE '' END || CASE WHEN OLD."dr_date" IS NOT NEW."dr_date" THEN 'dr_date,' ELSE '' END || CASE WHEN OLD."instruction" IS NOT NEW."instruction" THEN 'instruction,' ELSE '' END || CASE WHEN OLD."total" IS NOT NEW."total" THEN 'total,' ELSE '' END || CASE WHEN OLD."paper_id" IS NOT NEW."paper_id" THEN 'paper_id,' ELSE '' END || CASE WHEN OLD."created_by" IS NOT NEW."created_by" THEN 'created_by,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."updated_by" IS NOT NEW."updated_by" THEN 'updated_by,' ELSE '' END || CASE WHEN OLD."updated_at" IS NOT NEW."updated_at" THEN 'updated_at,' ELSE '' END || CASE WHEN OLD."submitted_by" IS NOT NEW."submitted_by" THEN 'submitted_by,' ELSE '' END || CASE WHEN OLD."submitted_at" IS NOT NEW."submitted_at" THEN 'submitted_at,' ELSE '' END || CASE WHEN OLD."approved_by" IS NOT NEW."approved_by" THEN 'approved_by,' ELSE '' END || CASE WHEN OLD."approved_at" IS NOT NEW."approved_at" THEN 'approved_at,' ELSE '' END || CASE WHEN OLD."receiving_id" IS NOT NEW."receiving_id" THEN 'receiving_id,' ELSE '' END || CASE WHEN OLD."reason" IS NOT NEW."reason" THEN 'reason,' ELSE '' END || CASE WHEN OLD."notified_at" IS NOT NEW."notified_at" THEN 'notified_at,' ELSE '' END || CASE WHEN OLD."attach_to" IS NOT NEW."attach_to" THEN 'attach_to,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_receiving_drafts__d" AFTER DELETE ON "rpos_receiving_drafts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_receiving_drafts', 'D', json_array(OLD."draft_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_coverage__i" AFTER INSERT ON "rpos_sale_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_coverage', 'I', json_array(NEW."sale_id", NEW."item_id"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'code', NEW."code", 'covered', NEW."covered", 'vat_exempt', NEW."vat_exempt"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_coverage__u" AFTER UPDATE ON "rpos_sale_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sale_id" IS NOT NEW."sale_id" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."code" IS NOT NEW."code" OR OLD."covered" IS NOT NEW."covered" OR OLD."vat_exempt" IS NOT NEW."vat_exempt")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_coverage', 'U', json_array(OLD."sale_id", OLD."item_id"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'code', NEW."code", 'covered', NEW."covered", 'vat_exempt', NEW."vat_exempt"),
rtrim(CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."code" IS NOT NEW."code" THEN 'code,' ELSE '' END || CASE WHEN OLD."covered" IS NOT NEW."covered" THEN 'covered,' ELSE '' END || CASE WHEN OLD."vat_exempt" IS NOT NEW."vat_exempt" THEN 'vat_exempt,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_sale_coverage__d" AFTER DELETE ON "rpos_sale_coverage"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_sale_coverage', 'D', json_array(OLD."sale_id", OLD."item_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_item_aliases__i" AFTER INSERT ON "rpos_supplier_item_aliases"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_item_aliases', 'I', json_array(NEW."alias_id"),
json_object('alias_id', NEW."alias_id", 'supplier_id', NEW."supplier_id", 'dr_key', NEW."dr_key", 'dr_text', NEW."dr_text", 'item_id', NEW."item_id", 'pack_factor', NEW."pack_factor", 'uses', NEW."uses", 'last_at', NEW."last_at", 'added_by', NEW."added_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_item_aliases__u" AFTER UPDATE ON "rpos_supplier_item_aliases"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."alias_id" IS NOT NEW."alias_id" OR OLD."supplier_id" IS NOT NEW."supplier_id" OR OLD."dr_key" IS NOT NEW."dr_key" OR OLD."dr_text" IS NOT NEW."dr_text" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."pack_factor" IS NOT NEW."pack_factor" OR OLD."uses" IS NOT NEW."uses" OR OLD."last_at" IS NOT NEW."last_at" OR OLD."added_by" IS NOT NEW."added_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_item_aliases', 'U', json_array(OLD."alias_id"),
json_object('alias_id', NEW."alias_id", 'supplier_id', NEW."supplier_id", 'dr_key', NEW."dr_key", 'dr_text', NEW."dr_text", 'item_id', NEW."item_id", 'pack_factor', NEW."pack_factor", 'uses', NEW."uses", 'last_at', NEW."last_at", 'added_by', NEW."added_by"),
rtrim(CASE WHEN OLD."alias_id" IS NOT NEW."alias_id" THEN 'alias_id,' ELSE '' END || CASE WHEN OLD."supplier_id" IS NOT NEW."supplier_id" THEN 'supplier_id,' ELSE '' END || CASE WHEN OLD."dr_key" IS NOT NEW."dr_key" THEN 'dr_key,' ELSE '' END || CASE WHEN OLD."dr_text" IS NOT NEW."dr_text" THEN 'dr_text,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."pack_factor" IS NOT NEW."pack_factor" THEN 'pack_factor,' ELSE '' END || CASE WHEN OLD."uses" IS NOT NEW."uses" THEN 'uses,' ELSE '' END || CASE WHEN OLD."last_at" IS NOT NEW."last_at" THEN 'last_at,' ELSE '' END || CASE WHEN OLD."added_by" IS NOT NEW."added_by" THEN 'added_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_item_aliases__d" AFTER DELETE ON "rpos_supplier_item_aliases"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_item_aliases', 'D', json_array(OLD."alias_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_paper_lines__i" AFTER INSERT ON "rpos_supplier_paper_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_paper_lines', 'I', json_array(NEW."line_id"),
json_object('line_id', NEW."line_id", 'paper_id', NEW."paper_id", 'reference', NEW."reference", 'ref_key', NEW."ref_key", 'line_date', NEW."line_date", 'amount', NEW."amount"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_paper_lines__u" AFTER UPDATE ON "rpos_supplier_paper_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."line_id" IS NOT NEW."line_id" OR OLD."paper_id" IS NOT NEW."paper_id" OR OLD."reference" IS NOT NEW."reference" OR OLD."ref_key" IS NOT NEW."ref_key" OR OLD."line_date" IS NOT NEW."line_date" OR OLD."amount" IS NOT NEW."amount")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_paper_lines', 'U', json_array(OLD."line_id"),
json_object('line_id', NEW."line_id", 'paper_id', NEW."paper_id", 'reference', NEW."reference", 'ref_key', NEW."ref_key", 'line_date', NEW."line_date", 'amount', NEW."amount"),
rtrim(CASE WHEN OLD."line_id" IS NOT NEW."line_id" THEN 'line_id,' ELSE '' END || CASE WHEN OLD."paper_id" IS NOT NEW."paper_id" THEN 'paper_id,' ELSE '' END || CASE WHEN OLD."reference" IS NOT NEW."reference" THEN 'reference,' ELSE '' END || CASE WHEN OLD."ref_key" IS NOT NEW."ref_key" THEN 'ref_key,' ELSE '' END || CASE WHEN OLD."line_date" IS NOT NEW."line_date" THEN 'line_date,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_paper_lines__d" AFTER DELETE ON "rpos_supplier_paper_lines"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_paper_lines', 'D', json_array(OLD."line_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_papers__i" AFTER INSERT ON "rpos_supplier_papers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_papers', 'I', json_array(NEW."paper_id"),
json_object('paper_id', NEW."paper_id", 'kind', NEW."kind", 'supplier_id', NEW."supplier_id", 'reference', NEW."reference", 'ref_key', NEW."ref_key", 'paper_date', NEW."paper_date", 'period_to', NEW."period_to", 'total', NEW."total", 'file', NEW."file", 'file_name', NEW."file_name", 'file_type', NEW."file_type", 'file_size', NEW."file_size", 'note', NEW."note", 'added_by', NEW."added_by", 'added_at', NEW."added_at", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_papers__u" AFTER UPDATE ON "rpos_supplier_papers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."paper_id" IS NOT NEW."paper_id" OR OLD."kind" IS NOT NEW."kind" OR OLD."supplier_id" IS NOT NEW."supplier_id" OR OLD."reference" IS NOT NEW."reference" OR OLD."ref_key" IS NOT NEW."ref_key" OR OLD."paper_date" IS NOT NEW."paper_date" OR OLD."period_to" IS NOT NEW."period_to" OR OLD."total" IS NOT NEW."total" OR OLD."file" IS NOT NEW."file" OR OLD."file_name" IS NOT NEW."file_name" OR OLD."file_type" IS NOT NEW."file_type" OR OLD."file_size" IS NOT NEW."file_size" OR OLD."note" IS NOT NEW."note" OR OLD."added_by" IS NOT NEW."added_by" OR OLD."added_at" IS NOT NEW."added_at" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_papers', 'U', json_array(OLD."paper_id"),
json_object('paper_id', NEW."paper_id", 'kind', NEW."kind", 'supplier_id', NEW."supplier_id", 'reference', NEW."reference", 'ref_key', NEW."ref_key", 'paper_date', NEW."paper_date", 'period_to', NEW."period_to", 'total', NEW."total", 'file', NEW."file", 'file_name', NEW."file_name", 'file_type', NEW."file_type", 'file_size', NEW."file_size", 'note', NEW."note", 'added_by', NEW."added_by", 'added_at', NEW."added_at", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."paper_id" IS NOT NEW."paper_id" THEN 'paper_id,' ELSE '' END || CASE WHEN OLD."kind" IS NOT NEW."kind" THEN 'kind,' ELSE '' END || CASE WHEN OLD."supplier_id" IS NOT NEW."supplier_id" THEN 'supplier_id,' ELSE '' END || CASE WHEN OLD."reference" IS NOT NEW."reference" THEN 'reference,' ELSE '' END || CASE WHEN OLD."ref_key" IS NOT NEW."ref_key" THEN 'ref_key,' ELSE '' END || CASE WHEN OLD."paper_date" IS NOT NEW."paper_date" THEN 'paper_date,' ELSE '' END || CASE WHEN OLD."period_to" IS NOT NEW."period_to" THEN 'period_to,' ELSE '' END || CASE WHEN OLD."total" IS NOT NEW."total" THEN 'total,' ELSE '' END || CASE WHEN OLD."file" IS NOT NEW."file" THEN 'file,' ELSE '' END || CASE WHEN OLD."file_name" IS NOT NEW."file_name" THEN 'file_name,' ELSE '' END || CASE WHEN OLD."file_type" IS NOT NEW."file_type" THEN 'file_type,' ELSE '' END || CASE WHEN OLD."file_size" IS NOT NEW."file_size" THEN 'file_size,' ELSE '' END || CASE WHEN OLD."note" IS NOT NEW."note" THEN 'note,' ELSE '' END || CASE WHEN OLD."added_by" IS NOT NEW."added_by" THEN 'added_by,' ELSE '' END || CASE WHEN OLD."added_at" IS NOT NEW."added_at" THEN 'added_at,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_supplier_papers__d" AFTER DELETE ON "rpos_supplier_papers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_supplier_papers', 'D', json_array(OLD."paper_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_vat_exempt_items__i" AFTER INSERT ON "rpos_vat_exempt_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_vat_exempt_items', 'I', json_array(NEW."item_id"),
json_object('item_id', NEW."item_id", 'state', NEW."state", 'entry', NEW."entry", 'source', NEW."source", 'price_choice', NEW."price_choice", 'price_before', NEW."price_before", 'price_after', NEW."price_after", 'tax_before', NEW."tax_before", 'person_id', NEW."person_id", 'changed_at', NEW."changed_at"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_vat_exempt_items__u" AFTER UPDATE ON "rpos_vat_exempt_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."item_id" IS NOT NEW."item_id" OR OLD."state" IS NOT NEW."state" OR OLD."entry" IS NOT NEW."entry" OR OLD."source" IS NOT NEW."source" OR OLD."price_choice" IS NOT NEW."price_choice" OR OLD."price_before" IS NOT NEW."price_before" OR OLD."price_after" IS NOT NEW."price_after" OR OLD."tax_before" IS NOT NEW."tax_before" OR OLD."person_id" IS NOT NEW."person_id" OR OLD."changed_at" IS NOT NEW."changed_at")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_vat_exempt_items', 'U', json_array(OLD."item_id"),
json_object('item_id', NEW."item_id", 'state', NEW."state", 'entry', NEW."entry", 'source', NEW."source", 'price_choice', NEW."price_choice", 'price_before', NEW."price_before", 'price_after', NEW."price_after", 'tax_before', NEW."tax_before", 'person_id', NEW."person_id", 'changed_at', NEW."changed_at"),
rtrim(CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."state" IS NOT NEW."state" THEN 'state,' ELSE '' END || CASE WHEN OLD."entry" IS NOT NEW."entry" THEN 'entry,' ELSE '' END || CASE WHEN OLD."source" IS NOT NEW."source" THEN 'source,' ELSE '' END || CASE WHEN OLD."price_choice" IS NOT NEW."price_choice" THEN 'price_choice,' ELSE '' END || CASE WHEN OLD."price_before" IS NOT NEW."price_before" THEN 'price_before,' ELSE '' END || CASE WHEN OLD."price_after" IS NOT NEW."price_after" THEN 'price_after,' ELSE '' END || CASE WHEN OLD."tax_before" IS NOT NEW."tax_before" THEN 'tax_before,' ELSE '' END || CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."changed_at" IS NOT NEW."changed_at" THEN 'changed_at,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_vat_exempt_items__d" AFTER DELETE ON "rpos_vat_exempt_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_vat_exempt_items', 'D', json_array(OLD."item_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_voids__i" AFTER INSERT ON "rpos_voids"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_voids', 'I', json_array(NEW."void_id"),
json_object('void_id', NEW."void_id", 'sale_id', NEW."sale_id", 'was_status', NEW."was_status", 'voided_at', NEW."voided_at", 'voided_by', NEW."voided_by", 'machine_id', NEW."machine_id", 'entry_id', NEW."entry_id", 'number', NEW."number", 'reason_code', NEW."reason_code", 'reason_text', NEW."reason_text"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_voids__u" AFTER UPDATE ON "rpos_voids"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."void_id" IS NOT NEW."void_id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."was_status" IS NOT NEW."was_status" OR OLD."voided_at" IS NOT NEW."voided_at" OR OLD."voided_by" IS NOT NEW."voided_by" OR OLD."machine_id" IS NOT NEW."machine_id" OR OLD."entry_id" IS NOT NEW."entry_id" OR OLD."number" IS NOT NEW."number" OR OLD."reason_code" IS NOT NEW."reason_code" OR OLD."reason_text" IS NOT NEW."reason_text")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_voids', 'U', json_array(OLD."void_id"),
json_object('void_id', NEW."void_id", 'sale_id', NEW."sale_id", 'was_status', NEW."was_status", 'voided_at', NEW."voided_at", 'voided_by', NEW."voided_by", 'machine_id', NEW."machine_id", 'entry_id', NEW."entry_id", 'number', NEW."number", 'reason_code', NEW."reason_code", 'reason_text', NEW."reason_text"),
rtrim(CASE WHEN OLD."void_id" IS NOT NEW."void_id" THEN 'void_id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."was_status" IS NOT NEW."was_status" THEN 'was_status,' ELSE '' END || CASE WHEN OLD."voided_at" IS NOT NEW."voided_at" THEN 'voided_at,' ELSE '' END || CASE WHEN OLD."voided_by" IS NOT NEW."voided_by" THEN 'voided_by,' ELSE '' END || CASE WHEN OLD."machine_id" IS NOT NEW."machine_id" THEN 'machine_id,' ELSE '' END || CASE WHEN OLD."entry_id" IS NOT NEW."entry_id" THEN 'entry_id,' ELSE '' END || CASE WHEN OLD."number" IS NOT NEW."number" THEN 'number,' ELSE '' END || CASE WHEN OLD."reason_code" IS NOT NEW."reason_code" THEN 'reason_code,' ELSE '' END || CASE WHEN OLD."reason_text" IS NOT NEW."reason_text" THEN 'reason_text,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_voids__d" AFTER DELETE ON "rpos_voids"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_voids', 'D', json_array(OLD."void_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallet_counts__i" AFTER INSERT ON "rpos_wallet_counts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallet_counts', 'I', json_array(NEW."count_id"),
json_object('count_id', NEW."count_id", 'wallet_id', NEW."wallet_id", 'cashup_id', NEW."cashup_id", 'moment', NEW."moment", 'counted', NEW."counted", 'expected', NEW."expected", 'employee_id', NEW."employee_id", 'counted_at', NEW."counted_at", 'remark', NEW."remark", 'last_entry_id', NEW."last_entry_id", 'last_sale_id', NEW."last_sale_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallet_counts__u" AFTER UPDATE ON "rpos_wallet_counts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."count_id" IS NOT NEW."count_id" OR OLD."wallet_id" IS NOT NEW."wallet_id" OR OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."moment" IS NOT NEW."moment" OR OLD."counted" IS NOT NEW."counted" OR OLD."expected" IS NOT NEW."expected" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."counted_at" IS NOT NEW."counted_at" OR OLD."remark" IS NOT NEW."remark" OR OLD."last_entry_id" IS NOT NEW."last_entry_id" OR OLD."last_sale_id" IS NOT NEW."last_sale_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallet_counts', 'U', json_array(OLD."count_id"),
json_object('count_id', NEW."count_id", 'wallet_id', NEW."wallet_id", 'cashup_id', NEW."cashup_id", 'moment', NEW."moment", 'counted', NEW."counted", 'expected', NEW."expected", 'employee_id', NEW."employee_id", 'counted_at', NEW."counted_at", 'remark', NEW."remark", 'last_entry_id', NEW."last_entry_id", 'last_sale_id', NEW."last_sale_id"),
rtrim(CASE WHEN OLD."count_id" IS NOT NEW."count_id" THEN 'count_id,' ELSE '' END || CASE WHEN OLD."wallet_id" IS NOT NEW."wallet_id" THEN 'wallet_id,' ELSE '' END || CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."moment" IS NOT NEW."moment" THEN 'moment,' ELSE '' END || CASE WHEN OLD."counted" IS NOT NEW."counted" THEN 'counted,' ELSE '' END || CASE WHEN OLD."expected" IS NOT NEW."expected" THEN 'expected,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."counted_at" IS NOT NEW."counted_at" THEN 'counted_at,' ELSE '' END || CASE WHEN OLD."remark" IS NOT NEW."remark" THEN 'remark,' ELSE '' END || CASE WHEN OLD."last_entry_id" IS NOT NEW."last_entry_id" THEN 'last_entry_id,' ELSE '' END || CASE WHEN OLD."last_sale_id" IS NOT NEW."last_sale_id" THEN 'last_sale_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallet_counts__d" AFTER DELETE ON "rpos_wallet_counts"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallet_counts', 'D', json_array(OLD."count_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallet_entries__i" AFTER INSERT ON "rpos_wallet_entries"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallet_entries', 'I', json_array(NEW."entry_id"),
json_object('entry_id', NEW."entry_id", 'wallet_id', NEW."wallet_id", 'kind', NEW."kind", 'amount', NEW."amount", 'fee', NEW."fee", 'fee_paid', NEW."fee_paid", 'wallet_delta', NEW."wallet_delta", 'drawer_delta', NEW."drawer_delta", 'cashup_id', NEW."cashup_id", 'sale_id', NEW."sale_id", 'reference', NEW."reference", 'customer_last4', NEW."customer_last4", 'reason', NEW."reason", 'employee_id', NEW."employee_id", 'created_at', NEW."created_at", 'voided_at', NEW."voided_at", 'voided_by', NEW."voided_by", 'void_reason', NEW."void_reason"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallet_entries__u" AFTER UPDATE ON "rpos_wallet_entries"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."entry_id" IS NOT NEW."entry_id" OR OLD."wallet_id" IS NOT NEW."wallet_id" OR OLD."kind" IS NOT NEW."kind" OR OLD."amount" IS NOT NEW."amount" OR OLD."fee" IS NOT NEW."fee" OR OLD."fee_paid" IS NOT NEW."fee_paid" OR OLD."wallet_delta" IS NOT NEW."wallet_delta" OR OLD."drawer_delta" IS NOT NEW."drawer_delta" OR OLD."cashup_id" IS NOT NEW."cashup_id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."reference" IS NOT NEW."reference" OR OLD."customer_last4" IS NOT NEW."customer_last4" OR OLD."reason" IS NOT NEW."reason" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."voided_at" IS NOT NEW."voided_at" OR OLD."voided_by" IS NOT NEW."voided_by" OR OLD."void_reason" IS NOT NEW."void_reason")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallet_entries', 'U', json_array(OLD."entry_id"),
json_object('entry_id', NEW."entry_id", 'wallet_id', NEW."wallet_id", 'kind', NEW."kind", 'amount', NEW."amount", 'fee', NEW."fee", 'fee_paid', NEW."fee_paid", 'wallet_delta', NEW."wallet_delta", 'drawer_delta', NEW."drawer_delta", 'cashup_id', NEW."cashup_id", 'sale_id', NEW."sale_id", 'reference', NEW."reference", 'customer_last4', NEW."customer_last4", 'reason', NEW."reason", 'employee_id', NEW."employee_id", 'created_at', NEW."created_at", 'voided_at', NEW."voided_at", 'voided_by', NEW."voided_by", 'void_reason', NEW."void_reason"),
rtrim(CASE WHEN OLD."entry_id" IS NOT NEW."entry_id" THEN 'entry_id,' ELSE '' END || CASE WHEN OLD."wallet_id" IS NOT NEW."wallet_id" THEN 'wallet_id,' ELSE '' END || CASE WHEN OLD."kind" IS NOT NEW."kind" THEN 'kind,' ELSE '' END || CASE WHEN OLD."amount" IS NOT NEW."amount" THEN 'amount,' ELSE '' END || CASE WHEN OLD."fee" IS NOT NEW."fee" THEN 'fee,' ELSE '' END || CASE WHEN OLD."fee_paid" IS NOT NEW."fee_paid" THEN 'fee_paid,' ELSE '' END || CASE WHEN OLD."wallet_delta" IS NOT NEW."wallet_delta" THEN 'wallet_delta,' ELSE '' END || CASE WHEN OLD."drawer_delta" IS NOT NEW."drawer_delta" THEN 'drawer_delta,' ELSE '' END || CASE WHEN OLD."cashup_id" IS NOT NEW."cashup_id" THEN 'cashup_id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."reference" IS NOT NEW."reference" THEN 'reference,' ELSE '' END || CASE WHEN OLD."customer_last4" IS NOT NEW."customer_last4" THEN 'customer_last4,' ELSE '' END || CASE WHEN OLD."reason" IS NOT NEW."reason" THEN 'reason,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."voided_at" IS NOT NEW."voided_at" THEN 'voided_at,' ELSE '' END || CASE WHEN OLD."voided_by" IS NOT NEW."voided_by" THEN 'voided_by,' ELSE '' END || CASE WHEN OLD."void_reason" IS NOT NEW."void_reason" THEN 'void_reason,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallet_entries__d" AFTER DELETE ON "rpos_wallet_entries"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallet_entries', 'D', json_array(OLD."entry_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallets__i" AFTER INSERT ON "rpos_wallets"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallets', 'I', json_array(NEW."wallet_id"),
json_object('wallet_id', NEW."wallet_id", 'name', NEW."name", 'provider', NEW."provider", 'payment_type', NEW."payment_type", 'takes_sales', NEW."takes_sales", 'location_id', NEW."location_id", 'number_last4', NEW."number_last4", 'partner_outlet', NEW."partner_outlet", 'services', NEW."services", 'fee_editable', NEW."fee_editable", 'service_slip', NEW."service_slip", 'archived', NEW."archived", 'created_at', NEW."created_at", 'created_by', NEW."created_by"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallets__u" AFTER UPDATE ON "rpos_wallets"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."wallet_id" IS NOT NEW."wallet_id" OR OLD."name" IS NOT NEW."name" OR OLD."provider" IS NOT NEW."provider" OR OLD."payment_type" IS NOT NEW."payment_type" OR OLD."takes_sales" IS NOT NEW."takes_sales" OR OLD."location_id" IS NOT NEW."location_id" OR OLD."number_last4" IS NOT NEW."number_last4" OR OLD."partner_outlet" IS NOT NEW."partner_outlet" OR OLD."services" IS NOT NEW."services" OR OLD."fee_editable" IS NOT NEW."fee_editable" OR OLD."service_slip" IS NOT NEW."service_slip" OR OLD."archived" IS NOT NEW."archived" OR OLD."created_at" IS NOT NEW."created_at" OR OLD."created_by" IS NOT NEW."created_by")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallets', 'U', json_array(OLD."wallet_id"),
json_object('wallet_id', NEW."wallet_id", 'name', NEW."name", 'provider', NEW."provider", 'payment_type', NEW."payment_type", 'takes_sales', NEW."takes_sales", 'location_id', NEW."location_id", 'number_last4', NEW."number_last4", 'partner_outlet', NEW."partner_outlet", 'services', NEW."services", 'fee_editable', NEW."fee_editable", 'service_slip', NEW."service_slip", 'archived', NEW."archived", 'created_at', NEW."created_at", 'created_by', NEW."created_by"),
rtrim(CASE WHEN OLD."wallet_id" IS NOT NEW."wallet_id" THEN 'wallet_id,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."provider" IS NOT NEW."provider" THEN 'provider,' ELSE '' END || CASE WHEN OLD."payment_type" IS NOT NEW."payment_type" THEN 'payment_type,' ELSE '' END || CASE WHEN OLD."takes_sales" IS NOT NEW."takes_sales" THEN 'takes_sales,' ELSE '' END || CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."number_last4" IS NOT NEW."number_last4" THEN 'number_last4,' ELSE '' END || CASE WHEN OLD."partner_outlet" IS NOT NEW."partner_outlet" THEN 'partner_outlet,' ELSE '' END || CASE WHEN OLD."services" IS NOT NEW."services" THEN 'services,' ELSE '' END || CASE WHEN OLD."fee_editable" IS NOT NEW."fee_editable" THEN 'fee_editable,' ELSE '' END || CASE WHEN OLD."service_slip" IS NOT NEW."service_slip" THEN 'service_slip,' ELSE '' END || CASE WHEN OLD."archived" IS NOT NEW."archived" THEN 'archived,' ELSE '' END || CASE WHEN OLD."created_at" IS NOT NEW."created_at" THEN 'created_at,' ELSE '' END || CASE WHEN OLD."created_by" IS NOT NEW."created_by" THEN 'created_by,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_wallets__d" AFTER DELETE ON "rpos_wallets"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_wallets', 'D', json_array(OLD."wallet_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_z_readings__i" AFTER INSERT ON "rpos_z_readings"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_z_readings', 'I', json_array(NEW."z_id"),
json_object('z_id', NEW."z_id", 'machine_id', NEW."machine_id", 'z_counter', NEW."z_counter", 'from_time', NEW."from_time", 'to_time', NEW."to_time", 'beg_invoice', NEW."beg_invoice", 'end_invoice', NEW."end_invoice", 'beg_return', NEW."beg_return", 'end_return', NEW."end_return", 'beg_void', NEW."beg_void", 'end_void', NEW."end_void", 'end_void_id', NEW."end_void_id", 'beg_total', NEW."beg_total", 'beg_reset', NEW."beg_reset", 'end_total', NEW."end_total", 'end_reset', NEW."end_reset", 'closed_by', NEW."closed_by", 'closed_at', NEW."closed_at", 'printed_at', NEW."printed_at", 'figures', NEW."figures"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_z_readings__u" AFTER UPDATE ON "rpos_z_readings"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."z_id" IS NOT NEW."z_id" OR OLD."machine_id" IS NOT NEW."machine_id" OR OLD."z_counter" IS NOT NEW."z_counter" OR OLD."from_time" IS NOT NEW."from_time" OR OLD."to_time" IS NOT NEW."to_time" OR OLD."beg_invoice" IS NOT NEW."beg_invoice" OR OLD."end_invoice" IS NOT NEW."end_invoice" OR OLD."beg_return" IS NOT NEW."beg_return" OR OLD."end_return" IS NOT NEW."end_return" OR OLD."beg_void" IS NOT NEW."beg_void" OR OLD."end_void" IS NOT NEW."end_void" OR OLD."end_void_id" IS NOT NEW."end_void_id" OR OLD."beg_total" IS NOT NEW."beg_total" OR OLD."beg_reset" IS NOT NEW."beg_reset" OR OLD."end_total" IS NOT NEW."end_total" OR OLD."end_reset" IS NOT NEW."end_reset" OR OLD."closed_by" IS NOT NEW."closed_by" OR OLD."closed_at" IS NOT NEW."closed_at" OR OLD."printed_at" IS NOT NEW."printed_at" OR OLD."figures" IS NOT NEW."figures")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_z_readings', 'U', json_array(OLD."z_id"),
json_object('z_id', NEW."z_id", 'machine_id', NEW."machine_id", 'z_counter', NEW."z_counter", 'from_time', NEW."from_time", 'to_time', NEW."to_time", 'beg_invoice', NEW."beg_invoice", 'end_invoice', NEW."end_invoice", 'beg_return', NEW."beg_return", 'end_return', NEW."end_return", 'beg_void', NEW."beg_void", 'end_void', NEW."end_void", 'end_void_id', NEW."end_void_id", 'beg_total', NEW."beg_total", 'beg_reset', NEW."beg_reset", 'end_total', NEW."end_total", 'end_reset', NEW."end_reset", 'closed_by', NEW."closed_by", 'closed_at', NEW."closed_at", 'printed_at', NEW."printed_at", 'figures', NEW."figures"),
rtrim(CASE WHEN OLD."z_id" IS NOT NEW."z_id" THEN 'z_id,' ELSE '' END || CASE WHEN OLD."machine_id" IS NOT NEW."machine_id" THEN 'machine_id,' ELSE '' END || CASE WHEN OLD."z_counter" IS NOT NEW."z_counter" THEN 'z_counter,' ELSE '' END || CASE WHEN OLD."from_time" IS NOT NEW."from_time" THEN 'from_time,' ELSE '' END || CASE WHEN OLD."to_time" IS NOT NEW."to_time" THEN 'to_time,' ELSE '' END || CASE WHEN OLD."beg_invoice" IS NOT NEW."beg_invoice" THEN 'beg_invoice,' ELSE '' END || CASE WHEN OLD."end_invoice" IS NOT NEW."end_invoice" THEN 'end_invoice,' ELSE '' END || CASE WHEN OLD."beg_return" IS NOT NEW."beg_return" THEN 'beg_return,' ELSE '' END || CASE WHEN OLD."end_return" IS NOT NEW."end_return" THEN 'end_return,' ELSE '' END || CASE WHEN OLD."beg_void" IS NOT NEW."beg_void" THEN 'beg_void,' ELSE '' END || CASE WHEN OLD."end_void" IS NOT NEW."end_void" THEN 'end_void,' ELSE '' END || CASE WHEN OLD."end_void_id" IS NOT NEW."end_void_id" THEN 'end_void_id,' ELSE '' END || CASE WHEN OLD."beg_total" IS NOT NEW."beg_total" THEN 'beg_total,' ELSE '' END || CASE WHEN OLD."beg_reset" IS NOT NEW."beg_reset" THEN 'beg_reset,' ELSE '' END || CASE WHEN OLD."end_total" IS NOT NEW."end_total" THEN 'end_total,' ELSE '' END || CASE WHEN OLD."end_reset" IS NOT NEW."end_reset" THEN 'end_reset,' ELSE '' END || CASE WHEN OLD."closed_by" IS NOT NEW."closed_by" THEN 'closed_by,' ELSE '' END || CASE WHEN OLD."closed_at" IS NOT NEW."closed_at" THEN 'closed_at,' ELSE '' END || CASE WHEN OLD."printed_at" IS NOT NEW."printed_at" THEN 'printed_at,' ELSE '' END || CASE WHEN OLD."figures" IS NOT NEW."figures" THEN 'figures,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__rpos_z_readings__d" AFTER DELETE ON "rpos_z_readings"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'rpos_z_readings', 'D', json_array(OLD."z_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales__i" AFTER INSERT ON "sales"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales', 'I', json_array(NEW."sale_id"),
json_object('sale_time', NEW."sale_time", 'customer_id', NEW."customer_id", 'employee_id', NEW."employee_id", 'comment', NEW."comment", 'invoice_number', NEW."invoice_number", 'quote_number', NEW."quote_number", 'sale_id', NEW."sale_id", 'sale_status', NEW."sale_status", 'dinner_table_id', NEW."dinner_table_id", 'work_order_number', NEW."work_order_number", 'sale_type', NEW."sale_type"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales__u" AFTER UPDATE ON "sales"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sale_time" IS NOT NEW."sale_time" OR OLD."customer_id" IS NOT NEW."customer_id" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."comment" IS NOT NEW."comment" OR OLD."invoice_number" IS NOT NEW."invoice_number" OR OLD."quote_number" IS NOT NEW."quote_number" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."sale_status" IS NOT NEW."sale_status" OR OLD."dinner_table_id" IS NOT NEW."dinner_table_id" OR OLD."work_order_number" IS NOT NEW."work_order_number" OR OLD."sale_type" IS NOT NEW."sale_type")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales', 'U', json_array(OLD."sale_id"),
json_object('sale_time', NEW."sale_time", 'customer_id', NEW."customer_id", 'employee_id', NEW."employee_id", 'comment', NEW."comment", 'invoice_number', NEW."invoice_number", 'quote_number', NEW."quote_number", 'sale_id', NEW."sale_id", 'sale_status', NEW."sale_status", 'dinner_table_id', NEW."dinner_table_id", 'work_order_number', NEW."work_order_number", 'sale_type', NEW."sale_type"),
rtrim(CASE WHEN OLD."sale_time" IS NOT NEW."sale_time" THEN 'sale_time,' ELSE '' END || CASE WHEN OLD."customer_id" IS NOT NEW."customer_id" THEN 'customer_id,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."comment" IS NOT NEW."comment" THEN 'comment,' ELSE '' END || CASE WHEN OLD."invoice_number" IS NOT NEW."invoice_number" THEN 'invoice_number,' ELSE '' END || CASE WHEN OLD."quote_number" IS NOT NEW."quote_number" THEN 'quote_number,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."sale_status" IS NOT NEW."sale_status" THEN 'sale_status,' ELSE '' END || CASE WHEN OLD."dinner_table_id" IS NOT NEW."dinner_table_id" THEN 'dinner_table_id,' ELSE '' END || CASE WHEN OLD."work_order_number" IS NOT NEW."work_order_number" THEN 'work_order_number,' ELSE '' END || CASE WHEN OLD."sale_type" IS NOT NEW."sale_type" THEN 'sale_type,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales__d" AFTER DELETE ON "sales"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales', 'D', json_array(OLD."sale_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_items__i" AFTER INSERT ON "sales_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_items', 'I', json_array(NEW."sale_id", NEW."item_id", NEW."line"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'description', NEW."description", 'serialnumber', NEW."serialnumber", 'line', NEW."line", 'quantity_purchased', NEW."quantity_purchased", 'item_cost_price', NEW."item_cost_price", 'item_unit_price', NEW."item_unit_price", 'discount', NEW."discount", 'discount_type', NEW."discount_type", 'item_location', NEW."item_location", 'print_option', NEW."print_option"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_items__u" AFTER UPDATE ON "sales_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sale_id" IS NOT NEW."sale_id" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."description" IS NOT NEW."description" OR OLD."serialnumber" IS NOT NEW."serialnumber" OR OLD."line" IS NOT NEW."line" OR OLD."quantity_purchased" IS NOT NEW."quantity_purchased" OR OLD."item_cost_price" IS NOT NEW."item_cost_price" OR OLD."item_unit_price" IS NOT NEW."item_unit_price" OR OLD."discount" IS NOT NEW."discount" OR OLD."discount_type" IS NOT NEW."discount_type" OR OLD."item_location" IS NOT NEW."item_location" OR OLD."print_option" IS NOT NEW."print_option")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_items', 'U', json_array(OLD."sale_id", OLD."item_id", OLD."line"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'description', NEW."description", 'serialnumber', NEW."serialnumber", 'line', NEW."line", 'quantity_purchased', NEW."quantity_purchased", 'item_cost_price', NEW."item_cost_price", 'item_unit_price', NEW."item_unit_price", 'discount', NEW."discount", 'discount_type', NEW."discount_type", 'item_location', NEW."item_location", 'print_option', NEW."print_option"),
rtrim(CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."description" IS NOT NEW."description" THEN 'description,' ELSE '' END || CASE WHEN OLD."serialnumber" IS NOT NEW."serialnumber" THEN 'serialnumber,' ELSE '' END || CASE WHEN OLD."line" IS NOT NEW."line" THEN 'line,' ELSE '' END || CASE WHEN OLD."quantity_purchased" IS NOT NEW."quantity_purchased" THEN 'quantity_purchased,' ELSE '' END || CASE WHEN OLD."item_cost_price" IS NOT NEW."item_cost_price" THEN 'item_cost_price,' ELSE '' END || CASE WHEN OLD."item_unit_price" IS NOT NEW."item_unit_price" THEN 'item_unit_price,' ELSE '' END || CASE WHEN OLD."discount" IS NOT NEW."discount" THEN 'discount,' ELSE '' END || CASE WHEN OLD."discount_type" IS NOT NEW."discount_type" THEN 'discount_type,' ELSE '' END || CASE WHEN OLD."item_location" IS NOT NEW."item_location" THEN 'item_location,' ELSE '' END || CASE WHEN OLD."print_option" IS NOT NEW."print_option" THEN 'print_option,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_items__d" AFTER DELETE ON "sales_items"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_items', 'D', json_array(OLD."sale_id", OLD."item_id", OLD."line"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_items_taxes__i" AFTER INSERT ON "sales_items_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_items_taxes', 'I', json_array(NEW."sale_id", NEW."item_id", NEW."line", NEW."name", NEW."percent"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'line', NEW."line", 'name', NEW."name", 'percent', NEW."percent", 'tax_type', NEW."tax_type", 'rounding_code', NEW."rounding_code", 'cascade_sequence', NEW."cascade_sequence", 'item_tax_amount', NEW."item_tax_amount", 'sales_tax_code_id', NEW."sales_tax_code_id", 'jurisdiction_id', NEW."jurisdiction_id", 'tax_category_id', NEW."tax_category_id"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_items_taxes__u" AFTER UPDATE ON "sales_items_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sale_id" IS NOT NEW."sale_id" OR OLD."item_id" IS NOT NEW."item_id" OR OLD."line" IS NOT NEW."line" OR OLD."name" IS NOT NEW."name" OR OLD."percent" IS NOT NEW."percent" OR OLD."tax_type" IS NOT NEW."tax_type" OR OLD."rounding_code" IS NOT NEW."rounding_code" OR OLD."cascade_sequence" IS NOT NEW."cascade_sequence" OR OLD."item_tax_amount" IS NOT NEW."item_tax_amount" OR OLD."sales_tax_code_id" IS NOT NEW."sales_tax_code_id" OR OLD."jurisdiction_id" IS NOT NEW."jurisdiction_id" OR OLD."tax_category_id" IS NOT NEW."tax_category_id")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_items_taxes', 'U', json_array(OLD."sale_id", OLD."item_id", OLD."line", OLD."name", OLD."percent"),
json_object('sale_id', NEW."sale_id", 'item_id', NEW."item_id", 'line', NEW."line", 'name', NEW."name", 'percent', NEW."percent", 'tax_type', NEW."tax_type", 'rounding_code', NEW."rounding_code", 'cascade_sequence', NEW."cascade_sequence", 'item_tax_amount', NEW."item_tax_amount", 'sales_tax_code_id', NEW."sales_tax_code_id", 'jurisdiction_id', NEW."jurisdiction_id", 'tax_category_id', NEW."tax_category_id"),
rtrim(CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."item_id" IS NOT NEW."item_id" THEN 'item_id,' ELSE '' END || CASE WHEN OLD."line" IS NOT NEW."line" THEN 'line,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."percent" IS NOT NEW."percent" THEN 'percent,' ELSE '' END || CASE WHEN OLD."tax_type" IS NOT NEW."tax_type" THEN 'tax_type,' ELSE '' END || CASE WHEN OLD."rounding_code" IS NOT NEW."rounding_code" THEN 'rounding_code,' ELSE '' END || CASE WHEN OLD."cascade_sequence" IS NOT NEW."cascade_sequence" THEN 'cascade_sequence,' ELSE '' END || CASE WHEN OLD."item_tax_amount" IS NOT NEW."item_tax_amount" THEN 'item_tax_amount,' ELSE '' END || CASE WHEN OLD."sales_tax_code_id" IS NOT NEW."sales_tax_code_id" THEN 'sales_tax_code_id,' ELSE '' END || CASE WHEN OLD."jurisdiction_id" IS NOT NEW."jurisdiction_id" THEN 'jurisdiction_id,' ELSE '' END || CASE WHEN OLD."tax_category_id" IS NOT NEW."tax_category_id" THEN 'tax_category_id,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_items_taxes__d" AFTER DELETE ON "sales_items_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_items_taxes', 'D', json_array(OLD."sale_id", OLD."item_id", OLD."line", OLD."name", OLD."percent"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_payments__i" AFTER INSERT ON "sales_payments"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_payments', 'I', json_array(NEW."payment_id"),
json_object('payment_id', NEW."payment_id", 'sale_id', NEW."sale_id", 'payment_type', NEW."payment_type", 'payment_amount', NEW."payment_amount", 'cash_refund', NEW."cash_refund", 'cash_adjustment', NEW."cash_adjustment", 'employee_id', NEW."employee_id", 'payment_time', NEW."payment_time", 'reference_code', NEW."reference_code"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_payments__u" AFTER UPDATE ON "sales_payments"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."payment_id" IS NOT NEW."payment_id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."payment_type" IS NOT NEW."payment_type" OR OLD."payment_amount" IS NOT NEW."payment_amount" OR OLD."cash_refund" IS NOT NEW."cash_refund" OR OLD."cash_adjustment" IS NOT NEW."cash_adjustment" OR OLD."employee_id" IS NOT NEW."employee_id" OR OLD."payment_time" IS NOT NEW."payment_time" OR OLD."reference_code" IS NOT NEW."reference_code")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_payments', 'U', json_array(OLD."payment_id"),
json_object('payment_id', NEW."payment_id", 'sale_id', NEW."sale_id", 'payment_type', NEW."payment_type", 'payment_amount', NEW."payment_amount", 'cash_refund', NEW."cash_refund", 'cash_adjustment', NEW."cash_adjustment", 'employee_id', NEW."employee_id", 'payment_time', NEW."payment_time", 'reference_code', NEW."reference_code"),
rtrim(CASE WHEN OLD."payment_id" IS NOT NEW."payment_id" THEN 'payment_id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."payment_type" IS NOT NEW."payment_type" THEN 'payment_type,' ELSE '' END || CASE WHEN OLD."payment_amount" IS NOT NEW."payment_amount" THEN 'payment_amount,' ELSE '' END || CASE WHEN OLD."cash_refund" IS NOT NEW."cash_refund" THEN 'cash_refund,' ELSE '' END || CASE WHEN OLD."cash_adjustment" IS NOT NEW."cash_adjustment" THEN 'cash_adjustment,' ELSE '' END || CASE WHEN OLD."employee_id" IS NOT NEW."employee_id" THEN 'employee_id,' ELSE '' END || CASE WHEN OLD."payment_time" IS NOT NEW."payment_time" THEN 'payment_time,' ELSE '' END || CASE WHEN OLD."reference_code" IS NOT NEW."reference_code" THEN 'reference_code,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_payments__d" AFTER DELETE ON "sales_payments"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_payments', 'D', json_array(OLD."payment_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_reward_points__i" AFTER INSERT ON "sales_reward_points"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_reward_points', 'I', json_array(NEW."id"),
json_object('id', NEW."id", 'sale_id', NEW."sale_id", 'earned', NEW."earned", 'used', NEW."used"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_reward_points__u" AFTER UPDATE ON "sales_reward_points"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."id" IS NOT NEW."id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."earned" IS NOT NEW."earned" OR OLD."used" IS NOT NEW."used")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_reward_points', 'U', json_array(OLD."id"),
json_object('id', NEW."id", 'sale_id', NEW."sale_id", 'earned', NEW."earned", 'used', NEW."used"),
rtrim(CASE WHEN OLD."id" IS NOT NEW."id" THEN 'id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."earned" IS NOT NEW."earned" THEN 'earned,' ELSE '' END || CASE WHEN OLD."used" IS NOT NEW."used" THEN 'used,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_reward_points__d" AFTER DELETE ON "sales_reward_points"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_reward_points', 'D', json_array(OLD."id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_taxes__i" AFTER INSERT ON "sales_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_taxes', 'I', json_array(NEW."sales_taxes_id"),
json_object('sales_taxes_id', NEW."sales_taxes_id", 'sale_id', NEW."sale_id", 'jurisdiction_id', NEW."jurisdiction_id", 'tax_category_id', NEW."tax_category_id", 'tax_type', NEW."tax_type", 'tax_group', NEW."tax_group", 'sale_tax_basis', NEW."sale_tax_basis", 'sale_tax_amount', NEW."sale_tax_amount", 'print_sequence', NEW."print_sequence", 'name', NEW."name", 'tax_rate', NEW."tax_rate", 'sales_tax_code_id', NEW."sales_tax_code_id", 'rounding_code', NEW."rounding_code"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_taxes__u" AFTER UPDATE ON "sales_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."sales_taxes_id" IS NOT NEW."sales_taxes_id" OR OLD."sale_id" IS NOT NEW."sale_id" OR OLD."jurisdiction_id" IS NOT NEW."jurisdiction_id" OR OLD."tax_category_id" IS NOT NEW."tax_category_id" OR OLD."tax_type" IS NOT NEW."tax_type" OR OLD."tax_group" IS NOT NEW."tax_group" OR OLD."sale_tax_basis" IS NOT NEW."sale_tax_basis" OR OLD."sale_tax_amount" IS NOT NEW."sale_tax_amount" OR OLD."print_sequence" IS NOT NEW."print_sequence" OR OLD."name" IS NOT NEW."name" OR OLD."tax_rate" IS NOT NEW."tax_rate" OR OLD."sales_tax_code_id" IS NOT NEW."sales_tax_code_id" OR OLD."rounding_code" IS NOT NEW."rounding_code")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_taxes', 'U', json_array(OLD."sales_taxes_id"),
json_object('sales_taxes_id', NEW."sales_taxes_id", 'sale_id', NEW."sale_id", 'jurisdiction_id', NEW."jurisdiction_id", 'tax_category_id', NEW."tax_category_id", 'tax_type', NEW."tax_type", 'tax_group', NEW."tax_group", 'sale_tax_basis', NEW."sale_tax_basis", 'sale_tax_amount', NEW."sale_tax_amount", 'print_sequence', NEW."print_sequence", 'name', NEW."name", 'tax_rate', NEW."tax_rate", 'sales_tax_code_id', NEW."sales_tax_code_id", 'rounding_code', NEW."rounding_code"),
rtrim(CASE WHEN OLD."sales_taxes_id" IS NOT NEW."sales_taxes_id" THEN 'sales_taxes_id,' ELSE '' END || CASE WHEN OLD."sale_id" IS NOT NEW."sale_id" THEN 'sale_id,' ELSE '' END || CASE WHEN OLD."jurisdiction_id" IS NOT NEW."jurisdiction_id" THEN 'jurisdiction_id,' ELSE '' END || CASE WHEN OLD."tax_category_id" IS NOT NEW."tax_category_id" THEN 'tax_category_id,' ELSE '' END || CASE WHEN OLD."tax_type" IS NOT NEW."tax_type" THEN 'tax_type,' ELSE '' END || CASE WHEN OLD."tax_group" IS NOT NEW."tax_group" THEN 'tax_group,' ELSE '' END || CASE WHEN OLD."sale_tax_basis" IS NOT NEW."sale_tax_basis" THEN 'sale_tax_basis,' ELSE '' END || CASE WHEN OLD."sale_tax_amount" IS NOT NEW."sale_tax_amount" THEN 'sale_tax_amount,' ELSE '' END || CASE WHEN OLD."print_sequence" IS NOT NEW."print_sequence" THEN 'print_sequence,' ELSE '' END || CASE WHEN OLD."name" IS NOT NEW."name" THEN 'name,' ELSE '' END || CASE WHEN OLD."tax_rate" IS NOT NEW."tax_rate" THEN 'tax_rate,' ELSE '' END || CASE WHEN OLD."sales_tax_code_id" IS NOT NEW."sales_tax_code_id" THEN 'sales_tax_code_id,' ELSE '' END || CASE WHEN OLD."rounding_code" IS NOT NEW."rounding_code" THEN 'rounding_code,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__sales_taxes__d" AFTER DELETE ON "sales_taxes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'sales_taxes', 'D', json_array(OLD."sales_taxes_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__stock_locations__i" AFTER INSERT ON "stock_locations"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'stock_locations', 'I', json_array(NEW."location_id"),
json_object('location_id', NEW."location_id", 'location_name', NEW."location_name", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__stock_locations__u" AFTER UPDATE ON "stock_locations"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."location_id" IS NOT NEW."location_id" OR OLD."location_name" IS NOT NEW."location_name" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'stock_locations', 'U', json_array(OLD."location_id"),
json_object('location_id', NEW."location_id", 'location_name', NEW."location_name", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."location_id" IS NOT NEW."location_id" THEN 'location_id,' ELSE '' END || CASE WHEN OLD."location_name" IS NOT NEW."location_name" THEN 'location_name,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__stock_locations__d" AFTER DELETE ON "stock_locations"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'stock_locations', 'D', json_array(OLD."location_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__suppliers__i" AFTER INSERT ON "suppliers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'suppliers', 'I', json_array(NEW."person_id"),
json_object('person_id', NEW."person_id", 'company_name', NEW."company_name", 'agency_name', NEW."agency_name", 'account_number', NEW."account_number", 'tax_id', NEW."tax_id", 'deleted', NEW."deleted", 'category', NEW."category"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__suppliers__u" AFTER UPDATE ON "suppliers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."person_id" IS NOT NEW."person_id" OR OLD."company_name" IS NOT NEW."company_name" OR OLD."agency_name" IS NOT NEW."agency_name" OR OLD."account_number" IS NOT NEW."account_number" OR OLD."tax_id" IS NOT NEW."tax_id" OR OLD."deleted" IS NOT NEW."deleted" OR OLD."category" IS NOT NEW."category")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'suppliers', 'U', json_array(OLD."person_id"),
json_object('person_id', NEW."person_id", 'company_name', NEW."company_name", 'agency_name', NEW."agency_name", 'account_number', NEW."account_number", 'tax_id', NEW."tax_id", 'deleted', NEW."deleted", 'category', NEW."category"),
rtrim(CASE WHEN OLD."person_id" IS NOT NEW."person_id" THEN 'person_id,' ELSE '' END || CASE WHEN OLD."company_name" IS NOT NEW."company_name" THEN 'company_name,' ELSE '' END || CASE WHEN OLD."agency_name" IS NOT NEW."agency_name" THEN 'agency_name,' ELSE '' END || CASE WHEN OLD."account_number" IS NOT NEW."account_number" THEN 'account_number,' ELSE '' END || CASE WHEN OLD."tax_id" IS NOT NEW."tax_id" THEN 'tax_id,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END || CASE WHEN OLD."category" IS NOT NEW."category" THEN 'category,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__suppliers__d" AFTER DELETE ON "suppliers"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'suppliers', 'D', json_array(OLD."person_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_categories__i" AFTER INSERT ON "tax_categories"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_categories', 'I', json_array(NEW."tax_category_id"),
json_object('tax_category_id', NEW."tax_category_id", 'tax_category', NEW."tax_category", 'tax_group_sequence', NEW."tax_group_sequence", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_categories__u" AFTER UPDATE ON "tax_categories"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."tax_category_id" IS NOT NEW."tax_category_id" OR OLD."tax_category" IS NOT NEW."tax_category" OR OLD."tax_group_sequence" IS NOT NEW."tax_group_sequence" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_categories', 'U', json_array(OLD."tax_category_id"),
json_object('tax_category_id', NEW."tax_category_id", 'tax_category', NEW."tax_category", 'tax_group_sequence', NEW."tax_group_sequence", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."tax_category_id" IS NOT NEW."tax_category_id" THEN 'tax_category_id,' ELSE '' END || CASE WHEN OLD."tax_category" IS NOT NEW."tax_category" THEN 'tax_category,' ELSE '' END || CASE WHEN OLD."tax_group_sequence" IS NOT NEW."tax_group_sequence" THEN 'tax_group_sequence,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_categories__d" AFTER DELETE ON "tax_categories"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_categories', 'D', json_array(OLD."tax_category_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_codes__i" AFTER INSERT ON "tax_codes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_codes', 'I', json_array(NEW."tax_code_id"),
json_object('tax_code_id', NEW."tax_code_id", 'tax_code', NEW."tax_code", 'tax_code_name', NEW."tax_code_name", 'city', NEW."city", 'state', NEW."state", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_codes__u" AFTER UPDATE ON "tax_codes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."tax_code_id" IS NOT NEW."tax_code_id" OR OLD."tax_code" IS NOT NEW."tax_code" OR OLD."tax_code_name" IS NOT NEW."tax_code_name" OR OLD."city" IS NOT NEW."city" OR OLD."state" IS NOT NEW."state" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_codes', 'U', json_array(OLD."tax_code_id"),
json_object('tax_code_id', NEW."tax_code_id", 'tax_code', NEW."tax_code", 'tax_code_name', NEW."tax_code_name", 'city', NEW."city", 'state', NEW."state", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."tax_code_id" IS NOT NEW."tax_code_id" THEN 'tax_code_id,' ELSE '' END || CASE WHEN OLD."tax_code" IS NOT NEW."tax_code" THEN 'tax_code,' ELSE '' END || CASE WHEN OLD."tax_code_name" IS NOT NEW."tax_code_name" THEN 'tax_code_name,' ELSE '' END || CASE WHEN OLD."city" IS NOT NEW."city" THEN 'city,' ELSE '' END || CASE WHEN OLD."state" IS NOT NEW."state" THEN 'state,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_codes__d" AFTER DELETE ON "tax_codes"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_codes', 'D', json_array(OLD."tax_code_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_jurisdictions__i" AFTER INSERT ON "tax_jurisdictions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_jurisdictions', 'I', json_array(NEW."jurisdiction_id"),
json_object('jurisdiction_id', NEW."jurisdiction_id", 'jurisdiction_name', NEW."jurisdiction_name", 'tax_group', NEW."tax_group", 'tax_type', NEW."tax_type", 'reporting_authority', NEW."reporting_authority", 'tax_group_sequence', NEW."tax_group_sequence", 'cascade_sequence', NEW."cascade_sequence", 'deleted', NEW."deleted"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_jurisdictions__u" AFTER UPDATE ON "tax_jurisdictions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."jurisdiction_id" IS NOT NEW."jurisdiction_id" OR OLD."jurisdiction_name" IS NOT NEW."jurisdiction_name" OR OLD."tax_group" IS NOT NEW."tax_group" OR OLD."tax_type" IS NOT NEW."tax_type" OR OLD."reporting_authority" IS NOT NEW."reporting_authority" OR OLD."tax_group_sequence" IS NOT NEW."tax_group_sequence" OR OLD."cascade_sequence" IS NOT NEW."cascade_sequence" OR OLD."deleted" IS NOT NEW."deleted")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_jurisdictions', 'U', json_array(OLD."jurisdiction_id"),
json_object('jurisdiction_id', NEW."jurisdiction_id", 'jurisdiction_name', NEW."jurisdiction_name", 'tax_group', NEW."tax_group", 'tax_type', NEW."tax_type", 'reporting_authority', NEW."reporting_authority", 'tax_group_sequence', NEW."tax_group_sequence", 'cascade_sequence', NEW."cascade_sequence", 'deleted', NEW."deleted"),
rtrim(CASE WHEN OLD."jurisdiction_id" IS NOT NEW."jurisdiction_id" THEN 'jurisdiction_id,' ELSE '' END || CASE WHEN OLD."jurisdiction_name" IS NOT NEW."jurisdiction_name" THEN 'jurisdiction_name,' ELSE '' END || CASE WHEN OLD."tax_group" IS NOT NEW."tax_group" THEN 'tax_group,' ELSE '' END || CASE WHEN OLD."tax_type" IS NOT NEW."tax_type" THEN 'tax_type,' ELSE '' END || CASE WHEN OLD."reporting_authority" IS NOT NEW."reporting_authority" THEN 'reporting_authority,' ELSE '' END || CASE WHEN OLD."tax_group_sequence" IS NOT NEW."tax_group_sequence" THEN 'tax_group_sequence,' ELSE '' END || CASE WHEN OLD."cascade_sequence" IS NOT NEW."cascade_sequence" THEN 'cascade_sequence,' ELSE '' END || CASE WHEN OLD."deleted" IS NOT NEW."deleted" THEN 'deleted,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_jurisdictions__d" AFTER DELETE ON "tax_jurisdictions"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_jurisdictions', 'D', json_array(OLD."jurisdiction_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_rates__i" AFTER INSERT ON "tax_rates"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_rates', 'I', json_array(NEW."tax_rate_id"),
json_object('tax_rate_id', NEW."tax_rate_id", 'rate_tax_code_id', NEW."rate_tax_code_id", 'rate_tax_category_id', NEW."rate_tax_category_id", 'rate_jurisdiction_id', NEW."rate_jurisdiction_id", 'tax_rate', NEW."tax_rate", 'tax_rounding_code', NEW."tax_rounding_code"),
NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_rates__u" AFTER UPDATE ON "tax_rates"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1 AND (OLD."tax_rate_id" IS NOT NEW."tax_rate_id" OR OLD."rate_tax_code_id" IS NOT NEW."rate_tax_code_id" OR OLD."rate_tax_category_id" IS NOT NEW."rate_tax_category_id" OR OLD."rate_jurisdiction_id" IS NOT NEW."rate_jurisdiction_id" OR OLD."tax_rate" IS NOT NEW."tax_rate" OR OLD."tax_rounding_code" IS NOT NEW."tax_rounding_code")
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_rates', 'U', json_array(OLD."tax_rate_id"),
json_object('tax_rate_id', NEW."tax_rate_id", 'rate_tax_code_id', NEW."rate_tax_code_id", 'rate_tax_category_id', NEW."rate_tax_category_id", 'rate_jurisdiction_id', NEW."rate_jurisdiction_id", 'tax_rate', NEW."tax_rate", 'tax_rounding_code', NEW."tax_rounding_code"),
rtrim(CASE WHEN OLD."tax_rate_id" IS NOT NEW."tax_rate_id" THEN 'tax_rate_id,' ELSE '' END || CASE WHEN OLD."rate_tax_code_id" IS NOT NEW."rate_tax_code_id" THEN 'rate_tax_code_id,' ELSE '' END || CASE WHEN OLD."rate_tax_category_id" IS NOT NEW."rate_tax_category_id" THEN 'rate_tax_category_id,' ELSE '' END || CASE WHEN OLD."rate_jurisdiction_id" IS NOT NEW."rate_jurisdiction_id" THEN 'rate_jurisdiction_id,' ELSE '' END || CASE WHEN OLD."tax_rate" IS NOT NEW."tax_rate" THEN 'tax_rate,' ELSE '' END || CASE WHEN OLD."tax_rounding_code" IS NOT NEW."tax_rounding_code" THEN 'tax_rounding_code,' ELSE '' END, ','),
NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
CREATE TRIGGER IF NOT EXISTS "rpos_sync__tax_rates__d" AFTER DELETE ON "tax_rates"
WHEN (SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1
BEGIN
INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")
SELECT "origin", "origin_seq", "hlc", 'tax_rates', 'D', json_array(OLD."tax_rate_id"), NULL, NULL, NULL, strftime('%Y-%m-%d %H:%M:%S', 'now') FROM "rpos_sync_stamp";
END;
