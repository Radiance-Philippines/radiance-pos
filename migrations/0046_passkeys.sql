-- radiance-pos migration 0046: passkeys, signing in with the device's fingerprint, face or screen lock instead of the
-- password (owner, 2026-11-09: "passkey?", then "Passkey sign-in"; his dialog: "Username, then fingerprint",
-- "Everyone"). The password stays. Additive: two new tables, no row of a shop changed. Neither is synced (core/Sync/Tables
-- SKIP): a credential stays on the shop's server, and a device signs a person in through it online (sync/passkey).
--   rpos_passkeys            one row a person's passkey in this shop: its credential id (base64url, as the browser
--                            names it), its public key (PEM; Ed25519 as "ed25519:<base64>"), its algorithm (COSE: -7
--                            ES256, -257 RS256, -8 EdDSA), its signature counter, its authenticator's model (AAGUID, hex),
--                            the name its person gave it, when it was added and last used; removed, never deleted (who
--                            and when: the activity log keeps the rest)
--   rpos_passkey_challenges  a paired device's passkey sign-in in progress (sync/passkey/challenge, then signin): the
--                            challenge, which device, for whom (0: a username the shop doesn't have), until when; used once
CREATE TABLE IF NOT EXISTS "rpos_passkeys" (
    "passkey_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "credential_id" TEXT NOT NULL UNIQUE,
    "public_key" TEXT NOT NULL,
    "alg" INTEGER NOT NULL CHECK ("alg" IN (-7, -257, -8)),
    "sign_count" INTEGER NOT NULL DEFAULT 0,
    "aaguid" TEXT NOT NULL DEFAULT '',
    "name" TEXT NOT NULL DEFAULT '',
    "created_at" TEXT NOT NULL,
    "last_used_at" TEXT,
    "removed_at" TEXT,
    "removed_by" INTEGER
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_passkeys__person" ON "rpos_passkeys" ("person_id", "removed_at");

CREATE TABLE IF NOT EXISTS "rpos_passkey_challenges" (
    "challenge" TEXT PRIMARY KEY,
    "device_id" INTEGER NOT NULL,
    "person_id" INTEGER NOT NULL,
    "expires_at" INTEGER NOT NULL
) STRICT;
