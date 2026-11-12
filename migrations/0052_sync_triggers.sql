-- radiance-pos migration 0052: the sync's triggers only where a device is paired (radiance-pos #330, batch 2; owner,
-- 2026-11-12: "pskiayos ng mga caching", dialog "Hindi, code fixes na lang"; the PM's rules for the device sync). 0041's
-- 222 rpos_sync__* triggers are most of a shop file's schema (about 300 KB on the canary shops), which SQLite parses
-- again on every request: Home 14.5 -> 6.8 ms and the register's item search 11.9 -> 4.3 ms without them. So a shop
-- keeps them only while it has a paired device (core/Sync/Triggers):
--   rpos_sync_triggers        one row: the trigger epoch, whether the file has its triggers, when that last changed. A
--                             drop and a create of the triggers each move the epoch on; never synced, emptied in a
--                             device's copy (core/Sync/Tables SKIP, COPY_EMPTY)
--   rpos_device_copies.epoch  the epoch of a device copy's snapshot: a copy older than the shop's epoch (the triggers
--                             taken out and made again since: its log may have a gap) is never served again
--                             (core/Sync/Copy). The copies made before this migration were made with every trigger in
--                             the file (0041 made them on every shop), so they start at the first epoch
-- Which shops drop them is not decided here (SQLite has no conditional DROP): tools/migrate.php settles the triggers
-- right after this migration, in its transaction, and after every later one (Triggers::settle): a shop without a
-- paired device (rpos_devices without revoked_at) drops every rpos_sync__* trigger and moves the epoch on; a shop with
-- one keeps them all. rpos_sync_log and its sqlite_sequence are never touched (the log's seq goes on from where it was
-- at the next pairing). A shop on a line without 0041 yet gets 0041's triggers first, then this, then the settling. A
-- device's file never drops its triggers: this SQL takes none out, and a device's file is not migrated by
-- tools/migrate.php.
CREATE TABLE IF NOT EXISTS "rpos_sync_triggers" (
    "id" INTEGER PRIMARY KEY CHECK ("id" = 1),
    "epoch" INTEGER NOT NULL,
    "present" INTEGER NOT NULL CHECK ("present" IN (0, 1)),
    "changed_at" INTEGER NOT NULL
) STRICT;
INSERT OR IGNORE INTO "rpos_sync_triggers" ("id", "epoch", "present", "changed_at") VALUES (1, 1, 1, CAST(strftime('%s', 'now') AS INTEGER));
ALTER TABLE "rpos_device_copies" ADD COLUMN "epoch" INTEGER NOT NULL DEFAULT 0;
UPDATE "rpos_device_copies" SET "epoch" = 1;
