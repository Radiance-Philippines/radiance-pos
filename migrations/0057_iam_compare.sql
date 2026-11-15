-- radiance-pos migration 0057: Radiance ID's compare queue, phase 1, Shadow (radiance-pos #321 step 6; radianceph
-- docs/IAM.md §API 6; owner, IAM dialogs 2026-11-10: "same username and pass pa rin sila"). After the shop has decided a
-- password sign-in, the shop sends Radiance ID the same question only to compare: the answer ok or denied, the hash
-- version before any upgrade and the password SEALED to Radiance ID's intake key. Additive: one new table, empty until
-- the shop's switch is on (its .env RADIANCE_ID=shadow, a host setting after the owner's dialog); nobody's sign-in
-- changes, and a sign-in never waits for it. Never synced to devices (core/Sync/Tables SKIP) and emptied in a device's
-- copy (COPY_EMPTY): it stays on the shop's server.
--   rpos_iam_compare  one compare waiting to be sent (core/RadianceIdCompare): when (Unix seconds), the username as
--                     typed (trimmed), the shop's answer, the hash version before any upgrade (null: no such person),
--                     the password sealed (never in clear: the plain one is only in memory at the sign-in and is
--                     sealed at once), the address, how many tries so far and when a sender last took it. Capped in
--                     size and age (RadianceIdCompare::MAX_ROWS, MAX_AGE: the oldest dropped, counted in the error
--                     log); the sign-in's own request sends it right after its answer when the host can, else
--                     tools/iam-send.php does; a row Radiance ID acknowledged is deleted.
CREATE TABLE IF NOT EXISTS "rpos_iam_compare" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "at" INTEGER NOT NULL,
    "username" TEXT NOT NULL CHECK (length("username") BETWEEN 1 AND 160),
    "result" TEXT NOT NULL CHECK ("result" IN ('ok', 'denied')),
    "hash_version" INTEGER CHECK ("hash_version" IS NULL OR "hash_version" IN (1, 2, 3)),
    "password_sealed" TEXT NOT NULL CHECK (length("password_sealed") BETWEEN 1 AND 1024),
    "address" TEXT,
    "tries" INTEGER NOT NULL DEFAULT 0,
    "claimed_at" INTEGER
) STRICT;
