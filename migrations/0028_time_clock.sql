-- radiance-pos migration 0028: the time clock that can't be cheated (#173; owner, 2026-10-31: "find a secure ttamper
-- proof and hindi ako maduduya ng mga empleyado time in time out mechanism."; dialog: the QR on the shop PC, the phone
-- locked to one person, GPS at the shop). Additive: new tables, IF NOT EXISTS; OSPOS never reads them.
-- docs/android/DESIGN.md section 6.
--   rpos_clock_devices: the PC a branch's QR shows on (Settings > Time clock > Use this PC); its cookie holds the
--     token, kept here hashed; another PC set for the branch ends the first one's
--   rpos_clock_spots: a branch's spot (set from a phone standing there) and how far from it a punch may be
--   rpos_punches: a time in or out, as it happened: the server's time, the branch's QR window, the phone that signed
--     it and where it was; each holds the hash of the one before it (a changed or removed one shows), and triggers
--     refuse UPDATE and DELETE
--   rpos_punch_fixes: a fix by the owner or an admin: a punch that should not count, or one that was missed, with the
--     reason and who; chained and append-only as the punches
--   rpos_punch_refusals: a punch refused, and why (expired QR, away from the shop, a fake location), so the owner sees
--     attempts
CREATE TABLE IF NOT EXISTS "rpos_clock_devices" (
    "device_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "location_id" INTEGER NOT NULL,
    "token_hash" TEXT NOT NULL,
    "name" TEXT NOT NULL DEFAULT '',
    "set_by" INTEGER NOT NULL DEFAULT 0,
    "set_at" TEXT NOT NULL,
    "revoked_at" TEXT DEFAULT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_clock_devices__location" ON "rpos_clock_devices" ("location_id", "revoked_at");
CREATE TABLE IF NOT EXISTS "rpos_clock_spots" (
    "location_id" INTEGER PRIMARY KEY,
    "lat" REAL NOT NULL,
    "lng" REAL NOT NULL,
    "radius" INTEGER NOT NULL DEFAULT 100,
    "set_by" INTEGER NOT NULL DEFAULT 0,
    "set_at" TEXT NOT NULL
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_punches" (
    "punch_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "location_id" INTEGER NOT NULL,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('in', 'out')),
    "at" TEXT NOT NULL,
    "phone_id" INTEGER NOT NULL,
    "lat" REAL NOT NULL,
    "lng" REAL NOT NULL,
    "accuracy" REAL NOT NULL,
    "distance" INTEGER NOT NULL,
    "window" INTEGER NOT NULL,
    "prev_hash" TEXT NOT NULL,
    "hash" TEXT NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_punches__person" ON "rpos_punches" ("person_id", "at");
CREATE INDEX IF NOT EXISTS "rpos_punches__at" ON "rpos_punches" ("at");
CREATE TRIGGER IF NOT EXISTS "rpos_punches__no_update" BEFORE UPDATE ON "rpos_punches"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a punch is never changed; a fix is a new row in rpos_punch_fixes'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_punches__no_delete" BEFORE DELETE ON "rpos_punches"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a punch is never deleted; a fix is a new row in rpos_punch_fixes'); END;
CREATE TABLE IF NOT EXISTS "rpos_punch_fixes" (
    "fix_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "punch_id" INTEGER DEFAULT NULL,
    "person_id" INTEGER NOT NULL,
    "location_id" INTEGER NOT NULL,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('in', 'out', 'void')),
    "at" TEXT NOT NULL,
    "reason" TEXT NOT NULL,
    "made_by" INTEGER NOT NULL,
    "made_at" TEXT NOT NULL,
    "prev_hash" TEXT NOT NULL,
    "hash" TEXT NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_punch_fixes__person" ON "rpos_punch_fixes" ("person_id", "at");
CREATE TRIGGER IF NOT EXISTS "rpos_punch_fixes__no_update" BEFORE UPDATE ON "rpos_punch_fixes"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a fix is never changed; make another'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_punch_fixes__no_delete" BEFORE DELETE ON "rpos_punch_fixes"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a fix is never deleted; make another'); END;
CREATE TABLE IF NOT EXISTS "rpos_punch_refusals" (
    "refusal_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "phone_id" INTEGER NOT NULL,
    "location_id" INTEGER NOT NULL DEFAULT 0,
    "at" TEXT NOT NULL,
    "reason" TEXT NOT NULL,
    "distance" INTEGER DEFAULT NULL,
    "accuracy" REAL DEFAULT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_punch_refusals__at" ON "rpos_punch_refusals" ("at");
