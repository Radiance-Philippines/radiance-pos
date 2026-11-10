-- radiance-pos migration 0048: signing in with Google, the web first (radiance-pos-apps docs/GOOGLE-SIGNIN.md, 9959a92;
-- owner, 2026-11-09: "planuhin ang google sign in"; his answers: everyone may link it in Profile with the password asked
-- again, a shop switch on at release that Radiance support may turn off and off on /demo, own devices only, one project
-- "Radiance Sign-in", and a forgotten password set again after a fresh Google sign-in). A person LINKS their Google
-- account, never signs up: the key is Google's "sub", the email only says which account it is. Additive: new tables and
-- two columns with a default; nobody's sign-in changes until they link Google. None of it is synced (core/Sync/Tables
-- SKIP) and a device's copy has it empty: it stays on the shop's server.
--   rpos_person_google      a person's Google link in this shop: the sub, the email at link time (masked once removed),
--                           how it was linked (web, android, windows), when, the last use; removed, never deleted (who,
--                           why). One open link per sub and per person (the partial unique indexes)
--   rpos_google_challenges  a device's nonce for a Google sign-in or link (W2, sync/google; the web keeps its own in the
--                           session): its SHA-256 only, which device, for whom, until when, used once. Its own table:
--                           0046's STRICT CHECK on rpos_passkey_challenges.purpose can't be widened without a rebuild
--   rpos_device_people.method  how a person's token on a device was given: password, passkey, google (an unlink ends
--                           only the Google-made ones)
--   rpos_person_auth.sessions_after  the person's web sessions signed in before this moment end (a password set again
--                           through Google ends their other sessions; modules/guard)
CREATE TABLE IF NOT EXISTS "rpos_person_google" (
    "link_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "sub" TEXT NOT NULL,
    "email" TEXT NOT NULL,
    "via" TEXT NOT NULL CHECK ("via" IN ('web', 'android', 'windows')),
    "linked_at" TEXT NOT NULL,
    "last_used_at" TEXT,
    "removed_at" TEXT,
    "removed_by" INTEGER,
    "removed_why" TEXT CHECK ("removed_why" IN ('self', 'owner', 'person_removed'))
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_person_google__sub" ON "rpos_person_google" ("sub") WHERE "removed_at" IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_person_google__person" ON "rpos_person_google" ("person_id") WHERE "removed_at" IS NULL;

CREATE TABLE IF NOT EXISTS "rpos_google_challenges" (
    "nonce_hash" TEXT PRIMARY KEY,
    "purpose" TEXT NOT NULL CHECK ("purpose" IN ('signin', 'link')),
    "device_id" INTEGER NOT NULL,
    "person_id" INTEGER NOT NULL,
    "created_at" INTEGER NOT NULL,
    "expires_at" INTEGER NOT NULL,
    "used_at" INTEGER
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_google_challenges__device" ON "rpos_google_challenges" ("device_id", "used_at");

ALTER TABLE "rpos_device_people" ADD COLUMN "method" TEXT NOT NULL DEFAULT 'password';
ALTER TABLE "rpos_person_auth" ADD COLUMN "sessions_after" TEXT;
