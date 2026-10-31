-- radiance-pos migration 0027: the phones linked to the shop's people, for Radiance POS V3 for Android (#172; owner,
-- 2026-10-31: "android companion app."; dialog: "Phone locked to one person"). Additive: two new tables, IF NOT
-- EXISTS; OSPOS never reads them. docs/android/DESIGN.md.
--   rpos_phone_links: a one-time code the owner (or an admin) shows as a QR to link one person's phone; kept hashed
--     (sha256), good for 10 minutes and once
--     code_hash, person_id, made_by, made_at, expires_at, used_at, used_by_phone
--   rpos_phones: a linked phone; every request it makes is signed by its key (EC P-256, made in the phone's hardware
--     and never leaving it); one phone per person: linking another revokes the earlier one
--     phone_id, person_id, public_key (DER, base64), attestation (the key's attestation chain, base64 DER, joined by
--     "."), attested ("strongbox" | "tee" | "software" | ""), model, android, app_version, push_token (Firebase),
--     linked_at, linked_by, last_seen_at, revoked_at, revoked_by
--   rpos_phone_sigs: the signatures seen in the last few minutes, so one is never accepted twice
CREATE TABLE IF NOT EXISTS "rpos_phone_links" (
    "code_hash" TEXT PRIMARY KEY,
    "person_id" INTEGER NOT NULL,
    "made_by" INTEGER NOT NULL DEFAULT 0,
    "made_at" TEXT NOT NULL,
    "expires_at" TEXT NOT NULL,
    "used_at" TEXT DEFAULT NULL,
    "used_by_phone" INTEGER DEFAULT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_phones" (
    "phone_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "public_key" TEXT NOT NULL,
    "attestation" TEXT NOT NULL DEFAULT '',
    "attested" TEXT NOT NULL DEFAULT '',
    "model" TEXT NOT NULL DEFAULT '',
    "android" TEXT NOT NULL DEFAULT '',
    "app_version" TEXT NOT NULL DEFAULT '',
    "push_token" TEXT NOT NULL DEFAULT '',
    "linked_at" TEXT NOT NULL,
    "linked_by" INTEGER NOT NULL DEFAULT 0,
    "last_seen_at" TEXT DEFAULT NULL,
    "revoked_at" TEXT DEFAULT NULL,
    "revoked_by" INTEGER DEFAULT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_phones__person" ON "rpos_phones" ("person_id", "revoked_at");
CREATE TABLE IF NOT EXISTS "rpos_phone_sigs" (
    "sig_hash" TEXT PRIMARY KEY,
    "phone_id" INTEGER NOT NULL,
    "at" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_phone_sigs__at" ON "rpos_phone_sigs" ("at");
