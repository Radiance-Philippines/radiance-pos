-- radiance-pos migration 0056: the shop file's epoch for Radiance ID, phase 1, Shadow (radiance-pos #354, #321;
-- radianceph docs/IAM.md §4.5 and §API 4, 5; admin/app/Support/Iam/ShadowImport.php EPOCH /^[A-Za-z0-9_-]{16,64}$/D).
-- Radiance ID refuses a copy or a batch of changes without it (422 invalid, field epoch: the first live copy, /test,
-- 2026-11-15). Each shop file has its own random id, made once and kept in the file, sent with every copy
-- (tools/iam-export.php) and every batch of changes (tools/iam-send.php). A restored file makes a new one: its outbox
-- numbers start again, and Radiance ID then refuses its changes (409 epoch_changed) until a full re-copy with the new
-- epoch comes (core/RadianceIdEpoch notices the restore and makes it; tools/iam-send.php sends the re-copy).
-- Additive: one new table of one row, made here for every shop file (tools/migrate.php: deploy/activate.sh at the
-- release, tools/new-shop.php for a new shop), so the read-only export never meets a file without one. A file restored
-- from before this migration gets its own new one at the next migrate. Never synced to devices (core/Sync/Tables SKIP)
-- and emptied in a device's copy (COPY_EMPTY): a file rebuilt from a device's copy never carries the server's epoch.
--   rpos_iam_epoch  id (always 1: one per file), epoch (32 lowercase hex: bin2hex(random_bytes(16)), here
--                   lower(hex(randomblob(16))), the same shape), made_at (Unix seconds), why (first: made once; restored:
--                   the host saw the file's outbox numbers go back, or another epoch than the file it saw last; answer:
--                   Radiance ID acknowledged numbers this file never gave; by_hand: tools/iam-epoch.php --new after a
--                   person restored the file). Changed only by core/RadianceIdEpoch, each time in the activity log.
CREATE TABLE IF NOT EXISTS "rpos_iam_epoch" (
    "id" INTEGER PRIMARY KEY CHECK ("id" = 1),
    "epoch" TEXT NOT NULL CHECK (length("epoch") = 32 AND "epoch" NOT GLOB '*[^0-9a-f]*'),
    "made_at" INTEGER NOT NULL,
    "why" TEXT NOT NULL CHECK ("why" IN ('first', 'restored', 'answer', 'by_hand'))
) STRICT;

INSERT OR IGNORE INTO "rpos_iam_epoch" ("id", "epoch", "made_at", "why")
VALUES (1, lower(hex(randomblob(16))), CAST(strftime('%s', 'now') AS INTEGER), 'first');
