-- radiance-pos migration 0079: Cloudflare Turnstile replaces Google reCAPTCHA on the sign-in page (owner, 2026-12-11:
-- "disable recaptcha use turnstile instead"). The reCAPTCHA keys come out of every shop (gcaptcha_enable,
-- gcaptcha_site_key, gcaptcha_secret_key) and Turnstile's come in switched off with no keys
-- (turnstile_enable 0, turnstile_site_key '', turnstile_secret_key ''): a shop that had reCAPTCHA on signs in without a
-- check until its owner puts a Turnstile widget's two keys in Settings > General and turns it on, rather than being
-- locked out by a widget that no longer exists. The settings' sync triggers (0041) are made again first, so the new secret
-- key, like the old one, is never logged for the devices. Running it again changes nothing.
DROP TRIGGER IF EXISTS "rpos_sync__app_config__i";
DROP TRIGGER IF EXISTS "rpos_sync__app_config__u";
DROP TRIGGER IF EXISTS "rpos_sync__app_config__d";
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

DELETE FROM "app_config" WHERE "key" IN ('gcaptcha_enable', 'gcaptcha_site_key', 'gcaptcha_secret_key');
INSERT INTO "app_config" ("key", "value") SELECT 'turnstile_enable', '0' WHERE NOT EXISTS (SELECT 1 FROM "app_config" WHERE "key" = 'turnstile_enable');
INSERT INTO "app_config" ("key", "value") SELECT 'turnstile_site_key', '' WHERE NOT EXISTS (SELECT 1 FROM "app_config" WHERE "key" = 'turnstile_site_key');
INSERT INTO "app_config" ("key", "value") SELECT 'turnstile_secret_key', '' WHERE NOT EXISTS (SELECT 1 FROM "app_config" WHERE "key" = 'turnstile_secret_key');
