-- radiance-pos migration 0046: passkeys, signing in with the fingerprint or face instead of the password (owner,
-- 2026-11-09: "passkey?", then "Passkey sign-in"; his dialogs: "Username, then fingerprint", "Everyone", a switch per
-- device on for phones and tablets and off for PCs, fingerprint or face only, the password asked again to add one, the
-- app offering it in Profile only; radiance-pos-apps docs/PASSKEYS.md). The password stays. Additive: new tables and one
-- column with a default; no person's sign-in changes until they add a passkey. None of it is synced (core/Sync/Tables
-- SKIP): credentials stay on the shop's server, and a device signs in through it online (sync/passkey, sync/passkeys).
--   rpos_passkeys            a person's passkey in this shop: its credential id (base64url), public key (PEM; Ed25519 as
--                            "ed25519:<base64>"), algorithm (COSE: -7 ES256, -257 RS256, -8 EdDSA), signature counter,
--                            authenticator model (AAGUID, hex), whether it is synced across the person's devices (the
--                            authenticator's backup state), the name its person gave it, added, last used; removed, never
--                            deleted
--   rpos_person_auth         per person: their passkey user handle (32 random bytes, base64url: never their id, never the
--                            same in two shops) and when their password was last set (password_at, the devices' 30 days)
--   rpos_passkey_challenges  a challenge given (sign-in or a new passkey; the web keeps its own in the session): its
--                            SHA-256 only, which device (0: none), for whom, until when, used once
--   rpos_devices.platform_unlock  the device's switch (Office > Devices): may its people unlock it with their fingerprint
--                            or face when offline. On for the phones and tablets paired so far, off for the PCs (a shared
--                            counter PC keeps the password)
CREATE TABLE IF NOT EXISTS "rpos_passkeys" (
    "passkey_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "credential_id" TEXT NOT NULL UNIQUE,
    "public_key" TEXT NOT NULL,
    "alg" INTEGER NOT NULL CHECK ("alg" IN (-7, -257, -8)),
    "sign_count" INTEGER NOT NULL DEFAULT 0,
    "aaguid" TEXT NOT NULL DEFAULT '',
    "synced" INTEGER NOT NULL DEFAULT 0 CHECK ("synced" IN (0, 1)),
    "name" TEXT NOT NULL DEFAULT '',
    "created_at" TEXT NOT NULL,
    "last_used_at" TEXT,
    "removed_at" TEXT,
    "removed_by" INTEGER
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_passkeys__person" ON "rpos_passkeys" ("person_id", "removed_at");

CREATE TABLE IF NOT EXISTS "rpos_person_auth" (
    "person_id" INTEGER PRIMARY KEY,
    "user_handle" TEXT UNIQUE,
    "password_at" TEXT
) STRICT;

CREATE TABLE IF NOT EXISTS "rpos_passkey_challenges" (
    "challenge_hash" TEXT PRIMARY KEY,
    "purpose" TEXT NOT NULL CHECK ("purpose" IN ('signin', 'create')),
    "device_id" INTEGER NOT NULL,
    "person_id" INTEGER NOT NULL,
    "created_at" INTEGER NOT NULL,
    "expires_at" INTEGER NOT NULL,
    "used_at" INTEGER
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_passkey_challenges__device" ON "rpos_passkey_challenges" ("device_id", "used_at");

ALTER TABLE "rpos_devices" ADD COLUMN "platform_unlock" INTEGER NOT NULL DEFAULT 0;
UPDATE "rpos_devices" SET "platform_unlock" = 1 WHERE "platform" IN ('android', 'ios');
