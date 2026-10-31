-- radiance-pos migration 0017: who is online in the staff chat (owner, 2026-10-25: "add online / active presence"; #105).
-- Additive: one new table, IF NOT EXISTS; OSPOS never reads it, and tools/export-mysql.php leaves it out.
-- One row per employee: when a POS page of theirs was last open and in front of them (the browser's heartbeat while the
-- tab is visible, modules/chat/lib/Chat_presence::touch). Written at most once a minute per person (the row is read
-- first and only written when it is a minute old), never for Radiance's "super" or a deleted employee. The chat shows
-- "Online" (seen in the last 2 minutes), "Active 5 min ago" (today), "Last seen <date>" (before), nothing without a row.
--   person_id  the employee (employees.person_id)
--   last_seen  'Y-m-d H:i:s', the shop's time
CREATE TABLE IF NOT EXISTS "rpos_presence" (
    "person_id" INTEGER NOT NULL PRIMARY KEY,
    "last_seen" TEXT NOT NULL
) STRICT, WITHOUT ROWID;
