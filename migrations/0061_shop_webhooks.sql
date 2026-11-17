-- radiance-pos migration 0061: incoming webhooks for the shop, phase 1 (radiance-pos #382; owner, 2026-11-18: "incoming
-- webhooks?" -> "Sa POS v3 shops"; sources picked: online orders, payments, delivery apps, anything). Additive only: four new
-- tables, IF NOT EXISTS; no existing table or row is touched. The number is older than 0070 and 0071 (it was claimed before
-- them): tools/migrate.php applies any file whose number is not in rpos_migrations, so a shop already at 0071 gets it.
--   rpos_hooks             one row per hook: POST <shop>/hooks/<hook_id>. secret: sealed with the shop's ENCRYPTION_KEY
--                          (modules/config/lib/Crypt), never the plain text; auth_mode hmac (X-Radiance-Signature over
--                          "<timestamp>.<raw body>") or bearer; action: order (a held sale for the counter), notice, payment_ref;
--                          mapping: JSON, which field of the payload goes where (dotted paths); kind: generic now, a provider's own
--                          later (phases 2 to 4)
--   rpos_hook_deliveries   every call a hook answered: its time, address, a few headers, the raw body (up to 1 MB), whether the
--                          signature held, what became of it (stored | done | failed | ignored) and why; kept 30 days
--                          (tools/live-prune.php)
--   rpos_hook_nonces       a call's replay keys (its signature, or a secret-token hook's body hash), kept 24 hours, so a call is never accepted twice
--                          (as rpos_phone_sigs); reference on a delivery: the order number an order hook mapped, so one order is held once
--   rpos_hook_rate         the calls a hook answered each minute (and the refused ones), for its limit
-- Never synced to devices (core/Sync/Tables SKIP and COPY_EMPTY); the staging sanitizer blanks the bodies and the secrets.
CREATE TABLE IF NOT EXISTS "rpos_hooks" (
    "hook_id" TEXT PRIMARY KEY,
    "name" TEXT NOT NULL,
    "kind" TEXT NOT NULL DEFAULT 'generic',
    "secret" TEXT NOT NULL DEFAULT '',
    "auth_mode" TEXT NOT NULL DEFAULT 'hmac' CHECK ("auth_mode" IN ('hmac', 'bearer')),
    "enabled" INTEGER NOT NULL DEFAULT 1 CHECK ("enabled" IN (0, 1)),
    "action" TEXT NOT NULL DEFAULT 'notice' CHECK ("action" IN ('order', 'notice', 'payment_ref')),
    "mapping" TEXT NOT NULL DEFAULT '{}',
    "created_by" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL,
    "secret_at" TEXT NOT NULL,
    "last_delivery_at" TEXT DEFAULT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_hook_deliveries" (
    "delivery_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "hook_id" TEXT NOT NULL REFERENCES "rpos_hooks" ("hook_id") ON DELETE CASCADE,
    "received_at" TEXT NOT NULL,
    "ip" TEXT NOT NULL DEFAULT '',
    "headers" TEXT NOT NULL DEFAULT '{}',
    "body" TEXT NOT NULL DEFAULT '',
    "signature_ok" INTEGER NOT NULL DEFAULT 0 CHECK ("signature_ok" IN (0, 1)),
    "status" TEXT NOT NULL DEFAULT 'stored' CHECK ("status" IN ('stored', 'done', 'failed', 'ignored')),
    "result" TEXT NOT NULL DEFAULT '',
    "action_ref" TEXT NOT NULL DEFAULT '',
    "reference" TEXT NOT NULL DEFAULT '',
    "replayed_at" TEXT DEFAULT NULL,
    "replayed_by" INTEGER DEFAULT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_hook_deliveries__hook" ON "rpos_hook_deliveries" ("hook_id", "delivery_id");
CREATE INDEX IF NOT EXISTS "rpos_hook_deliveries__received" ON "rpos_hook_deliveries" ("received_at");
CREATE INDEX IF NOT EXISTS "rpos_hook_deliveries__reference" ON "rpos_hook_deliveries" ("hook_id", "reference");
CREATE TABLE IF NOT EXISTS "rpos_hook_nonces" (
    "hook_id" TEXT NOT NULL,
    "nonce_hash" TEXT NOT NULL,
    "at" INTEGER NOT NULL,
    PRIMARY KEY ("hook_id", "nonce_hash")
) STRICT, WITHOUT ROWID;
CREATE INDEX IF NOT EXISTS "rpos_hook_nonces__at" ON "rpos_hook_nonces" ("at");
CREATE TABLE IF NOT EXISTS "rpos_hook_rate" (
    "hook_id" TEXT NOT NULL,
    "minute" INTEGER NOT NULL,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('ok', 'bad')),
    "hits" INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY ("hook_id", "minute", "kind")
) STRICT, WITHOUT ROWID;
