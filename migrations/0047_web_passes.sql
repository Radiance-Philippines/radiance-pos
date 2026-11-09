-- radiance-pos migration 0047: a one-time pass from the app to the web (owner, via the Android session, 2026-11-09: "andaming
-- button na nag reredirect sa web … tapos need ko pa mag sign in"): a page the apps don't draw yet opens in the browser
-- already signed in. A paired device asks for one for the person signed in on it (sync/office/web-pass, signed by the
-- device and that person's token); the link signs them in once, within 60 seconds, and lands on that page of this shop.
-- Additive: one new table, not synced (core/Sync/Tables SKIP).
--   rpos_web_passes  a pass: its SHA-256 only, for whom, from which device, the page (a path in this shop), when made, until
--                    when, when used (once)
CREATE TABLE IF NOT EXISTS "rpos_web_passes" (
    "token_hash" TEXT PRIMARY KEY,
    "person_id" INTEGER NOT NULL,
    "device_id" INTEGER NOT NULL,
    "page" TEXT NOT NULL DEFAULT '',
    "created_at" INTEGER NOT NULL,
    "expires_at" INTEGER NOT NULL,
    "used_at" INTEGER
) STRICT;
