-- radiance-pos migration 0070: the encrypted, read-only cache of a retired shop's accounts, IAM P3a (radiance-pos #366;
-- radianceph docs/IAM.md §4.15, §API (P3) 3; radianceph PR #138; owner, 2026-11-16: "Radiance ID is the master; each retired
-- shop keeps an encrypted cache, used only when Radiance ID can't be reached"). Additive: two tables, EMPTY until
-- tools/iam-retire.php fills them for one shop (a host step after the owner's dialog for that shop; never the demo). Never
-- synced to devices and emptied in a device's copy (core/Sync/Tables SKIP and COPY_EMPTY).
--   rpos_iam_cache        one row per person Radiance ID has for the shop (deleted ones too). The secrets (the hash, the
--                         authenticator secret) live only in `box`: XChaCha20-Poly1305 under the shop's cache key (a file on
--                         the POS host, run/keys/iam-cache/<slug>.key, never in the shop folder), every plain column bound
--                         in the box's associated data, so a copied file shows no hash and an edited row no longer opens.
--   rpos_iam_cache_state  one row (id 1): the pull cursor, the cache key's id, when the shop was retired / stepped back,
--                         when it last pulled and checked, and the counts not yet reported (counts only).
--                         back_pending (1 until Radiance ID acknowledged `shop_step` back), signed_step and signed_step_at
--                         (the step in the last signed answer: the cron steps back when it says less than retired).
CREATE TABLE IF NOT EXISTS "rpos_iam_cache" (
    "person_id" INTEGER PRIMARY KEY,
    "username" TEXT NOT NULL,
    "deleted" INTEGER NOT NULL DEFAULT 0 CHECK ("deleted" IN (0, 1)),
    "paused" INTEGER NOT NULL DEFAULT 0 CHECK ("paused" IN (0, 1)),
    "kind" TEXT CHECK ("kind" IS NULL OR "kind" IN ('bcrypt', 'md5_wrapped', 'argon2id')),
    "new_password" TEXT NOT NULL DEFAULT 'none' CHECK ("new_password" IN ('due', 'declined', 'none')),
    "password_at" INTEGER,
    "mfa" INTEGER NOT NULL DEFAULT 0 CHECK ("mfa" IN (0, 1)),
    "seq" INTEGER NOT NULL DEFAULT 0,
    "fp" TEXT NOT NULL DEFAULT '',
    "box" TEXT NOT NULL,
    "refreshed_at" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_iam_cache_username" ON "rpos_iam_cache" ("username" COLLATE NOCASE);

CREATE TABLE IF NOT EXISTS "rpos_iam_cache_state" (
    "id" INTEGER PRIMARY KEY CHECK ("id" = 1),
    "cursor" INTEGER NOT NULL DEFAULT 0,
    "key_id" TEXT,
    "retired_at" INTEGER,
    "back_at" INTEGER,
    "back_pending" INTEGER NOT NULL DEFAULT 0,
    "signed_step" TEXT,
    "signed_step_at" INTEGER NOT NULL DEFAULT 0,
    "pulled_at" INTEGER NOT NULL DEFAULT 0,
    "check_sent_at" INTEGER NOT NULL DEFAULT 0,
    "checked_at" INTEGER NOT NULL DEFAULT 0,
    "c_cache" INTEGER NOT NULL DEFAULT 0,
    "c_cache_stale" INTEGER NOT NULL DEFAULT 0,
    "c_cache_missing" INTEGER NOT NULL DEFAULT 0,
    "c_change_wait" INTEGER NOT NULL DEFAULT 0
) STRICT;
INSERT OR IGNORE INTO "rpos_iam_cache_state" ("id") VALUES (1);

--   rpos_iam_cache_tries  the wrong tries the cache answered (a username in lower case, or an address, and a time), for the shop-side
--                         limiter that applies whenever the cache answers: 10 a username and 30 an address in 15 minutes, then the
--                         `limited` words. Trimmed to the last hour. Never a password.
CREATE TABLE IF NOT EXISTS "rpos_iam_cache_tries" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "at" INTEGER NOT NULL,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('u', 'a')),
    "name_key" TEXT NOT NULL CHECK (length("name_key") BETWEEN 1 AND 160)
) STRICT;
--   rpos_iam_cache_undo   an account made in Radiance ID whose ANSWER was lost (amendment H): the reserved person's row was released, so
--                         a `deleted` for that person (via undo) waits here until iam-send's minute cron has sent it and Radiance
--                         ID acknowledged it (200, or 409 unknown_person). Meanwhile a 409 username_taken for that username shows
--                         "try again in a minute", not the taken words. Never synced to devices.
CREATE TABLE IF NOT EXISTS "rpos_iam_cache_undo" (
    "person_id" INTEGER PRIMARY KEY,
    "username" TEXT NOT NULL,
    "at" INTEGER NOT NULL,
    "tries" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_iam_cache_tries_key" ON "rpos_iam_cache_tries" ("kind", "name_key", "at");
