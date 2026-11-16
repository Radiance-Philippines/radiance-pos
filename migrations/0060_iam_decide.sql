-- radiance-pos migration 0060: Radiance ID decides the password, P2 (radiance-pos #360; radianceph docs/IAM.md §4.19 and
-- §API (P2); owner, 2026-11-16: "Radiance ID na ang magdedesisyon", the shop's no decides a mismatch: "2 with
-- throttling"). Additive: two small tables, untouched until a shop's .env says RADIANCE_ID=decide (a host setting after
-- the owner's dialog for that shop; never the demo). Never synced to devices and emptied in a device's copy: they stay on
-- the shop's server (core/Sync/Tables).
--   rpos_iam_decide    one row (id 1), the shop's memory of Radiance ID between requests (core/RadianceIdDecide):
--                      the owner's step in the last signed answer and when (admin_step, admin_step_at), the failures in a
--                      row and the time until which Radiance ID is skipped (fails, skip_until: 3 in a row, 60 s), when
--                      the last heartbeat went (heartbeat_at), the fallbacks of each kind not yet reported (c_*, counts
--                      only), and when the shop was marked out of step with Radiance ID, and why (never a password or a
--                      hash). Rows are written by the sign-in and read by tools/iam-send.php.
--   rpos_iam_mismatch  the sign-ins where Radiance ID said yes and the shop said no (the shop's no decides), per
--                      username (lower case), for the throttle: 5 in 15 minutes and Radiance ID is not asked about that
--                      name for 15 minutes. Only a name and a time; trimmed to the last hour.
CREATE TABLE IF NOT EXISTS "rpos_iam_decide" (
    "id" INTEGER PRIMARY KEY CHECK ("id" = 1),
    "admin_step" TEXT CHECK ("admin_step" IS NULL OR "admin_step" IN ('local', 'shadow', 'decide')),
    "admin_step_at" INTEGER NOT NULL DEFAULT 0,
    "fails" INTEGER NOT NULL DEFAULT 0,
    "skip_until" INTEGER NOT NULL DEFAULT 0,
    "heartbeat_at" INTEGER NOT NULL DEFAULT 0,
    "c_unreachable" INTEGER NOT NULL DEFAULT 0,
    "c_behind" INTEGER NOT NULL DEFAULT 0,
    "c_disagree" INTEGER NOT NULL DEFAULT 0,
    "c_limited" INTEGER NOT NULL DEFAULT 0,
    "c_local_no" INTEGER NOT NULL DEFAULT 0,
    "out_of_step_at" INTEGER,
    "out_of_step_why" TEXT
) STRICT;

CREATE TABLE IF NOT EXISTS "rpos_iam_mismatch" (
    "id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "at" INTEGER NOT NULL,
    "name_key" TEXT NOT NULL CHECK (length("name_key") BETWEEN 1 AND 160)
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_iam_mismatch_name" ON "rpos_iam_mismatch" ("name_key", "at");
